<?php
declare(strict_types=1);

namespace app\common\service\ai;

use RuntimeException;

final class ScriptAnalysisStreamFormatter
{
    public static function startSseHeaders(): void
    {
        ignore_user_abort(true);
        @set_time_limit(210);
        @ini_set('zlib.output_compression', '0');
        @ini_set('implicit_flush', '1');
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache, no-transform');
        header('Connection: keep-alive');
        header('X-Accel-Buffering: no');
        echo ": connected\n\n";
        @flush();
    }

    public static function sendSse(string $event, array $payload): void
    {
        if (connection_aborted()) {
            return;
        }
        echo "event: {$event}\n";
        echo 'data: ' . json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n\n";
        @flush();
    }

    public static function sendHeartbeat(): void
    {
        if (connection_aborted()) {
            return;
        }
        echo ": ping\n\n";
        @flush();
    }

    /** Extract a valid JSON object even if the model wraps it with markdown fences or prose. */
    public static function extractJsonObject(string $raw): array
    {
        $text = trim($raw);
        $text = preg_replace('/^```(?:json)?\s*|\s*```$/u', '', $text) ?? $text;
        $decoded = json_decode($text, true, 64);
        if (is_array($decoded) && !array_is_list($decoded)) {
            return $decoded;
        }
        $start = strpos($text, '{');
        $end = strrpos($text, '}');
        if ($start !== false && $end !== false && $end > $start) {
            $slice = substr($text, $start, $end - $start + 1);
            $decoded = json_decode($slice, true, 64);
            if (is_array($decoded) && !array_is_list($decoded)) {
                return $decoded;
            }
        }
        throw new RuntimeException('剧情分析返回格式不正确');
    }

    /**
     * Incrementally extract readable script & observation text from partial JSON output.
     *
     * @param array<int, array<string, mixed>> $images
     * @return array{text:string, observations:string}
     */
    public static function formatPreview(string $raw, array $images = [], string $pointLabel = '门店展示', string $refLabel = '门店参考'): array
    {
        $data = self::decodePartialJsonObject($raw);
        if (!$data) {
            return ['text' => '', 'observations' => ''];
        }
        $observations = '';
        if (isset($data['product_observations']) && is_string($data['product_observations'])) {
            $observations = trim($data['product_observations']);
        } elseif (isset($data['product_info']) && is_string($data['product_info'])) {
            $observations = trim($data['product_info']);
        }

        $script = is_array($data['script'] ?? null) ? $data['script'] : [];
        $slotMap = [];
        foreach ($images as $index => $image) {
            $slot = (string)($image['reference_slot_id'] ?? '');
            if ($slot !== '') {
                $slotMap[$slot] = '@图片' . ($index + 1);
            }
        }

        $parts = [];
        $summary = trim((string)($script['summary'] ?? ''));
        if ($summary !== '') {
            $parts[] = $summary;
        }
        if (is_array($script['characters'] ?? null)) {
            foreach ($script['characters'] as $char) {
                if (!is_array($char)) {
                    continue;
                }
                $name = trim((string)($char['name'] ?? ''));
                $appearance = trim((string)($char['appearance'] ?? ''));
                if ($name !== '' || $appearance !== '') {
                    $parts[] = $name !== '' && $appearance !== '' ? "{$name}：{$appearance}" : ($name ?: $appearance);
                }
            }
        }
        if (is_array($script['shots'] ?? null)) {
            foreach ($script['shots'] as $idx => $shot) {
                if (!is_array($shot)) {
                    continue;
                }
                $action = trim((string)($shot['action'] ?? ''));
                $dialogue = trim((string)($shot['dialogue'] ?? ''));
                $point = trim((string)($shot['product_point'] ?? ''));
                $camera = trim((string)($shot['camera'] ?? ''));
                $sound = trim((string)($shot['sound'] ?? ''));
                $hasTime = isset($shot['start']) && is_numeric($shot['start']) && isset($shot['end']) && is_numeric($shot['end']);
                if ($action === '' && $dialogue === '' && $point === '' && $camera === '' && $sound === '' && !$hasTime) {
                    continue;
                }
                $header = $hasTime
                    ? '【镜头' . ($idx + 1) . '｜' . $shot['start'] . '-' . $shot['end'] . '秒】'
                    : '【镜头' . ($idx + 1) . '】';
                $lines = [$header . $action];
                if ($dialogue !== '') {
                    $lines[] = '台词：' . $dialogue;
                }
                if ($point !== '') {
                    $lines[] = $pointLabel . '：' . $point;
                }
                if ($camera !== '') {
                    $lines[] = '镜头：' . $camera;
                }
                if ($sound !== '') {
                    $lines[] = '声音：' . $sound;
                }
                if (!empty($shot['source_slots']) && is_array($shot['source_slots']) && $slotMap) {
                    $refs = [];
                    foreach ($shot['source_slots'] as $slot) {
                        $key = (string)$slot;
                        if (isset($slotMap[$key])) {
                            $refs[] = $slotMap[$key];
                        }
                    }
                    if ($refs) {
                        $lines[] = $refLabel . '：' . implode('、', $refs);
                    }
                }
                $parts[] = implode("\n", $lines);
            }
        }
        $ending = trim((string)($script['ending'] ?? ''));
        if ($ending !== '') {
            $parts[] = $ending;
        }

        return [
            'text' => implode("\n\n", $parts),
            'observations' => $observations,
        ];
    }

