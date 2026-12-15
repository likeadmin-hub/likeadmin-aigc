<?php
declare(strict_types=1);
namespace app\common\service\agent;

use InvalidArgumentException;
use LogicException;

/**
 * One durable step per dispatch. Registrations and handlers are application code.
 * The caller owns the lease, authorization, billing and atomic checkpoint.
 */
final class AgentRuntime
{
    public function __construct(private array $routes) {}

    /**
     * Resolve one bounded dialogue decision. The adapter accounts for the model
     * call before returning its output, even when that output is superseded.
     * Only prose can stream. Only a complete, current decision can reach a tool.
     *
     * @param callable(callable):array $generate
     * @param callable(string,bool):void $preview
     * @param callable(bool):bool $superseded Atomically check for edits, sealing
     *        the turn before an effect. A handoff leaves the next step editable.
     * @return array|null Null means the adapter has already queued the new goal.
     */
    public static function decide(
        TurnDecision $menu, callable $generate, callable $preview, callable $superseded,
        ?callable $activity = null, ?DecisionTools $native = null
    ): ?array {
        $stream = new DecisionStream($menu, $native, $preview(...), $activity ? $activity(...) : null);
        // Attachments, quoting and receipt setup may have taken long enough
        // for an amendment to arrive. Never spend on a known obsolete turn.
        if ($superseded(false)) return null;
        $result = $generate($stream);
        if ($superseded(false)) return null;
        $choice = $stream->resolve($result);
        if ($choice['action']!=='handoff' && $superseded(true)) return null;
        return $choice;
    }

    /**
     * Model and tools exchange correlated receipts through a transport adapter.
     * The application controls registration, metering and the atomic seal before
     * a write. Pending readers yield to their durable worker without inventing
     * a completion message or consuming another inference.
     *
     * @param array<string,array{limit:int,read:bool,invoke:callable,reusable?:bool,validate?:callable,finish?:?callable}> $tools
     * @param callable():array $model Returns text and a list of id/name/input calls.
     * @param callable(array):void $observe Appends one complete batch of receipts.
     * @param callable(bool):void $checkpoint Throws on cancellation or a newer goal.
     */
    public static function runTools(array $tools,callable $model,callable $observe,callable $checkpoint): string
    {
        $ledger = new ToolCallLedger($tools);
        for ($round=0; $round<24; $round++) {
            $checkpoint(false);
            $turn = $model();
            if (!is_array($turn['calls']??null)) {
                throw new InvalidArgumentException('本次模型返回不完整，已停止后续操作。');
            }
            if (!$turn['calls']) {
                if (!is_string($turn['text']??null) || (trim($turn['text'])==='' && !$ledger->hasEffect())) {
                    throw new InvalidArgumentException('未收到有效的正式回复，已停止后续操作。');
                }
                $checkpoint(true);
                return $turn['text'];
            }
            // The reply is presentation metadata, never an input to a write
            // or its idempotency key. Only a registered verifier can release
            // it, and only for a single successful, synchronous effect.
            $call=$turn['calls'][0]??[];
            $name=$call['name']??null;
            $tool=is_string($name)?($tools[$name]??[]):[];
            $reply=$call['input']['reply_on_success']??null;
            $finish=count($turn['calls'])===1 && empty($tool['read']) && is_callable($tool['finish']??null)
                && is_string($reply) && trim($reply)!=='';
            if ($finish) unset($turn['calls'][0]['input']['reply_on_success']);
            $receipts = $ledger->dispatch($turn['calls'],$checkpoint);
            if ($receipts===null) return '';
            if ($finish && isset($receipts[$call['id']]['result'])) {
                $checkpoint(true);
                $answer=$tool['finish']($receipts[$call['id']]['result'],$reply);
                if (is_string($answer) && trim($answer)!=='') return $answer;
            }
            $observe($receipts);
        }
        throw new InvalidArgumentException('本轮已达到执行上限，请缩小处理范围后继续。');
    }

    public function owner(string $stage): ?string
    {
        return $this->routes[$stage]['agent']??null;
    }

    /** Use the same capability declaration for discovery and execution. */
    public function allows(string $stage,string $tool): bool
    {
        return in_array($tool,$this->routes[$stage]['tools']??[],true);
    }

    public function authorize(string $stage,string $tool): void
    {
        if (!$this->allows($stage,$tool)) {
            throw new InvalidArgumentException('当前任务不支持此操作');
        }
    }

    /** The handler may use model decisions to select a declared successor only. */
    public function dispatch(string $stage,array $handlers): string
    {
        $route=$this->routes[$stage]??null;
        if (!$route||!isset($handlers[$route['handler']])) throw new LogicException('Unregistered agent step');
        $next=$handlers[$route['handler']]();
        if (!in_array($next,$route['next'],true)) throw new LogicException('Invalid agent handoff');
        return $next;
    }

    /** Allow a required first tool only within the already filtered registry.
     * Do not force a second call after an error, receipt or empty permission set. */
    public static function singleTarget(array $history,array $tools,?string $target): bool
    {
        $last=end($history);
        return $target!==null&&$target!==''&&($last['role']??'')==='user'
            &&count($tools)===1&&($tools[0]['function']['name']??null)===$target;
    }

    /**
     * Only the response paired with the last standalone tool call can end a turn.
     * This checks correlation, not success: the adapter must still verify the effect
     * against live state under the current user's permissions.
     */
    public static function singleReceipt(array $history,string $tool): ?array
    {
        $result=array_pop($history);
        $request=array_pop($history);
        $calls=$request['tool_calls']??[];
        if (($result['role']??'')!=='tool'||empty($result['tool_call_id'])||
            ($request['role']??'')!=='assistant'||!is_array($calls)||count($calls)!==1||
            ($calls[0]['function']['name']??'')!==$tool||($calls[0]['id']??null)!==$result['tool_call_id']||
            !is_string($result['content']??null)) return null;
        $receipt=json_decode($result['content'],true);
        return is_array($receipt)&&!array_is_list($receipt)?$receipt:null;
    }

    /** Summarize committed work only. No tool parameters, private reasoning or inferred successes. */
    public function activity(string $skill,string $stage,array $events): array
    {
        $history=[];
        foreach ($events as $event) {
            $agent=$this->owner($event['finished']??'');
            if (!$agent||($event['agent']??null)!==$agent) continue;
            $last=array_key_last($history);
            if ($last===null||$agent!==$history[$last]['agent']) {
                $history[]=['agent'=>$agent,'steps'=>1];
            } else ++$history[$last]['steps'];
        }
        return ['version'=>1,'skill'=>$skill,'active'=>$this->owner($stage),'history'=>array_slice($history,-12)];
    }

    /** Internal work notes stay available for inspection without becoming dialogue. */
    public static function dialogue(array $messages): array
    {
        return array_values(array_filter($messages,static fn($m)=>
            ($m['text']??'')!==''&&empty($m['transient'])&&($m['channel']??'dialogue')==='dialogue'));
    }
}
