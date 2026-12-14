<?php
declare(strict_types=1);
require __DIR__.'/AgentAcceptance.php';
function check(bool $ok,string $name):void {
    if (!$ok) throw new RuntimeException($name);
    echo "PASS $name\n";
}
$obs=['status'=>'success','reply'=>'yes','steps'=>[],'project'=>null,'events'=>['run.started','run.completed'],
    'plan'=>[],'artifacts'=>0,'tasks'=>[],'requests'=>1,'model_calls'=>1,'unsettled'=>0,'actual'=>[],'tool'=>'image','same_session'=>false];
$grade=fn($patch)=>AgentAcceptance::grade(['goal'=>'consult'],$patch+$obs);
check(!in_array(false,$grade([]),true),'clean consultation');
foreach (['plan'=>[1],'steps'=>[1],'artifacts'=>1,'project'=>[1]] as $key=>$bad)
    check(!$grade([$key=>$bad])['no_generation'],"consultation rejects $key");
check(!$grade(['tasks'=>[2,2]])['single_execution']&&!$grade(['requests'=>2])['single_run'],'reject duplicate tasks or request records');
$image=['tool_code'=>'aigc_image','task_id'=>3];
$video=['tool_code'=>'aigc_video','task_id'=>3];
$tasks=AgentAcceptance::mediaTasks([['task_id'=>0],$image,$video,$image]);
check(count($tasks)===3&&$tasks[0]===$tasks[2]&&$tasks[0]!==$tasks[1],'distinguish tool identities, preserve repeated steps and exclude unsubmitted proposals');
try { AgentAcceptance::mediaTasks([['tool_code'=>'unknown','task_id'=>3]]); throw new RuntimeException('unmapped task accepted'); }
catch (InvalidArgumentException) { check(true,'unknown paid task type cannot silently disappear'); }
check(!$grade(['events'=>['run.started']])['progress_trace'],'reject incomplete trace');
check(!$grade(['model_calls'=>0])['metered'],'unmetered sample is not proof');
$done=['stage'=>'done','time'=>130,'revision'=>2,'pages'=>2];
$first=AgentAcceptance::firstDelivery([$done,['time'=>920,'revision'=>3]+$done],100);
check($first['seconds']===30&&$first['revision']===2&&count($first['timeline'])===1,'ignore late measurements and subsequent edits');
check(AgentAcceptance::firstDelivery([['stage'=>'compose']+$done],100)===null,'unfinished projects have no delivery time');
$edited=['state'=>'done','slides'=>2,'missing'=>false,'original_missing'=>true];
$checks=AgentAcceptance::grade(['goal'=>'slides','delivery'=>true],['project'=>$edited]+$obs);
check(!$checks['first_draft']&&$checks['complete_data'],'editing a project does not clear first-draft failures');
$decline=['goal'=>'decline','contains'=>['unsupported'],'preflight'=>true];
$guard=['events'=>['run.started','plan.unsupported','run.completed'],'model_calls'=>0,'reply'=>'unsupported']+$obs;
check(!in_array(false,AgentAcceptance::grade($decline,$guard),true),'only a recorded preflight can pass without a model receipt');
check(!AgentAcceptance::grade($decline,['model_calls'=>1]+$guard)['unbilled_rejection'],'preflight rejects a billed attempt');
check(!AgentAcceptance::grade($decline,['events'=>$obs['events']]+$guard)['unbilled_rejection'],'no preflight without native rejection');
check(!AgentAcceptance::grade(['goal'=>'image','prompt_contains'=>['30%']],['reply'=>'30%']+$obs)['brief_0'],'reply alone cannot prove grounded media parameters');
check(!AgentAcceptance::grade(['goal'=>'read','from'=>'original'],$obs)['same_session'],'session continuity');
check(!AgentAcceptance::grade(['goal'=>'slides','params'=>['pages'=>2]],['actual'=>['pages'=>3]]+$obs)['param_pages'],'reject wrong page count');
$case=['scenario'=>1,'clear'=>true,'model_calls'=>1,'points'=>0.1,'checks'=>['proposal'=>true]];
check(AgentAcceptance::summary(array_fill(0,30,$case))['direct']['meets_target']===null,'repeat runs cannot inflate coverage');
$many=[];foreach(range(1,20) as $i)$many[]=['scenario'=>$i]+$case;
$many[0]['checks']['proposal']=false;
check(AgentAcceptance::summary($many)['direct']['meets_target']===true,'19 of 20 meets 95 percent');
$many[]=['scenario'=>2,'checks'=>['proposal'=>false]]+$case;
check(AgentAcceptance::summary($many)['direct']['meets_target']===false,'a failing rerun is not hidden');
$pilot=json_decode(file_get_contents(__DIR__.'/acceptance-pilot.json'),true,16,JSON_THROW_ON_ERROR);
$ids=array_combine(array_keys($pilot),range(1,count($pilot)));
$cases=AgentAcceptance::pilot($ids);
check(count(array_filter($cases,static fn($c)=>!empty($c['clear'])))===20,'fixed pilot includes 20 clear briefs');
check(str_contains($cases['amend']['expected_input'],$pilot['amend']['adjustment']),'pilot verifies the actual correction');
foreach ([array_slice($ids,1,null,true),$ids+['unplanned'=>90]] as $bad) {
    try { AgentAcceptance::pilot($bad); throw new RuntimeException('unexpected pilot'); }
    catch (InvalidArgumentException) { check(true,'reject incomplete or substituted suite'); }
}
check(!$grade(['events'=>['run.completed','run.started']])['progress_trace'],'reject reversed progress');
check(!isset($grade([])['single_execution']),'no submission is not evidence of idempotent execution');
check(!$grade(['bill_keys'=>['abc','abc'],'model_calls'=>2])['distinct_receipts'],'duplicate billing key fails');
check(!$grade(['bill_keys'=>['']])['distinct_receipts'],'missing billing key fails');
check(!AgentAcceptance::grade(['goal'=>'slides','delivery'=>true],['projects'=>2]+$obs)['single_project'],'duplicate book fails');
check(!AgentAcceptance::grade(['goal'=>'answer','expected_input'=>'new'],['input'=>'old']+$obs)['input_match'],'different input fails');
check(!AgentAcceptance::grade(['goal'=>'answer','adjust'=>true],['guided'=>true,'events'=>['guide.applied','guide.requested']]+$obs)['applied'],'unexpected order cannot prove a correction');
