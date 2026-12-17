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
foreach (['总预算 30 点算力，最多花 3.21 个算力','預算 3.21 點算力','at most 3.21 credits','budget: 3.21 credits'] as $amount) {
    checkCap(Budget::instruction($amount)===3.21,'localized ceiling');
}
checkCap(Budget::instruction('最多花三十算力')===30.0,'written amount');
checkCap(Budget::instruction('海报印上“预算 2 点算力”，文字是“no credits”')===null,'quoted numeric copy');
foreach (['一分算力也不花','不要花一点算力','no credits','文字也不要扣费','这次不收费','任何算力都不许消耗，不要消耗任何算力','不扣费，帮我看看','请不要扣费。',
    '请用0算力给我建议。','花费0算力，写一篇短文。','全程0算力。','按 0.00 点算力执行','本轮不可以扣费。','不要收取任何费用。','本轮算力支出为0',
    '本次不允许扣费','禁止收费','先不扣费，看看能做吗？','请先不收钱。','零算力回答','不允许这次扣任何算力',
    'Do not spend credits','Do not charge me anything','Please do not use credits.'] as $text)
    rejectCap(fn()=>Budget::instruction($text),'文字推理');
foreach (['本次预算 0 算力','上限 1.001 算力','limit: 0 credits','预算 -2 算力','上限 2-4 算力','预算一百零五算力'] as $text) rejectCap(fn()=>Budget::instruction($text),'未提交');
checkCap(Budget::fixed(priceCap(3.21))===3.21,'fixed quote');
$meter=priceCap(1);
$meter['quote']['snapshot']['quote']['market_snapshot']['billing_meter']=['unit'=>'token'];
foreach ([priceCap(5,'reserved','output_second'),priceCap(3,'actual_usage'),$meter,[]] as $bad)
    rejectCap(fn()=>Budget::fixed($bad),'无法确定');
// Spoken constraints and turn permissions share one admission decision.
foreach ([
    '这次最多只能花 1 算力','这次只能用1算力','我只有 1 算力','预算不要超过1算力',
    '这次只能花 1 点算力','本轮就给你 1 算力','总共只能扣 1 算力','这单算力不能超过1',
    '算力上限 1，做一张海报','最多不要超过一点算力','算力不能超过1点','預算不要超過１點算力',
    '本次算力 ≤ 1','算力<=1','本轮算力 ＜＝ 1 点','整单就用 1 算力','整个任务算力支出不得高于1点','控制算力在 1 点以内',
    '消耗不要多于 1 算力','总共可花1算力','我只允许你用1算力','这次给你1算力','本次只消耗2算力，算力支出≤1点',
    '控制在 1 算力以内','1 算力封顶','only spend 1 credit','禁止超出 1 算力','不可以超过1算力','本轮最多允许消耗1算力',
    '这次只准花 1 算力','算力最高 1','本轮算力限 1 点','这次最多用1个点的算力','每步最高 1 算力','算力1点以内','我最多能花1算力','我最多可以消耗1算力',
] as $constraint) {
    $brief='请生成一张开业海报，'.$constraint.'。';
    $p=['_task_mode'=>'pilot','_decision_version'=>18,'mode'=>'auto'];
    Budget::capture($p,$brief,10);
    checkCap(Budget::textLimit($p)===1.0 && $p['mode']==='ask','limit not applied '.$constraint);
    $input=\app\common\service\agent\TurnInput::fromEvents($brief,null,'');
    $policy=\app\common\service\agent\CreativeAccess::policy($input,true,false,'',false,extended:true);
    checkCap(!$policy->authorized('请生成一张开业海报','aigc_image'),'partial permission '.$constraint);
}
foreach (['这次0算力，能不能做这份方案？','这次请不要扣费。','这次 ０ 算力。','请生成一张海报，本轮零算力。'] as $constraint)
    rejectCap(fn()=>Budget::instruction($constraint),'文字推理');
foreach (['印上“最多只能花 1 算力”，营销预算 100 元。','海报写「这次请不要扣费」。','做一张优惠券海报，最高优惠 3 元。','用深青色背景。','这次制作视频需要多少算力？',
    '产品价格0算力，写一条广告。','用20算力回答是否够用？','海报上写“算力 ≤ 1”。','本轮预算 ≤ 1 元。',
    '会员价格最多 3 算力一张，请解释这个定价。','不要花钱做视频，只讨论方案。','本次请不要扣费生成图片'] as $copy)
    checkCap(Budget::instruction($copy)===null,'content treated as grant '.$copy);
checkCap(Budget::instruction('最多用10算力回答')===10.0,'zero suffix is not a no-charge request');
checkCap(Budget::instruction('算力上限 3.5，另外最多只能花 2.21 算力。')===2.21,'multiple constraints');
foreach (['本次最多花 2 到 4 算力。','算力上限2到4','仅用二至四点算力','limit to 2 or 4 credits',
    '算力小于 3 点','算力消耗 < 2 点','最多花 3 算力，算力小于1',
    '最多只能花半个算力，实际要多少？','算力上限一点五','算力上限：一点五点','算力上限 1/2','算力上限1 点 5',
    '本轮不超过 1/2 算力','预算3点算力左右','算力上限约 3','算力上限半个','低于2算力','please keep this below 2 credits','limit to 1/2 credits'] as $ambiguous)
    rejectCap(fn()=>Budget::instruction($ambiguous),'请明确');
