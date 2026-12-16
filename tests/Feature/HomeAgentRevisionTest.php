<?php
declare(strict_types=1);
use app\common\service\agent\{PlanRevision,RecoveryPoint,TaskPlanner,TaskRequirements,TurnDecision};
use app\common\service\app\aigc_llm\agent\{AgentTurn,CreativeDelivery};

require dirname(__DIR__,2).'/vendor/autoload.php';
require_once dirname(__DIR__).'/Support/ToolLedgerReplay.php';

function checkRevision(bool $ok,string $why): void
{
    if (!$ok) throw new RuntimeException($why);
}
function denyRevision(callable $fn): void
{
    try { $fn(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException('Invalid change was accepted');
}

$base="保存清单，再做海报\n\n补充要求\n";
$changes="换成视频\n\n补充要求\n只出方案";
$content=$base.$changes;
$poster=['tool_code'=>'image','title'=>'海报','instruction'=>'使用清单'];
$sound=['tool_code'=>'audio','title'=>'配乐','instruction'=>'使用上一步的主题'];
$state=['revision_from'=>strlen($base),'state'=>'continuing','completed'=>[$poster],
    'active'=>$poster,'input_ids'=>[7],'pending'=>[$poster],'artifact_floor'=>7,'step_floor'=>3];
$offers=array_fill_keys(['image','video','audio'],['fields'=>['prompt'=>'string']]);
$allowed=array_keys($offers);
$menu=new TurnDecision($offers,[],[],false,$allowed,false,true,'image');
$draft=['action'=>'draft','title'=>'预告片','tool'=>'video','prompt'=>'入口特写'];
$parse=static fn($input)=>$menu->decode(json_encode($input,JSON_THROW_ON_ERROR));
$choice=$parse($draft+['replace'=>'换成视频','then'=>[$sound]]);
$apply=static fn($data)=>PlanRevision::apply($state,$content,$data,$allowed);
$preserved=$parse($draft+['replace'=>'换成视频']);
checkRevision($apply($preserved)['pending']===[$poster],'unmentioned future work dropped');
$drop=$parse($draft+['replace'=>'换成视频','then'=>[]]);
checkRevision($apply($drop)['pending']===[],'withdrawn future work kept');
$next=$apply($choice);
checkRevision($next['active']['tool_code']==='video'&&$next['pending']===[$sound],'wrong replacement');
checkRevision(!isset($next['revision_from'])&&$next['input_ids']===[7]&&$next['completed']===$state['completed'],'receipt lost');
checkRevision(TaskPlanner::advance($next,[8])['active']===$sound,'wrong dependency');
checkRevision(TaskPlanner::advance($state,[])['input_ids']===[7],'paused stage lost prior receipt');
denyRevision(fn()=>$parse($draft));
denyRevision(fn()=>$parse(['action'=>'create','replace'=>'换成视频']+$draft));
denyRevision(fn()=>$parse(['tool'=>'image','then'=>[$sound]]+$draft));
denyRevision(fn()=>$apply(['replace'=>'保存清单']+$choice));
denyRevision(fn()=>$apply(['replace'=>'拼凑内容']+$choice));
denyRevision(fn()=>$apply(['then'=>[$sound,$sound]]+$choice));
denyRevision(fn()=>$apply(['tool'=>'unknown']+$choice));
denyRevision(fn()=>PlanRevision::apply($next,$content,$choice,$allowed));
denyRevision(fn()=>PlanRevision::apply(['input_ids'=>[]]+$state,$content,$choice,$allowed));
denyRevision(fn()=>(new TurnDecision($offers))->decode(json_encode($draft+['replace'=>'换成视频'])));
$stop=$parse(['action'=>'reply','text'=>'保留已交付的清单。','replace'=>'后面的都取消']);
$stopped=PlanRevision::apply($state,$base.'后面的都取消',$stop,$allowed);
checkRevision($stopped['active']===null&&!$stopped['pending']&&$stopped['input_ids']===[7],'stop lost or scheduled work');
checkRevision(TaskPlanner::advance($stopped,[22])===$stopped,'stop was restarted');
checkRevision(AgentTurn::activity('running','checkpoint.resumed')==='resuming','resume hidden');
checkRevision(AgentTurn::activity('success','checkpoint.resumed')==='','stale activity');

// Stable writes receive one bounded redelivery. IDs are still unique. A
// second repetition stops and distinct arrays must not alias one another.
$writes=0;
$tool=['limit'=>1,'read'=>false,'reusable'=>true,'invoke'=>static function($input)use(&$writes) {
    return ['result'=>['receipt'=>++$writes]];
}];
$a=['id'=>'a','name'=>'save','input'=>['data'=>['x'=>1,'y'=>[1,2]]]];
$b=['id'=>'b','input'=>['data'=>['y'=>[1,2],'x'=>1]]]+$a;
$execute=static function(array $batches,array $config) {
    $observed=[];
    $batches[]=['calls'=>[],'text'=>'done'];
    replayToolBatches(['save'=>$config],$batches,
        static function($results)use(&$observed){$observed+=$results;},static fn()=>null);
    return $observed;
};
foreach ([[['calls'=>[$a,$b]]],[['calls'=>[$a]],['calls'=>[$b]]]] as $batches) {
    $writes=0;
    $receipts=$execute($batches,$tool);
    checkRevision($writes===1&&$receipts['a']===$receipts['b'],'duplicate write');
}
denyRevision(fn()=>$execute([['calls'=>[$a,$b]],['calls'=>[['id'=>'c']+$a]]],$tool));
denyRevision(fn()=>$execute([['calls'=>[$a,$b]]],['reusable'=>false]+$tool));
denyRevision(fn()=>$execute([['calls'=>[$a,['input'=>['data'=>['x'=>1,'y'=>[2,1]]]]+$b]]],$tool));
denyRevision(fn()=>$execute([['calls'=>[$a,$a]]],$tool));
$run=['tenant_id'=>1,'user_id'=>2,'session_id'=>3,'message_id'=>4,'id'=>5,'status'=>'running',
    'lease_token'=>'test-lease','phase'=>'chat','content'=>$content,'attachments'=>'[]',
    'preferences'=>json_encode(['_sequence'=>$next])];
$point=RecoveryPoint::make($run,'choice',[]);
checkRevision(RecoveryPoint::eligible($run,$point,[]),'valid recovery lost');
foreach ([['pending'=>[]],['input_ids'=>[22]]] as $change) {
    $changed=['preferences'=>json_encode(['_sequence'=>$change+$next])]+$run;
    checkRevision(!RecoveryPoint::eligible($changed,$point,[]),'changed plan resumed');
}
$wire=['_decision_channel'=>'native','_decision_version'=>6];
$run['preferences']=json_encode($wire);
$point=RecoveryPoint::make($run,'response',[]);
checkRevision(RecoveryPoint::eligible($run,$point,[]),'native recovery lost');
unset($wire['_decision_version']);
$run['preferences']=json_encode($wire);
checkRevision(!RecoveryPoint::eligible($run,$point,[]),'native schema changed during recovery');
$brief='请做一张开业海报，再制作一条宣传视频，最后做一份 4 页招商 PPT。';
$queue=[
    ['tool_code'=>'aigc_video','title'=>'视频','instruction'=>'用首张海报','requires'=>[1]],
    ['tool_code'=>'presentation','title'=>'招商 PPT','instruction'=>'用第一步成果','requires'=>[1]],
];
$base=['first'=>'aigc_image','state'=>'planned','active'=>null,'completed'=>[],'pending'=>$queue,'original'=>$queue,
    'scope'=>'old','receipts'=>[],'extended'=>true,'revision_from'=>strlen($brief)];
$tail=TaskPlanner::advance($base,[71])+['revision_from'=>strlen($brief)];
$plan=['_task_mode'=>'pilot','_decision_version'=>18,'_sequence'=>$tail];
CreativeDelivery::capture($plan,$brief);
$ids=array_column($plan['_deliverables'],'target_id');
checkRevision(count(array_unique($ids))===3,'outputs need stable identities');
foreach (['把视频色调改成暖色，其他安排不变。','不要取消视频，片尾多停留一秒。','字幕改成“取消视频”。',
    '取消视频，保留视频和 PPT。','保留宣传片，取消视频。','是否取消视频？','如果时间不够，取消视频。','不要取消后续','“取消后面所有未完成的步骤”'] as $edit) {
    $copy=$plan;
    CreativeDelivery::amend($copy,$brief,$edit);
    checkRevision($copy===$plan,'unrelated goal removed: '.$edit);
    foreach ([$edit,'取消视频','暖色'] as $quote) {
        denyRevision(fn()=>PlanRevision::apply($tail,$brief.$edit,['action'=>'reply','replace'=>$quote],[]));
    }
}
$edit='把视频色调改成暖色，其他安排不变。';
foreach (['aigc_video','aigc_image'] as $tool) {
    $choice=['action'=>'draft','tool'=>$tool,'title'=>'改色','replace'=>'暖色'];
    denyRevision(fn()=>PlanRevision::apply($tail,$brief.$edit,$choice+['then'=>[]],[$tool]));
}
$switch='第二步换成 Word 通知';
$messages=['第二步换成 Word 通知，改到周六','改到周日西门，第三步照旧'];
$history=['initial'=>$brief,'items'=>[['id'=>1,'stage'=>2,'text'=>$messages[0]],['id'=>2,'stage'=>2,'text'=>$messages[1]]]];
$source=$brief."\n".implode("\n",$messages);
$input=\app\common\service\agent\TurnInput::fromEvents($source,$history,"\n");
$choice=['action'=>'document','title'=>'通知','replace'=>$switch];
$revised=PlanRevision::apply($tail,$source,$choice,['document'],$input);
$copy=['_guide_version'=>1]+$plan;
CreativeDelivery::revise($copy,$tail,$revised);
checkRevision(array_column($copy['_deliverables'],'kind')===['poster','document','slides']
    && $copy['_deliverables'][2]['target_id']===$ids[2],'replacement lost its target or rewrote the next one');
denyRevision(fn()=>PlanRevision::apply($tail,$brief.'不要'.$switch,$choice,['document']));
foreach (['第三步换成 Word 通知','把第三步换成 Word 通知','把幻灯片改成 Word 通知','把视频色调改成 Word 通知'] as $wrong) {
    denyRevision(fn()=>PlanRevision::apply($tail,$brief.$wrong,['replace'=>$wrong]+$choice,['document']));
}
foreach (['剩下的先全部取消，保留 PPT。','海报不用做了，后面的也停。','取消后续，保留视频。'] as $wrong) {
    denyRevision(fn()=>PlanRevision::apply($tail,$brief.$wrong,['action'=>'reply','replace'=>$wrong],[]));
}
$swap='把视频换成 Word 通知';
checkRevision(PlanRevision::apply($tail,$brief.$swap,['replace'=>$swap]+$choice,['document'])['active']['tool_code']==='document','named swap lost');
$edit='取消视频，保留最后的招商 PPT。';
$copy=$plan;
CreativeDelivery::amend($copy,$brief,$edit);
checkRevision(array_column($copy['_deliverables'],'target_id')===[$ids[0],$ids[2]],'wrong target retired');
$kept=$copy['_sequence'];
checkRevision($kept['state']==='continuing' && $kept['active']===$queue[1] && $kept['input_ids']===[71]
    && $kept['receipts']===[1=>[71]] && !isset($kept['scope'],$kept['revision_from']),'wrong independent stage or authority');
foreach ([[2],[1,2],null] as $needs) {
    $copy=$plan;
    if ($needs===null) unset($copy['_sequence']['pending'][0]['requires']);
    else $copy['_sequence']['pending'][0]['requires']=$needs;
    CreativeDelivery::amend($copy,$brief,$edit);
    $wait=$copy['_sequence'];
    checkRevision($wait['state']==='needs_input' && $wait['input_ids']===[] && TaskPlanner::progress($wait)['completed']===1
        && TaskPlanner::advance($wait,[19])===$wait && !TaskPlanner::openWork($wait,'success'),'missing source replaced');
}
$copy=$plan;
CreativeDelivery::amend($copy,$brief,'取消后面所有未完成的步骤。');
checkRevision($copy['_sequence']['state']==='stopped' && array_column($copy['_deliverables'],'target_id')===[$ids[0]],'explicit stop');
$frozen=$plan+['_creative_project'=>['id'=>'p','version'=>3,'brand_version'=>1],
    '_project_inputs'=>[['id'=>913,'file_id'=>'owned','preview_url'=>'temporary']],
    '_ppt_options'=>['pages'=>4,'project_work_ids'=>[913]],'_plan_revision'=>1,
    '_creative_skill'=>['id'=>'launch','version'=>'stable','guide'=>'guide'],
    '_task_limit'=>10,'models'=>['text'=>'first'],'_guide_version'=>1];
$hash=TaskRequirements::seal($frozen,'quote');
$run['preferences']=json_encode($frozen);
$point=RecoveryPoint::make($run,'choice',[]);
checkRevision(RecoveryPoint::eligible($run,$point,[]),'frozen recovery lost');
foreach (['_creative_project'=>['id'=>'p','version'=>4], '_project_inputs'=>[['id'=>914,'file_id'=>'other']],
    '_image_input'=>['file_id'=>'other'],'_creative_skill'=>['id'=>'launch','version'=>'later','guide'=>'new'],
    '_ppt_options'=>['pages'=>5,'project_work_ids'=>[913]],'_deliverables'=>[],'_requires_receipt'=>false,
    '_plan_revision'=>2,'_guide_version'=>2,'_task_limit'=>11,'_sequence'=>['active'=>null]+$tail,
    'models'=>['text'=>'other'],'generation'=>['quantity'=>3]] as $key=>$value) {
    $updated=[$key=>$value]+$frozen;
    $moved=['preferences'=>json_encode($updated)]+$run;
    checkRevision(!RecoveryPoint::eligible($moved,$point,[]),'recovered changed '.$key);
    denyRevision(fn()=>TaskRequirements::assertApproved($updated));
    checkRevision(TaskRequirements::seal($updated,'quote')!==$hash,'reused confirmation '.$key);
}
$progress=$frozen;
$progress['_reply_version']=17;
$progress['_project_inputs'][0]['preview_url']='renewed';
$progress['_creative_review']=['checked'=>['visual']];
TaskRequirements::assertApproved($progress);
checkRevision(RecoveryPoint::eligible(['preferences'=>json_encode($progress)]+$run,$point,[]),'delivery progress blocked recovery');
checkRevision(!RecoveryPoint::eligible(['lease_token'=>'new']+$run,$point,[]),'different worker could claim old authority');
checkRevision(!RecoveryPoint::eligible($run,$point,['reserved'=>1]) && !RecoveryPoint::eligible($run,$point,['pending'=>1]),'unresolved fee replayed');
$legacy=['_decision_version'=>18,'_task_mode'=>'pilot'];
checkRevision(TaskRequirements::seal($legacy,'old')==='old','legacy approval changed');
checkRevision(!TaskRequirements::journal($legacy),'legacy journal changed');
$record=$plan;
$record['_deliverables'][0]['file_id']='private';
$initial=TaskRequirements::journal($record)['requirements'];
$record['_guide_version']=1;
CreativeDelivery::amend($record,$brief,'取消视频，保留最后的招商 PPT。');
$after=TaskRequirements::journal($record)['requirements'];
checkRevision(array_column($initial['items'],'target_id')===$ids && !str_contains(json_encode($initial),'private')
    && array_column($after['items'],'target_id')===[$ids[0],$ids[2]] && $after['revision']===1,'incomplete change record');
$record['_deliverables'][]=['kind'=>'video','tool'=>'aigc_video','count'=>1];
$record['_deliverables'][0]['target_id']='r1-3';
TaskRequirements::identify($record);
checkRevision(count(array_unique(array_column($record['_deliverables'],'target_id')))===3,'duplicate carried target identity');
(require dirname(__DIR__).'/Support/HomeAgentRemovalGraphs.php')();
echo "Agent revision and tool receipt checks passed\n";
