<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

/** The provider retains native call IDs and protocol history. The engine
 * controls scheduling, scope, supersession and when to yield. */
final class AgentToolSession
{
    public static function isRead(string $name): bool
    {
        return in_array($name,['read_session_context','read_presentation','read_long_asset','find_creation_tools','describe_creation_tool','read_creative_skill'],true);
    }

    public static function registry(array $tools): array
    {
        $registry=[];
        foreach ($tools as $tool) {
            if (!$tool instanceof AgentFunctionTool) throw new \LogicException('Invalid agent tool');
            $name=$tool->getName();
            // The home ledger dispatches a whole validated batch. A tool
            // declaring an SDK approval gate must use the native gate instead.
            if ($tool->requiresApproval()!==false || isset($registry[$name])) throw new \LogicException('Invalid agent tool registration');
            $registry[$name]=[
                'read'=>self::isRead($name),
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
        // Compatibility entry for callers without a durable run id. Only
        // the host can resume business work. Never reuse a shared thread.
        return CreativeAgent::respond('ephemeral:'.bin2hex(random_bytes(16)),$provider,$instructions,$tools,$messages,$checkpoint);
    }
}
