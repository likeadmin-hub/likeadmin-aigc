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
    public static function decide(TurnDecision $menu,callable $generate,callable $preview,callable $superseded,?callable $activity=null): ?array
    {
        $buffer='';$visible='';$last=0.0;$action=null;
        $result=$generate(static function(string $event,array $data)use(&$buffer,&$visible,&$last,&$action,$menu,$preview,$activity): void {
            if ($event!=='delta'||($action!==null&&!in_array($action,['reply','clarify'],true))) return;
            $buffer.=(string)($data['delta']??'');
            if ($action===null) {
                $action=$menu->streamAction($buffer);
                if ($action===null) {
                    if (strlen($buffer)>256) $action='unknown';
                    return;
                }
                if (!in_array($action,['reply','clarify'],true)) {
                    if ($activity&&in_array($action,['draft','create','document'],true)) $activity($action==='document'?'document':'proposal');
                    $buffer='';
                    return;
                }
            }
            if (microtime(true)-$last<0.15) return;
            $text=TurnDecision::replyPrefix($buffer);
            if ($text===null||$text===$visible||!str_starts_with($text,$visible)) return;
            // JSON framing, split escapes and partial code points must not
            // consume the first visible update's throttle window.
            $last=microtime(true);
            $preview($text,false);
            $visible=$text;
        });
        if ($superseded(false)) return null;
        try {
            if (!empty($result['tool_calls'])||($result['content_source']??'content')==='reasoning'
                ||!is_string($result['content']??null)) {
                throw new InvalidArgumentException('未收到有效的正式回复，没有执行操作。');
            }
            $choice=$menu->decode($result['content']);
        } catch (InvalidArgumentException $error) {
            if ($visible!=='') $preview('',true);
            throw $error;
        }
        if ($visible!==''&&(!in_array($choice['action'],['reply','clarify'],true)||!str_starts_with($choice['text'],$visible))) {
            $preview('',false);
        }
        if ($choice['action']!=='handoff'&&$superseded(true)) return null;
        return $choice;
    }

    /** Map arguments are unordered, list positions and scalar types are
     * significant. Only tools explicitly promising a stable receipt opt in. */
    private static function canonical(array $input): array
    {
        if (!array_is_list($input)) ksort($input,SORT_STRING);
        foreach ($input as $key=>$value) if (is_array($value)) $input[$key]=self::canonical($value);
        return $input;
    }

    /**
     * Model and tools exchange correlated receipts through a transport adapter.
     * The application controls registration, metering and the atomic seal before
     * a write. Pending readers yield to their durable worker without inventing
     * a completion message or consuming another inference.
     *
     * @param array<string,array{limit:int,read:bool,invoke:callable,reusable?:bool}> $tools
     * @param callable():array $model Returns text and a list of id/name/input calls.
     * @param callable(array):void $observe Appends one complete batch of receipts.
     * @param callable(bool):void $checkpoint Throws on cancellation or a newer goal.
     */
    public static function runTools(array $tools,callable $model,callable $observe,callable $checkpoint): string
    {
        $seen=[];$counts=[];$saved=[];$repeated=[];
        for ($round=0;$round<24;$round++) {
            $checkpoint(false);
            $turn=$model();
            $calls=$turn['calls'];
            if (!$calls) {
                $checkpoint(true);
                return $turn['text'];
            }
            // Validate the entire batch before running any of its tools.
            if (!array_is_list($calls)||count($calls)>16) throw new InvalidArgumentException('单轮工具调用过多。');
            $hasRead=false;$keys=[];$batch=[];
            foreach ($calls as $call) {
                $id=$call['id'];$name=$call['name'];
                if (!is_string($id)||$id===''||isset($seen[$id])||!isset($tools[$name])||!is_array($call['input'])) {
                    throw new InvalidArgumentException('工具调用重复或超出本轮允许的范围。');
                }
                $seen[$id]=true;
                $hasRead=$hasRead||$tools[$name]['read'];
                if (!$tools[$name]['read']&&!empty($tools[$name]['reusable'])) {
                    $key=hash('sha256',serialize([$name,self::canonical($call['input'])]));
                    $keys[$id]=$key;
                    if (isset($saved[$key])||isset($batch[$key])) {
                        if (isset($repeated[$key])) throw new InvalidArgumentException('该操作已完成，请使用已有结果。');
                        $repeated[$key]=true;
                        continue;
                    }
                    $batch[$key]=true;
                }
                $counts[$name]=($counts[$name]??0)+1;
                if ($counts[$name]>$tools[$name]['limit']) throw new InvalidArgumentException('已达到本轮工具调用上限。');
            }
            $results=[];$pending=false;$failed=false;
            foreach ($calls as $call) {
                $tool=$tools[$call['name']];
                // Calls in one model output cannot depend on a receipt that
                // did not yet exist, regardless of their serialization order.
                if (!$tool['read']&&$hasRead) {
                    $results[$call['id']]=['error'=>'本批只读取资料。请先使用读取结果，再单独提交需要保存的操作。'];
                    continue;
                }
                if (!$tool['read']&&$failed) {
                    $results[$call['id']]=['error'=>'同批操作未完成，本次操作未执行，请依据已有结果调整。'];
                    continue;
                }
                $checkpoint(!$tool['read']);
                // A model may restate the same write with a fresh call ID.
                // Return its real receipt once, never replay the side effect.
                $key=$keys[$call['id']]??null;
                if ($key!==null&&isset($saved[$key])) {
                    $results[$call['id']]=$saved[$key];
                    continue;
                }
                $receipt=$tool['invoke']($call['input']);
                if ($key!==null&&isset($receipt['result'])&&!isset($receipt['error'])&&empty($receipt['pending'])) {
                    $saved[$key]=$receipt;
                }
                $results[$call['id']]=$receipt;
                $pending=$pending||!empty($receipt['pending']);
                $failed=$failed||isset($receipt['error']);
            }
            if ($pending) return '';
            $observe($results);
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
