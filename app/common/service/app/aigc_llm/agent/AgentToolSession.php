<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\AgentRuntime;
use NeuronAI\Chat\Messages\{ToolCallMessage,ToolResultMessage};
use NeuronAI\Tools\ToolOutput;

/** The provider retains native call IDs and protocol history. The engine
 * controls scheduling, scope, supersession and when to yield. */
final class AgentToolSession
{
    public static function registry(array $tools): array
    {
        $registry=[];
        foreach ($tools as $tool) {
            $name=$tool->getName();
            if (!$tool instanceof AgentFunctionTool||isset($registry[$name])) throw new \LogicException('Invalid agent tool registration');
            $registry[$name]=[
                'read'=>in_array($name,['read_session_context','read_presentation','read_long_asset','find_creation_tools','describe_creation_tool','read_creative_skill'],true),
                'limit'=>$tool->getMaxRuns()??4,
                'reusable'=>in_array($name,['plan_creation','create_document','plan_creation_followups'],true),
                'validate'=>$tool->validateCall(...),
                'finish'=>$tool->finish,
                'invoke'=>static function(array $args)use($tool,$name): array {
                    $result=$tool($args['payload']);
                    if ($result->isError()) return ['error'=>(string)$result];
                    return ['result'=>$result,'pending'=>$name==='read_long_asset'&&(AgentStore::json((string)$result)['status']??'')==='pending'];
                }
            ];
        }
        return $registry;
    }

    public static function run(MarketNeuronProvider $provider,string $instructions,array $tools,array $messages,callable $checkpoint): string
    {
        $provider->systemPrompt($instructions)->setTools($tools);
        $registry=self::registry($tools);
        $calls=[];
        return AgentRuntime::runTools($registry,
            static function()use($provider,&$messages,&$calls): array {
                $reply=$provider->chat(...$messages)->message();
                $calls=$reply instanceof ToolCallMessage?$reply->getToolCalls():[];
                $messages[]=$reply;
                return ['text'=>(string)$reply->getContent(),'calls'=>array_map(static fn($call)=>[
                    'id'=>$call->getCallId(),'name'=>$call->getName(),'input'=>$call->getInputs(),
                ],$calls)];
            },
            static function(array $receipts)use(&$messages,&$calls): void {
                foreach ($calls as $call) {
                    $receipt=$receipts[$call->getCallId()];
                    $call->setResult($receipt['result']??ToolOutput::error($receipt['error']));
                }
                $messages[]=new ToolResultMessage($calls);
            },$checkpoint);
    }
}
