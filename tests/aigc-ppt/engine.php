<?php
declare(strict_types=1);

use app\common\service\agent\{AgentTask,TaskCharges};
use app\common\service\app\aigc_ppt\PresentationProgress;

$src=dirname(__DIR__,2).'/app/common/service/';
foreach (['agent/AgentTask','agent/TaskCharges','app/aigc_ppt/Projects','app/aigc_ppt/PptPlanner',
    'app/aigc_ppt/WorkPlan','app/aigc_ppt/StudioCheck','app/aigc_ppt/PresentationProgress'] as $file) require_once $src.$file.'.php';
function expectTask(bool $good,string $why): void {
    if (!$good) throw new RuntimeException($why);
    echo "PASS $why\n";
}
$root=['id'=>7,'session_id'=>8,'status'=>'success'];
expectTask(AgentTask::snapshot($root)['state']==='answered','a reply does not imply a delivered artifact');
expectTask(AgentTask::snapshot($root,['state'=>'confirmation'])['state']==='confirmation','child needs confirmation');
$native=['id'=>9,'step'=>4,'state'=>'done'];
$book=['id'=>6,'revision'=>2,'page_count'=>2];
$ctx=['audits'=>[['stage'=>'proof','pages'=>[1,2]]],'quality'=>['revision'=>2,'measured'=>true,'benchmark'=>['pages'=>2,'overflow'=>0,'reviewed'=>2]]];
$adapter=static fn($state,$patch=[])=>PresentationProgress::describe($book,['state'=>$state]+$native,
    array_replace_recursive($ctx,$patch),['auto_review'=>true,'pages'=>2],[['seq'=>4,'stage'=>$state,'time'=>10,'secret'=>'hidden']]);
$coverage=['quality'=>['slides'=>['a','b'],'benchmark'=>['reviewed'=>1]]];
expectTask($adapter('done',$coverage)['quality']['review_pending'],'an incomplete visual review also triggers one local layout check');
$coverage['quality']['layout_reviewed']=true;
expectTask(!$adapter('done',$coverage)['quality']['review_pending']&&$adapter('done',$coverage)['state']==='attention',
    'completing local checks does not invent a missing visual review or restart it');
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

use app\common\service\app\aigc_ppt\ArtDirection;
foreach (['ArtDirection','Deck','EvidenceMath','ConversionEvidence','CreativeDirection'] as $class) require_once $src.'app/aigc_ppt/'.$class.'.php';
$facts='周五19点在二楼阅览室，限30人。';
foreach (['周五 19:00','19：00','19点整','19时'] as $time) expectTask(ArtDirection::supported($time,$facts),'equivalent clock '.$time);
foreach (['19:30','19点半','19:00 赚取99元','19:00 00人','19:30 30人'] as $copy) expectTask(!ArtDirection::supported($copy,$facts),'no invented minute or additional claim');
expectTask(!ArtDirection::supported('19:00','19点半开始，00人'),'reject unsupported full hour');
$plan=ArtDirection::evidence([['title'=>'夜读','summary'=>'19:00 到场','notes'=>'19:00 绝不超过 99人','blocks'=>['周五 19:00','19:30'],
    'rows'=>[['活动','时间'],['夜读','19:00'],['讨论','19:30']]]],$facts,1)[0];
expectTask($plan['blocks']===['周五 19:00','[XX]']&&str_contains($plan['notes'],'19:00')&&str_contains($plan['notes'],'[XX]'),'keep sourced time during partial redaction');
expectTask($plan['rows'][1][1]==='19:00'&&$plan['rows'][2][1]===''&&!empty($plan['missing']),'validate table times with the same evidence');

require_once $src.'agent/AgentPilot.php';
use app\common\service\agent\AgentPilot;
$config=['pilot'=>'1, 10','observe'=>'12,13'];
foreach ([1=>'pilot',10=>'pilot',11=>'off',12=>'observe',0=>'off'] as $tenant=>$mode)
    expectTask(AgentPilot::mode($tenant,$config)===$mode,'tenant scope '.$tenant);
