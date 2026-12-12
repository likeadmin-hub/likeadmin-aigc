<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Match the authored components' capacity to the evidence in the reviewed slide. */
final class PptCatalogFit
{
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
