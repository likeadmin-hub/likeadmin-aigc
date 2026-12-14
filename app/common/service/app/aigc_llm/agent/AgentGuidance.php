<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use InvalidArgumentException;
use think\facade\Db;
use app\common\model\app\aigc_llm\AigcLlmSensitiveWord;

final class AgentPlanRequeued extends \RuntimeException {}

/** Corrections serialize with the worker until the first tool decision. */
final class AgentGuidance
{
    private static function active(array $run): bool
    {
        $prefs=AgentStore::json($run['preferences']);
        return !empty($prefs['_allow_guide'])&&empty($prefs['_workspace'])&&(empty($prefs['_guided'])||!empty($prefs['_guide_v2']))
            &&$run['phase']==='chat'&&in_array($run['status'],['queued','running'],true)&&empty($run['cancel_requested']);
    }

    private static function events(array $run)
    {
        return AgentStore::owner('event',(int)$run['tenant_id'],(int)$run['user_id'])->where('run_id',$run['id'])
            ->whereIn('event_type',['guide.requested','guide.sealed','guide.applied'])->order('id','desc');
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
                return $applied+['unapplied_guide'=>AgentStore::json($event['payload'])['text']];
            }
            return $applied;
        }
        if (AgentDeliveryService::acceptsChange($run)) return $applied+['can_guide'=>true];
        if (!self::active($run)) return $applied;
        $event=self::events($run)->find();
        if (!$event||$event['event_type']==='guide.applied') return $applied+['can_guide'=>true];
        return $event['event_type']==='guide.requested'?$applied+['guide_pending'=>true]:$applied;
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
            $duringDelivery=AgentDeliveryService::acceptsChange($run);
            if (!$duringDelivery&&(($event&&$event['event_type']!=='guide.applied')||!self::active($run))) throw new InvalidArgumentException('已过本次调整时机，请作为下一条消息发送');
            if (mb_strlen(self::combined($run,$text))>(isset(AgentStore::json($run['preferences'])['_ppt_options'])?6000:10000))
                throw new InvalidArgumentException('合并后的内容过长，请精简补充要求');
            AgentStore::event($run,'guide.requested',['key'=>$key,'text'=>$text]);
            if ($duringDelivery) {
                // The provider already owns the original. Revise its evaluation goal only.
                $prefs=AgentStore::json($run['preferences']);
                $prefs['_guided']=true;
                $prefs['_guide_version']=1+(int)($prefs['_guide_version']??0);
                $content=self::combined($run,$text);
                self::replaceRequest($run,$content);
                AgentStore::update($run,['preferences'=>AgentStore::encode($prefs),'content'=>$content]);
                AgentStore::event($run,'guide.applied',['version'=>$prefs['_guide_version'],'scope'=>'delivery']);
            }
        });
    }

    private static function replaceRequest(array $run,string $content): void
    {
        $t=(int)$run['tenant_id'];$u=(int)$run['user_id'];
        $owner=['tenant_id'=>$t,'user_id'=>$u,'session_id'=>$run['session_id'],'delete_time'=>0];
        $parent=Db::name('aigc_llm_message')->where($owner+['id'=>$run['message_id'],'role'=>'assistant'])->value('parent_user_message_id');
        if (!$parent||!Db::name('aigc_llm_message')->where($owner+['id'=>$parent,'role'=>'user'])->update(['content'=>$content,'update_time'=>time()]))
            throw new InvalidArgumentException('原始消息不可用');
    }

    private static function combined(array $run,string $text): string
    {
        return $run['content']."\n\n补充要求\n".$text;
    }

    /** If true the old worker must return without passing its response to any tool. */
    public static function handoff(array $run,bool $seal): bool
    {
        if (!self::active($run)) return false;
        return Db::transaction(static function()use($run,$seal){
            $t=(int)$run['tenant_id'];$u=(int)$run['user_id'];
            $current=AgentStore::owner('run',$t,$u)->where('id',$run['id'])->lock(true)->find();
            if (!$current||$current['lease_token']!==$run['lease_token']||!self::active($current))
                throw new InvalidArgumentException('执行状态已变化');
            $event=self::events($current)->find();
            if (!$event||$event['event_type']==='guide.applied') {
                if ($seal) AgentStore::event($current,'guide.sealed',[]);
                return false;
            }
            if ($event['event_type']!=='guide.requested') return false;
            $content=self::combined($current,AgentStore::json($event['payload'])['text']);
            $prefs=AgentStore::json($current['preferences']);
            // No earlier tools, quotes or side effects can exist before the first sealed decision.
            $prefs['mode']='ask';
            $prefs['_guided']=true;
            $prefs['_guide_version']=1+(int)($prefs['_guide_version']??0);
            unset($prefs['_reply_stages']);
            self::replaceRequest($current,$content);
            AgentStore::update($current,['preferences'=>AgentStore::encode($prefs),'content'=>$content,'reply'=>'',
                'status'=>'queued','lease_token'=>'','lease_until'=>0,'next_run_time'=>0]);
            AgentStore::event($current,'guide.applied',['request_event'=>(int)$event['id'],'version'=>$prefs['_guide_version']]);
            return true;
        });
    }
}
