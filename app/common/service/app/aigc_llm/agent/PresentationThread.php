<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\model\app\aigc_llm\AigcLlmMessage;
use app\common\service\app\aigc_llm\AigcLlmService;
use app\common\service\app\aigc_ppt\Projects;
use InvalidArgumentException;
use think\facade\Db;

/** The deck owns its editing state; its visible conversation lives in the home message history. */
final class PresentationThread
{
    private const PREFIX = 'ppt-thread:';

    public static function bookSql(): string
    {
        $prefs=AgentStore::table('preference')->getTable();
        $prefix=self::PREFIX;
        return "COALESCE((SELECT CAST(JSON_EXTRACT(p.preferences,'$.book') AS UNSIGNED) FROM `{$prefs}` p
            WHERE p.tenant_id=s.tenant_id AND p.user_id=s.user_id AND p.workspace_key=CONCAT('{$prefix}',s.id)),0)";
    }

    public static function open(int $tenant,int $user,int $id): int
    {
        return Db::transaction(static function() use($tenant,$user,$id) {
            $book=Projects::book($tenant,$user,$id,true);
            if (empty($book['brief']['template_key'])) throw new InvalidArgumentException('请选择模板文稿');
            $previous=(int)($book['brief']['template_session_id']??0);
            if ($previous && AgentWorkspaceScope::sessions($tenant,$user)->where('id',$previous)->find()) {
                self::restoreTurn($book);
                return $previous;
            }
            $session=AigcLlmService::createSession($tenant,$user,['title'=>$book['title']]);
            $sessionId=(int)$session['id'];
            AgentStore::table('preference')->insert(Projects::owner($tenant,$user)+['workspace_key'=>self::PREFIX.$sessionId,
                'preferences'=>AgentStore::encode(['book'=>$id]),'create_time'=>time(),'update_time'=>time()]);
            $book['brief']['template_session_id']=$sessionId;
            Db::name(Projects::BOOK)->where(Projects::owner($tenant,$user)+['id'=>$id])->update(['brief'=>AgentStore::encode($book['brief'])]);
            // An explicit reopen after session deletion starts a fresh conversation.
            if (!$previous) self::append($book,Projects::run($book)['context']['chat']??[]);
            return $sessionId;
        });
    }

    public static function detach(array $book): void
    {
        $session=$book['brief']['template_session_id']??0;
        if ($session) AgentStore::table('preference')->where(Projects::owner($book['tenant_id'],$book['user_id'])
            +['workspace_key'=>self::PREFIX.$session])->delete();
    }

    public static function syncCompleted(array $book): void
    {
        Db::transaction(static function() use($book) {
            $current=Projects::book($book['tenant_id'],$book['user_id'],$book['id'],true);
            if ($current['active_run']===$book['active_run'] && !empty($current['brief']['template_session_id'])) {
                self::restoreTurn($current);
            }
        });
    }

    /** A run already in flight during an upgrade can finish on an older consumer. */
    private static function restoreTurn(array $book): void
    {
        $scope=Projects::owner($book['tenant_id'],$book['user_id'])+['session_id'=>$book['brief']['template_session_id']];
        $last=AigcLlmMessage::where($scope+['role'=>'user'])->order('seq','desc')->find();
        if (!$last) return;
        $chat=Projects::run($book)['context']['chat']??[];
        $responses=[];
        foreach (array_reverse($chat) as $entry) {
            if ($entry['role']==='user') {
                if ($entry['text']!==$last['content'] || !$responses) return;
                $responses=array_reverse($responses);
                $saved=AigcLlmMessage::where($scope+['parent_user_message_id'=>$last['id'],'role'=>'assistant'])
                    ->order('seq')->column('content');
                if ($saved===array_slice(array_column($responses,'text'),0,count($saved))) {
                    self::append($book,array_slice($responses,count($saved)));
                }
                return;
            }
            if (self::visible($entry)) $responses[]=$entry;
        }
    }

    private static function visible(array $entry): bool
    {
        return in_array($entry['role']??'',['user','assistant'],true) && empty($entry['transient'])
            && ($entry['channel']??'')!=='work' && trim($entry['text']??'')!=='';
    }

    public static function append(array $book,array $entries): void
    {
        $sessionId=(int)($book['brief']['template_session_id']??0);
        if (!$sessionId || !$entries) return;
        $entries=array_filter($entries,[self::class,'visible']);
        if (!$entries) return;
        $owner=Projects::owner($book['tenant_id'],$book['user_id']);
        $session=AgentWorkspaceScope::sessions($book['tenant_id'],$book['user_id'])->where('id',$sessionId)->lock(true)->find();
        if (!$session) return;
        $scope=$owner+['session_id'=>$sessionId];
        $seq=(int)AigcLlmMessage::where($scope)->max('seq');
        $parent=(int)AigcLlmMessage::where($scope+['role'=>'user'])->max('id');
        $now=time();
        foreach ($entries as $entry) {
            $isUser=$entry['role']==='user';
            $row=AigcLlmMessage::create($scope+['role'=>$entry['role'],'content'=>$entry['text'],'seq'=>++$seq,
                'parent_user_message_id'=>$isUser?0:$parent,'status'=>'done','token_usage_json'=>[],
                'finish_reason'=>'','create_time'=>$now,'update_time'=>$now,'delete_time'=>0]);
            if ($isUser) $parent=(int)$row['id'];
        }
        $session->save(['message_count'=>(int)$session['message_count']+count($entries),'last_message_at'=>$now,'update_time'=>$now]);
    }
}