$session=['_ppt_client'=>true];
$legacy=$session;$other=$session;
AgentPilot::enroll(1,'pc-v1',$legacy,$config);
AgentPilot::enroll(11,'pc-v2',$other,$config);
expectTask($legacy===$session&&$other===$session,'legacy client and out-of-scope tenant unchanged');
AgentPilot::enroll(1,'pc-v2',$session,$config);
$stopped=['_ppt_client'=>true];
AgentPilot::enroll(1,'pc-v2',$stopped,[]);
expectTask(AgentPilot::active($session)&&!AgentPilot::active($stopped),'stop new enrollments without losing running task receipts');
AgentPilot::enroll(1,'pc-v2',$stopped,$config);
expectTask(AgentPilot::active($stopped),'resume enrollment');

require_once $src.'agent/TaskJournal.php';
use app\common\service\agent\TaskJournal;
$events=[['id'=>4,'event_type'=>'task.linked','payload'=>'{}','create_time'=>100],
    ['id'=>8,'event_type'=>'task.command','payload'=>['key'=>'private','action'=>'guide','revision'=>2,'from_page'=>3],'create_time'=>110],
    ['id'=>9,'event_type'=>'task.command','payload'=>['action'=>'cancel','revision'=>3],'create_time'=>111]];
$folded=TaskJournal::project(3,array_merge($events,[$events[1]]),[],static fn($v)=>array_intersect_key($v,['from_page'=>true]));
expectTask($folded['plan_version']===5&&$folded['cursor']===9&&count($folded['commands'])===2,'continue plan version after two earlier amendments');
expectTask($folded['commands'][0]===['action'=>'guide','version'=>4,'revision'=>2,'time'=>110,'from_page'=>3],'safe command history');
$input=['plan_version'=>5,'revision'=>3,'child_id'=>13];
TaskJournal::guard($input,5,3,13);
foreach (['revision'=>4,'plan_version'=>6,'child_id'=>'13junk'] as $key=>$value) {
    try {TaskJournal::guard([$key=>$value]+$input,5,3,13);throw new RuntimeException('unexpected admission');}
    catch (InvalidArgumentException) {expectTask(true,'reject stale or invalid '.$key);}
}
$charge=TaskCharges::summarize([10=>['action_code'=>'a','actual_user_price'=>0.125001,'status'=>'success'],
    20=>['action_code'=>'b','actual_user_price'=>0,'status'=>'failed'],22=>['action_code'=>'b','actual_user_price'=>null,'status'=>'running']],[20=>0,22=>2550000]);
expectTask($charge['pending']===2&&$charge['reserved']===2.55&&$charge['points']===0.125001&&count($charge['actions'])===1,'settlement, unresolved receipt and actual reservation stay separate');
expectTask(AgentTask::snapshot($root,$adapter('done'))['verified_revision']===2,'only export the checked revision');
expectTask(AgentTask::snapshot($root,$adapter('failed'))['verified_revision']===null,'failed run never authorizes export');
$observed=PresentationProgress::describe($book,$native,['audits'=>[['stage'=>'proof','pages'=>[1,1,17]],['stage'=>'jury','pages'=>[2]]]]+
    $ctx,['auto_review'=>true,'pages'=>2],[]);
expectTask($observed['state']==='attention'&&$observed['quality']['review_pages']===[1]&&$observed['quality']['unreviewed']===[2],'coverage needs actual proof pages');
$observed=$adapter('done',['agenda'=>['deferred'=>[2,17,2,1]]]);
expectTask($observed['state']==='attention'&&$observed['quality']['deferred_pages']===[1,2]&&$observed['quality']['unreviewed']===[],
    'completed proof with deferred reflow remains actionable');
$observed=$adapter('done',['audits'=>[['stage'=>'proof','pages'=>[1,1]]],'agenda'=>['deferred'=>[2,1]]]);
expectTask($observed['quality']['deferred_pages']===[1]&&$observed['quality']['unreviewed']===[2],'do not mix unreviewed and deferred pages');
$observed=$adapter('done',['plan'=>[[],['missing'=>true]]]);
expectTask($observed['state']==='attention'&&$observed['quality']['unfinished']===[2],'an empty redacted cell cannot be approved');

