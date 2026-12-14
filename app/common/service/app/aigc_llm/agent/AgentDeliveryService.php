<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,DeliveryLoop,TaskCharges};
use think\facade\Db;
use InvalidArgumentException;

/** Durable host for the shared delivery loop. Paid I/O never runs under a DB lock. */
final class AgentDeliveryService
{
    private const INSPECTORS=['aigc_image'=>AgentImageInspector::class];

    /** Link native receipts only through steps of this run. Never include source artifacts. */
    public static function charges(array $run,array $steps,bool $requireSuccess=false): array
    {
        $links=['aigc_llm_agent_run'=>[(int)$run['id']]];
        foreach ($steps as $step) {
            $adapter=self::INSPECTORS[$step['tool_code']]??null;
            if (!$adapter||(int)$step['run_id']!==(int)$run['id']||(int)$step['task_id']<1) {
                if ($requireSuccess) throw new InvalidArgumentException('缺少已提交的任务');
                continue;
            }
            $links[$adapter::BUSINESS_TABLE][]=(int)$step['task_id'];
        }
        return TaskCharges::read((int)$run['tenant_id'],(int)$run['user_id'],$links,$requireSuccess);
    }

    public static function offer(array $run,array $steps): ?array
    {
        $prefs=AgentStore::json($run['preferences']);
        if (!AgentPilot::active($prefs)||!empty($prefs['_workspace'])||isset($prefs['_pilot_limit'])
            ||!empty($prefs['_sequence'])||$run['status']!=='awaiting_confirmation'||count($steps)!==1) return null;
        $step=$steps[0];
        $inspector=self::INSPECTORS[$step['tool_code']]??null;
        $plan=AgentStore::json($step['prepared']);
        if (!$inspector||$step['status']!=='proposed'||(int)$step['task_id']||!empty($plan['_removed'])
            ||($plan['inputs']['quantity']??1)!=1||!empty($plan['inputs']['reference_images'])
            ||!isset($plan['quote']['user'])||!is_numeric($plan['quote']['user'])) return null;
        try { $review=$inspector::quote((int)$run['tenant_id']); }
        catch (\Throwable) { return null; }
        $unit=(float)$plan['quote']['user'];
        $token=hash('sha256',AgentStore::encode([$run['id'],$run['approval_hash'],$step['id'],$unit,$review]));
        return compact('review','unit','token')+['step'=>(int)$step['id'],'tool'=>$step['tool_code']];
    }

    public static function authorize(array $run,string $token,int $repairs): array
    {
        $steps=AgentStore::owner('step',(int)$run['tenant_id'],(int)$run['user_id'])
            ->where('run_id',$run['id'])->select()->toArray();
        $offer=self::offer($run,$steps);
        if (!$offer||!hash_equals($offer['token'],$token)) throw new InvalidArgumentException('验收报价已变化，请刷新后重新确认');
        $state=DeliveryLoop::start($offer['step'],$repairs);
        $state['offer']=$offer;
        return $state;
    }

    public static function view(array $run,array $steps): array
    {
        $d=AgentStore::json($run['preferences'])['_delivery']??null;
        if ($d) {
            $view=array_intersect_key($d,array_flip(['phase','limit','step','checks','notice']));
            if ($run['cancel_requested']) $view['phase']='canceled';
            elseif (in_array($run['status'],AgentStore::TERMINAL,true)&&$view['phase']!=='passed') $view['phase']='attention';
            return ['delivery'=>$view];
        }
        $o=self::offer($run,$steps);
        if (!$o) return [];
        return ['review_offer'=>['token'=>$o['token'],'model'=>$o['review']['label'],
            'per_review'=>$o['review']['estimate'],'per_creation'=>$o['unit']]];
    }

    public static function acceptsChange(array $run): bool
    {
        $prefs=AgentStore::json($run['preferences']);
        return $run['phase']==='tools'&&in_array($run['status'],['running','waiting_tasks'],true)
            &&empty($run['cancel_requested'])&&($prefs['_delivery']['phase']??'')==='waiting'
            &&AgentStore::owner('step',(int)$run['tenant_id'],(int)$run['user_id'])
                ->where(['id'=>$prefs['_delivery']['step'],'run_id'=>$run['id']])
                ->whereIn('status',['submitting','running'])->count()===1;
    }

    private static function lock(array $run): array
    {
        $r=AgentStore::owner('run',(int)$run['tenant_id'],(int)$run['user_id'])->where('id',$run['id'])->lock(true)->find();
        if (!$r||!$run['lease_token']||$run['lease_token']!==$r['lease_token']||$r['status']!=='running'
            ||$r['phase']!=='tools'||(int)$r['lease_until']<time()||$r['cancel_requested'])
            throw new InvalidArgumentException('任务状态已变化');
        return $r;
    }

