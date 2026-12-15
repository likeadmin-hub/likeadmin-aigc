<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,DecisionTools,RecoveryPoint,TaskCharges,TurnDecision};
use think\facade\Db;

/**
 * Close the crash window between text settlement and storing a local choice.
 * This adapter is strictly read-only with respect to the market and wallets.
 * A request ID alone, even if it is the last one in a run, is not evidence.
 */
final class AgentDecisionReceipt
{
    public static function start(array $run,array $request): array
    {
        $id=bin2hex(random_bytes(16));
        AgentRecovery::mark($run,'response',[
            'id'=>$id,'digest'=>hash('sha256',AgentStore::encode($request))
        ]);
        $request['_agent_decision_id']=$id;
        return $request;
    }

    /** First check under the stale lease. Never fall back to fresh inference. */
    public static function ready(array $run,array $data,array $ledger): bool
    {
        try {
            return self::verified($run,$data,$ledger)!==null;
        } catch (\Throwable) {
            return false;
        }
    }

    /** Reconstruct the request from live rights and sources before using
     * an answer. A changed file, model, prompt, scope or menu blocks replay. */
    public static function resume(array $run,array $data,array $request): ?array
    {
        if (!is_string($data['digest']??null)
            ||!hash_equals($data['digest'],hash('sha256',AgentStore::encode($request)))) return null;
        $ledger=TaskCharges::read((int)$run['tenant_id'],(int)$run['user_id'],['aigc_llm_agent_run'=>[$run['id']]]);
        return self::verified($run,$data,$ledger);
    }

