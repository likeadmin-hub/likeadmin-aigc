<?php
declare(strict_types=1);

use app\common\service\agent\{AgentRuntime,TaskCharges};
use app\common\service\app\aigc_llm\agent\{AgentDialogueDecision,AgentStore as S,AgentTextReceipt};
use think\facade\Db;

require dirname(__DIR__,2).'/vendor/autoload.php';
(new think\App())->initialize();

// Deliberately independent of workers, model adapters and task execution.
// Only replay synthetic, explicitly selected pilot runs on a local database.
set_exception_handler(static function(Throwable $error):void {
    $detail=$error instanceof ReplayFailure?$error->getMessage():get_class($error).' in '.basename($error->getFile()).':'.$error->getLine();
    fwrite(STDERR,'Replay failed: '.$detail.PHP_EOL);
    exit(1);
});
final class ReplayFailure extends RuntimeException {}
function expectReplay(bool $ok,string $reason):void
{
    if (!$ok) throw new ReplayFailure($reason);
}

$db=config('database.connections.mysql');
expectReplay(PHP_SAPI==='cli' && $db['hostname']==='127.0.0.1'
    && in_array($db['database'],['x_cn','z_cn'],true),'Local CLI only');
$tenant=(int)getenv('REPLAY_TENANT');
$user=(int)getenv('REPLAY_USER');
$prefix=(string)getenv('REPLAY_PREFIX');
$ids=(string)getenv('REPLAY_RUNS');
expectReplay($tenant>0 && $user>0 && (bool)preg_match('/^agent[a-z0-9_-]{7,55}$/D',$prefix)
    && (bool)preg_match('/^[1-9]\d*(?:,[1-9]\d*){0,99}$/D',$ids),'Specify a pilot owner, prefix, and 1 to 100 run IDs');
$ids=array_map('intval',explode(',',$ids));
expectReplay(count(array_unique($ids))===count($ids),'Duplicate runs');
request()->tenantId=$tenant;
request()->userId=$user;
request()->userInfo=['user_id'=>$user,'tenant_id'=>$tenant];
$owner=['tenant_id'=>$tenant,'user_id'=>$user];
$totals=['runs'=>0,'responses'=>0,'superseded'=>0,'reply'=>0,'draft'=>0,'normalized'=>0,'also_current'=>0];
Db::execute('SET TRANSACTION READ ONLY');
Db::startTrans();
try {
    foreach ($ids as $i=>$id) {
        $run=S::run($tenant,$user,$id);
        $prefs=S::json($run['preferences']);
        expectReplay(str_starts_with($run['request_id'],$prefix) && isset($prefs['_pilot_limit'])
            && in_array($run['status'],['success','canceled','awaiting_confirmation'],true)
            && empty($prefs['_workspace']) && empty($prefs['_sequence']),'Not a completed, scoped test run #'.($i+1));
        $events=S::owner('event',$tenant,$user)->where('run_id',$id)->order('id')->column('event_type');
        $steps=S::owner('step',$tenant,$user)->where('run_id',$id)->order('id')->select()->toArray();
        $tasks=Db::name('ai_app_task')->where($owner+['business_table'=>'aigc_llm_agent_run','business_id'=>$id])
            ->order('id')->field('id,app_code,action_code,status,request_summary')->select()->toArray();
        $ledger=TaskCharges::read($tenant,$user,['aigc_llm_agent_run'=>[$id]]);
        expectReplay($tasks && !$ledger['reserved'] && !$ledger['pending'] && $ledger['calls']===count($tasks)
            && count($tasks)===1+count(array_keys($events,'guide.applied',true)),'Ambiguous charges or missing amendments');
        $decision=AgentDialogueDecision::create($run,$prefs,'',false);
        $choices=[];
        foreach ($tasks as $j=>$task) {
            expectReplay($task['app_code']==='aigc_llm' && $task['action_code']==='agent_chat'
                && $task['status']==='success','Only settled text responses may be replayed');
            $logs=Db::name('ai_consumption_log')->where($owner+['app_task_id'=>$task['id']])
                ->field('id,billing_status,run_status,app_code,action_code,request_summary')->limit(2)->select()->toArray();
            expectReplay(count($logs)===1 && $logs[0]['billing_status']==='settled' && $logs[0]['run_status']==='success'
                && $logs[0]['app_code']===$task['app_code'] && $logs[0]['action_code']===$task['action_code'],'Unsettled, duplicate or mismatched log');
            $receipt=AgentTextReceipt::read($tenant,$user,(int)$logs[0]['id']);
            $origin=S::json($task['request_summary'])['agent_decision_id']??null;
            expectReplay(($receipt['complete']??false)===true && $receipt['run_id']===$id && empty($receipt['reading_source'])
                && $origin===($receipt['decision_id']??null)
                && $origin===(S::json($logs[0]['request_summary'])['agent_decision_id']??null),'Missing or mismatched receipt');
            $visible=array_intersect_key($receipt['result'],array_flip(['content','content_source','tool_calls','finish_reason']));
            $old=$j<count($tasks)-1;
            $choice=AgentRuntime::decide($decision->menu,
                static fn(callable $listen)=>$visible,static fn()=>null,static fn(bool $seal)=>$old,null,$decision->functions);
            $totals['responses']++;
            if ($old) {
                expectReplay($choice===null,'Superseded choice was accepted');
                $totals['superseded']++;
                continue;
            }
            // Decode the exact native payload again under today's schema.
            // No new prompt is sent. This is compatibility, not an A/B sample.
            if ($decision->functions && ($prefs['_decision_version']??5)<6) {
                $today=AgentDialogueDecision::create($run,['_decision_version'=>6]+$prefs,'',false);
                $again=AgentRuntime::decide($today->menu,static fn()=> $visible,
                    static fn()=>null,static fn()=>false,null,$today->functions);
                expectReplay($again==$choice,'Current protocol decoded an existing decision differently');
                $totals['also_current']++;
            }
            $action=$choice['action']??'';
            if ($action==='reply') {
                expectReplay(!$steps && $choice['text']===$run['reply'],'Visible reply mismatch #'.($i+1));
            } elseif ($action==='draft') {
                expectReplay(count($steps)===1 && $steps[0]['tool_code']===$choice['tool']
                    && !(int)$steps[0]['task_id'] && $steps[0]['status']==='proposed','Unexpected draft effect');
                $expected=AgentDialogueDecision::proposal($run,$choice)['parameters'];
                $saved=S::json($steps[0]['prepared']);
                $actual=($saved['params']??[])+($saved['inputs']??[]);
                foreach ($expected as $field=>$value) {
                    expectReplay(($actual[$field]??null)===$value,'Draft field mismatch at #'.($i+1));
                }
                $totals['normalized']++;
            } else {
                throw new ReplayFailure('Unsupported replay action');
            }
            $totals[$action]++;
            $choices[]=$action;
        }
        expectReplay(count($choices)===1,'Wrong terminal decision count');
        $totals['runs']++;
        printf("case %02d  %s  responses %d  %s\n",$i+1,$decision->functions?'native':'legacy',count($tasks),$choices[0]);
    }
} finally {
    Db::rollback();
}
echo json_encode($totals,JSON_THROW_ON_ERROR).PHP_EOL;
