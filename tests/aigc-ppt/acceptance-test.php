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

$strict=['schema'=>2,'clear'=>true,'tool'=>'slides','goal'=>'slides','subjects'=>['培训'],'expected_input'=>'培训手册',
    'params'=>['images'=>0,'pages'=>2],'delivery'=>true,'auto_review'=>true,'reference'=>['id'=>7,'revision'=>2],
    'changed_copy'=>'行动','export'=>true,'submissions'=>1,'visible_events'=>['run.started','compose','done']];
$valid=['plan'=>['title'=>'培训手册','images'=>0,'pages'=>2,'key'=>'test'],'input'=>'培训手册','reply'=>'将按入职流程组织内容。',
    'actual'=>['images'=>0,'pages'=>2],'tool'=>'slides','projects'=>1,'events'=>['run.started','compose','done','run.completed'],
    'project'=>['images'=>0,'revision'=>3,'quality_revision'=>3,'state'=>'done','slides'=>2,'missing'=>false,'original_missing'=>false,
        'timeline'=>[['stage'=>'compose'],['stage'=>'done']],'reviewed'=>2,'review_pages'=>[1,2],'deferred'=>0,'review_interrupted'=>false],
    'evidence'=>['reference'=>['id'=>7,'revision'=>2],'changed_copy'=>'下一步行动','export'=>['revision'=>3,'reopened'=>true,'editable'=>true],
        'submissions'=>['action-1'],'visible_events'=>['run.started','compose','done']]]+$obs;
foreach ([
    'subject_match'=>['plan'=>['title'=>'旅行']],
    'no_reask'=>['reply'=>'请问需要几页？'],
    'visible_events'=>['evidence'=>['visible_events'=>['run.started','done']]],
    'executed_images'=>['project'=>['images'=>1]],
    'reference'=>['evidence'=>['reference'=>['revision'=>1]]],
    'changed_copy'=>['evidence'=>['changed_copy'=>'旧稿']],
    'first_clean'=>['project'=>['original_missing'=>true]],
    'export'=>['evidence'=>['export'=>['reopened'=>false]]],
    'submissions'=>['evidence'=>['submissions'=>['action-1','action-1']],'bill_keys'=>['bill-1','bill-2'],'model_calls'=>2],
    'visual_coverage'=>['project'=>['reviewed'=>0]]
] as $key=>$bad) {
    check(!in_array(false,AgentAcceptance::grade($strict,$valid),true),"control $key");
    check(AgentAcceptance::grade($strict,array_replace_recursive($valid,$bad))[$key]===false,"reject $key");
}
$both=[];
foreach (['auto','slides'] as $tool) foreach (range(1,20) as $id) {
    $both[]=['scenario'=>$id,'clear'=>true,'tool'=>$tool,'checks'=>AgentAcceptance::grade(['tool'=>$tool]+$strict,['tool'=>$tool]+$valid)];
}
$both[0]['checks']['param_pages']=false;
$both[1]['checks']['subject_match']=false;
$results=AgentEvidence::report($both);
check(!$results['auto']['gate']&&$results['selected']['gate'],'do not pool automatic and explicitly selected samples');
check(AgentEvidence::report([])['auto']['gate']===null,'no observations cannot pass');