use app\common\service\app\aigc_ppt\WorkPlan;
$before=['title'=>'保留','summary'=>'此前摘要','blocks'=>['第一项','第二项'],'rows'=>[]];
$book=['brief'=>[]];
$next=['id'=>37,'state'=>'compose','policy'=>[],'context'=>['cursor'=>0,'working'=>1,'plan'=>[$before,$before]]];
foreach (['末页只留一条，记录顾客未成交的主要原因','第2页只写一句：先听顾客说完'] as $k=>$line) {
    $request=['command_id'=>'replace-'.$k,'instruction'=>$line,'from_page'=>2];
    expectTask(WorkPlan::replace($book,$next,$request)===2,'amend an unstarted page '.$k);
}
$race=['brief'=>[]];
$inflight=['from_page'=>1]+$request;
expectTask(WorkPlan::replace($race,$next,$inflight)===2,'worker claiming page one cannot invalidate an explicit edit to pending page two');
foreach (['claimed','advanced','range'] as $why) {
    $worker=$next;$edit=$inflight;
    if ($why==='claimed') $edit['instruction']='第1页只留一条，不能覆盖已开始的页面';
    if ($why==='advanced') {$worker['context']['cursor']=1;unset($worker['context']['working']);}
    try {
        if ($why==='range') WorkPlan::guide($race,$worker,$edit);
        else WorkPlan::replace($race,$worker,$edit);
        throw new RuntimeException('unexpected cursor widening');
    } catch (InvalidArgumentException) {expectTask(true,'cursor race protects '.$why);}
}
$ctx=$next['context'];$ctx['guides']=WorkPlan::guides($book,$next);
WorkPlan::applyReplacement($ctx,1);
WorkPlan::applyReplacement($ctx,2);
$saved=$ctx;
WorkPlan::applyReplacement($ctx,2);
expectTask($saved===$ctx&&$ctx['plan'][0]===$before&&$ctx['plan'][1]['summary']==='先听顾客说完'&&
    !$ctx['plan'][1]['blocks']&&$ctx['applied_copy']===['replace-1'=>2],'newest copy wins once and preceding pages survive');
expectTask(empty(WorkPlan::task($ctx,2)['layout_updates']),'no content instructions in layout-only guidance');
foreach (['第1页只留一句：新标题','末页只留一条，先打电话。再发短信','第3页正文改为：新增一页','末页只写一句：取消执行'] as $i=>$line) {
    try {WorkPlan::replace($book,$next,['instruction'=>$line]+$request);throw new RuntimeException('unexpected replacement');}
    catch (InvalidArgumentException) {expectTask(true,'preserve scope '.$i);}
}
foreach (['data','held','media','correction'] as $why) {
    $trial=$next;$context=&$trial['context'];
    if ($why==='data') $context['plan'][1]['rows']=[['时间','地点']];
    if ($why==='media') $context['design']['scenes'][2]=['scene'=>'a'];
    if ($why==='held') $context['agenda']['held'][2]=$before;
    if ($why==='correction') $context['agenda']['target']=2;
    unset($context);
    try {WorkPlan::replace($book,$trial,$request);throw new RuntimeException('unexpected overwrite '.$why);}
    catch (InvalidArgumentException) {expectTask(true,'cannot overwrite '.$why);}
}
$log=['id'=>34,'event_type'=>'task.command','create_time'=>55,'payload'=>['key'=>'replace-1','action'=>'replace','revision'=>1,'from_page'=>2]];
expectTask(!isset(TaskJournal::project(1,[$log])['commands'][0]['applied'])&&
    TaskJournal::project(1,[$log],['replace-1'])['commands'][0]['applied'],'differentiate accepted and applied changes');

require_once $src.'app/aigc_ppt/PptMemory.php';
use app\common\service\app\aigc_ppt\PptMemory;
expectTask(PptMemory::requested('参考项目约定，先不提交')&&!PptMemory::requested('不要沿用个人偏好')&&
    !PptMemory::requested('只读上次项目的第二页'),'read style memory only for explicit reuse');
