<?php
declare(strict_types=1);

use app\common\service\agent\{AgentPilot,DecisionStream,TaskPlanner,TurnDecision,TurnInput,TurnPolicy};
use app\common\service\app\aigc_llm\agent\{AgentDecisionFunctions,AgentDialogueDecision,AgentMediaOptions};

require dirname(__DIR__,2).'/vendor/autoload.php';

// Standalone contract test: own a request-local catalogue cache without
// booting ThinkPHP, opening a database or resolving a real model.
if (!function_exists('request')) {
    function request(): object {
        static $request;
        return $request??=(object)['marketCatalogReadScope'=>null];
    }
}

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
AgentPilot::configureDecision($versioned,['protocol'=>'openai_responses'],['decision_version'=>14]+$flags);
$check($versioned['_decision_version']===14,'preview rollout');
AgentPilot::configureDecision($versioned,['protocol'=>'openai_responses'],['decision_version'=>15]+$flags);
$check($versioned['_decision_version']===15,'selection explanation rollout');
AgentPilot::configureDecision($versioned,['protocol'=>'openai_responses'],['decision_version'=>16]+$flags);
$check($versioned['_decision_version']===16,'model capability and proposal rollout');
$scope=['_turn'=>['id'=>'slides','output'=>'presentation'],'_ppt_client'=>true,'mode'=>'auto']+$versioned;
$help=['preferences'=>$scope,'content'=>'你能生图吗？','attachments'=>[]];
$read=AgentDialogueDecision::create($help,$scope,'',false,true);
$check($read->menu->policy->readOnly&&$read->functions->schemas()===[],'capability answer has no action grants');
$reply=str_repeat("参数选项会因模型而异。\n",24).'这是用户指定的结尾。';
$check($read->functions->decode($read->menu,['content'=>$reply])===['action'=>'reply','text'=>$reply],'unmodified model answer');
$refuse(fn()=>$read->functions->decode($read->menu,['finish_reason'=>'tool_calls','tool_calls'=>[['id'=>'bad','function'=>['name'=>'prepare_presentation','arguments'=>'{}']]]]));
$refuse(fn()=>$read->menu->decode('{"action":"reply","text":"撤销","withdraw":"你能生图吗？"}'));
$jsonScope=$scope;
unset($jsonScope['_decision_channel']);
$jsonRead=AgentDialogueDecision::create(['preferences'=>$jsonScope]+$help,$jsonScope,'',false,true);
$check($jsonRead->functions===null&&$jsonRead->menu->decode(json_encode(['action'=>'reply','text'=>$reply]))['text']===$reply,'JSON full text');
$refuse(fn()=>$jsonRead->menu->decode('{"action":"handoff","target":"specialist"}'));
$schema=['description'=>'预览','type'=>'object','properties'=>['title'=>['type'=>'string'],'pages'=>['type'=>'integer']],
    'required'=>['title','pages'],'additionalProperties'=>false];
$proposal=new TurnDecision([],policy:$policy,proposals:['presentation'=>$schema]);
$propose=AgentDecisionFunctions::forTurn($proposal,false,false);
$values=['title'=>'培训','pages'=>4];
$nativeChoice=$propose->decode($proposal,['finish_reason'=>'tool_calls','tool_calls'=>[['id'=>'demo','function'=>['name'=>'prepare_presentation','arguments'=>json_encode($values)]]]]);
$command=['action'=>'proposal','tool'=>'presentation'];
$check($nativeChoice===$proposal->decode(json_encode($command+$values))&&$nativeChoice===$command+['parameters'=>$values],'same unsubmitted proposal across protocols');
$refuse(fn()=>$proposal->accept((object)($command+$values+['authorization'=>$latest])));
$refuse(fn()=>$proposal->accept((object)(['pages'=>'4']+$command+$values)));
$refuse(fn()=>$proposal->accept((object)(['tool'=>'unknown']+$command+$values)));
$refuse(fn()=>(new TurnDecision([],policy:$only,proposals:['presentation'=>$schema]))->accept((object)($command+$values)));
$check(!str_contains(AgentDecisionFunctions::delegation(new TurnDecision([],['history'])),'specialist'),'no absent specialist');
$check(!str_contains(AgentDecisionFunctions::delegation(new TurnDecision([],['specialist'],proposals:['presentation'=>$schema])),'history'),'no absent reader');
foreach ([$propose,null] as $transport) {
    $progress=[];
    $flow=new DecisionStream($proposal,$transport,static function(){throw new RuntimeException('exposed proposal arguments');},
        static function(string $kind)use(&$progress){$progress[]=$kind;});
    if ($transport) {
        $flow->observeTool('prepare_presentation');
        $flow->observeTool('prepare_presentation');
    } else {
        foreach (['{"action":"pro','posal",','"approach":"not user text'] as $chunk) $flow('delta',['delta'=>$chunk]);
    }
    $check($progress===['proposal'],'exactly one proposal status, no submission or raw text');
}
$body='明确第一天的联络人、要交的材料，以及第一周的练习安排。';
$history=['recent'=>[['role'=>'user','content'=>'入职培训'],['role'=>'assistant','content'=>$body],
    ['role'=>'user','content'=>'重新做一份']],'continuity'=>['pending'=>[['title'=>'第一稿','approach'=>$body,'pages'=>4]]]];