    /** Only the verified visible answer may be shown or quoted as history.
     * Never replay the decision, update a ledger or restore authority. */
    public static function reviewText(array $run,array $charges): ?string
    {
        $prefs=AgentStore::json($run['preferences']);
        if (!AgentPilot::creative($prefs)||($prefs['_decision_channel']??'')!=='native'
            ||$run['status']!=='needs_review'||$run['phase']!=='chat'||!empty($run['cancel_requested'])
            ||$charges['calls']!==1||$charges['pending']!==1||!empty($prefs['_sequence'])
            ||!empty($prefs['_long_reads'])||!empty($prefs['_guide_version'])||AgentStore::json($run['attachments'])) return null;
        try {
            $point=AgentStore::json(AgentStore::owner('event',(int)$run['tenant_id'],(int)$run['user_id'])
                ->where(['run_id'=>$run['id'],'event_type'=>'checkpoint.saved'])->order('id','desc')->value('payload'));
            $id=$point['data']['id']??null;
            if (($point['kind']??null)!=='response'||($point['scope']??null)!==RecoveryPoint::scope($run)
                ||!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)||!empty(AgentGuidance::view($run)['guide_pending'])) return null;
            $match=self::matchingReceipt($run,$id,'settlement_failed');
            if (!$match) return null;
            $result=$match['result'];
            if (!empty($result['tool_calls'])||!in_array($result['finish_reason']??null,['stop','completed','end_turn','stop_sequence'],true)) return null;
            $answer=(new DecisionTools())->decode(new TurnDecision([]),$result)['text'];
            return str_starts_with($answer,(string)$run['reply']) ? $answer : null;
        } catch (\Throwable) {
            // Expired, invalid or inaccessible evidence leaves the stored preview intact.
            return null;
        }
    }

    /** Keep follow-up context aligned with the text the user can actually see.
     * Fail closed if the receipt represents any other effect or a partial turn. */
    public static function historyText(array $run): ?string
    {
        $prefs=AgentStore::json($run['preferences']);
        if (!AgentPilot::creative($prefs)||$run['status']!=='needs_review'||$run['phase']!=='chat'
            ||!empty($prefs['_presentation_v1'])||count($prefs['_reply_stages']??[])!==1) return null;
        $tenant=(int)$run['tenant_id'];
        $user=(int)$run['user_id'];
        foreach (['step','artifact'] as $table) {
            if (AgentStore::owner($table,$tenant,$user)->where('run_id',$run['id'])->value('id')) return null;
        }
        return self::reviewText($run,TaskCharges::read($tenant,$user,['aigc_llm_agent_run'=>[$run['id']]]));
    }

    private static function verified(array $run,array $data,array $ledger): ?array
    {
        $tenant=(int)$run['tenant_id'];
        $user=(int)$run['user_id'];
        $prefs=AgentStore::json($run['preferences']);
        $id=$data['id']??null;
        if (!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id)
            ||($prefs['_decision_channel']??'')!=='native'||!empty($prefs['_workspace'])
            ||$run['phase']!=='chat'||!empty($run['cancel_requested'])
            ||!empty($ledger['pending'])||!empty($ledger['reserved'])) return null;
        $limit=CreativeBudget::textLimit($prefs);
        if ($limit!==null) {
            $count=AgentStore::owner('event',$tenant,$user)->where(['run_id'=>$run['id'],'event_type'=>'task.reserved'])->count();
            if ($count!==$ledger['calls']||$ledger['points']>$limit) return null;
        }
        foreach (['step','artifact'] as $kind) {
            $floor=(int)($prefs['_sequence'][$kind.'_floor']??0);
            if (AgentStore::owner($kind,$tenant,$user)->where('run_id',$run['id'])->where('id','>',$floor)->value('id')) return null;
        }
        $match=self::matchingReceipt($run,$id,'settled');
        if (!$match) return null;
        $log=$match['log'];
        $usage=AgentStore::json($log['usage_snapshot']);
        unset($usage['settlement_basis']);
        return $match['result']+['consumption_id'=>(int)$log['id'],'usage'=>$usage,'billing'=>[
            'billing_status'=>'settled','tenant_cost_points'=>(float)$log['actual_tenant_cost'],
            'user_charge_points'=>(float)$log['actual_user_price']
        ]+array_intersect_key($usage,array_flip(['prompt_tokens','completion_tokens']))];
    }

    private static function matchingReceipt(array $run,string $id,string $billingStatus): ?array
    {
        $tenant=(int)$run['tenant_id'];
        $user=(int)$run['user_id'];
        $owner=['tenant_id'=>$tenant,'user_id'=>$user];
        $task=Db::name('ai_app_task')->where($owner+['business_table'=>'aigc_llm_agent_run','business_id'=>$run['id']])
            ->order('id','desc')->field('id,app_code,action_code,status,request_summary')->find();
        if (!$task||$task['status']!=='success'||$task['app_code']!=='aigc_llm'||$task['action_code']!=='agent_chat'
            ||(AgentStore::json($task['request_summary'])['agent_decision_id']??null)!==$id) return null;
        $logs=Db::name('ai_consumption_log')->where($owner+['app_task_id'=>$task['id']])
            ->field('id,app_code,action_code,billing_status,run_status,request_summary,usage_snapshot,actual_tenant_cost,actual_user_price')
            ->limit(2)->select()->toArray();
        if (count($logs)!==1) return null;
        $log=$logs[0];
        if ($log['app_code']!==$task['app_code']||$log['action_code']!==$task['action_code']
            ||$log['billing_status']!==$billingStatus||$log['run_status']!=='success'
            ||(AgentStore::json($log['request_summary'])['agent_decision_id']??null)!==$id) return null;
        $receipt=AgentTextReceipt::read($tenant,$user,(int)$log['id']);
        if (($receipt['complete']??null)!==true||($receipt['decision_id']??null)!==$id
            ||!empty($receipt['reading_source'])||$receipt['run_id']!==(int)$run['id']) return null;

        // The encrypted evidence can contain non-user output. Only expose
        // the same visible channels the decision decoder would have seen.
        return ['log'=>$log,'result'=>array_intersect_key($receipt['result'],array_flip(['content','content_source','tool_calls','finish_reason']))];
    }
}