expectTask(PptMemory::forReference(['personal'=>['note'=>'提示'],'project'=>['note'=>'近期约定']])===
    ['project'=>'近期约定','personal'=>'提示'],'project before personal, both below current request');
expectTask(PptMemory::forReference(['personal'=>['note'=>''],'project'=>['note'=>'']])===[],'exclude revoked notes from model input');

$events=[['stage'=>'plan','seq'=>1],['stage'=>'direct','seq'=>2]];
foreach(range(3,52) as $seq) $events[]=['stage'=>'compose','seq'=>$seq,'pages'=>$seq-2,'time'=>11,'time_ms'=>11512];
$progress=PresentationProgress::describe(['id'=>6,'revision'=>2,'page_count'=>2],$native,['writing'=>['pages'=>[1=>[],2=>[]]]],['pages'=>50],$events);
expectTask(AgentTask::snapshot($root,$progress)['planned']===2,'keep a separate durable outline count');
expectTask(array_column($progress['timeline'],'phase')===['plan','direct','compose']&&$progress['timeline'][2]['time_ms']===11512&&$progress['timeline'][2]['completed']===50,'retain early phases and most recent wall time on long manuscripts');

use app\common\service\agent\{AgentRuntime,TaskPlanner};
require_once $src.'agent/AgentRuntime.php';
require_once $src.'agent/TaskPlanner.php';
// A test adapter with its own tool collection exercises actual scheduling and dispatch,
// including an interrupted worker and a failed dependency; it has no slide primitives.
$nodes=['scan'=>['requires'=>[]],'save'=>['requires'=>['scan']],'verify'=>['requires'=>['save']]];
$routes=[
    'scan'=>['agent'=>'indexer','tools'=>['count'],'handler'=>'read','next'=>['save','blocked']],
    'save'=>['agent'=>'editor','tools'=>['write_index'],'handler'=>'persist','next'=>['verify']],
    'verify'=>['agent'=>'inspector','tools'=>['open'],'handler'=>'confirm','next'=>['done','blocked']]
];
$engine=new AgentRuntime($routes);
expectTask(TaskPlanner::valid($nodes)&&!TaskPlanner::valid(['scan'=>['requires'=>['verify']]]+$nodes),'validate all dependencies before dispatch');
foreach (['ok','failed','canceled'] as $outcome) {
    $journal=[];$objects=[];$nextStage='scan';$state=['seq'=>0,'state'=>'running','run_id'=>20];
    $handlers=[
        'read'=>static function()use($engine,$outcome){$engine->authorize('scan','count');return $outcome==='failed'?'blocked':'save';},
        'persist'=>static function()use($engine,&$objects){$engine->authorize('save','write_index');$objects[]='verified index';return 'verify';},
        'confirm'=>static function()use($engine,&$objects){$engine->authorize('verify','open');return $objects===['verified index']?'done':'blocked';}
    ];
    foreach (range(1,3) as $step) {
        if ($step===2&&$outcome==='canceled') {$state['state']='canceled';break;}
        $ready=TaskPlanner::ready($nodes,$journal);
        expectTask($ready===[$nextStage],'rebuild the next step only from completed work');
        $stage=$ready[0];$nextStage=$engine->dispatch($stage,$handlers);
        $state['seq']++;
        if ($nextStage==='blocked') {$state['state']='failed';break;}
        $journal[]=$stage;
        if ($nextStage==='done') {
            $state['state']='delivered';
            $state+=['artifact_id'=>41,'revision'=>1,'verified_revision'=>1];
        }
        $journal=json_decode(json_encode($journal,JSON_THROW_ON_ERROR),true,20,JSON_THROW_ON_ERROR);
    }
    $snapshot=AgentTask::snapshot($root,$state);
    expectTask($snapshot['state']===($outcome==='ok'?'delivered':$outcome)&&count($objects)===($outcome==='ok'?1:0),'independent executor '.$outcome);
}
try {$engine->authorize('scan','write_index');throw new RuntimeException('undeclared write');}
catch (InvalidArgumentException) {expectTask(true,'read ability cannot write a derived index');}

