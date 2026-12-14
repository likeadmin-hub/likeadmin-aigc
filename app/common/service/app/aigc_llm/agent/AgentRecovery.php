<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,RecoveryPoint,TaskCharges};
use think\facade\Db;

/** Internal journal. A replacement lease can consume a saved local action
 * once. Any ambiguity, including a second crash, stays review-only. */
final class AgentRecovery
{
    private static function events(array $run)
    {
        return AgentStore::owner('event',(int)$run['tenant_id'],(int)$run['user_id'])->where('run_id',$run['id']);
    }

    public static function mark(array $run,string $kind,array $data=[]): void
    {
        if (!AgentPilot::active(AgentStore::json($run['preferences']))) return;
        Db::transaction(static function()use($run,$kind,$data) {
            $current=AgentStore::owner('run',(int)$run['tenant_id'],(int)$run['user_id'])->where('id',$run['id'])->lock(true)->find();
            if (!$current||!$run['lease_token']||$current['lease_token']!==$run['lease_token']
                ||$current['status']!=='running'||(int)$current['lease_until']<time()) throw new \RuntimeException('执行租约已变更');
            AgentStore::event($current,'checkpoint.saved',RecoveryPoint::make($current,$kind,$data));
        });
    }

    /** Called under the stale run's row lock, before replacing its lease. */
    public static function requeue(array $run): bool
    {
        if (!AgentPilot::active(AgentStore::json($run['preferences']))||!in_array($run['phase'],['chat','reading'],true)) return false;
        $row=self::events($run)->where('event_type','checkpoint.saved')->order('id','desc')->find();
        if (!$row) return false;
        $point=AgentStore::json($row['payload']);
        $t=(int)$run['tenant_id'];$u=(int)$run['user_id'];
        $ledger=TaskCharges::read($t,$u,['aigc_llm_agent_run'=>[$run['id']]]);
        if (!RecoveryPoint::eligible($run,$point,$ledger)) return false;
        if (AgentStore::owner('step',$t,$u)->where('run_id',$run['id'])->whereIn('status',['submitting','running','needs_review'])->count()) return false;
        if (self::events($run)->where('event_type','checkpoint.resumed')->count()>=1) return false;
        AgentStore::event($run,'checkpoint.queued',['point'=>(int)$row['id']]);
        AgentStore::update($run,['status'=>'queued','lease_token'=>'','lease_until'=>0,'next_run_time'=>0]);
        return true;
    }

    /** Inside claim transaction. A pending marker is consumed exactly once. */
    public static function claim(array $run): ?array
    {
        if (!AgentPilot::active(AgentStore::json($run['preferences']))||!in_array($run['phase'],['chat','reading'],true)) return null;
        $marker=self::events($run)->whereIn('event_type',['checkpoint.queued','checkpoint.resumed'])->order('id','desc')->find();
        if (!$marker||$marker['event_type']!=='checkpoint.queued') return null;
        $id=(int)(AgentStore::json($marker['payload'])['point']??0);
        $point=AgentStore::json(self::events($run)->where(['id'=>$id,'event_type'=>'checkpoint.saved'])->value('payload'));
        AgentStore::event($run,'checkpoint.resumed',['point'=>$id]);
        // A lost journal entry must never fall through to a fresh paid call.
        return $point?:['kind'=>'invalid'];
    }
}