foreach ([true,false] as $recent) {
    if (!$recent) $history['recent']=array_slice($history['recent'],-1);
    $wire=implode("\n",array_column(AgentDialogueDecision::messages($history),'content'));
    $check(substr_count($wire,$body)===1&&str_contains($wire,'第一稿')&&str_contains($wire,'"pages":4'),'carry one full proposal and its facts');
}
$manual=new TurnPolicy($input,false,false,false);
$paired=new TurnDecision($offers,followups:['aigc_image'],document:true,continuity:true,policy:$manual,pairedPreview:true);
$functions=AgentDecisionFunctions::forTurn($paired,false,false,true);
$save=static fn(array $args)=>$functions->decode($paired,['finish_reason'=>'tool_calls','tool_calls'=>[['id'=>'test','function'=>[
    'name'=>'save_document','arguments'=>json_encode(['title'=>'通知','text'=>'明天集合。']+$args)]]]]);
$preview=['title'=>'海报','summary'=>'海报用一只橙色小船。','aigc_image'=>['prompt'=>'橙色纸船']];
$combined=$save(['preview'=>$preview]);
$check($combined['then']===[['tool_code'=>'aigc_image','title'=>'海报','instruction'=>$preview['summary']]]
    &&$combined['preview']['action']==='draft','executable fields leaked to plan');
$verified=$functions->review($paired,$combined['preview']);
$check($verified===$combined['preview']&&!isset($save([])['preview']),'preview changed');
$padded=$save(['preview'=>['title'=>' 海报 ','summary'=>" \n".$preview['summary']."\n"]+$preview]);
$check($padded['preview']===$verified && $padded['then']===$combined['then'],'preview and receipt normalization differ');
$one=['state'=>'continuing','first'=>'document','active'=>$combined['then'][0],'original'=>$combined['then'],'input_ids'=>[17]];
$check(TaskPlanner::soleContinuation($one,'document'),'lost sole document follow-up');
foreach ([['pending'=>$combined['then']],['completed'=>$combined['then']],['spec_from'=>2],['revision_from'=>2],
          ['input_ids'=>[]],['input_ids'=>[17,18]],['first'=>'aigc_video'],['original'=>[]]] as $other) {
    $check(!TaskPlanner::soleContinuation($other+$one,'document'),'wrong turn determining settings');
}
$utterances=['给我做两张，画幅 9:16，分辨率 1k。','数量改为一张，画幅 16:9。','用蓝色。'];
$edited=TurnInput::fromEvents(implode("\n",$utterances),['initial'=>$utterances[0],
    'items'=>[['stage'=>1,'id'=>10,'text'=>$utterances[1]],['stage'=>1,'id'=>11,'text'=>$utterances[2]]]],"\n");
