<?php
declare(strict_types=1);
use app\common\service\agent\{AgentRuntime,PlanRevision,RecoveryPoint,TaskPlanner,TurnDecision};
use app\common\service\app\aigc_llm\agent\AgentTurn;

require dirname(__DIR__,2).'/vendor/autoload.php';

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
    AgentRuntime::runTools(['save'=>$config],static function()use(&$batches){return array_shift($batches);},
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
echo "Agent revision and tool receipt checks passed\n";
