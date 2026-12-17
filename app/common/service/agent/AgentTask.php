<?php
declare(strict_types=1);
namespace app\common\service\agent;

/**
 * One goal can outlive its initiating conversation turn. Domain adapters own
 * execution and emit *facts*, never free-form model progress or credentials.
 * A complete snapshot is replayable without a second writer or a second queue.
 */
final class AgentTask
{
    public static function snapshot(array $root, ?array $child=null): array
    {
        $state=match ($root['status']) {
            'queued'=>'queued','running','waiting_tasks'=>'running',
            'awaiting_confirmation'=>'confirmation','canceled'=>'canceled',
            'needs_review'=>'reconcile','partial_success'=>'attention',
            'success'=>'answered',default=>'failed'
        };
        $task=['id'=>(int)$root['id'],'session_id'=>(int)$root['session_id'],'state'=>$state,
            'plan_version'=>max(1,(int)($root['plan_version']??1)),'run_id'=>0,'seq'=>0,'revision'=>0];
        if ($child===null||$state!=='answered') return $task;
        $state=$child['state']??'attention';
        if (!in_array($state,['confirmation','running','waiting','paused','checking','reconcile','attention',
            'failed','canceled','draft','delivered','unavailable'],true)) $state='attention';
        if ($state==='delivered'&&(empty($child['artifact_id'])||empty($child['revision'])||
            ($child['verified_revision']??-1)!==$child['revision'])) $state='draft';
        if (!empty($child['uncertain'])) $state='reconcile';
        $task['state']=$state;
        foreach (['artifact_id','revision','run_id','seq','completed','planned','total'] as $key)
            $task[$key]=max(0,(int)($child[$key]??0));
        $task['verified_revision']=$state==='delivered'?$task['revision']:null;
        $task['phase']=$child['phase']??'';
        $task['timeline']=$child['timeline']??[];
        return $task;
    }

    /** Scope command identity to the owning task, not to a changing worker lease. */
    public static function command(int $id,string $key,array $data): array
    {
        if ($id<1||!preg_match('/^[A-Za-z0-9_-]{16,96}$/D',$key)) throw new \InvalidArgumentException('操作标识无效');
        ksort($data);
        return ['key'=>hash('sha256',$id.':'.$key),'digest'=>hash('sha256',json_encode($data,JSON_THROW_ON_ERROR))];
    }
}