$channel=['code'=>'aigc_image'];
$limits=['properties'=>['ratio'=>['enum'=>['1:1','16:9']],'quantity'=>['enum'=>[1]],'quality'=>['enum'=>['1k']]]];
$effective=AgentMediaOptions::fixed($channel,$limits,$edited);
ksort($effective);
$check($effective===['quality'=>'1k','quantity'=>1,'ratio'=>'16:9'],'a superseded constraint survived');
$refuse(fn()=>AgentMediaOptions::fixed(['generation_preferences'=>['ratio'=>'1:1']]+$channel,$limits,$edited));
$refuse(fn()=>AgentMediaOptions::reconcile($effective,['quantity'=>2]));
$modelOnly=['models'=>['image'=>'demo'],'generation'=>['mode'=>'custom','image'=>[],'video'=>[]]];
$unlocked=\app\common\service\app\aigc_llm\agent\AgentComposerSettings::parameters($modelOnly,'aigc_image');
$check($unlocked===[],'choosing a model pinned a format');
$portrait=['properties'=>['ratio'=>['enum'=>['16:9','9:16']],'quality'=>['enum'=>['2k']]]];
foreach (['改成 9：16 竖版，2K','画幅换成 9:16，2K','改成 9:16，2K','做一张 9:16 的竖图，2K'] as $request) {
    $specs=AgentMediaOptions::fixed(['generation_preferences'=>$unlocked]+$channel,$portrait,$request);
    $check(($specs['ratio']??null)==='9:16'&&($specs['quality']??null)==='2k','format edit lost');
}
foreach (['改成 9:30','开会时间改成 9:30','不要改成 9:16 竖版','文案写 9:16 开场','参考图 9:16 竖版','画幅 9:16 或者 16:9','改成 9:16:00'] as $ambiguous) {
    $check(!isset(AgentMediaOptions::fixed($channel,$portrait,$ambiguous)['ratio']),'ambiguous format pinned');
}
$check(AgentMediaOptions::matchesRequest('aigc_video','竖屏 9:16，1080P，5秒',['ratio'=>'9:16','resolution'=>'1080p','duration'=>5])
    && !AgentMediaOptions::matchesRequest('aigc_video','竖屏 9:16，1080P，5秒',['ratio'=>'16:9','resolution'=>'1080p','duration'=>5]),'ignored video ratio');
$video=['aigc_video'=>['label'=>'视频','fields'=>['prompt'=>'string','ratio'=>['16:9','9:16'],'duration'=>[1,2,3]],
    'selected'=>['ratio'=>'16:9'],'required'=>['ratio','prompt']]];
$oldVideo=new TurnDecision($video);
$newVideo=new TurnDecision($video,explainSelections:true);
$projection=$newVideo->modelMenu()['drafts']->aigc_video;
$check(!isset($oldVideo->modelMenu()['drafts']->aigc_video['selected_options'])
    && $projection['selected_options']===['ratio'=>['16:9','9:16']] && $projection['selected']===['ratio'=>'16:9']
    && !isset($projection['fields']['ratio']) && $projection['required']===['prompt'],'choice became a write permission');
$tools=AgentDecisionFunctions::forTurn($newVideo,false,false)->schemas();
$draft=array_column(array_column($tools,'function'),null,'name')['draft_aigc_video'];
$check(str_contains($draft['description'],'16:9')&&str_contains($draft['description'],'9:16')
    && !isset($draft['parameters']['properties']->parameters['properties']->ratio),'missing read-only choices or writable fixed setting');
$pinned=['generation_preferences'=>['ratio'=>'16:9'],'code'=>'aigc_video'];
$format=['properties'=>['ratio'=>['enum'=>['16:9','9:16']],'duration'=>['enum'=>[1,2,3]]]];
try {
    AgentMediaOptions::fixed($pinned,$format,'1 秒，画幅 9:16。');
    throw new RuntimeException('silently replaced a selected format');
} catch (InvalidArgumentException $e) {
    $check(str_contains($e->getMessage(),'9:16') && str_contains($e->getMessage(),'16:9')
        && str_contains($e->getMessage(),'继续') && !str_contains($e->getMessage(),'不支持'),'wrong remedy for a preference');
}
try {
    AgentMediaOptions::fixed($pinned,$format,'画幅 4:3。');
    throw new RuntimeException('allowed an unsupported format');
} catch (InvalidArgumentException $e) {
    $check(str_contains($e->getMessage(),'当前模型支持') && !str_contains($e->getMessage(),'当前选的'),'mistook a limit for a preference');
}
$pinned['generation_preferences']['ratio']='9:16';
$continued=AgentMediaOptions::fixed($pinned,$format,'1 秒，画幅 9:16。');
$check($continued['ratio']==='9:16' && $continued['duration']===1,'adjusting the selection lost duration');
foreach (['authorization'=>'立即生成','then'=>[],'goal'=>[],'replace'=>'覆盖','withdraw'=>'取消'] as $key=>$bad) {
    $refuse(fn()=>$functions->review($paired,$verified+[$key=>$bad]));
}
$refuse(fn()=>$functions->review($paired,['action'=>'create']+$verified));
$refuse(fn()=>$save(['preview'=>$preview,'then'=>$combined['then']]));
$refuse(fn()=>$save(['preview'=>$preview+['aigc_video'=>['prompt'=>'越界']]]));
$refuse(fn()=>$save(['preview'=>['aigc_image'=>['prompt'=>'橙色','file_id'=>'foreign']]+$preview]));
$refuse(fn()=>$save(['preview'=>['title'=>'空','summary'=>'无工具']]));
$refuse(fn()=>$menu->accept((object)['action'=>'document','title'=>'通知','text'=>'正文','preview'=>(object)$preview]));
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
