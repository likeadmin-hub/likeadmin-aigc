<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Match the authored components' capacity to the evidence in the reviewed slide. */
final class PptCatalogFit
{
    /** English character limits alone cannot prevent CJK titles from colliding with the next flex item. */
    public static function fitHeadings(array $layout): array
    {
        return PptCatalogSlide::mapLayout($layout, static function (array $node): array {
            if ($node['type'] !== 'text' || !empty($node['decorative'])
                || !preg_match('/(?:^|_)(?:title|heading|headline)(?:_text)?$/iD', $node['name'] ?? '')) return $node;
            $text = trim(implode('', array_column($node['runs'] ?? [], 'text')));
            if (!preg_match('/[\p{Han}\p{Hangul}\p{Hiragana}\p{Katakana}]/u', $text)) return $node;
            $width = (float)($node['size']['width'] ?? 0);
            $height = (float)($node['size']['height'] ?? 0);
            $base = (float)($node['font']['size'] ?? 0);
            $largest = $base;
            foreach ($node['runs'] as $run) $largest = max($largest, (float)($run['font']['size'] ?? 0));
            if ($width <= 0 || $height <= 0 || $largest < 16 || $largest > 600) return $node;
            $lines = array_map(static fn($s)=>mb_strwidth($s)/2, preg_split('/\R/u', $text));
            $lineHeight = (float)($node['font']['line_height'] ?? 1.15);
            if ($lineHeight <= 0 || $lineHeight > 3) return $node;
            $spacing = max(0, (float)($node['font']['letter_spacing'] ?? 0));
            $fits = static function(float $size) use ($width,$height,$lines,$lineHeight,$spacing): bool {
                $columns = floor($width / ($size + $spacing));
                if (!$columns) return false;
                $count = 0;
                foreach ($lines as $length) $count += max(1, (int)ceil($length / $columns));
                return $count * $size * $lineHeight <= $height + 1;
            };
            if ($fits($largest)) return $node;
            for ($size=(int)floor($largest); $size>14 && !$fits($size); --$size) {}
            $ratio = $size / $largest;
            $scale = static function(array &$font) use ($ratio): void {
                if (isset($font['size'])) $font['size'] = floor($font['size'] * $ratio * 100) / 100;
                if (isset($font['letter_spacing'])) $font['letter_spacing'] = round($font['letter_spacing'] * $ratio, 2);
            };
            if (isset($node['font'])) $scale($node['font']);
            foreach ($node['runs'] as &$run) if (isset($run['font'])) $scale($run['font']);
            unset($run);
            return $node;
        });
    }

    public static function steps(array $outline, array $passages): array
    {
        $body = ($outline['summary'] ?? '')."\n".($outline['title'] ?? '');
        $found = [];
        foreach ($passages as $line) {
            if (!str_contains($body, $line) || !preg_match('/^([^：:]{2,80})[：:]\s*(.+)$/u', $line, $m)) continue;
            if (!preg_match('/工作|步骤|步驟|事项|任务|任务清单|举措|安排|actions?|tasks?|steps?|priorities/i', $m[1])) continue;
            $items = preg_split('/\s*(?:[、，,；;]|\band\b)\s*/iu', preg_replace('/[。.!！]+$/u', '', $m[2]));
            if (count($items) < 2 || count($items) > 10 || array_filter($items, static fn(string $s): bool =>
                mb_strlen($s) < 2 || mb_strlen($s) > 60)) continue;
            $found[] = $items;
        }
        return count($found) === 1 ? $found[0] : [];
    }

    public static function stepArray(array $schema): bool
    {
        if (($schema['type'] ?? '') !== 'array') return false;
        $keys = json_encode($schema['items']['properties'] ?? []);
        return preg_match('/"(?:step|stage)_(?:heading|description|marker|number|index)"/i', $keys) === 1;
    }

    public static function fitStepCount(array $schema, int $count): array
    {
        if (!$count) return $schema;
        if (self::stepArray($schema) && $count <= ($schema['maxItems'] ?? 10)) {
            $schema['minItems'] = $schema['maxItems'] = $count;
        }
        foreach ($schema['properties'] ?? [] as $key=>$field) $schema['properties'][$key] = self::fitStepCount($field, $count);
        return $schema;
    }

    /** A partially populated provider response still needs one editable group per source action. */
    public static function stepItems(array $content, array $schema, array $steps): array
    {
        foreach ($schema['properties'] ?? [] as $key=>$field) {
            if (self::stepArray($field) && count($steps) <= ($field['maxItems'] ?? 10)) {
                $items = is_array($content[$key] ?? null) && array_is_list($content[$key]) ? $content[$key] : [];
                $content[$key] = array_pad(array_slice($items, 0, count($steps)), count($steps), []);
            } elseif (isset($field['properties'])) {
                $child = self::stepItems(is_array($content[$key] ?? null) ? $content[$key] : [], $field, $steps);
                if ($child) $content[$key] = $child;
            }
        }
        return $content;
    }
}
