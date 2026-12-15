<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\{AgentStore as S,AgentExecutionService as Engine,CreativeBudget as Budget,AgentPlanService};
use app\common\service\agent\RecoveryPoint;
use think\facade\{Config,Db};

require dirname(__DIR__,2).'/vendor/autoload.php';
(new think\App())->initialize();
require dirname(__DIR__).'/Support/HomeAgentFixture.php';
set_exception_handler(static function(Throwable $e) {
    fwrite(STDERR,get_class($e).' '.basename($e->getFile()).':'.$e->getLine().' '.$e->getMessage().PHP_EOL);
    exit(1);
});
function checkCap(bool $value,string $why): void {
    if (!$value) throw new RuntimeException($why);
}
function rejectCap(Closure $call,string $expected): void {
    try { $call(); } catch(InvalidArgumentException $e) {
        checkCap(str_contains($e->getMessage(),$expected),'Expected '.$expected.', got '.$e->getMessage());
        return;
    }
    throw new RuntimeException('Missing protection '.$expected);
}
function priceCap(float $value,string $mode='reserved',string $unit='per_call'): array {
    return ['capability'=>['code'=>'aigc_image'],'quote'=>['user'=>$value,'tenant'=>2,'snapshot'=>[
        'quote'=>['user_charge_points'=>$value,'billing_unit'=>$unit,'settlement_mode'=>$mode,'market_snapshot'=>['usage_unit'=>$unit]]]]];
}

checkCap(Budget::instruction('先看方案，不要扣费生成图片')===null,'media restriction vs text');
checkCap(Budget::instruction('海报标题用“本次不要扣费”，预算 50 元')===null,'quoted prices are creative copy');
checkCap(Budget::instruction('本次预算为 8 算力，最多花 4.29 算力')===4.29,'smallest ceiling');
foreach (['文字也不要扣费','这次不收费','任何算力都不许消耗，不要消耗任何算力','不扣费，帮我看看','请不要扣费。'] as $text)
    rejectCap(fn()=>Budget::instruction($text),'文字推理');
foreach (['本次预算 0 算力','上限 1.001 算力'] as $text) rejectCap(fn()=>Budget::instruction($text),'未提交');
checkCap(Budget::fixed(priceCap(3.21))===3.21,'fixed quote');
$meter=priceCap(1);
$meter['quote']['snapshot']['quote']['market_snapshot']['billing_meter']=['unit'=>'token'];
foreach ([priceCap(5,'reserved','output_second'),priceCap(3,'actual_usage'),$meter,[]] as $bad)
    rejectCap(fn()=>Budget::fixed($bad),'无法确定');
$legacy=['_task_mode'=>'pilot','_decision_version'=>17];
rejectCap(fn()=>Budget::capture($legacy,'hello',2),'不支持');
$preview=['_pilot_limit'=>3,'_task_mode'=>'pilot','_decision_version'=>18];
Budget::capture($preview,'预算为1算力',null);
checkCap(Budget::textLimit($preview)===1.0&&!S::confirmationAllowed($preview),'preview remains text-only');
checkCap(!isset(S::validatePreferences(['_task_limit'=>8])['_task_limit']),'cannot forge a preference');