    /** Repair a truncated JSON object prefix into a decodable associative array. */
    private static function decodePartialJsonObject(string $raw): array
    {
        $text = ltrim($raw);
        if (str_starts_with($text, '```')) {
            $text = preg_replace('/^```(?:json)?\s*/u', '', $text) ?? $text;
        }
        $start = strpos($text, '{');
        if ($start === false) {
            return [];
        }
        $slice = substr($text, $start);
        $direct = json_decode($slice, true, 64);
        if (is_array($direct) && !array_is_list($direct)) {
            return $direct;
        }

        $len = strlen($slice);
        $inString = false;
        $escape = false;
        $stack = [];
        for ($i = 0; $i < $len; $i++) {
            $ch = $slice[$i];
            if ($inString) {
                if ($escape) {
                    $escape = false;
                } elseif ($ch === '\\') {
                    $escape = true;
                } elseif ($ch === '"') {
                    $inString = false;
                }
                continue;
            }
            if ($ch === '"') {
                $inString = true;
            } elseif ($ch === '{') {
                $stack[] = '}';
            } elseif ($ch === '[') {
                $stack[] = ']';
            } elseif (($ch === '}' || $ch === ']') && $stack && end($stack) === $ch) {
                array_pop($stack);
            }
        }

        $candidate = $slice;
        if ($inString) {
            // Trim trailing incomplete escape sequence (e.g. `\` or `\u12`)
            $candidate = preg_replace('/\\\\(?:u[0-9a-fA-F]{0,3})?$/', '', $candidate) ?? $candidate;
            $candidate .= '"';
        }
        $candidate = rtrim($candidate);
        // If we ended right after an object property key or colon/comma, trim incomplete tail.
        $candidate = preg_replace('/,\s*$/', '', $candidate) ?? $candidate;
        if (preg_match('/:\s*$/', $candidate)) {
            $candidate .= 'null';
        } elseif ($stack && end($stack) === '}' && preg_match('/[{,]\s*"(?:[^"\\\\]|\\\\.)*"\s*$/', $candidate)) {
            $candidate .= ':null';
        } elseif (preg_match('/(?:^|[{,:\[])\s*(?:t|tr|tru|f|fa|fal|fals|n|nu|nul|-|\d+\.)$/', $candidate)) {
            $candidate = preg_replace('/([\{,:\[]\s*)(?:t|tr|tru|f|fa|fal|fals|n|nu|nul|-|\d+\.)$/', '$1null', $candidate) ?? $candidate;
        }
        $candidate = preg_replace('/,\s*$/', '', $candidate) ?? $candidate;
        while ($stack) {
            $candidate .= array_pop($stack);
        }

        $decoded = json_decode($candidate, true, 64);
        return is_array($decoded) && !array_is_list($decoded) ? $decoded : [];
    }
}
