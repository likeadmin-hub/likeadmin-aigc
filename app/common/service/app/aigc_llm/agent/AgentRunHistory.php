<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_llm\agent;

use app\common\model\app\aigc_llm\AigcLlmMessage;
use app\common\service\agent\{AgentPilot,DecisionStream};
use InvalidArgumentException;

/** Read-only index of a single home conversation. Never load step payloads,
 * resolve assets, inspect external tasks or infer delivery from run status. */
final class AgentRunHistory
{
    private const SIZE=30;

    public static function page(int $tenant,int $user,int $session,mixed $before=0,bool $withMessages=false): array
    {
        if (AgentWorkspaceScope::app()!=='aigc_llm' || $session<1 || $tenant<1 || $user<1) {
            throw new InvalidArgumentException('请选择当前对话。');
        }
        AgentWorkspaceScope::assertSession($tenant,$user,$session);
        if ((!is_int($before)&&!is_string($before)) || !preg_match('/^(?:0|[1-9]\d{0,17})$/D',(string)$before)) {
            throw new InvalidArgumentException('历史位置无效，请重新打开对话。');
        }
        $query=AgentStore::owner('run',$tenant,$user)->where('session_id',$session);
        if ($before>0) $query->where('id','<',(int)$before);
        $rows=$query->order('id','desc')->limit(self::SIZE+1)
            ->field('id,session_id,message_id,status,preferences,content,reply,cancel_requested'.($withMessages?',attachments':''))->select()->toArray();
        $more=count($rows)>self::SIZE;
        $previous=$more?array_pop($rows):null;
        $cursor=$more?(int)end($rows)['id']:null;
        $messages=AigcLlmMessage::where(['tenant_id'=>$tenant,'user_id'=>$user,'session_id'=>$session,'delete_time'=>0]);
        if ($withMessages) {
            // The app appends each user/assistant pair before inserting its
            // run. Use the extra row as an exclusive lower bound, preserving
            // plain messages between two runs and before the first Agent turn.
            if ($previous) $messages->where('id','>',(int)$previous['message_id']);
            if ($before>0) $messages->where('id','<=',(int)($rows[0]['message_id']??0));
            $messages->field('id,role,seq,parent_user_message_id,content,status,create_time')->order(['seq'=>'asc','id'=>'asc']);
        } else {
            if (!$rows) return ['items'=>[],'next_before_id'=>null];
            $messages->where('role','assistant')->whereIn('id',array_column($rows,'message_id'))
                ->field('id,role,parent_user_message_id,content');
        }
        $messages=array_column($messages->select()->toArray(),null,'id');
        $items=$keys=[];
        foreach ($rows as $run) {
            $message=$messages[$run['message_id']]??null;
            if (!$message || $message['role']!=='assistant') continue;
            if (AgentWorkspaceScope::key(AgentWorkspaceScope::fromRun($run))!==AgentWorkspaceScope::key()) {
                throw new InvalidArgumentException('任务不属于当前工作区');
            }
            $prefs=AgentStore::json($run['preferences']);
            $item=['id'=>(int)$run['id'],'session_id'=>$session,'status'=>$run['status'],
                'message_id'=>(int)$run['message_id'],'user_message_id'=>(int)$message['parent_user_message_id'],
                'cancel_requested'=>(int)$run['cancel_requested'],'summary'=>true];
            // Most replies already arrived through messageLists. Only send
            // replacements where canonical display differs from the message.
            $reply=(string)$run['reply'];
            if (AgentPilot::orchestrated($prefs)) $reply=DecisionStream::body($reply,(string)$run['content']);
            if ($withMessages) {
                $messages[$item['message_id']]['content']=$reply;
                $parent=$item['user_message_id'];
                if (($messages[$parent]['role']??'')==='user') {
                    $messages[$parent]['attachments']=AgentExecutionService::displayAttachments($tenant,$user,AgentStore::json($run['attachments']));
                }
                $key=$prefs['_presentation_v1']['key']??'';
                if (is_string($key) && $key!=='') $keys[$item['id']]=$key;
            } elseif ($reply!==(string)$message['content']) $item['reply']=$reply;
            if (isset($prefs['_turn'])) $item['creation_intent']=array_intersect_key($prefs['_turn'],
                array_flip(['id','quantity','duration','direction','style']));
            if (isset($prefs['_presentation_v1'])) $item['has_presentation']=true;
            if ($run['status']==='success' && isset($prefs['_creative_skill'])
                && ($directions=CreativeSkillBook::directions($reply))) {
                $item['skill_hint']=array_intersect_key($prefs['_creative_skill'],array_flip(['id','name','version']))+['directions'=>$directions];
            }
            $items[]=$item;
        }
        if ($withMessages && $keys) {
            $hints=AgentPresentation::historyHints($tenant,$user,$keys);
            foreach ($items as $i=>$item) {
                if (isset($hints[$item['id']])) $items[$i]['deck_hint']=$hints[$item['id']];
            }
        }
        return ['items'=>$items,'next_before_id'=>$cursor]+($withMessages?['messages'=>array_values($messages)]:[]);
    }
}