HomeAgentFixture::isolatedWallets();
Config::set(['pilot'=>'1','observe'=>'','native_protocols'=>'openai_chat openai_responses anthropic_messages','decision_version'=>18],'agent_engine');
request()->tenantId=1;request()->userId=1;request()->userInfo=['tenant_id'=>1,'user_id'=>1];
Db::startTrans();
try {
    $submit=['task_client'=>'pc-v2','presentation_client'=>'pc-v1','task_limit'=>5,'preferences'=>HomeAgentFixture::preferences(),
        'request_id'=>'creative-cap-'.bin2hex(random_bytes(12)),'content'=>'为周末市集做一张海报，本轮预算 4.2 算力。'];
    rejectCap(fn()=>Engine::submit(1,1,['content'=>'文字也不要扣费，做一个提纲。']+$submit),'文字推理');
    rejectCap(fn()=>Engine::submit(1,1,['pilot_limit'=>3]+$submit),'单一');
    checkCap(!S::owner('run',1,1)->where('request_id',$submit['request_id'])->count(),'blocked before admission');
    $out=Engine::submit(1,1,$submit);
    $id=(int)$out['id'];
    checkCap($out['task_limit']===4.2&&(int)Engine::submit(1,1,$submit)['id']===$id,'effective limit and idempotency');
    rejectCap(fn()=>Engine::submit(1,1,['task_limit'=>6]+$submit),'请求');
    $run=S::run(1,1,$id);
    $prefs=S::json($run['preferences']);
    $ledger=['calls'=>1,'points'=>1.05,'pending'=>0];
    checkCap(Budget::remaining($run,$prefs,$ledger)===3.15,'net of text');
    rejectCap(fn()=>Budget::remaining($run,$prefs,['pending'=>1]+$ledger),'待核对');
    $copy=$run;$copy['preferences']=S::encode(['_task_limit'=>6]+$prefs);
    checkCap(RecoveryPoint::scope($run)!==RecoveryPoint::scope($copy),'replay ceiling frozen');
    $proposal=['prepared'=>S::encode(priceCap(2.2))];
    checkCap(Budget::review($run,[$proposal])===['task_limit_remaining'=>4.2],'card shows available spend');
    checkCap(Budget::review($run,[$proposal,$proposal])['task_limit_issue']==='insufficient','over-limit card');
    checkCap(Budget::review($run,[['prepared'=>S::encode($meter)]])['task_limit_issue']==='unbounded','no metered approval');
    checkCap(Budget::review($run,[$proposal,['prepared'=>S::encode(['_removed'=>true])],
        ['prepared'=>S::encode(['_superseded_by'=>2])]])===['task_limit_remaining'=>4.2],'no double counting');
    rejectCap(fn()=>AgentPlanService::assertAffordable($run,[['status'=>'approved','prepared'=>S::encode($meter)]]),'无法确定');
    checkCap(Budget::review(['preferences'=>'{}'],[$proposal])===[],'no new fields without ceiling');
    AgentPlanService::assertAffordable($run,[$proposal]);
    rejectCap(fn()=>AgentPlanService::assertAffordable($run,[$proposal,$proposal]),'超过本轮');
    S::table('step')->insertGetId(['tenant_id'=>1,'user_id'=>1,'run_id'=>$id,'title'=>'海报','tool_code'=>'aigc_image',
        'prepared'=>S::encode(priceCap(2.2)+['_execution'=>['started_at'=>time()]]),'status'=>'submitting',
        'task_id'=>0,'result'=>'','error'=>'','step_key'=>hash('sha256','budget-'.$id),'create_time'=>time(),'update_time'=>time()]);
    checkCap(Budget::remaining($run,$prefs,$ledger)===0.95,'charge admitted but no task id visible yet');
    rejectCap(fn()=>AgentPlanService::assertAffordable($run,[$proposal]),'超过本轮');
    S::table('run')->where('id',$id)->update(['status'=>'awaiting_confirmation']);
    S::table('step')->insertGetId(['tenant_id'=>1,'user_id'=>1,'run_id'=>$id,'title'=>'海报','tool_code'=>'aigc_image',
        'prepared'=>$proposal['prepared'],'status'=>'proposed','task_id'=>0,'result'=>'','error'=>'',
        'step_key'=>hash('sha256','budget-next-'.$id),'create_time'=>time(),'update_time'=>time()]);
    $card=Engine::detail(1,1,$id);
    checkCap($card['can_confirm']===false&&$card['task_limit_remaining']===2.0&&$card['task_limit_issue']==='insufficient','blocking reason on the actual approval card');
    checkCap(!Db::name('ai_app_task')->where(['business_table'=>'aigc_llm_agent_run','business_id'=>$id])->count(),'no upstream work');
    echo "PASS per-request budget, immutable approval, zero-spend entry, metered rejection, partial charges, replay and prior holds\n";
} finally {
    Db::rollback();
}
