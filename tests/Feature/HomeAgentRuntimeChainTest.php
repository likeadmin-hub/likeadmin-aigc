<?php
declare(strict_types=1);

use app\common\service\agent\{AgentRuntime,TaskPlanner,TurnDecision};
use app\common\service\app\aigc_llm\agent\{AgentToolSession,AgentFunctionTool,MarketNeuronProvider};
use NeuronAI\Chat\Messages\UserMessage;

require dirname(__DIR__,2).'/vendor/autoload.php';

function expectChain(bool $ok): void
{
    if (!$ok) throw new RuntimeException('Invalid chain behavior');
}
function rejectChain(callable $fn): void
{
    try { $fn(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException('Invalid plan was accepted');
}
$entry=['tool_code'=>'video','title'=>'镜头','instruction'=>'使用刚生成的图片'];
$offers=['image'=>['fields'=>['prompt'=>'string']]];
$menu=new TurnDecision($offers,[],[],false,['video'],true);
$plan=['action'=>'draft','tool'=>'image','title'=>'首帧','prompt'=>'书店','then'=>[$entry]];
expectChain($menu->decode(json_encode($plan))['then']===[$entry]);
rejectChain(fn()=>(new TurnDecision($offers))->decode(json_encode($plan)));
rejectChain(fn()=>$menu->decode(json_encode(['action'=>'reply','text'=>'好的','then'=>[$entry]])));
foreach ([[],[$entry+['file_id'=>'forged']],[$entry+['price'=>0]],[['tool_code'=>'other']+$entry],array_fill(0,4,$entry)] as $steps) {
    rejectChain(fn()=>$menu->decode(json_encode(['then'=>$steps]+$plan)));
}
$doc=['action'=>'document','title'=>'开业','text'=>'活动正文','then'=>[$entry]];
rejectChain(fn()=>(new TurnDecision([]))->decode(json_encode($doc)));
expectChain($menu->decode(json_encode($doc))===$doc);
$state=['active'=>null,'pending'=>[$entry],'completed'=>[]];
expectChain(TaskPlanner::advance($state,[])['state']==='needs_input');
$state=TaskPlanner::advance($state,[9,9]);
expectChain($state['active']===$entry&&$state['input_ids']===[9]);
$state=TaskPlanner::advance($state,[12]);
expectChain($state['state']==='completed'&&$state['input_ids']===[12]&&$state['completed']===[$entry]);

$writes=0;$registry=['write'=>['read'=>false,'limit'=>3,'invoke'=>static function()use(&$writes){ $writes++;return []; }]];
$write=['name'=>'write','id'=>'c1','input'=>[]];
$noop=static fn()=>null;
foreach ([$write,['id'=>'c2','name'=>'forged']+$write] as $other) {
    rejectChain(fn()=>AgentRuntime::runTools($registry,fn()=>['calls'=>[$write,$other]],$noop,$noop));
}
$registry['read']=['read'=>true,'limit'=>1,'invoke'=>static fn()=>['pending'=>true]];
$batch=[['id'=>'c0','name'=>'read','input'=>[]],$write];
expectChain(AgentRuntime::runTools($registry,fn()=>['calls'=>$batch],$noop,$noop)==='');
expectChain(AgentRuntime::runTools($registry,fn()=>['calls'=>array_reverse($batch)],$noop,$noop)==='');
expectChain($writes===0);
$registry['read']['invoke']=static fn()=>['result'=>'evidence'];
$turns=[['calls'=>array_reverse($batch)],['calls'=>[],'text'=>'reconsidered']];
$answer=AgentRuntime::runTools($registry,static function()use(&$turns){return array_shift($turns);},
    static function($results){expectChain(isset($results['c1']['error'])&&$results['c0']['result']==='evidence');},$noop);
expectChain($answer==='reconsidered'&&$writes===0);

// Use the real transport codec to verify correlation, including a correction
// arriving after the read and before a write.
foreach ([false,true] as $interrupt) {
    $calls=0;$seals=[];$reads=0;
    $lookup=new AgentFunctionTool('read_session_context','read',['type'=>'object','properties'=>(object)[]],static function()use(&$reads){$reads++;return ['source'=>'evidence'];});
    $provider=new MarketNeuronProvider('fixture',static function($input)use(&$calls) {
        if (++$calls===1) return ['content'=>'','tool_calls'=>[['id'=>'lookup-1','function'=>['name'=>'read_session_context','arguments'=>'{"payload":{}}']]]];
        $last=end($input['messages']);
        expectChain($last['tool_call_id']==='lookup-1'&&str_contains($last['content'],'evidence'));
        return ['content'=>'final'];
    });
    try {
        $final=AgentToolSession::run($provider,'test',[$lookup],[new UserMessage('question')],
            static function(bool $seal)use(&$seals,$interrupt,&$reads) {
                if ($interrupt&&$reads) throw new LogicException('superseded');
                $seals[]=$seal;
            });
        expectChain(!$interrupt&&$final==='final'&&$calls===2&&array_filter($seals)===[3=>true]);
    } catch (LogicException $e) {
        expectChain($interrupt&&$calls===1&&!array_filter($seals)&&$e->getMessage()==='superseded');
    }
}
echo "Agent runtime chain checks passed\n";
