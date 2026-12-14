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
check(!$grade(['events'=>['run.started']])['progress_trace'],'reject incomplete trace');
check(!$grade(['model_calls'=>0])['metered'],'unmetered sample is not proof');
check(!AgentAcceptance::grade(['goal'=>'read','from'=>'original'],$obs)['same_session'],'session continuity');
check(!AgentAcceptance::grade(['goal'=>'slides','params'=>['pages'=>2]],['actual'=>['pages'=>3]]+$obs)['param_pages'],'reject wrong page count');
$case=['scenario'=>1,'clear'=>true,'model_calls'=>1,'points'=>0.1,'checks'=>['proposal'=>true]];
check(AgentAcceptance::summary(array_fill(0,30,$case))['direct']['meets_target']===null,'repeat runs cannot inflate coverage');
$many=[];foreach(range(1,20) as $i)$many[]=['scenario'=>$i]+$case;
$many[0]['checks']['proposal']=false;
check(AgentAcceptance::summary($many)['direct']['meets_target']===true,'19 of 20 meets 95 percent');
$many[]=['scenario'=>2,'checks'=>['proposal'=>false]]+$case;
check(AgentAcceptance::summary($many)['direct']['meets_target']===false,'a failing rerun is not hidden');