check(!AgentAcceptance::grade($strict,array_replace_recursive($valid,['plan'=>['pages'=>3]]))['proposed_pages'],'a corrected project does not repair an earlier page mismatch');
check(!AgentAcceptance::grade($strict,array_replace_recursive($valid,['project'=>['review_pages'=>[1,1]]]))['visual_coverage'],'review aggregate is not proof of distinct pages');
check(!AgentAcceptance::grade(['delivery'=>false]+$strict,$valid)['plan_only'],'a paid child must fail a proposal-only case');
$snapshot=['verify_snapshot'=>true]+$strict;
$proof=['delivery_state'=>'delivered','verified_revision'=>3,'unfinished_pages'=>[]];
foreach (['missing'=>[], 'pass'=>$proof,'draft'=>['delivery_state'=>'attention']+$proof,'revision'=>['verified_revision'=>2]+$proof,
          'unclear'=>['unfinished_pages'=>[2]]+$proof] as $label=>$example) {
    $observation=$valid;
    $observation['project']+=$example;
    check(AgentAcceptance::grade($snapshot,$observation)['verified_snapshot']===($label==='pass'),"project snapshot $label");
}
foreach ([''=>'empty','第1页写活动，每页'=>'truncated','先介绍场地和路线，再交代行程。'=>'pass'] as $summary=>$label) {
    $observation=$valid;
    $observation['plan']['approach']=$summary;
    check(AgentAcceptance::grade(['require_summary'=>true]+$strict,$observation)['summary']===($label==='pass'),"request summary $label");
}
$labelled=AgentEvidence::report([['expected_tool'=>'auto','tool'=>'slides','clear'=>true,'scenario'=>1,'checks'=>['route'=>false]]]);
check($labelled['auto']['total']===1&&$labelled['selected']['total']===0,'a routing mistake stays in its intended cohort');

$trials=$owners=[];
foreach (range(1,20) as $i) foreach (['auto','slides'] as $arm) {
    $row=$i.'_'.$arm;
    $trials[$row]=['clear'=>true,'scenario'=>$i,'expected_tool'=>$arm];
    $owners[$row]=count($owners)+1;
}
check(AgentEvidence::paired($trials,$owners)['comparable'],'20 frozen pairs with unique sessions');
$swap=$trials;$swap['1_slides']['scenario']=21;
check(!AgentEvidence::paired($swap,$owners)['comparable'],'unrelated arms cannot masquerade as a paired comparison');
check(!AgentEvidence::paired($trials,['2_auto'=>1]+$owners)['comparable'],'same-session carryover disqualifies paired evidence');
check(!AgentEvidence::paired($trials+['repeat'=>$trials['1_auto']],$owners+['repeat'=>100])['comparable'],'a retry belongs in a separate trial');

$officeSpec=$strict+['office_check'=>true];
$office=$valid;
$officePage=['text'=>5,'overlap'=>0,'outside'=>0];
$office['evidence']['export']+=['sha256'=>str_repeat('a',64),'audit'=>[
    'sha256'=>str_repeat('a',64),'pdf_sha256'=>str_repeat('b',64),'revision'=>3,
    'slides'=>2,'flags'=>[],'pages'=>[['page'=>1]+$officePage,['page'=>2]+$officePage]]];
check(AgentAcceptance::grade($officeSpec,$office)['office_check']===true,'office control');
check(AgentAcceptance::grade($officeSpec,$valid)['office_check']===false,'office result required');
foreach (['changed'=>['sha256'=>str_repeat('f',64)],'old'=>['revision'=>1],'missing'=>['pages'=>[1=>['page'=>1]]],
    'overlap'=>['pages'=>[1=>['overlap'=>1]]],'outside'=>['pages'=>[1=>['outside'=>3]]],
    'blank'=>['pages'=>[1=>['text'=>0]]],'flag'=>['flags'=>[2]]] as $problem=>$data) {
    $test=array_replace_recursive($office,['evidence'=>['export'=>['audit'=>$data]]]);
    check(AgentAcceptance::grade($officeSpec,$test)['office_check']===false,"reject office $problem");
}

$notice=['goal'=>'document','must_include'=>['周日','一楼'],'must_exclude'=>['名额有限','**']];
$observed=['reply'=>'周日一楼','document'=>'周日一楼报名。'];
check(!in_array(false,AgentEvidence::checks($notice,$observed),true),'inspect actual document facts');
check(!AgentEvidence::checks($notice,['document'=>'周日一楼报名，名额有限！']+$observed)['must_exclude_0'],'unsupported restrictions fail');
check(!AgentEvidence::checks($notice,['document'=>'一楼报名']+$observed)['must_include_0'],'document text is not inferred from reply');
check(!AgentEvidence::checks($notice,[])['must_exclude_0'],'absent document cannot pass a negative test');
check(!AgentEvidence::checks(['goal'=>'image','must_include'=>['居中']],['reply'=>'居中','actual'=>['prompt'=>'侧面']])['must_include_0'],'bound image brief takes precedence over reply');
