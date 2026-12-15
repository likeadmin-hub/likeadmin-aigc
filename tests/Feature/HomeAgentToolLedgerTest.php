<?php
declare(strict_types=1);

use app\common\service\agent\AgentRuntime;
use app\common\service\app\aigc_llm\agent\{AgentFunctionTool,AgentToolSession,MarketNeuronProvider};
use NeuronAI\Chat\Messages\UserMessage;

require dirname(__DIR__,2).'/vendor/autoload.php';

function ledgerAssert(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

function ledgerRun(array $tools, array $turns, bool $shouldReject=false): array
{
    $turns[] = ['calls'=>[],'text'=>'delivered'];
    $observed = $seals = [];
    try {
        $text = AgentRuntime::runTools($tools,
            static function()use(&$turns){return array_shift($turns);},
            static function($results)use(&$observed){$observed+=$results;},
            static function($seal)use(&$seals){if ($seal) $seals[]=true;});
        ledgerAssert(!$shouldReject,'accepted an invalid turn');
    } catch (InvalidArgumentException $error) {
        if (!$shouldReject) throw $error;
        $text = null;
    }
    return [$observed,count($seals),$text];
}

$writes = $reads = 0;
$write = ['id'=>'a','name'=>'save','input'=>['title'=>'sample']];
$read = ['id'=>'r','name'=>'read','input'=>[]];
$tools = [
    'save'=>['limit'=>1,'read'=>false,'reusable'=>true,'invoke'=>static function($args)use(&$writes){
        return ['result'=>['id'=>++$writes]];
    }],
    'read'=>['limit'=>5,'read'=>true,'invoke'=>static function()use(&$reads){return ['result'=>++$reads];}],
];
foreach ([[],['calls'=>false],['calls'=>[]],['calls'=>[],'text'=>' '],['calls'=>['key'=>$write]],
          ['calls'=>[$write,['id'=>' ']+$read]],['calls'=>[$write,['name'=>[]]+$read]],
          ['calls'=>[$write,['id'=>'a']+$read]],['calls'=>[$write,['input'=>'bad']+$read]]] as $bad) {
    [, $seals] = ledgerRun($tools,[$bad],true);
    ledgerAssert(!$seals && !$writes && !$reads,'committed part of a malformed batch');
}
foreach ([[$write,$read],[$read,$write]] as $batch) {
    $writes = $reads = 0;
    [$log,$seals] = ledgerRun($tools,[['calls'=>$batch],['calls'=>[['id'=>'b']+$write]],['calls'=>[['id'=>'c']+$write]]]);
    ledgerAssert($writes===1 && $reads===1 && isset($log['a']['error']) && $log['b']===$log['c']
        && $seals===2,'suppressed or re-delivered call consumed the write quota or sealed an extra time');
}
$reads = 0;
$waiting = $tools;
$waiting['read']['invoke'] = static function()use(&$reads){$reads++; return ['pending'=>true];};
[$log,$seals,$text] = ledgerRun($waiting,[['calls'=>[$read,['id'=>'r2']+$read]]]);
ledgerAssert($reads===1 && $log===[] && !$seals && $text==='','scheduled work after an asynchronous handoff');

$attempts = [];
$refused = $tools;
$refused['save']['limit'] = 2;
$refused['save']['invoke'] = static function($args)use(&$attempts) {
    $attempts[] = $args['title'];
    return $args['title']==='sample' ? ['error'=>'invalid title'] : ['result'=>'receipt'];
};
[$log] = ledgerRun($refused,[['calls'=>[$write]],['calls'=>[['id'=>'b']+$write]],
    ['calls'=>[['id'=>'c','input'=>['title'=>'corrected']]+$write]]]);
ledgerAssert($attempts===['sample','corrected'] && $log['b']===$log['a'] && $log['c']['result']==='receipt',
    'replayed failed write or blocked a corrected request');
$attempts = [];
[$log] = ledgerRun($refused,[['calls'=>[$write,['id'=>'b','input'=>['title'=>'corrected']]+$write]],
    ['calls'=>[['id'=>'c','input'=>['title'=>'corrected']]+$write]]]);
ledgerAssert($attempts===['sample','corrected'] && isset($log['b']['error']) && $log['c']['result']==='receipt',
    'unexecuted sibling consumed a quota');
$repeated = array_map(static fn($id)=>['calls'=>[['id'=>(string)$id]+$read]],range(1,4));
[$log] = ledgerRun($tools,$repeated);
ledgerAssert(count($log)===4,'failed to read changing evidence');
$static = $tools;
$static['read']['invoke'] = static fn()=>['result'=>new class implements Stringable {public function __toString():string{return 'same';}}];
[$log] = ledgerRun($static,$repeated,true);
ledgerAssert(count($log)===2,'unbounded repeated observation');

// Real protocol adapter: a malformed second write must suppress the first.
// The model receives a receipt for BOTH, corrects the input, saves once.
$writes = $calls = 0;
$save = new AgentFunctionTool('create_document','save',[
    'type'=>'object','properties'=>['title'=>['type'=>'string']],'required'=>['title'],'additionalProperties'=>false
],static function($args)use(&$writes){$writes++; return ['file'=>'document'];},1);
$provider = new MarketNeuronProvider('fixture',static function($input)use(&$calls,&$writes){
    $call=static fn($id,$title)=>['id'=>$id,'function'=>['name'=>'create_document',
        'arguments'=>json_encode(['payload'=>['title'=>$title]])]];
    if (++$calls===1) return ['content'=>'','tool_calls'=>[$call('first','ok'),$call('bad',88)]];
    if ($calls===2) {
        ledgerAssert($writes===0 && array_column(array_slice($input['messages'],-2),'tool_call_id')===['first','bad'],
            'adapter committed a partial batch or lost a call id');
        return ['content'=>'','tool_calls'=>[$call('corrected','ok')]];
    }
    return ['content'=>'saved'];
});
$answer = AgentToolSession::run($provider,'test',[$save],[new UserMessage('question')],static fn()=>null);
ledgerAssert($writes===1 && $calls===3 && $answer==='saved','correction did not recover');

// A final answer travels outside the effect arguments. A refusal or a read
// must never release it, even if it sounds like a successful delivery.
foreach (['ok','rejected','invalid','unverified'] as $scenario) {
    $writes=$calls=$checks=0;
    $save=new AgentFunctionTool('create_document','save',[
        'type'=>'object','properties'=>['title'=>['type'=>'string']],'required'=>['title'],'additionalProperties'=>false
    ],static function($args)use(&$writes,$scenario){
        ledgerAssert($args===['title'=>'brief'],'presentation metadata escaped into a write');
        if ($scenario==='rejected') throw new InvalidArgumentException('denied');
        $writes++;
        return ['created'=>true,'file'=>'verified-file'];
    },finish:static function($result,$answer)use(&$checks,$scenario){
        $checks++;
        ledgerAssert(json_decode((string)$result,true)['file']==='verified-file','wrong receipt');
        return $scenario==='unverified'?null:$answer;
    });
    $provider=new MarketNeuronProvider('fixture',static function($input)use(&$calls,$scenario){
        if (++$calls>1) return ['content'=>'continued'];
        ledgerAssert(isset($input['tools'][0]['function']['parameters']['properties']['reply_on_success']),'missing option');
        $args=['payload'=>['title'=>$scenario==='invalid'?false:'brief'],'reply_on_success'=>'ready'];
        return ['tool_calls'=>[['id'=>'doc','function'=>['name'=>'create_document','arguments'=>json_encode($args)]]]];
    });
    $answer=AgentToolSession::run($provider,'test',[$save],[new UserMessage('save it')],static fn()=>null);
    ledgerAssert($calls===($scenario==='ok'?1:2) && $answer===($scenario==='ok'?'ready':'continued')
        && $writes===$checks && $checks===(in_array($scenario,['ok','unverified'],true)?1:0),
        'premature reply, unverified delivery or extra inference');
}
$reads=0;
$readOnly=['read'=>['read'=>true,'limit'=>1,'invoke'=>static fn()=>['result'=>'data'],
    'finish'=>static function(){throw new RuntimeException('read released an answer');}]];
[$log,$seals,$answer]=ledgerRun($readOnly,[['calls'=>[['name'=>'read','id'=>'x','input'=>['reply_on_success'=>'not ready']]]]]);
ledgerAssert($answer!=='not ready' && isset($log['x']),'read-only claim became a final answer');
echo "Tool call ledger checks passed\n";
