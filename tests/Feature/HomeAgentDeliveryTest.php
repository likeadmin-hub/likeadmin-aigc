<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/vendor/autoload.php';

use app\common\service\agent\DeliveryLoop as Loop;

function expectDelivery(bool $test): void {
    if (!$test) throw new RuntimeException('Delivery invariant failed');
}
function denied(callable $action): void {
    try {$action(); throw new RuntimeException('Expected rejection');} catch (InvalidArgumentException) {}
}
$pass=['decision'=>'accept','checks'=>[['criterion'=>'颜色','evidence'=>'白色瓶身','result'=>'pass']]];
$fix=['decision'=>'revise','checks'=>[['criterion'=>'颜色','evidence'=>'蓝色瓶身','result'=>'fail']],'revision'=>'白色瓶身'];
$state=Loop::begin(Loop::start(7,1),7,12);
denied(fn()=>Loop::begin($state,7,12));
denied(fn()=>Loop::observe($state,$pass+['model_id'=>42]));
denied(fn()=>Loop::observe($state,['decision'=>'accept','checks'=>[]]));
denied(fn()=>Loop::observe($state,['decision'=>'accept','checks'=>[['result'=>'pass']]]));
expectDelivery(Loop::observe($state,$pass)['phase']==='passed');
expectDelivery(Loop::observe($state,['decision'=>'accept']+$fix)['phase']==='attention');
$unknown=$fix;$unknown['checks'][0]['result']='unknown';
expectDelivery(Loop::observe($state,$unknown)['phase']==='attention');
expectDelivery(Loop::observe(Loop::begin(Loop::start(7,0),7,12),$fix)['phase']==='attention');
$pending=Loop::observe($state,$fix);
expectDelivery($pending['phase']==='replan');
$next=Loop::scheduled($pending,8);
denied(fn()=>Loop::scheduled($next,9));
denied(fn()=>Loop::begin($next,7,33));
denied(fn()=>Loop::begin($next,8,12));
$next=Loop::begin($next,8,33);
expectDelivery(Loop::observe($next,$fix)['phase']==='attention');
$final=Loop::observe($next,$pass);
expectDelivery($final['phase']==='passed'&&count($final['checks'])===2);
denied(fn()=>Loop::observe($final,$pass));
echo "PASS evidence, revision identity, bounded correction, fail closed and replay\n";
