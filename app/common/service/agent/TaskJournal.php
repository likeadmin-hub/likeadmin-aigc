<?php
declare(strict_types=1);
namespace app\common\service\agent;

/** A projection of the owning run's append-only journal. The domain cursor stays independent. */
final class TaskJournal
{
    public static function project(int $rootVersion,array $events,array $applied=[],?callable $present=null): array
    {
        $version=max(1,$rootVersion);
        $cursor=0;$commands=[];
        usort($events,static fn($a,$b)=>(int)$a['id']<=>(int)$b['id']);
        foreach ($events as $event) {
            $id=(int)$event['id'];
            if ($id<=$cursor) continue;
            $cursor=$id;
            if ($event['event_type']!=='task.command') continue;
            $v=$event['payload'];
            if (is_string($v)) $v=json_decode($v,true,64,JSON_THROW_ON_ERROR);
            ++$version;
            // Do not expose instructions, idempotency keys, fingerprints or provider data.
            $commands[]=['action'=>$v['action'],'version'=>$version,
                'revision'=>(int)$v['revision'],'time'=>(int)$event['create_time']]
                +($present?$present($v):[]);
            if (isset($v['key'])&&in_array($v['key'],$applied,true)) $commands[array_key_last($commands)]['applied']=true;
        }
        return ['plan_version'=>$version,'cursor'=>$cursor,'commands'=>$commands];
    }

    /** Gate additional writes on an exact snapshot. Idempotent replays are checked before this. */
    public static function guard(array $input,int $version,int $revision,int $child): void
    {
        foreach (['plan_version'=>$version,'revision'=>$revision,'child_id'=>$child] as $key=>$number) {
            if (!isset($input[$key])||(!is_int($input[$key])&&!is_string($input[$key]))||(string)$input[$key]!== (string)$number)
                throw new \InvalidArgumentException('作品版本已变化，请刷新后重试');
        }
    }
}