require_once $src.'agent/TaskCoordinator.php';
use app\common\service\agent\TaskCoordinator;

$job=['id'=>204,'session_id'=>301,'status'=>'success'];
$entry=TaskCoordinator::opened($job,'auto');
expectTask($entry===['task_id'=>204,'session_id'=>301,'entry'=>'auto','plan_version'=>1],'task is anchored to a single initiating turn');
$instruction=['run_id'=>204,'session_id'=>301,'command_id'=>'dispatch_20261214_123','action'=>'annotate',
    'child_id'=>15,'revision'=>2,'plan_version'=>1];
$log=[];$writes=0;
$exec=static function(string $token)use(&$writes){
    if (strlen($token)!==64) throw new LogicException('missing idempotency key');
    ++$writes;
    return ['item'=>3,'revision'=>999,'version'=>999];
};
$append=static function(array $event)use(&$log){
    $log[]=['event_type'=>'task.command','payload'=>json_encode($event),'id'=>count($log)+1,'create_time'=>100];
};
expectTask(TaskCoordinator::apply($job,$instruction,$log,1,2,15,$exec,$append),'adapter commits a neutral command');
expectTask(!TaskCoordinator::apply($job,array_reverse($instruction,true),$log,2,3,16,$exec,$append),
    'retry after lost response finds original before observing newer state');
foreach ([['action'=>'cancel'],['run_id'=>203],['session_id'=>999],['command_id'=>'independent_20261214']] as $bad) {
    try {TaskCoordinator::apply($job,$bad+$instruction,$log,2,3,16,$exec,$append);throw new RuntimeException('admission bypass');}
    catch (InvalidArgumentException) {expectTask($writes===1&&count($log)===1,'mismatch rejected before any effect');}
}
try {
    TaskCoordinator::apply($job,['command_id'=>'different_20261214']+$instruction,[],1,2,15,
        static fn()=>throw new RuntimeException('upstream failed'),$append);
    throw new LogicException('error swallowed');
} catch (RuntimeException $e) {expectTask($e->getMessage()==='upstream failed'&&count($log)===1,'failed effect has no applied receipt');}
$history=TaskJournal::project(1,$log);
expectTask($history['commands']===[['action'=>'annotate','version'=>2,'revision'=>2,'time'=>100]],'core fields are immutable and adapter details private by default');
$actor=['state'=>'delivered','artifact_id'=>8,'revision'=>4,'verified_revision'=>4,'run_id'=>15];
$pending=TaskCoordinator::observe($job,'auto',$actor,$history,$charge);
expectTask($pending['state']==='reconcile'&&!isset($pending['verified_revision'])&&$pending['charge_scope']==='task',
    'pending receipts withhold verified delivery without changing the original task');
$quoted=TaskCoordinator::observe($job,'auto',null,[],TaskCharges::summarize([],[]),['root_id'=>203,'revision'=>4]);
expectTask($quoted['source_task_id']===203&&$quoted['charge_scope']==='turn'&&!$quoted['charges']['calls'],
    'reference never transfers a prior payment or an entitlement');
expectTask(!isset(TaskCoordinator::observe($job,'auto',null,[],null,['root_id'=>205,'revision'=>4])['source_task_id']),
    'source cannot refer to a future task');

use app\common\service\agent\TaskAdapter;
require_once $src.'agent/TaskAdapter.php';
$effects=[];
$owns=static fn($row)=>($row['executor']??null)==='proofreader';
$inspect=static fn($row)=>['task'=>AgentTask::snapshot($row),'card'=>['findings'=>2]];
$proofreader=new TaskAdapter('review',$owns,$inspect,['annotate'],
    static function($row,$input)use(&$effects){
        $effects[]=$row['id'];
        return ['count'=>1];
    });
