<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,TaskPlanner,TaskRequirements,TurnInput};
use InvalidArgumentException;
use think\facade\Db;
use app\common\model\app\aigc_llm\AigcLlmSensitiveWord;

final class AgentPlanRequeued extends \RuntimeException {}

/** Corrections serialize with the worker until the first tool decision. */
final class AgentGuidance
{
    private const SEPARATOR="\n\n补充要求\n";
    private static function active(array $run,bool $receive=true): bool
    {
        $prefs=AgentStore::json($run['preferences']);
        // A stopped sequence cannot take another correction. The worker
        // which just applied the stop must still seal its current turn.
        if ($receive && in_array($prefs['_sequence']['state']??'',['needs_input','stopped'],true)) return false;
        return !empty($prefs['_allow_guide'])&&empty($prefs['_workspace'])&&(empty($prefs['_guided'])||!empty($prefs['_guide_v2']))
            &&($run['phase']==='chat'||($run['phase']==='reading'&&($prefs['_task_mode']??'')==='pilot'))
            &&in_array($run['status'],['queued','running'],true)&&empty($run['cancel_requested']);
    }

    private static function events(array $run)
    {
        return AgentStore::owner('event',(int)$run['tenant_id'],(int)$run['user_id'])->where('run_id',$run['id'])
            ->whereIn('event_type',['guide.requested','guide.sealed','guide.applied','guide.opened'])->order('id','desc');
    }

    /** Adjacent corrections submitted during one model call are handed
     * over in arrival order, once, under the same run lock. */
    private static function pending(array $run,array $last): string
    {
        $data=AgentStore::json($last['payload']);
        $count=(int)($data['count']??1);
        if ($count<=1) return $data['text'];
        $items=self::events($run)->where('id','<=',$last['id'])->limit($count)->column('payload');
        return implode(self::SEPARATOR,array_map(static fn($raw)=>AgentStore::json($raw)['text'],array_reverse($items)));
    }

    public static function view(array $run): array
    {
        $prefs=AgentStore::json($run['preferences']);
        $applied=!empty($prefs['_guided'])?['guided_content'=>$run['content']]:[];
        if (empty($prefs['_guide_v2'])&&$applied) return $applied;
        if (!empty($prefs['_guide_v2'])) $applied['guide_version']=(int)($prefs['_guide_version']??0);
        // Never replay a provider call with an unknown outcome. Keep an accepted
        // change available to its owner even if the worker died before handoff.
        if (!empty($prefs['_allow_guide'])&&empty($prefs['_workspace'])
            &&in_array($run['status'],['failed','needs_review','canceled'],true)) {
            $event=self::events($run)->find();
            if ($event&&$event['event_type']==='guide.requested') {
                return $applied+['unapplied_guide'=>self::pending($run,$event)];
            }
            return $applied;
        }
        if (!self::active($run)) return $applied;
        $event=self::events($run)->find();
        if (!$event||in_array($event['event_type'],['guide.applied','guide.opened'],true)) return $applied+['can_guide'=>true];
        if ($event['event_type']!=='guide.requested') return $applied;
        $more=!empty($prefs['_guide_v2'])&&(AgentStore::json($event['payload'])['count']??1)<8;
        return $applied+['guide_pending'=>true]+($more?['can_guide'=>true]:[]);
    }

    /** Render genuine user turns where they arrived, without splitting a
     * user's own prose on a delimiter. The canonical prompt remains intact. */
    public static function timeline(array $run,array $view): ?array
    {
        if (!isset($view['guide_version'])||(!isset($view['guided_content'])&&empty($view['guide_pending']))) return null;
        $events=AgentStore::owner('event',(int)$run['tenant_id'],(int)$run['user_id'])->where('run_id',$run['id'])
            ->whereIn('event_type',['guide.requested','guide.applied','sequence.continuing'])
            ->order('id')->field('id,event_type,payload')->select();
        $stage=1;$batch=[];$items=[];$suffix='';$version=0;
        foreach ($events as $event) {
            if ($event['event_type']==='sequence.continuing') {++$stage;continue;}
            $data=AgentStore::json($event['payload']);
            if ($event['event_type']==='guide.requested') {
                if (!is_string($data['text']??null)||($data['stage']??$stage)!==$stage) return null;
                $batch[]=['id'=>(int)$event['id'],'stage'=>$stage,'text'=>$data['text']];
                continue;
            }
            if (!$batch||end($batch)['id']!==(int)($data['request_event']??0)) return null;
            foreach ($batch as $item) $suffix=self::combined(['content'=>$suffix],$item['text']);
            array_push($items,...$batch);
            $batch=[];$version=(int)($data['version']??0);
        }
        if ($version!==$view['guide_version']||!str_ends_with($run['content'],$suffix)) return null;
        // Failed/canceled runs expose the last, unapplied batch separately.
        if (!empty($view['guide_pending'])) array_push($items,...$batch);
        if (!$items) return null;
        return ['initial'=>substr($run['content'],0,strlen($run['content'])-strlen($suffix)),'items'=>$items];
    }