checkCap(Budget::instruction('会员价格最多 3 算力一张，本轮算力上限 1。')===1.0,'price with explicit limit');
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
    // Stop at local plan admission. No worker, upstream transport or paid
    // capability is invoked even if a regression were to allow confirmation.
    foreach (['这次0算力','这次请不要扣费','请用0算力给建议','本轮算力 < 2'] as $zero) {
        $input=['request_id'=>'cap-zero-'.bin2hex(random_bytes(9)),'task_limit'=>10,
            'preferences'=>['mode'=>'auto']+$submit['preferences'],'content'=>'请生成一张开业海报，'.$zero.'。']+$submit;
        rejectCap(fn()=>Engine::submit(1,1,$input),'未');
        checkCap(!S::owner('run',1,1)->where('request_id',$input['request_id'])->count(),'zero request reached worker');
    }
    foreach (['这次最多花 1 算力','这次最多只能花 1 算力','预算不要超过1算力','预算不超过1算力',
        '这次只能用1算力','算力上限 1','算力 ≤ 1','整单就用1算力','合计最多 3 算力'] as $constraint) {
        $input=['request_id'=>'cap-guard-'.bin2hex(random_bytes(9)),'task_limit'=>10,
            'preferences'=>['mode'=>'auto']+$submit['preferences'],'content'=>'请生成一张开业海报，'.$constraint.'。']+$submit;
        $rid=Engine::submit(1,1,$input)['id'];
        $fake=priceCap(3);
        S::table('step')->insert(['tenant_id'=>1,'user_id'=>1,'run_id'=>$rid,'title'=>'海报','tool_code'=>'aigc_image',
            'prepared'=>S::encode($fake),'status'=>'proposed','task_id'=>0,'result'=>'','error'=>'',
            'step_key'=>hash('sha256','cap-guard-'.$rid),'create_time'=>time(),'update_time'=>time()]);
        $approval=hash('sha256','test-confirm-'.$rid);
        S::table('run')->where('id',$rid)->update(['status'=>'awaiting_confirmation','approval_hash'=>$approval]);
        $guard=Engine::detail(1,1,$rid);
        if ($constraint==='合计最多 3 算力') {
            checkCap($guard['can_confirm'] && (float)$guard['task_limit']===3.0,'quote exactly at ceiling');
            continue;
        }
        checkCap(!$guard['can_confirm'] && (float)$guard['task_limit']===1.0 && $guard['task_limit_issue']==='insufficient','spoken limit on quote');
        rejectCap(fn()=>Engine::confirm(1,1,$rid,$approval),'超过本轮');
        checkCap(S::run(1,1,$rid)['status']==='awaiting_confirmation' && !S::table('step')->where('run_id',$rid)->value('task_id'),'entered queue');
    }
    echo "PASS three-point proposal against eight one-point limits, four blocked requests and exact-cap control\n";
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
    // At automatic admission each item could fit on its own. Reserve no
    // item at all if the batch is too expensive, or has any unbounded price.
    foreach ([['fixed',2.4,2.3,'insufficient'],['metered',1,1,'unbounded'],['fits',2,1.8,'']] as [$type,$one,$two,$why]) {
        $input=['request_id'=>'cap-auto-'.bin2hex(random_bytes(9)),
            'preferences'=>['mode'=>'auto']+$submit['preferences'],'content'=>'做两张海报','task_limit'=>4]+$submit;
        $auto=Engine::submit(1,1,$input);
        $rid=$auto['id'];
        S::table('run')->where('id',$rid)->update(['status'=>'running','phase'=>'chat','lease_token'=>bin2hex(random_bytes(12)),'lease_until'=>time()+45]);
        $running=S::run(1,1,$rid);
        \app\common\service\app\aigc_llm\agent\AgentReplyService::begin($running);
        foreach ([priceCap($one),$why==='unbounded'?$meter:priceCap($two)] as $order=>$prepared) {
            $step=S::table('step')->insertGetId(['tenant_id'=>1,'user_id'=>1,'run_id'=>$rid,'title'=>'海报','tool_code'=>'aigc_image',
                'prepared'=>S::encode($prepared),'status'=>'proposed','task_id'=>0,'result'=>'','error'=>'',
                'step_key'=>hash('sha256','budget-auto-'.$rid.'-'.$order),'create_time'=>time(),'update_time'=>time()]);
        }
        $feedback=(new ReflectionMethod(Engine::class,'planFeedback'))->invoke(null,$running,(int)$step);
        checkCap($feedback['requires_confirmation']===($why!==''),'incorrect planner notification '.$type);
        (new ReflectionMethod(Engine::class,'completeChat'))->invoke(null,$running,0,'');
        $batch=Engine::detail(1,1,$rid);
        checkCap($batch['mode']==='auto' && empty(array_filter(array_column($batch['steps'],'task_id'))),'unexpected native submission');
        if ($why==='') {
            checkCap($batch['status']==='queued' && $batch['phase']==='tools','bounded automatic batch');
        } else {
            checkCap($batch['status']==='awaiting_confirmation' && $batch['task_limit_issue']===$why && !$batch['can_confirm']
                && $batch['confirmation_reason']==='budget_exceeded' && count(array_filter(array_column($batch['steps'],'editable')))===2,'lost adjustable batch '.$type);
            rejectCap(fn()=>Engine::confirm(1,1,$rid,$batch['approval_hash']),$why==='unbounded'?'无法确定':'超过本轮');
        }
    }
    echo "PASS automatic batch checks fixed total and metered items before queue admission\n";
    echo "PASS per-request budget, immutable approval, zero-spend entry, metered rejection, partial charges, replay and prior holds\n";
} finally {
    Db::rollback();
}
