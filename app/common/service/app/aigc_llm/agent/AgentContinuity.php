<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,GoalLedger,TaskPlanner,TurnInput};
use think\facade\Db;

/** Adapter between the session's owned records and the engine's goal journal. */
final class AgentContinuity
{
    public static function record(array $run,array $change,?TurnInput $input=null): void
    {
        $prefs=AgentStore::json($run['preferences']);
        if (!$change||!AgentPilot::active($prefs)||empty($prefs['_topic']['root_run_id'])
            ||$prefs['_topic']['decision']==='clarify') return;
        $cited=($prefs['_decision_version']??5)>=6;
        $citation=GoalLedger::cite($change,$run['content'],$cited?($input??AgentGuidance::accepted($run)):null);
        if (!$citation) return;
        $version=(int)($prefs['_guide_version']??0);
        AgentStore::event($run,'goal.delta',$citation+['version'=>$version]);
    }

    public static function context(array $run): array
    {
        $prefs=AgentStore::json($run['preferences']);
        if (!AgentPilot::active($prefs)||empty($prefs['_topic']['root_run_id'])
            ||$prefs['_topic']['decision']==='clarify') return [];
        $t=(int)$run['tenant_id'];$u=(int)$run['user_id'];
        $ids=AgentTopicService::runIds($run);
        $rows=AgentStore::owner('event',$t,$u)->whereIn('run_id',$ids)->where('event_type','goal.delta')
            ->order('id','desc')->field('run_id,payload')->select()->toArray();
        $data=[];
        if ($rows) {
            $scope=['tenant_id'=>$t,'user_id'=>$u,'session_id'=>$run['session_id'],'delete_time'=>0];
            $owners=AgentStore::owner('run',$t,$u)->where('session_id',$run['session_id'])
                ->whereIn('id',array_unique(array_column($rows,'run_id')))->field('id,message_id,preferences')->select()->toArray();
            $parents=Db::name('aigc_llm_message')->where($scope+['role'=>'assistant'])
                ->whereIn('id',array_column($owners,'message_id'))->column('parent_user_message_id','id');
            $sources=$parents?Db::name('aigc_llm_message')->where($scope+['role'=>'user'])
                ->whereIn('id',array_values($parents))->column('content','id'):[];
            $versions=[];$messages=[];$changes=[];
            foreach ($owners as $owner) {
                $versions[$owner['id']]=(int)(AgentStore::json($owner['preferences'])['_guide_version']??0);
                $messages[$owner['id']]=$parents[$owner['message_id']]??0;
            }
            foreach ($rows as $row) {
                $delta=AgentStore::json($row['payload']);$id=$row['run_id'];
                if (!isset($versions[$id])||$versions[$id]<$delta['version']) continue;
                if ($versions[$id]!==$delta['version']&&!isset($delta['bytes'])) continue;
                $changes[]=$delta+['source'=>$messages[$id]];
            }
            $data['goals']=GoalLedger::project($changes,$sources);
        }
        $prior=(int)($prefs['_prior_plan']??0);
        if ($prior&&in_array($prior,$ids,true)&&($prefs['_decision_version']??0)>=16) {
            $source=AgentStore::owner('run',$t,$u)->where(['session_id'=>$run['session_id'],'id'=>$prior])->find();
            if ($source&&AgentPresentation::unsubmitted($source)) {
                $data['pending'][]=AgentPresentation::proposalContext($source);
                return array_filter($data);
            }
        }
        if ($prior&&in_array($prior,$ids,true)&&self::priorStatus($run,$prior)==='awaiting_confirmation') {
            $steps=AgentStore::owner('step',$t,$u)->where(['run_id'=>$prior,'status'=>'proposed','task_id'=>0])->order('id')->select();
            foreach ($steps as $step) {
                $saved=AgentStore::json($step['prepared']);
                if (!empty($saved['_removed'])||!empty($saved['_superseded_by'])) continue;
                $params=($saved['params']??[])+($saved['inputs']??[]);
                $prompt=(string)($params['prompt']??'');
                $item=['tool'=>$step['tool_code'],'title'=>$step['title'],'prompt'=>mb_substr($prompt,0,1500)];
                if (($prefs['_decision_channel']??'')==='native') {
                    $fields=match ($step['tool_code']) {
                        'aigc_image'=>['ratio','quality','quantity'],
                        'aigc_video'=>['ratio','resolution','duration'],
                        default=>[]
                    };
                    // Never pass file IDs, quotes, settings for another medium,
                    // channel selection, approval hashes or private inputs.
                    foreach ($fields as $field) {
                        $value=$params[$field]??null;
                        if (is_scalar($value)&&strlen((string)$value)<=64) $item['settings'][$field]=$value;
                    }
                    if (mb_strlen($prompt)>1500) $item['partial']=true;
                }
                $data['pending'][]=$item;
            }
        }
        return array_filter($data);
    }

    /** Only the latest exchange in this topic can provide unfinished work.
     * The originating user message and reply must both still be readable. */
    public static function openWork(array $run,array $previous,array $recent): array
    {
        $prefs=AgentStore::json($run['preferences']);
        $before=AgentStore::json($previous['preferences']);
        if (($prefs['_decision_version']??0)<6 || empty($before['_sequence'])
            || !empty($prefs['_sequence']) || !empty($previous['cancel_requested'])
            || empty($before['_topic']['root_run_id']) || !AgentPilot::active($before)
            || ($prefs['_topic']['root_run_id']??0)!==$before['_topic']['root_run_id']
            || ($prefs['_topic']['decision']??'')!=='continue') return [];
        foreach (['tenant_id','user_id','session_id'] as $field) {
            if ((int)$run[$field] !== (int)$previous[$field]) return [];
        }
        if (!self::hasExchange($previous,$recent)) return [];
        $work=TaskPlanner::openWork($before['_sequence'],$previous['status']);
        if ($work && AgentPilot::orchestrated($prefs)
            && ($targets=CreativeDelivery::remaining($prefs,(string)($run['content']??''),$work,$before['_deliverables']??[]))) {
            $work['targets']=$targets;
        }
        return $work;
    }

