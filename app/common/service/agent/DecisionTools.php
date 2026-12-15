<?php
declare(strict_types=1);

namespace app\common\service\agent;

use InvalidArgumentException;
use JsonException;
use LogicException;
use stdClass;

/**
 * Native model transport for ONE decision. Functions bind to a server-owned
 * action, never to a PHP callable or a name supplied by the model. This
 * registry can decode an intent, but has no way to execute it.
 */
final class DecisionTools
{
    private array $bindings = [];
    private array $functions = [];

    public function __construct(public readonly bool $requiresChoice = false) {}

    public static function object(array $properties, array $required = []): array
    {
        return ['type'=>'object', 'properties'=>(object)$properties,
            'required'=>$required, 'additionalProperties'=>false];
    }

    public function register(string $name, string $description, array $schema, array $binding): void
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,63}$/D', $name) || isset($this->bindings[$name])
            || !isset($binding['action']) || ($schema['type']??'') !== 'object'
            || array_intersect_key($binding, (array)$schema['properties'])) {
            throw new LogicException('Invalid decision registration');
        }
        $this->bindings[$name] = $binding;
        $this->functions[$name] = ['name'=>$name, 'description'=>$description, 'parameters'=>$schema];
    }

    public function schemas(): array
    {
        return array_map(static fn(array $function): array => ['type'=>'function','function'=>$function],
            array_values($this->functions));
    }

    /** A name appearing in a streamed call can only inform progress. */
    public function activity(string $name): ?string
    {
        return TurnDecision::activityFor($this->bindings[$name]['action']??'');
    }

    /** Even syntactically valid arguments are provisional if the provider
     * stopped at an output cap. Never repair or re-send a billed response. */
    public static function requireComplete(array $result): void
    {
        $reason=$result['finish_reason']??'';
        if (in_array($reason,['length','max_tokens','max_output_tokens'],true)) {
            throw new InvalidArgumentException('模型回复达到输出上限，本次回复不完整。请缩短要求或分段继续。');
        }
        if (!in_array($reason,['','stop','end_turn','stop_sequence','completed','tool_calls','tool_use'],true)
            || (in_array($reason,['tool_calls','tool_use'],true) && empty($result['tool_calls']))) {
            throw new InvalidArgumentException('模型没有完整返回本次结果，请核对后再继续。');
        }
    }

    public function decode(TurnDecision $menu, array $result): array
    {
        self::requireComplete($result);
        $calls = $result['tool_calls'] ?? [];
        $reason = $result['finish_reason'] ?? '';
        if (!is_array($calls) || !array_is_list($calls) || count($calls)>1) throw self::invalid();
        if (!$calls) {
            if ($this->requiresChoice) throw self::invalid();
            $text = $result['content'] ?? '';
            if (($result['content_source']??'content') !== 'content' || !is_string($text) || trim($text)===''
                || !in_array($reason, ['', 'stop', 'end_turn', 'stop_sequence', 'completed'], true)) {
                throw self::invalid();
            }
            // A reply may be code, JSON, or even a verbatim example of a tool
            // call. Never parse or truncate the user's requested output.
            return $menu->accept((object)['action'=>'reply', 'text'=>$text]);
        }
        $call = $calls[0];
        $name = $call['function']['name'] ?? null;
        $raw = $call['function']['arguments'] ?? null;
        if (!is_string($call['id']??null) || trim($call['id'])==='' || ($call['type']??'function')!=='function'
            || !is_string($name) || !isset($this->bindings[$name]) || !is_string($raw)
            || !in_array($reason, ['tool_calls', 'tool_use', 'stop', 'end_turn', 'completed'], true)) {
            throw self::invalid();
        }
        try {
            $args = json_decode($raw, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw self::invalid();
        }
        self::validate($args, $this->functions[$name]['parameters']);
        $decision=$this->bindings[$name] + (array)$args;
        if ($decision['action']==='create' && !$menu->policy) {
            // An incomplete or unsupported authorization can still yield an
            // editable proposal. Never pass a citation to a media provider.
            if (!$menu->citesRequest($decision['authorization']??'')) $decision['action']='draft';
            unset($decision['authorization']);
        }
        return $menu->accept((object)$decision);
    }

    /** Re-admit a locally prepared preview through today's draft schema.
     * An old choice can never restore authority, goals or more steps. */
    public function review(TurnDecision $menu, array $candidate): array
    {
        if (($candidate['action']??null)!=='draft' || !is_array($candidate['parameters']??null)
            || array_diff_key($candidate,array_flip(['action','tool','title','parameters','summary']))) throw self::invalid();
        foreach ($this->bindings as $name=>$binding) {
            if ($binding['action']!=='draft' || ($candidate['tool']??null)!==$binding['tool']) continue;
            $args=['title'=>$candidate['title']??null,'parameters'=>(object)$candidate['parameters'],
                'summary'=>$candidate['summary']??null];
            self::validate((object)$args,$this->functions[$name]['parameters']);
            return $menu->accept((object)($binding+$args));
        }
        throw self::invalid();
    }

    /** Strict subset used by our native functions. No coercion from model
     * strings, no undeclared field, and no assumption of vendor enforcement.
     * Domain validators separately re-check prices, options and ownership. */
    public static function validate(mixed $value, array $rule): void
    {
        $matches = match ($rule['type']??'') {
            'object' => $value instanceof stdClass,
            'array' => is_array($value),
            'string' => is_string($value),
            'integer' => is_int($value),
            'number' => is_int($value) || (is_float($value) && is_finite($value)),
            'boolean' => is_bool($value),
            default => false,
        };
        if (!$matches || (isset($rule['enum']) && !in_array($value, $rule['enum'], true))) throw self::invalid();
        if (is_array($value)) {
            if (count($value)>($rule['maxItems']??PHP_INT_MAX)) throw self::invalid();
            foreach ($value as $item) self::validate($item, $rule['items']);
        } elseif ($value instanceof stdClass) {
            $fields = (array)($rule['properties']??[]);
            if (array_diff($rule['required']??[], array_keys((array)$value))) throw self::invalid();
            foreach ($value as $key=>$item) {
                $field = $fields[$key] ?? $rule['additionalProperties'] ?? false;
                if (!is_array($field)) throw self::invalid();
                self::validate($item, $field);
            }
        }
    }

    private static function invalid(): InvalidArgumentException
    {
        return new InvalidArgumentException('这次回复没有完整说明要执行的操作，未提交任务。');
    }
}
