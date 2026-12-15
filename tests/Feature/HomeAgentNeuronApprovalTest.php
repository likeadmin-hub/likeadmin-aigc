<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\{AgentFunctionTool,MarketNeuronProvider};
use NeuronAI\Agent\Agent;
use NeuronAI\Chat\Messages\UserMessage;

require dirname(__DIR__,2).'/vendor/autoload.php';

$calls=$writes=0;
$provider=new MarketNeuronProvider('offline',static function($request)use(&$calls){
    if (++$calls>2) throw new RuntimeException('Cancellation made an unexpected inference');
    if ($calls===2) {
        $ids=array_values(array_filter(array_column($request['messages'],'tool_call_id')));
        if ($ids!==['first','second']) throw new RuntimeException('Missing canceled results');
        return ['content'=>'new turn'];
    }
    return ['content'=>'','tool_calls'=>array_map(static fn($id)=>['type'=>'function','id'=>$id,
        'function'=>['name'=>'test_commit','arguments'=>'{"payload":{"title":"preview"}}']],['first','second'])];
});
$tool=(new AgentFunctionTool('test_commit','save',[
    'type'=>'object','properties'=>['title'=>['type'=>'string']],'required'=>['title']
],static function()use(&$writes){ ++$writes;return ['done'=>true]; }))->requireApproval();
$agent=(new Agent())->setThreadId('guarded-approval')->setAiProvider($provider)->setInstructions('offline')->setTools([$tool]);
$agent->chat(new UserMessage('prepare'));
if ($agent->inspect()?->interrupt===null || $calls!==1 || $writes!==0) throw new RuntimeException('Call should wait for approval');
$agent->cancelToolCalls()->run();
if ($agent->inspect()?->interrupt!==null||$writes!==0||$calls!==1) throw new RuntimeException('Canceled batch ran');
$reply=$agent->chat(new UserMessage('next'));
if ($reply->getMessage()?->getContent()!=='new turn'||$writes!==0||$calls!==2) throw new RuntimeException('Thread blocked');
echo "PASS native cancellation closes both pending calls, zero effects or extra inference, next turn usable\n";

try {
    \app\common\service\app\aigc_llm\agent\AgentToolSession::registry([$tool]);
    throw new RuntimeException('Bypassed native approval');
} catch (LogicException) {}
if ($writes!==0 || $calls!==2) throw new RuntimeException('Unverified tool executed');
echo "PASS ledger refuses native gated tools\n";
