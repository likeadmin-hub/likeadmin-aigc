<?php
declare(strict_types=1);
namespace app\common\service\agent;

/**
 * Pure transition rules for any task adapter. The caller authenticates the
 * workspace and owns the transaction, root lock and execution of the effect.
 * Never load a domain model or start a provider from this class.
 */
final class TaskCoordinator
{
    public static function opened(array $root,string $entry): array
    {
        if ((int)$root['id']<1||(int)$root['session_id']<1||!preg_match('/^[a-z][a-z0-9_]{0,47}$/D',$entry))
            throw new \InvalidArgumentException('任务入口无效');
        return ['task_id'=>(int)$root['id'],'session_id'=>(int)$root['session_id'],
            'entry'=>$entry,'plan_version'=>1];
    }

    /** A child can earn its own receipt without completing the user's
     * entire order. Preserve its verified revision for opening the result. */
    public static function withDelivery(array $task,array $delivery): array
    {
        $task['delivery']=$delivery;
        if (!in_array($task['state'],['answered','delivered'],true)) return $task;
        $verified=$task['state']==='delivered' && !empty($task['artifact_id']) && !empty($task['revision'])
            && ($task['verified_revision']??null)===$task['revision'];
        $complete=$delivery['phase']==='ready' && $delivery['total']>0
            && $delivery['completed']===$delivery['total'] && (!empty($delivery['artifact_ids']) || $verified);
        $task['state']=$delivery['phase']==='needs_input'?'waiting':($complete?'delivered':'attention');
        return $task;
    }

    /** The originating turn is the task identity. A source task is a separate
     * authorization boundary, not another opportunity to charge its receipts. */
    public static function observe(array $root,string $entry,?array $child,array $journal,
        ?array $charges=null,?array $source=null,?array $delivery=null): array
    {
        $task=AgentTask::snapshot($root,$child);
        if ($delivery!==null) $task=self::withDelivery($task,$delivery);
        $task['entry']=$entry;
        $task['plan_version']=max($task['plan_version'],(int)($journal['plan_version']??1));
        $task+=array_intersect_key($journal,['cursor'=>true,'commands'=>true]);
        if ($source!==null&&($source['root_id']??0)>0&&$source['root_id']<$task['id']&&
            ($source['revision']??0)>0) $task['source_task_id']=(int)$source['root_id'];
        if ($charges!==null) {
            $task['charges']=$charges;
            $task['charge_scope']=$child!==null?'task':'turn';
            if ($charges['pending']&&(in_array($task['state'],['delivered','draft','failed','attention','answered'],true)
                || ($task['state']==='waiting' && ($delivery['phase']??'')==='needs_input'))) {
                $task['state']='reconcile';
                $task['verified_revision']=null;
            }
        }
        return $task;
    }

    /** One command admission rule for every adapter. A lost response may
     * arrive after a newer revision. Check the original receipt first. */
    public static function apply(array $root,array $input,array $events,int $version,int $revision,int $child,
        callable $execute,callable $append): bool
    {
        foreach (['run_id'=>$root['id'],'session_id'=>$root['session_id']] as $field=>$expected) {
            $value=$input[$field]??null;
            if ((!is_int($value)&&!is_string($value))||(string)$value!==(string)$expected)
                throw new \InvalidArgumentException('会话不匹配');
        }
        if (!is_string($input['command_id']??null)||!is_string($input['action']??null))
            throw new \InvalidArgumentException('操作标识无效');
        $identity=AgentTask::command((int)$root['id'],$input['command_id'],$input);
        foreach ($events as $event) {
            if ($event['event_type']!=='task.command') continue;
            $receipt=$event['payload'];
            if (is_string($receipt)) $receipt=json_decode($receipt,true,64,JSON_THROW_ON_ERROR);
            if (($receipt['key']??null)!==$identity['key']) continue;
            if (!hash_equals($receipt['digest'],$identity['digest'])) throw new \InvalidArgumentException('请求标识重复');
            return false;
        }
        TaskJournal::guard($input,$version,$revision,$child);
        $details=$execute($identity['key']);
        $append($identity+['action'=>$input['action'],'child_id'=>$child,'version'=>$version+1,
            'revision'=>$revision]+$details);
        return true;
    }
}
