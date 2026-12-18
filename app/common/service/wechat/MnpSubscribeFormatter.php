<?php

namespace app\common\service\wechat;

/**
 * Parses WeChat subscribe template content and sanitizes outbound field values
 * to conform strictly to WeChat's subscribeMessage field rules (preventing 47003).
 */
final class MnpSubscribeFormatter
{
    /**
     * Parses raw WeChat template content like:
     * "订单编号:{{character_string1.DATA}}\n支付金额:{{amount2.DATA}}"
     *
     * @return array<int, array{key:string, label:string, rule:string}>
     */
    public static function parseTemplateFields(string $content): array
    {
        $fields = [];
        $lines = preg_split('/\r?\n/', trim($content)) ?: [];
        foreach ($lines as $line) {
            if (!preg_match('/\{\{\s*([a-z_]+[0-9]+)\.DATA\s*\}\}/i', $line, $m)) {
                continue;
            }
            $key = $m[1];
            $label = trim(preg_replace('/\{\{.*?\}\}/', '', $line) ?? '');
            $label = trim($label, " \t\n\r\0\x0B:：");
            $rule = preg_replace('/[0-9]+$/', '', $key) ?: 'thing';
            $fields[] = [
                'key' => $key,
                'label' => $label !== '' ? $label : $key,
                'rule' => strtolower($rule),
            ];
        }
        return $fields;
    }

    /**
     * Automatically builds field_mapping from parsed WeChat fields and scene catalog metadata.
     *
     * @return array<int, array{key:string, label:string, rule:string, value:string}>
     */
    public static function autoBuildMapping(string $sceneKey, string $templateContent): array
    {
        $scene = MnpSubscribeSceneCatalog::get($sceneKey);
        $fields = self::parseTemplateFields($templateContent);
        if (!$fields || !$scene) {
            return [];
        }
        $slots = $scene['semantic_slots'] ?? [];
        $availableVars = $scene['available_vars'] ?? [];
        $usedVars = [];
        $mapping = [];

        foreach ($fields as $field) {
            $matchedVar = '';
            $label = $field['label'];
            $rule = $field['rule'];

            // 1. Semantic label match
            foreach ($slots as $slot) {
                $varName = (string)$slot['var'];
                foreach ((array)$slot['match'] as $kw) {
                    if ($kw !== '' && mb_stripos($label, (string)$kw) !== false) {
                        $matchedVar = $varName;
                        break 2;
                    }
                }
            }

            // 2. Fallback by WeChat field rule type
            if ($matchedVar === '') {
                foreach ($availableVars as $varMeta) {
                    $vKey = (string)$varMeta['key'];
                    if (in_array($vKey, $usedVars, true)) {
                        continue;
                    }
                    if (($varMeta['rule'] ?? '') === $rule) {
                        $matchedVar = $vKey;
                        break;
                    }
                }
            }

            // 3. Final fallback to first unused variable
            if ($matchedVar === '') {
                foreach ($availableVars as $varMeta) {
                    $vKey = (string)$varMeta['key'];
                    if (!in_array($vKey, $usedVars, true)) {
                        $matchedVar = $vKey;
                        break;
                    }
                }
            }

            if ($matchedVar !== '') {
                $usedVars[] = $matchedVar;
            }

            $mapping[] = [
                'key' => $field['key'],
                'label' => $label,
                'rule' => $rule,
                'value' => $matchedVar !== '' ? ('{' . $matchedVar . '}') : '',
            ];
        }

        return $mapping;
    }

    /**
     * Selects 2~5 best kid values from WeChat public template keywords for a scene.
     *
     * @param array<int, array<string, mixed>> $keywords
     * @return int[]
     */
    public static function pickKidList(string $sceneKey, array $keywords): array
    {
        $scene = MnpSubscribeSceneCatalog::get($sceneKey);
        if (!$scene || !$keywords) {
            return [];
        }
        $picked = [];
        foreach ((array)($scene['semantic_slots'] ?? []) as $slot) {
            if (count($picked) >= 5) {
                break;
            }
            foreach ($keywords as $kw) {
                $kid = (int)($kw['kid'] ?? 0);
                if ($kid <= 0 || in_array($kid, $picked, true)) {
                    continue;
                }
                $name = (string)($kw['name'] ?? '');
                foreach ((array)$slot['match'] as $needle) {
                    if ($needle !== '' && mb_stripos($name, (string)$needle) !== false) {
                        $picked[] = $kid;
                        break 2;
                    }
                }
            }
        }
        // WeChat requires at least 2 keywords and at most 5
        foreach ($keywords as $kw) {
            if (count($picked) >= 3) {
                break;
            }
            $kid = (int)($kw['kid'] ?? 0);
            if ($kid > 0 && !in_array($kid, $picked, true)) {
                $picked[] = $kid;
            }
        }
        return array_slice($picked, 0, 5);
    }

