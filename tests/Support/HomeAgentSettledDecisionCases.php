<?php
declare(strict_types=1);

use app\common\model\ai\{AiConsumptionLog,AiAppTask};
use app\common\service\app\aigc_llm\AigcLlmService;
use app\common\service\app\aigc_llm\agent\{
    AgentExecutionService as E,AgentStore as S,AgentTextAdmission,AgentDecisionReceipt,
    AgentTopicService,AgentReplyService,AgentContextService,AgentDialogueDecision,AgentTextReceipt,
    AgentGuidance,MarketNeuronProvider
};
use app\common\service\power\BillingTransportFixture as F;
use think\facade\Db;

// Intentionally requires the isolated HTTP transport AND wallet transaction
// supplied by HomeAgentBillingRecoveryTest. Never make a live request here.
if (!class_exists(F::class,false)||!function_exists('fixture')||!isset($selection,$model)) {
    throw new LogicException('Requires HomeAgentBillingRecoveryTest');
}
$cases=['settled','recorded','sealed','preview','pending','partial','missing','association','scope',
    'prompt','later','guidance','cancel','stale_decision'];
foreach ($cases as $scenario) fixture(static function()use($model,$scenario) {
    $text=$scenario==='preview'?'准备一份线稿海报方案。':'请解释一下现场分工怎么安排更顺畅。';
    $id=(int)E::submit(1,1,['request_id'=>'resume-settled-'.bin2hex(random_bytes(12)),
        'task_client'=>'pc-v2','content'=>$text,'preferences'=>HomeAgentFixture::preferences()])['id'];
    $run=S::run(1,1,$id);
    $prefs=['_task_mode'=>'pilot','_decision_channel'=>'native','_guide_v2'=>true,'_allow_guide'=>true,
        '_authored_reply'=>true]+S::json($run['preferences']);
    S::update($run,['status'=>'running','lease_until'=>time()+180,'lease_token'=>bin2hex(random_bytes(16)),'preferences'=>S::encode($prefs)]);
    $run=AgentTopicService::resolve(S::run(1,1,$id),static fn()=>[]);
    AgentReplyService::begin($run);
    $context=AgentContextService::build($run);
    $prefs=S::json($run['preferences']);
    $prompt=AigcLlmService::executionConfig(1)['config_json']['system_prompt']??'';
    $decision=AgentDialogueDecision::create($run,$prefs,$prompt.($scenario==='prompt'?'旧版':''),false);
    $request=$decision->request($run,$context,MarketNeuronProvider::inputBudget($model));
    $request=AgentDecisionReceipt::start($run,$request);
    $before=AiConsumptionLog::count();
    $result=AgentTextAdmission::generate($run,$request,static function(){});
    $cid=(int)$result['consumption_id'];
    $log=AiConsumptionLog::findOrEmpty($cid)->toArray();
    $task=AiAppTask::findOrEmpty($log['app_task_id'])->toArray();
    $receipt=AgentTextReceipt::read(1,1,$cid);
    check(($receipt['decision_id']??null)===$request['_agent_decision_id'],'missing receipt binding');
    check($log['billing_status']==='settled'&&$task['status']==='success','fixture did not settle');
    $wallet=balance();
    // The provider has responded. Stop the simulated first worker here.
    if ($scenario==='pending') AiConsumptionLog::where('id',$cid)->update(['billing_status'=>'settlement_failed']);
    if ($scenario==='missing') {
        $path=runtime_path().'home-agent-text-receipts/'.$log['consume_no'].'.json';
        check(isset(\app\common\service\app\aigc_llm\agent\TextReceiptFault::$owned[$path]),'unowned receipt');
        unlink($path);
    }
    if ($scenario==='partial') AgentTextReceipt::record($log,$task,$receipt['result'],false);
    if ($scenario==='association') {
        $other=$task;
        $other['request_summary']=['agent_decision_id'=>bin2hex(random_bytes(16))];
        AgentTextReceipt::record($log,$other,$receipt['result'],true);
    }
    if ($scenario==='preview') {
        $call=['id'=>'proposal','function'=>['name'=>'draft_aigc_image',
            'arguments'=>S::encode(['title'=>'海报','parameters'=>['prompt'=>'线稿']])]];
        AgentTextReceipt::record($log,$task,['finish_reason'=>'tool_calls','tool_calls'=>[$call]],true);
    }
    if ($scenario==='stale_decision') S::event($run,'decision.selected',['action'=>'reply']);
    if ($scenario==='scope') {
        $current=S::json(S::run(1,1,$id)['preferences']);
        $current['mode']='auto';
        S::update($run,['preferences'=>S::encode($current)]);
    }
    if ($scenario==='later') {
        unset($task['id']);
        $task['create_time']=$task['update_time']=$task['finish_time']=time();
        $task['task_no']='AT'.strtoupper(bin2hex(random_bytes(10)));
        $task['idempotency_key']='IK'.strtoupper(bin2hex(random_bytes(10)));
        $task['request_summary']=['agent_decision_id'=>bin2hex(random_bytes(16))];
        $task['actual_tenant_cost']=$task['actual_user_price']=0;
        AiAppTask::create($task);
    }
    if ($scenario==='recorded') {
        Db::name('aigc_llm_message')->where('id',$run['message_id'])->update([
            'token_usage_json'=>S::encode(['calls'=>[['consumption_id'=>$cid,'purpose'=>'dialogue']]])]);
    }
    if ($scenario==='cancel') S::update($run,['cancel_requested'=>1]);
    if ($scenario==='sealed') AgentGuidance::handoff($run,true);
    if ($scenario==='guidance') AgentGuidance::request(1,1,['run_id'=>$id,'session_id'=>$run['session_id'],
        'request_id'=>'correct-settled-'.bin2hex(random_bytes(8)),'content'=>'只看晚班的安排。']);
    S::update($run,['lease_until'=>time()-2]);
    E::tick(1,$id);
    $view=E::detail(1,1,$id);
    $status=$view['status'];
    if (in_array($scenario,['settled','recorded','sealed'],true)) {
        check($status==='success'&&$view['reply']==='可信正文，已保留。','did not restore '.$scenario.' '.$status.' '.$view['error']);
        $calls=S::json(Db::name('aigc_llm_message')->where('id',$run['message_id'])->value('token_usage_json'))['calls'];
        check(array_column($calls,'consumption_id')===[$cid],'missing or duplicate usage');
        check(E::tick(1,$id)===0,'completed reply was runnable again');
    } elseif ($scenario==='preview') {
        check($status==='awaiting_confirmation'&&count($view['steps'])===1&&!$view['steps'][0]['task_id'],'recovery submitted or dropped preview');
    } elseif ($scenario==='guidance') {
        check($status==='queued'&&$view['guide_version']===1&&$view['reply']==='','old receipt won over new edit');
    } elseif ($scenario==='cancel') {
        check($status==='canceled','stop lost to worker recovery');
    } else {
        check($status==='needs_review'&&!$view['steps'],'unsafe replay '.$scenario.' '.$status);
    }
    foreach (E::events(1,1,$id,0) as $event) {
        if (str_starts_with($event['event'],'checkpoint.')) check($event['data']===[],'private checkpoint leaked');
    }
    check(AiConsumptionLog::count()===$before+1&&F::$calls===1&&balance()===$wallet,'repeat charge '.$scenario);
});
echo 'PASS '.count($cases)." settled-response interruption and recovery scenarios\n";