    public static function hasExchange(array $previous,array $recent): bool
    {
        $messages=array_column($recent,null,'id');
        $reply=$messages[$previous['message_id']]??[];
        $source=$messages[$reply['parent_user_message_id']??0]??[];
        return ($reply['role']??'')==='assistant' && ($source['role']??'')==='user'
            && $source['content']===$previous['content'];
    }

    /** Only the currently offered work must be untouched. An earlier
     * delivered stage stays paid and must not invalidate this proposal. */
    public static function retainable(int $tenant,int $user,int $id): bool
    {
        $old=AgentStore::run($tenant,$user,$id);
        if ($old['phase']!=='chat' || $old['status']!=='awaiting_confirmation' || !empty($old['cancel_requested'])
            || !AgentPilot::active(AgentStore::json($old['preferences']))) return false;
        $sequence=AgentSequenceService::state($old);
        $floor=($sequence['state']??'')==='continuing' && \app\common\service\agent\TaskPlanner::started($sequence) && !empty($sequence['active'])
            ? (int)$sequence['step_floor'] : 0;
        $steps=AgentStore::owner('step',$tenant,$user)->where('run_id',$id)
            ->field('id,status,task_id,prepared,result')->select()->toArray();
        $offered=false;
        foreach ($steps as $step) {
            $meta=AgentStore::json($step['prepared']);
            if (!(int)$step['task_id']&&(!empty($meta['_superseded_by'])||!empty($meta['_removed']))) continue;
            if ((int)$step['id']<=$floor) {
                if ($step['status']!=='success'||(int)$step['task_id']<=0
                    ||(AgentStore::json($step['result'])['status']??'')==='partial_success') return false;
                continue;
            }
            if ($step['status']!=='proposed'||(int)$step['task_id']) return false;
            $offered=true;
        }
        return $offered;
    }

    /** One unsubmitted proposal can survive a conversation. Only a pointer
     * written while holding the session lock can carry it to another turn.
     * Older chats had no pointer. Cross only proven read-only catalogue events.
     * Never walk past a different task, a submission or a withdrawal. */
    public static function pendingPresentation(int $tenant,int $user,int $session,?int $headId=null): ?int
    {
        $runs=static fn()=>AgentStore::owner('run',$tenant,$user)->where('session_id',$session);
        $head=$runs()->order('id','desc')->find();
        if (!$head||($headId!==null&&(int)$head['id']!==$headId)
            ||in_array($head['status'],['queued','running','waiting_tasks','awaiting_confirmation'],true)) return null;
        $has=static fn(int $id,string $event)=>AgentStore::owner('event',$tenant,$user)
            ->where(['run_id'=>$id,'event_type'=>$event])->count()>0;
        $source=$head;
        while (!AgentPresentation::prepared($source)) {
            $prefs=AgentStore::json($source['preferences']);
            if (!AgentPilot::active($prefs)||!empty($prefs['_workspace'])) return null;
            $id=(int)$source['id'];
            if (($prefs['_decision_version']??0)>=16) {
                $prior=(int)($prefs['_prior_plan']??0);
                if (!$prior||$prior>=$id||$has($id,'plan.retired')) return null;
                $source=$runs()->where('id',$prior)->find();
                break;
            }
            if ($source['status']!=='success'||$source['phase']!=='chat'||!$has($id,'capability.answered')) return null;
            $source=$runs()->where('id','<',$id)->order('id','desc')->find();
            if (!$source) return null;
        }
        if (!$source||!AgentPresentation::unsubmitted($source)||
            AgentStore::owner('step',$tenant,$user)->where('run_id',$source['id'])->count()) return null;
        return (int)$source['id'];
    }

    public static function priorStatus(array $run,int $id): string
    {
        return (string)AgentStore::owner('run',(int)$run['tenant_id'],(int)$run['user_id'])
            ->where(['session_id'=>$run['session_id'],'id'=>$id])->value('status');
    }

    public static function retire(array $run): void
    {
        $prior=(int)(AgentStore::json($run['preferences'])['_prior_plan']??0);
        if (!$prior) return;
        $changed=AgentStore::owner('run',(int)$run['tenant_id'],(int)$run['user_id'])
            ->where(['session_id'=>$run['session_id'],'id'=>$prior,'status'=>'awaiting_confirmation'])
            ->update(['status'=>'canceled','cancel_requested'=>1,'update_time'=>time()]);
        if ($changed || self::priorStatus($run,$prior)==='success') {
            // A prepared presentation is a successful chat, not a running
            // task. Retire its pointer without rewriting a historical reply.
            AgentStore::event($run,'plan.retired',['previous'=>$prior]);
        }
    }

    public static function assertIdle(array $plan): void
    {
        $other=AgentStore::owner('run',(int)$plan['tenant_id'],(int)$plan['user_id'])->where('session_id',$plan['session_id'])
            ->where('id','<>',$plan['id'])->whereIn('status',['queued','running','waiting_tasks'])->lock(true)->find();
        if ($other) throw new \InvalidArgumentException('正在处理新要求，请等本轮结束后再操作方案。');
    }
}
