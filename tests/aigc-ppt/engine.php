<?php
declare(strict_types=1);

use app\common\service\agent\{AgentTask,TaskCharges};
use app\common\service\app\aigc_ppt\PresentationProgress;

$src=dirname(__DIR__,2).'/app/common/service/';
foreach (['agent/AgentTask','agent/TaskCharges','app/aigc_ppt/Projects','app/aigc_ppt/PptPlanner',
    'app/aigc_ppt/WorkPlan','app/aigc_ppt/PresentationProgress'] as $file) require_once $src.$file.'.php';
function expectTask(bool $good,string $why): void {
    if (!$good) throw new RuntimeException($why);
    echo "PASS $why\n";
}
$root=['id'=>7,'session_id'=>8,'status'=>'success'];
expectTask(AgentTask::snapshot($root)['state']==='answered','a reply does not imply a delivered artifact');
expectTask(AgentTask::snapshot($root,['state'=>'confirmation'])['state']==='confirmation','child needs confirmation');
$native=['id'=>9,'step'=>4,'state'=>'done'];
$book=['id'=>6,'revision'=>2,'page_count'=>2];
$ctx=['quality'=>['revision'=>2,'measured'=>true,'benchmark'=>['pages'=>2,'overflow'=>0,'reviewed'=>2]]];
$adapter=static fn($state,$patch=[])=>PresentationProgress::describe($book,['state'=>$state]+$native,
    array_replace_recursive($ctx,$patch),['auto_review'=>true,'pages'=>2],[['seq'=>4,'stage'=>$state,'time'=>10,'secret'=>'hidden']]);
foreach(['queued'=>'running','proof'=>'checking','await_plan'=>'waiting','paused'=>'paused','canceled'=>'canceled',
         'failed'=>'failed','done'=>'delivered','unexpected'=>'attention'] as $stage=>$result) {
    $s=AgentTask::snapshot($root,$adapter($stage));
    expectTask($s['state']===$result&&$s['seq']===4&&!isset($s['timeline'][0]['secret']),$stage.' observation');
}
foreach (['stale'=>['revision'=>1],'pending'=>['measured'=>false],'copy'=>['benchmark'=>['unfinished_copy'=>[2]]],
    'coverage'=>['benchmark'=>['reviewed'=>1]],'deferred'=>['benchmark'=>['deferred'=>1]],'missing_image'=>['benchmark'=>['missing_media'=>[1]]],
    'interrupted'=>['review_interrupted'=>true],'overflow'=>['benchmark'=>['overflow'=>1]]] as $name=>$patch) {
    expectTask(AgentTask::snapshot($root,$adapter('done',['quality'=>$patch]))['state']!=='delivered',$name.' prevents false success');
}
expectTask(AgentTask::snapshot($root,$adapter('canceled',['uncertain'=>true]))['state']==='reconcile','unknown receipt survives cancellation');
expectTask(AgentTask::snapshot(['status'=>'failed']+$root,$adapter('done'))['state']==='failed','failed parent not upgraded');
$key='stable-command-1000';
$a=AgentTask::command(7,$key,['a'=>1,'b'=>2]);
expectTask($a===AgentTask::command(7,$key,['b'=>2,'a'=>1]),'canonical command');
expectTask($a['key']!==AgentTask::command(8,$key,[])['key'],'command scoped to root');
expectTask($a['digest']!==AgentTask::command(7,$key,['a'=>1])['digest'],'reject changed payload');
expectTask(TaskCharges::remaining(['pending'=>0,'points'=>0.25],1)===0.75,'subtract original dialogue from creation budget');
foreach([['pending'=>1,'points'=>0],['pending'=>0,'points'=>1]] as $ledger) {
    try {TaskCharges::remaining($ledger,1);throw new RuntimeException('unexpected admission');}
    catch (InvalidArgumentException $e){expectTask(true,'unknown or exhausted budget blocked');}
}
// A non-PPT adapter can exercise the same lifecycle without a project or provider.
foreach(['running','failed','canceled','delivered'] as $stage) {
    $s=AgentTask::snapshot($root,['state'=>$stage,'artifact_id'=>12,'revision'=>5,'verified_revision'=>5]);
    expectTask($s['state']===$stage,'secondary adapter '.$stage);
}
