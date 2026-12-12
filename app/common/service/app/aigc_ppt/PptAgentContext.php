<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use app\common\service\open_platform\{OpenException, OpenSchema};
use app\common\service\power\TextModelCapacity;
use InvalidArgumentException;
use JsonException;
use stdClass;

/** Keeps tool protocol exchanges atomic when fitting a PPT edit to the market model. */
final class PptAgentContext
{
    public static function prepare(array $messages, string $system, array $tools, array $model, bool $smart = false): array
    {
        $messages = self::compact($messages);
        $limits = TextModelCapacity::metadata($model);
        $window = $limits['context_window'] ?: 32768;
        $output = TextModelCapacity::output($model, $smart ? 16384 : 4096);
        $minimum = min($output, $smart ? 1024 : 512);
        $margin = max(256, min(4096, intdiv($window, 20)));
        $inputLimit = $limits['max_input_tokens'] ?: $window;
        $historyEnd = self::latestUser($messages);
        while (true) {
            $body = json_encode([$system, $messages, $tools], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $input = (int)ceil(strlen($body) / 3);
            $available = $window - $margin - $input;
            if (($available >= $output && $input <= $inputLimit) || $historyEnd === 0) break;
            // Previous user turns consist only of a user message and its saved reply.
            $next = 1;
            while ($next < $historyEnd && $messages[$next]['role'] !== 'user') ++$next;
            array_splice($messages, 0, $next);
            $historyEnd -= $next;
        }
        if ($available < $minimum || $input > $inputLimit) {
            throw new InvalidArgumentException('当前选区和工具结果超出模型上下文，请缩小编辑范围。');
        }
        return ['messages'=>$messages, 'max_tokens'=>min($output, $available)];
    }

    private static function latestUser(array $messages): int
    {
        for ($index = count($messages) - 1; $index > 0; --$index) {
            if ($messages[$index]['role'] === 'user') return $index;
        }
        return 0;
    }

    private static function compact(array $messages): array
    {
        $groups = [];
        for ($i = self::latestUser($messages) + 1, $count = count($messages); $i < $count; ++$i) {
            $calls = $messages[$i]['tool_calls'] ?? [];
            if ($messages[$i]['role'] !== 'assistant' || !$calls) continue;
            $end = $i + 1;
            while ($end < $count && $messages[$end]['role'] === 'tool') ++$end;
            $results = array_slice($messages, $i + 1, $end - $i - 1);
            if (array_column($calls, 'id') !== array_column($results, 'tool_call_id')) continue;
            $groups[] = [$i, $end - $i, $calls, $results];
            $i = $end - 1;
        }
        array_pop($groups);
        foreach (array_reverse($groups) as [$start, $length, $calls, $results]) {
            $receipts = array_map(self::receipt(...), $calls, $results);
            array_splice($messages, $start, $length, [[
                'role'=>'assistant',
                'content'=>'Earlier tool results (already executed; re-read current targets if details are needed): '
                    .json_encode($receipts, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]]);
        }
        return $messages;
    }

    private static function receipt(array $call, array $response): array
    {
        $name = $call['function']['name'];
        $payload = json_decode($response['content'], true);
        $result = $payload['result'] ?? [];
        $summary = ['tool'=>$name, 'ok'=>($payload['ok'] ?? false) === true];
        $target = (array)($result['slide'] ?? []) + (array)$result;
        foreach (['index','layoutId','elementPath','saved','updated','added','deleted','imageStatus'] as $key) {
            $value = $target[$key] ?? null;
            if (is_int($value) || is_bool($value)) $summary[$key] = $value;
            if (is_string($value)) $summary[$key] = mb_substr($value, 0, 160);
        }
        if ($name === 'generateAssets' && $summary['ok']) {
            foreach ($result['assets'] ?? [] as $asset) {
                $url = $asset['url'] ?? '';
                if (is_string($url) && preg_match('~^ppt-asset://[a-z0-9_-]{1,64}$~D', $url)) {
                    $summary['pendingImage'] = $url;
                    break;
                }
            }
        }
        return $summary;
    }

    /** Validate the entire provider batch before dispatching its first tool. */
    public static function calls(array $result, array $tools, int $remaining, int $maxTokens, bool $smart = false): ?array
    {
        $finish = strtolower((string)($result['finish_reason'] ?? ''));
        $protocol = $result['protocol_evidence'] ?? [];
        $terminal = strtolower((string)($protocol['terminal_status'] ?? ''));
        $billing = $result['billing']['billing_status'] ?? 'settled';
        $invalid = ['length','max_tokens','max_output_tokens','incomplete','in_progress','failed','content_filter','refusal','safety'];
        $max = (int)($result['effective_max_tokens'] ?? 0) ?: $maxTokens;
        $used = (int)($result['usage']['completion_tokens'] ?? 0);
        if ($billing !== 'settled' || ($protocol['terminal_seen'] ?? true) === false
            || in_array($finish, $invalid, true) || in_array($terminal, $invalid, true)
            || ($finish === '' && $max > 0 && $used >= $max)) return null;

        $calls = $result['tool_calls'] ?? [];
        if (!is_array($calls) || count($calls) > $remaining) return null;
        if (!$calls && (in_array($finish, ['tool_calls','tool_use','function_call'], true)
            || in_array($terminal, ['tool_calls','tool_use','function_call'], true)
            || ($result['content_source'] ?? '') === 'reasoning')) return null;

        $schemas = array_column(array_column($tools, 'function'), 'parameters', 'name');
        $validated = [];
        $seen = [];
        foreach ($calls as $call) {
            if (!is_array($call) || !is_array($call['function'] ?? null)) return null;
            $id = $call['id'] ?? null;
            $name = $call['function']['name'] ?? null;
            if (!is_string($id) || trim($id) === '' || isset($seen[$id])
                || !is_string($name) || !isset($schemas[$name])) return null;
            try {
                $arguments = $call['function']['arguments'] ?? '{}';
                if (is_array($arguments) && ($arguments === [] || !array_is_list($arguments))) $arguments = (object)$arguments;
                $encoded = is_string($arguments) ? ($arguments === '' ? '{}' : $arguments)
                    : json_encode($arguments, JSON_THROW_ON_ERROR);
                $object = json_decode($encoded, false, 32, JSON_THROW_ON_ERROR);
                if (!$object instanceof stdClass) return null;
                if ($smart && $name === 'getSlideAtIndex'
                    && (($object->elementPath ?? null) === '' || ($object->componentId ?? null) === '')) {
                    // A blank Smart discovery hint means no hint. The selected edit scope is independent.
                    foreach (['elementPath', 'componentId'] as $hint) {
                        if (($object->$hint ?? null) === '') $object->$hint = null;
                    }
                    $call['function']['arguments'] = $encoded = json_encode($object, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                }
                $schema = $schemas[$name];
                // Nullable discovery hints are optional in both existing editors.
                foreach ($schema['required'] ?? [] as $key => $field) {
                    if (property_exists($object, $field)) continue;
                    try {
                        OpenSchema::validate(null, $schema['properties'][$field]);
                        unset($schema['required'][$key]);
                    } catch (OpenException) {
                        // The schema check below reports an absent required value.
                    }
                }
                OpenSchema::validate($object, $schema, strictObjects:true);
                $validated[] = [$call, json_decode($encoded, true, 32, JSON_THROW_ON_ERROR)];
            } catch (JsonException|OpenException) {
                return null;
            }
            $seen[$id] = true;
        }
        return $validated;
    }
}