$viewer=new TaskAdapter('reader',static fn($row)=>($row['executor']??null)==='reader',$inspect);
$job['executor']='proofreader';
$handler=TaskAdapter::resolve($job,$viewer,$proofreader);
expectTask($handler===$proofreader&&$handler->observe($job)['task']['adapter']==='review','read uses the owner selected from the stored task');
expectTask($handler->command($job,$instruction)['count']===1,'a non-studio adapter can execute a registered command');
foreach ([['adapter'=>'reader'],['run_id'=>300],['session_id'=>700],['action'=>'delete']] as $fields) {
    try {$handler->command($job,$fields+$instruction);throw new RuntimeException('unexpected effect');}
    catch (InvalidArgumentException) {expectTask($effects===[204],'invalid command rejected before the effect');}
}
try {$viewer->command(['executor'=>'reader']+$job,$instruction);throw new RuntimeException('write from read-only adapter');}
catch(InvalidArgumentException) {expectTask($effects===[204],'read-only adapter cannot write');}
try {TaskAdapter::resolve($job,$proofreader,$proofreader);throw new RuntimeException('ambiguous adapter');}
catch(LogicException) {expectTask($effects===[204],'two task owners cannot act');}
expectTask(TaskAdapter::resolve(['executor'=>'other']+$job,$viewer,$proofreader)===null,'unregistered tasks have no write handler');
$partial=new TaskAdapter('partial',$owns,static fn($job)=>['task'=>['state'=>'unavailable'],'card'=>['cover'=>'private']]);
expectTask($partial->observe($job)===null,'inaccessible observations cannot expose cached card data');
try {
    $swapped=new TaskAdapter('wrong',$owns,static fn($job)=>$inspect(['session_id'=>302]+$job));
    $swapped->observe($job);
    throw new RuntimeException('wrong owner');
} catch(LogicException) {expectTask(true,'cross-session card rejected');}
$evA=$log[0];
$evB=['id'=>2,'create_time'=>160]+$evA;
$events=TaskJournal::project(1,[$evB,$evA,$evB]);
expectTask($events['cursor']===2&&array_column($events['commands'],'time')===[100,160],
    'out of order journal replay presents each event once in commit order');

$slots=[['object_id'=>'a'],['object_id'=>'b']];
expectTask($adapter('illustrate',['slots'=>$slots])['remaining_images']===2,'pending slots include the in-flight image');
expectTask($adapter('illustrate',['slots'=>[$slots[0]]])['remaining_images']===1,'image progress follows persisted slots');
expectTask(!$adapter('done',['slots'=>$slots])['remaining_images'],'never infer completed illustrations from the deck page count');

expectTask(TaskPlanner::window(73,24,4)===['capacity'=>3,'remaining'=>1,'spare'=>false],'no second attempt while first attempts would be displaced');
expectTask(TaskPlanner::window(96,24,4)['spare']===false&&TaskPlanner::window(120,24,4)['spare']===true,'a retry needs a full spare slot');
expectTask(TaskPlanner::window(-1,24,4)['capacity']===0,'do not start optional work beyond a deadline');
foreach ([[1,0,1],[1,2,-1]] as $window) {
    try { TaskPlanner::window(...$window);throw new RuntimeException('unbounded work estimate'); }
    catch (InvalidArgumentException) { expectTask(true,'invalid planning window rejected'); }
}
$awaiting=$adapter('done',['pending_verification'=>[2,2,0,'3',500]]);
expectTask($awaiting['state']==='attention'&&$awaiting['verified_revision']===null&&$awaiting['quality']['pending_verification']===[2]
    &&$awaiting['quality']['reviewed']===2,'initial vision coverage does not certify a missing verdict');
$attention=$adapter('done',['quality'=>['issues'=>[['page'=>2,'risks'=>['private-token']],['page'=>500]],'unresolved'=>[1,1]]]);
expectTask($attention['quality']['issue_pages']===[1,2]&&!str_contains(json_encode($attention),'private-token'),'display only bounded page numbers for unresolved checks');
$stale=$adapter('done',['quality'=>['revision'=>1,'issues'=>[['page'=>1]]]]);
expectTask($stale['quality']['issue_pages']===[],'do not display findings from a different revision');
