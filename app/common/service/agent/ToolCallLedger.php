<?php
declare(strict_types=1);

namespace app\common\service\agent;

use InvalidArgumentException;
use LogicException;

/**
 * Per-inference-chain accounting. The immutable inputs identify a stable
 * effect, while a provider call ID only correlates a single receipt. The
 * application's persistent operation keys still protect across workers.
 */
final class ToolCallLedger
{
    private array $ids = [];
    private array $counts = [];
    private array $receipts = [];
    private array $redelivered = [];
    private ?string $lastObservation = null;
    private bool $repeated = false;
    private bool $wrote = false;

    public function __construct(private array $tools)
    {
        foreach ($tools as $name=>$tool) {
            if (!is_string($name) || trim($name)==='' || !is_bool($tool['read']??null)
                || !is_int($tool['limit']??null) || $tool['limit']<1 || !is_callable($tool['invoke']??null)
                || (isset($tool['validate']) && !is_callable($tool['validate']))) {
                throw new LogicException('Invalid tool registration');
            }
        }
    }

    public function hasEffect(): bool
    {
        return $this->wrote;
    }

    public function finishReply(mixed $text, callable $checkpoint): string
    {
        if (!is_string($text) || (trim($text)==='' && !$this->hasEffect())) {
            throw new InvalidArgumentException('未收到有效的正式回复，已停止后续操作。');
        }
        $checkpoint(true);
        return $text;
    }

    /** A string is terminal,
     * including an empty one when the long reader owns the next step. */
    public function step(array $calls, callable $checkpoint): array|string
    {
        // The reply is presentation metadata, never an input to a write
        // or its idempotency key. Only a registered verifier can release
        // it, and only for a single successful, synchronous effect.
        $call=$calls[0]??[];
        $name=$call['name']??null;
        $tool=is_string($name)?($this->tools[$name]??[]):[];
        $reply=$call['input']['reply_on_success']??null;
        $finish=count($calls)===1 && empty($tool['read']) && is_callable($tool['finish']??null)
            && is_string($reply) && trim($reply)!=='';
        if ($finish) unset($calls[0]['input']['reply_on_success']);
        $receipts = $this->dispatch($calls,$checkpoint);
        if ($receipts===null) return '';
        if ($finish && isset($receipts[$call['id']]['result'])) {
            $checkpoint(true);
            $answer=$tool['finish']($receipts[$call['id']]['result'],$reply);
            if (is_string($answer) && trim($answer)!=='') return $answer;
        }
        return $receipts;
    }

    /** Null means an asynchronous reader took over. Do not infer again. */
    public function dispatch(array $calls, callable $checkpoint): ?array
    {
        if (!array_is_list($calls) || count($calls)>16) throw new InvalidArgumentException('单轮工具调用不合法。');
        $reading = false;
        foreach ($calls as $call) {
            $id = $call['id']??null;
            $name = $call['name']??null;
            if (!is_string($id) || trim($id)==='' || isset($this->ids[$id])
                || !is_string($name) || !isset($this->tools[$name]) || !is_array($call['input']??null)) {
                throw new InvalidArgumentException('工具调用重复或超出本轮允许的范围。');
            }
            $this->ids[$id] = true;
            $reading = $reading || $this->tools[$name]['read'];
        }

        // Preflight every eligible argument before the first effect. A write
        // in the same model response as a read cannot be based on its result.
        $errors = [];
        $reserved = $this->counts;
        $duplicates = $this->redelivered;
        $keys = [];
        $batch = [];
        foreach ($calls as $call) {
            ['id'=>$id,'name'=>$name,'input'=>$args] = $call;
            $tool = $this->tools[$name];
            if ($reading && !$tool['read']) continue;
            if (isset($tool['validate']) && ($error=$tool['validate']($args))!==null) {
                $errors[$id] = $error;
                continue;
            }
            if (!$tool['read'] && !empty($tool['reusable'])) {
                $key = self::fingerprint([$name,$args]);
                $keys[$id] = $key;
                if (isset($this->receipts[$key]) || isset($batch[$key])) {
                    if (isset($duplicates[$key])) throw new InvalidArgumentException('该操作已有结果，请依据结果调整。');
                    $duplicates[$key] = true;
                    continue;
                }
                $batch[$key] = true;
            }
            $reserved[$name] = ($reserved[$name]??0)+1;
            if ($reserved[$name]>$tool['limit']) throw new InvalidArgumentException('已达到本轮工具调用上限。');
        }

        $failed = false;
        $results = [];
        $observations = [];
        foreach ($calls as $call) {
            ['id'=>$id,'name'=>$name,'input'=>$args] = $call;
            $tool = $this->tools[$name];
            $key = $keys[$id]??null;
            if ($errors) {
                $receipt = ['error'=>$errors[$id]??'同批参数有误，未执行。请修正后重新提交。'];
            } elseif (!$tool['read'] && $reading) {
                $receipt = ['error'=>'本批只读取资料。请先使用读取结果，再单独提交需要保存的操作。'];
            } elseif (!$tool['read'] && $failed) {
                $receipt = ['error'=>'同批操作未完成，本次操作未执行，请依据已有结果调整。'];
            } elseif ($key!==null && isset($this->receipts[$key])) {
                $checkpoint(false);
                $this->redelivered[$key] = true;
                $receipt = $this->receipts[$key];
            } else {
                $checkpoint(!$tool['read']);
                $this->counts[$name] = ($this->counts[$name]??0)+1;
                $receipt = $tool['invoke']($args);
                if (!empty($receipt['pending'])) return null;
                if (!is_array($receipt) || isset($receipt['result'])===isset($receipt['error'])) {
                    throw new LogicException('Missing or ambiguous tool receipt');
                }
                if (!$tool['read'] && isset($receipt['result'])) $this->wrote = true;
                // Re-deliver a refusal as well. A fresh call ID cannot turn
                // a failed stable operation into a retry with the same args.
                if ($key!==null) $this->receipts[$key] = $receipt;
            }
            $results[$id] = $receipt;
            if (isset($receipt['error'])) $failed = true;
            if ($tool['read'] || $errors) {
                $value = $receipt['result']??$receipt['error'];
                $observations[] = self::fingerprint([$name,$args,$value instanceof \Stringable ? (string)$value : $value]);
            }
        }
        // No-progress protection compares the returned evidence as well as
        // inputs. Live observations may legitimately change between reads.
        sort($observations);
        $snapshot = $observations ? self::fingerprint($observations) : null;
        $same = $snapshot!==null && $snapshot===$this->lastObservation;
        if ($same && $this->repeated) throw new InvalidArgumentException('连续操作没有获得新信息，已停止重复请求。');
        $this->lastObservation = $snapshot;
        $this->repeated = $same;
        return $results;
    }

    private static function fingerprint(array $values): string
    {
        return hash('sha256',serialize(self::canonical($values)));
    }

    private static function canonical(array $values): array
    {
        if (!array_is_list($values)) ksort($values,SORT_STRING);
        foreach ($values as $key=>$value) if (is_array($value)) $values[$key] = self::canonical($value);
        return $values;
    }
}