    /**
     * Renders and sanitizes outbound WeChat `data` object from field mapping and runtime vars.
     *
     * @param array<int, array<string, mixed>> $fieldMapping
     * @param array<string, mixed> $vars
     * @return array<string, array{value:string}>
     */
    public static function buildPayloadData(array $fieldMapping, array $vars): array
    {
        $data = [];
        foreach ($fieldMapping as $item) {
            $key = trim((string)($item['key'] ?? ''));
            if ($key === '') {
                continue;
            }
            $rule = strtolower(trim((string)($item['rule'] ?? '')));
            if ($rule === '') {
                $rule = strtolower(preg_replace('/[0-9]+$/', '', $key) ?: 'thing');
            }
            $template = (string)($item['value'] ?? '');
            $rendered = preg_replace_callback('/\{([a-zA-Z0-9_]+)\}/', static function (array $m) use ($vars): string {
                $k = $m[1];
                return isset($vars[$k]) ? (string)$vars[$k] : '';
            }, $template) ?? $template;

            $data[$key] = ['value' => self::sanitizeByRule($rule, $rendered)];
        }
        return $data;
    }

    public static function sanitizeByRule(string $rule, string $value): string
    {
        $clean = trim((string)preg_replace('/[\r\n\t\x00-\x1F\x7F]+/u', ' ', $value));
        $clean = trim((string)preg_replace('/\s{2,}/u', ' ', $clean));

        return match ($rule) {
            'phrase' => self::sanitizePhrase($clean),
            'character_string' => self::sanitizeCharacterString($clean),
            'amount' => self::sanitizeAmount($clean),
            'time' => self::sanitizeTime($clean),
            'date' => self::sanitizeDate($clean),
            'number' => self::sanitizeNumber($clean),
            'name' => self::truncate($clean !== '' ? $clean : '用户', 10),
            'phone_number' => self::sanitizePhone($clean),
            default => self::truncate($clean !== '' ? $clean : '暂无说明', 20),
        };
    }

    private static function sanitizePhrase(string $value): string
    {
        // WeChat phrase strictly allows <= 5 Chinese characters only
        $chinese = preg_replace('/[^\x{4e00}-\x{9fa5}]/u', '', $value) ?? '';
        if ($chinese === '') {
            return '已完成';
        }
        return mb_substr($chinese, 0, 5, 'UTF-8');
    }

    private static function sanitizeCharacterString(string $value): string
    {
        $ascii = preg_replace('/[^a-zA-Z0-9_\-\.:\/#]/', '', $value) ?? '';
        if ($ascii === '') {
            return 'N/A';
        }
        return substr($ascii, 0, 32);
    }

    private static function sanitizeAmount(string $value): string
    {
        if (preg_match('/([0-9]+(?:\.[0-9]+)?)/', $value, $m)) {
            $num = number_format((float)$m[1], 2, '.', '');
            return '¥' . $num;
        }
        return '¥0.00';
    }

    private static function sanitizeTime(string $value): string
    {
        if (preg_match('/^\d{4}年\d{1,2}月\d{1,2}日\s+\d{2}:\d{2}/u', $value)) {
            return $value;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}(:\d{2})?$/', $value)) {
            return $value;
        }
        $ts = is_numeric($value) ? (int)$value : strtotime($value);
        if (!$ts || $ts <= 0) {
            $ts = time();
        }
        return date('Y年m月d日 H:i', $ts);
    }

    private static function sanitizeDate(string $value): string
    {
        $ts = is_numeric($value) ? (int)$value : strtotime($value);
        if (!$ts || $ts <= 0) {
            $ts = time();
        }
        return date('Y年m月d日', $ts);
    }

    private static function sanitizeNumber(string $value): string
    {
        $digits = preg_replace('/[^0-9.]/', '', $value) ?? '';
        return $digits !== '' ? substr($digits, 0, 32) : '0';
    }

    private static function sanitizePhone(string $value): string
    {
        $digits = preg_replace('/[^0-9+\-]/', '', $value) ?? '';
        return $digits !== '' ? substr($digits, 0, 17) : '0000000';
    }

    private static function truncate(string $value, int $maxChars): string
    {
        if (mb_strlen($value, 'UTF-8') <= $maxChars) {
            return $value;
        }
        return mb_substr($value, 0, max(1, $maxChars - 3), 'UTF-8') . '...';
    }
}