    private static function save(array $run,array $state,array $fields=[]): void
    {
        $prefs=AgentStore::json($run['preferences']);
        $prefs['_delivery']=$state;
        AgentStore::update($run,['preferences'=>AgentStore::encode($prefs)]+$fields);
        AgentStore::event($run,'delivery.'.$state['phase'],['step'=>$state['step'],'revision'=>count($state['checks'])]);
    }

    /** Claim the exact artifact before vision I/O. An abandoned check is never replayed. */
    private static function claim(array $run): array
    {
        $current=self::lock($run);
        $d=AgentStore::json($current['preferences'])['_delivery'];
        $step=AgentStore::owner('step',(int)$run['tenant_id'],(int)$run['user_id'])
            ->where(['run_id'=>$run['id'],'id'=>$d['step'],'status'=>'success','tool_code'=>$d['offer']['tool']])->find();
        if (!$step||!(int)$step['task_id']) throw new InvalidArgumentException('缺少已完成的步骤');
        $artifacts=AgentArtifactService::forSteps($current,[$step]);
        if (count($artifacts)!==1) throw new InvalidArgumentException('缺少唯一的验收作品');
        $d=DeliveryLoop::begin($d,(int)$step['id'],(int)$artifacts[0]['id']);
        self::save($current,$d,['lease_until'=>time()+1500]);
        return [$current,$d,$step,$artifacts[0]];
    }

    /** Returns queued, passed or attention. Only a passed revision may be delivered. */
    public static function advance(array $run): string
    {
        $state=AgentStore::json($run['preferences'])['_delivery'];
        if (in_array($state['phase'],['passed','attention'],true)) return $state['phase'];
        $t=(int)$run['tenant_id'];$u=(int)$run['user_id'];
        $next=null;
        try {
            AgentStore::access($t,$u);
            [$current,$state,$step,$artifact]=Db::transaction(static fn()=>self::claim($run));
            $offer=$state['offer'];
            $inspector=self::INSPECTORS[$offer['tool']];
            $plan=AgentStore::json($step['prepared']);
            $original=$state['original']??$plan['inputs'];
            $state['original']=$original;
            $steps=AgentStore::owner('step',$t,$u)->where('run_id',$run['id'])->select()->toArray();
            $before=self::charges($current,$steps,true);
            $report=$inspector::inspect($current,$artifact,[
                'instruction'=>$current['content'],'approved'=>$original['prompt'],
                'avoid'=>$original['negative_prompt']??'','ratio'=>$original['ratio']??'auto'
            ],$offer['review']);
            $after=self::charges($current,$steps,true);
            if ($after['calls']!==$before['calls']+1) throw new InvalidArgumentException('验收回执待核对');
            $state=DeliveryLoop::observe($state,$report);
            if ($state['phase']==='replan') {
                $next=$inspector::revise($current,$plan,$report['revision']);
                if (!isset($next['quote']['user'])||$next['quote']['user']>$offer['unit']||
                    $next['capability']!==$plan['capability']||$next['params']['model_id']!==$plan['params']['model_id'])
                    throw new InvalidArgumentException('修复报价或模型已变化');
            }
        } catch (\Throwable $e) {
            \think\facade\Log::warning('Agent delivery '.(int)$run['id'].' '.get_class($e).' at '.basename($e->getFile()).':'.$e->getLine());
            $next=null;
            $state['phase']='attention';
            $state['notice']='未能完成核验或修复，已保留生成结果，请查看作品和费用。';
        }
        return Db::transaction(static function()use($run,$state,$next,$t,$u){
            $current=self::lock($run);
            if ($next!==null) {
                // Attach the correction and publish its new version in the same transaction.
                // The normal worker rechecks the quote, authorization and cancellation at admission.
                $id=AgentStore::table('step')->insertGetId(['tenant_id'=>$t,'user_id'=>$u,'run_id'=>$run['id'],
                    'title'=>'修复稿','step_key'=>hash('sha256','repair:'.$state['step']),
                    'tool_code'=>$state['offer']['tool'],'prepared'=>AgentStore::encode($next),
                    'result'=>'','create_time'=>time(),'update_time'=>time()]);
                $state=DeliveryLoop::scheduled($state,(int)$id);
                self::save($current,$state,['status'=>'queued','next_run_time'=>0,'lease_until'=>0,'lease_token'=>'']);
                return 'queued';
            }
            self::save($current,$state);
            return $state['phase'];
        });
    }
}