    public static function accepted(array $run): TurnInput
    {
        $prefs=AgentStore::json($run['preferences']);
        $timeline=null;
        if (!empty($prefs['_guide_v2'])&&!empty($prefs['_guided'])) {
            // A second update may already be pending. Include only batches
            // atomically applied to this run and leave the rest for handoff.
            $timeline=self::timeline($run,['guided_content'=>$run['content'],'guide_version'=>(int)$prefs['_guide_version']]);
            if (!$timeline) throw new InvalidArgumentException('无法核实补充内容，未执行旧要求。');
        }
        return TurnInput::fromEvents($run['content'],$timeline,self::SEPARATOR);
    }

    public static function request(int $tenant,int $user,array $input): void
    {
        $id=(int)($input['run_id']??0);
        $text=is_string($input['content']??null)?trim($input['content']):'';
        $key=$input['request_id']??null;
        if (!$id||!is_string($key)||!preg_match('/^[A-Za-z0-9_-]{16,96}$/D',$key)||$text===''||mb_strlen($text)>1000)
            throw new InvalidArgumentException('补充要求需为 1 到 1000 字');
        AgentStore::access($tenant,$user);
        AgentWorkspaceScope::assertRun($tenant,$user,$id);
        foreach (AigcLlmSensitiveWord::where(['tenant_id'=>$tenant,'status'=>1])->column('word') as $word)
            if ($word!==''&&mb_stripos($text,$word)!==false) throw new InvalidArgumentException('内容包含不允许的词语，请调整后重试');
        Db::transaction(static function()use($tenant,$user,$id,$input,$key,$text){
            $run=AgentStore::owner('run',$tenant,$user)->where('id',$id)->lock(true)->find();
            if (!$run||(int)$run['session_id']!==(int)($input['session_id']??0)) throw new InvalidArgumentException('会话不匹配');
            // A delayed retry can refer to an earlier revision, even after a later stop.
            $event=self::events($run)->find();
            foreach (AgentStore::owner('event',$tenant,$user)->where(['run_id'=>$id,'event_type'=>'guide.requested'])->column('payload') as $json) {
                $old=AgentStore::json($json);
                if ($old['key']!==$key) continue;
                if ($old['text']===$text) return;
                throw new InvalidArgumentException('请求标识重复');
            }
            if (AgentPilot::orchestrated(AgentStore::json($run['preferences']))) {
                try { $limit=CreativeBudget::instruction($text); }
                catch (InvalidArgumentException) { $limit=0; }
                if ($limit!==null) throw new InvalidArgumentException('执行中不能更换算力上限。请先停止当前任务，核对已用算力后再发送。');
            }
            // A retry of an accepted edit above stays idempotent even after
            // the next artifact has been saved. A new edit from an old view
            // must never silently target the following stage.
            $target=[];
            if (array_key_exists('guide_stage',$input)) {
                $state=AgentSequenceService::state($run);
                $stage=$state ? TaskPlanner::progress($state)['current'] : 1;
                if ($stage===null || (!is_string($input['guide_stage'])&&!is_int($input['guide_stage']))
                    || (string)$input['guide_stage']!==(string)$stage) {
                    throw new InvalidArgumentException('已过本次调整时机，请作为下一条消息发送');
                }
                $target['stage']=$stage;
            }
            $version=AgentStore::json($run['preferences'])['_guide_version']??0;
            if (array_key_exists('guide_version',$input) && ((!is_int($input['guide_version']) && !is_string($input['guide_version']))
                || (string)$version!==(string)$input['guide_version'])) {
                throw new InvalidArgumentException('计划已有新的修改，请查看最新安排后再调整。');
            }
            $count=1;$base=$run;
            if (!self::active($run)||($event['event_type']??'')==='guide.sealed')
                throw new InvalidArgumentException('已过本次调整时机，请作为下一条消息发送');
            if (($event['event_type']??'')==='guide.requested') {
                $count+=(int)(AgentStore::json($event['payload'])['count']??1);
                if ($count>8||empty(AgentStore::json($run['preferences'])['_guide_v2']))
                    throw new InvalidArgumentException('请等本次调整生效后再补充。');
                $base['content']=self::combined($run,self::pending($run,$event));
            }
            if (mb_strlen(self::combined($base,$text))>(isset(AgentStore::json($run['preferences'])['_ppt_options'])?6000:10000))
                throw new InvalidArgumentException('合并后的内容过长，请精简补充要求');
            AgentStore::event($run,'guide.requested',['key'=>$key,'text'=>$text,'count'=>$count]+$target);
        });
    }

