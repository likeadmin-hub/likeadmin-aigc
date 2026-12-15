<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\ToolCallLedger;
use NeuronAI\Agent\Agent;
use NeuronAI\Agent\Nodes\ChatNode;

/**
 * A fresh Neuron conversation per leased execution. The project owns durable
 * state, so neither a process-level message store nor workflow replay can
 * carry calls or approvals into another user's turn.
 */
final class CreativeAgent extends Agent
{
    private CreativeToolNode $effects;

    protected function nodes(): array
    {
        return [...$this->entryNodes(),new ChatNode(),$this->effects,...$this->exitNodes()];
    }

    public static function respond(string $thread, MarketNeuronProvider $provider, string $instructions,
        array $tools, array $messages, callable $checkpoint): string
    {
        $ledger=new ToolCallLedger(AgentToolSession::registry($tools));
        $agent=new self();
        $agent->effects=new CreativeToolNode($ledger,$checkpoint(...));
        $checkpoint(false);
        $state=$agent->setThreadId($thread)->setAiProvider($provider)->setInstructions($instructions)
            ->setTools($tools)->setContextWindow(PHP_INT_MAX)->chat($messages);
        $text=(string)$state->getMessage()?->getContent();
        if (!$state->get('creative.finished',false)) {
            if (trim($text)==='' && !$ledger->hasEffect()) throw new \InvalidArgumentException('未收到有效的正式回复，已停止后续操作。');
            $checkpoint(true);
        }
        return $text;
    }
}
