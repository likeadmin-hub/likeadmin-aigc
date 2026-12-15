<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\ToolCallLedger;
use NeuronAI\Agent\AgentState;
use NeuronAI\Agent\Events\{AgentOutputEvent,AIInferenceEvent,ToolCallEvent};
use NeuronAI\Agent\Nodes\AgentNodeInterface;
use NeuronAI\Chat\Messages\{AssistantMessage,ToolResultMessage};
use NeuronAI\Providers\ProviderResponse;
use NeuronAI\Tools\{ToolCall,ToolOutput};
use NeuronAI\Workflow\Node;

/** Let Neuron run the conversation, but validate each whole batch before
 * any effect. Model-supplied call IDs only correlate receipts. */
final class CreativeToolNode extends Node implements AgentNodeInterface
{
    public function __construct(private ToolCallLedger $ledger, private \Closure $checkpoint) {}

    private function guard(bool $seal): void
    {
        // Renew the SDK's own workflow lease. Only the business checkpoint
        // below can validate worker ownership and seal an authorized write.
        $this->heartbeat();
        ($this->checkpoint)($seal);
    }

    public function __invoke(ToolCallEvent $event, AgentState $state): AIInferenceEvent|AgentOutputEvent
    {
        $calls=$event->toolCallMessage->getToolCalls();
        $round=$state->get('creative.round',0)+1;
        if ($round>=24) throw new \InvalidArgumentException('本轮已达到执行上限，请缩小处理范围后继续。');
        $state->set('creative.round',$round);
        $receipts=$this->ledger->step(array_map(static fn(ToolCall $call): array=>[
            'id'=>$call->getCallId(),'name'=>$call->getName(),'input'=>$call->getInputs(),
        ],$calls),$this->guard(...));
        if (is_string($receipts)) {
            $state->set('creative.finished',true);
            $state->setResponse(new ProviderResponse(new AssistantMessage($receipts)));
            return new AgentOutputEvent();
        }
        foreach ($calls as $call) {
            $receipt=$receipts[$call->getCallId()];
            $call->setResult($receipt['result']??ToolOutput::error($receipt['error']));
        }
        $this->guard(false);
        $state->request->messages=[$event->toolCallMessage,new ToolResultMessage($calls)];
        return AIInferenceEvent::fromRequest($state->request);
    }
}