    private static function combined(array $run,string $text): string
    {
        return $run['content'].self::SEPARATOR.$text;
    }

    /** If true the old worker must return without passing its response to any tool. */
    public static function handoff(array $run,bool $seal): bool
    {
        if (!self::active($run,false)) return false;
        return Db::transaction(static function()use($run,$seal){
            $t=(int)$run['tenant_id'];$u=(int)$run['user_id'];
            $current=AgentStore::owner('run',$t,$u)->where('id',$run['id'])->lock(true)->find();
            if (!$current||$current['lease_token']!==$run['lease_token']||!self::active($current,false))
                throw new InvalidArgumentException('执行状态已变化');
            $event=self::events($current)->find();
            if (!$event||in_array($event['event_type'],['guide.applied','guide.opened'],true)) {
                if ($seal) AgentStore::event($current,'guide.sealed',[]);
                return false;
            }
            if ($event['event_type']!=='guide.requested') return false;
            $changes=self::pending($current,$event);
            $content=self::combined($current,$changes);
            $prefs=AgentStore::json($current['preferences']);
            // A new correction supersedes only this stage. Retain the first
            // boundary if more edits arrive during the next model call.
            if (!empty($prefs['_guide_v2'])&&!empty($prefs['_sequence']['active'])) {
                $prefs['_sequence']['revision_from']??=strlen($content)-strlen($changes);
            }
            // Only clear the uncommitted stage, never an earlier delivery.
            $prefs['mode']='ask';
            // Never keep a previous automatic file binding after a scope change.
            unset($prefs['_image_input'],$prefs['_sample_prices']);
            $before=$prefs['_sequence']??[];
            CreativeDelivery::amend($prefs,$current['content'],$changes);
            if (!empty($before['active']) && $before!==$prefs['_sequence']) {
                AgentSequenceService::assertUncommitted($current,$before);
                AgentStore::event($current,'sequence.revised',['version'=>1+(int)($prefs['_guide_version']??0),
                    'from'=>$before['active']['tool_code'],'to'=>$prefs['_sequence']['active']['tool_code']??'',
                    'pending'=>count($prefs['_sequence']['pending'])]);
            }
            $prefs['_guided']=true;
            $prefs['_guide_version']=1+(int)($prefs['_guide_version']??0);
            if (isset($prefs['_requirements_version'])) TaskRequirements::identify($prefs);
            AgentReplyService::advance($prefs);
            $prior=AgentSequenceService::prefix($current);
            $stages=$prefs['_reply_stages']??[];
            if ($prior===''||!$stages) unset($prefs['_reply_stages']);
            elseif (end($stages)['streaming']) array_pop($prefs['_reply_stages']);
            // Re-evaluate the changed goal before scheduling any more reading.
            // Preserve metered source notes and cursors for explicit continuation.
            if ($current['phase']==='reading') {
                foreach ($prefs['_long_reads']??[] as $file=>$job) {
                    if ($job['status']==='pending') $prefs['_long_reads'][$file]['status']='suspended';
                }
            }
            $owner=['tenant_id'=>$t,'user_id'=>$u,'session_id'=>$current['session_id'],'delete_time'=>0];
            $parent=Db::name('aigc_llm_message')->where($owner+['id'=>$current['message_id'],'role'=>'assistant'])->value('parent_user_message_id');
            if (!$parent||!Db::name('aigc_llm_message')->where($owner+['id'=>$parent,'role'=>'user'])->update(['content'=>$content,'update_time'=>time()]))
                throw new InvalidArgumentException('原始消息不可用');
            AgentStore::update($current,['preferences'=>AgentStore::encode($prefs),'content'=>$content,'reply'=>rtrim($prior),
                'phase'=>'chat','status'=>'queued','lease_token'=>'','lease_until'=>0,'next_run_time'=>0]);
            AgentStore::event($current,'guide.applied',['request_event'=>(int)$event['id'],'version'=>$prefs['_guide_version']]
                +TaskRequirements::journal($prefs));
            return true;
        });
    }
}
