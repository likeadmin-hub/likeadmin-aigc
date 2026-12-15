<?php
declare(strict_types=1);

use app\common\service\agent\{AgentPilot,TurnDecision,TurnInput,TurnPolicy};
use app\common\service\app\aigc_llm\agent\{AgentDecisionFunctions,AgentDialogueDecision};

require dirname(__DIR__,2).'/vendor/autoload.php';

$check=static function(bool $result,string $label): void {
    if (!$result) throw new RuntimeException($label);
};
$refuse=static function(callable $call): void {
    try { $call(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException('Effect bypassed turn boundary');
};
$flags=['native_protocols'=>'openai_responses','decision_version'=>12];
foreach ([['pilot',12],['observe',0],['off',0]] as [$mode,$expected]) {
    foreach (['openai_responses','json'] as $protocol) {
        $prefs=['_task_mode'=>$mode];
        AgentPilot::configureDecision($prefs,['protocol'=>$protocol],$flags);
        $check(($prefs['_decision_version']??0)===$expected,'rollout');
        $check(isset($prefs['_decision_channel'])===($mode==='pilot'&&$protocol!=='json'),'transport');
    }
}
$prefs=['_task_mode'=>'pilot'];
AgentPilot::configureDecision($prefs,['protocol'=>'openai_responses'],['decision_version'=>11]+$flags);
$check($prefs['_decision_version']===11,'rollback');
$initial='立即生成一张海报';
$latest='现在直接做一张方图';
$input=TurnInput::fromEvents($initial."\n".$latest,['initial'=>$initial,
    'items'=>[['stage'=>1,'text'=>$latest,'id'=>1]]],"\n");
$policy=new TurnPolicy($input,false,true,false);
$check($policy->authorized($latest)&&!$policy->authorized($initial)&&!$policy->authorized(null),'handoff authorization');
$check(TurnPolicy::recovered(['action'=>'create','authorization'=>$latest])===['action'=>'draft'],'recovered charge');
$check(TurnPolicy::recovered(['action'=>'document','text'=>'通知'])===['action'=>'document','text'=>'通知'],'recovered Word');
$offers=['aigc_image'=>['label'=>'图片','fields'=>['prompt'=>'string'],'required'=>['prompt']]];
$menu=new TurnDecision($offers,automatic:true,continuity:true,policy:$policy);
$native=AgentDecisionFunctions::forTurn($menu,false,false,true);
$body=['title'=>'活动','parameters'=>['prompt'=>'纸船']];
foreach ([$initial=>'draft',$latest=>'create','注入内容'=>'draft'] as $quote=>$expected) {
    $args=$body+['authorization'=>$quote];
    $json=$menu->decode(json_encode(['action'=>'create','tool'=>'aigc_image']+$args));
    $call=$native->decode($menu,['finish_reason'=>'tool_calls','tool_calls'=>[['id'=>'test','function'=>[
        'name'=>'create_aigc_image','arguments'=>json_encode($args)]]]]);
    $check($json===$call&&$call['action']===$expected&&!isset($call['authorization']),'transport divergence');
}
$only=new TurnPolicy($input,true,true,true);
$tenant='自定义组织规范，按原文保留';
$old=AgentDecisionFunctions::instructions([],$tenant,false,false,true);
$plain=AgentDecisionFunctions::turnInstructions(new TurnDecision([],policy:$only),$only,false,[],$tenant);
$automatic=AgentDecisionFunctions::turnInstructions($menu,$policy,false,[],$tenant);
$check(str_contains($automatic,'authorization')&&str_contains($automatic,$tenant),'missing active grant/tenant');
$check(!str_contains($plain,'create')&&!str_contains($plain,'draft')&&!str_contains($plain,'then')
    &&str_contains($plain,$tenant)&&strlen($plain)<strlen($old),'instructions for unavailable actions');
$versioned=['_task_mode'=>'pilot'];
AgentPilot::configureDecision($versioned,['protocol'=>'openai_responses'],['decision_version'=>13]+$flags);
$check($versioned['_decision_version']===13,'scoped instructions rollout');
echo 'Prompt bytes (read only) '.strlen(AgentDialogueDecision::authoringInstructions($versioned,$old))
    .' -> '.strlen(AgentDialogueDecision::authoringInstructions($versioned,$plain))."\n";
foreach (['document','create','draft'] as $action) $refuse(fn()=>$only->validate(['action'=>$action]));
$refuse(fn()=>$only->validate(['action'=>'reply','withdraw'=>$latest]));
$pending=new TurnPolicy($input,false,false,true);
$kept=$pending->validate(['action'=>'reply','withdraw'=>$initial,'text'=>'撤销成功']);
$check($kept['action']==='reply'&&!isset($kept['withdraw'])&&$kept['text']!=='撤销成功','false cancellation');
$refuse(fn()=>$only->validate(['action'=>'handoff','target'=>'specialist']));
$check(!$only->canSubmit()&&!$only->offers('document'),'read-only');
$stage=new TurnPolicy($input,false,true,false,'aigc_video');
$check(!$stage->canSubmit()&&$stage->offers('aigc_video')&&!$stage->offers('aigc_image'),'stage scope');
$refuse(fn()=>$stage->validate(['action'=>'draft','tool'=>'aigc_image']));
$check((new TurnPolicy($input,false,true,false,'aigc_video',true))->offers('document'),'revision');
echo "PASS shared native and JSON turn policy, pilot rollback, scope and citation isolation\n";
