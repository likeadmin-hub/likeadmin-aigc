<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Apply Presenton V2 component content to the authored layout before validating text, datasets and assets. */
final class PptTemplateContent
{
    public static function hydrate(array $layout, array $content, array $contract): array
    {
        $properties = $contract['schema']['properties'];
        if (!array_intersect_key($content, $properties)) {
            throw new InvalidArgumentException('模型返回的演示稿格式有误，请重试');
        }
        $ids = [];
        foreach ($layout['components'] as $i=>$component) $ids[] = $component['id'] ?? "component_$i";
        $counts = array_count_values($ids);
        $seen = $keys = [];
        foreach ($ids as $i=>$id) {
            $index = $seen[$id] ?? 0;
            $base = $counts[$id] > 1 ? $id.'_'.$index : $id;
            $key = $base;
            for ($suffix = 1; isset($keys[$key]); ++$suffix) $key = $base.'_'.$suffix;
            $keys[$key] = true;
            $seen[$id] = $index + 1;
            $component = $layout['components'][$i];
            $values = $content[$key] ?? [];
            if (!is_array($values)) continue;
            $elements = $component['elements'] ?? [];
            $schema = $properties[$key] ?? [];
            $repeat = $contract['repeats'][$i] ?? null;
            $layout['components'][$i]['elements'] = $repeat !== null && is_array($values[$repeat] ?? null)
                ? self::repeat($elements, $values[$repeat], $schema['properties'][$repeat] ?? [], true)
                : self::elements($elements, $values, $schema);
        }
        return $layout;
    }

    private static function elements(array $elements, array $content, array $schema): array
    {
        $seen = [];
        foreach ($elements as &$element) $element = self::element($element, $content, $schema, $seen);
        return $elements;
    }

    private static function repeat(array $children, array $items, array $schema, bool $center): array
    {
        if (!$children || !array_is_list($items)) return $children;
        $items = array_slice($items, 0, $schema['maxItems'] ?? count($children));
        $start = $center ? max(0, intdiv(count($children) - count($items), 2)) : 0;
        $result = [];
        foreach ($items as $index=>$item) {
            $child = $children[min($start + $index, count($children) - 1)];
            unset($child['__presenton_manual_position']);
            if ($index >= count($children)) $child = self::renameRepeat($child, $index + 1);
            $seen = [];
            $child = self::element($child, $item, $schema['items'] ?? [], $seen, true);
            $result[] = self::numberStep($child, $index + 1);
        }
        return $result;
    }

    private static function numberStep(array $node, int $position): array
    {
        if (($node['type'] ?? '') === 'text' && preg_match('/^(?:step|stage|item)_(?:marker|index|number)$/i', $node['name'] ?? '')) {
            $sample = implode('', array_column($node['runs'] ?? [], 'text'));
            if (preg_match('/^\d{1,2}$/D', $sample)) {
                $node['_step_ordinal'] = str_pad((string)$position, str_starts_with($sample, '0') ? strlen($sample) : 1, '0', STR_PAD_LEFT);
            }
        }
        foreach (['children','elements'] as $key) {
            if (isset($node[$key])) foreach ($node[$key] as &$child) {
                // An inner repeat has already numbered its own items.
                if (!isset($child['_step_ordinal'])) $child = self::numberStep($child, $position);
            }
            unset($child);
        }
        if (isset($node['child']) && !isset($node['child']['_step_ordinal'])) $node['child'] = self::numberStep($node['child'], $position);
        return $node;
    }

    private static function renameRepeat(array $node, int $position): array
    {
        if (isset($node['name'])) $node['name'] = preg_replace('/_\d+(?=_|$)/', '_'.$position, $node['name']);
        foreach (['children','elements'] as $key) {
            if (isset($node[$key])) foreach ($node[$key] as &$child) $child = self::renameRepeat($child, $position);
            unset($child);
        }
        if (isset($node['child'])) $node['child'] = self::renameRepeat($node['child'], $position);
        return $node;
    }

    private static function element(array $node, mixed $content, array $schema, array &$seen, bool $direct = false): array
    {
        $name = $node['name'] ?? '';
        $type = $node['type'] ?? '';
        $container = in_array($type, ['container','flex','grid','group'], true);
        $fields = is_array($content) ? $content : [];
        $occurrence = ($seen[$name] ?? 0) + 1;
        $seen[$name] = $occurrence;
        $plain = preg_replace('/_\d+(?=_|$)/', '', $name);
        $aliases = [$name];
        if (!$direct || !$container || count($fields) === 1) {
            $aliases = [$name, $plain, preg_replace('/^[^_]+_/', '', $plain)];
        }
        if ($occurrence > 1) array_unshift($aliases, $name.'_'.$occurrence);
        $found = false;
        foreach ($aliases as $key) {
            if ($key === '' || !array_key_exists($key, $fields)) continue;
            $found = true;
            $content = $fields[$key];
            $schema = $schema['properties'][$key] ?? [];
            break;
        }
        if (!$container) {
            if (($found || $direct) && ($node['decorative'] ?? true) === false) $node['_generated_value'] = $content;
            return $node;
        }
        $scope = [];
        if (!$found) $scope = &$seen;
        if (isset($node['child'])) {
            $node['child'] = self::element($node['child'], $content, $schema, $scope, $direct && !$found);
        }
        if (isset($node['children'])) {
            if ($found && is_array($content) && array_is_list($content)) {
                $node['children'] = self::repeat($node['children'], $content, $schema, $type === 'group');
            } else {
                foreach ($node['children'] as &$child) $child = self::element($child, $content, $schema, $scope, $direct && !$found);
            }
        }
        return $node;
    }

    public static function slotValue(string $type, mixed $value): mixed
    {
        if (!is_array($value)) return $value;
        return match ($type) {
            'image' => $value['image_prompt'] ?? '',
            'table' => is_array($value['columns'] ?? null) && is_array($value['rows'] ?? null)
                ? array_merge([$value['columns']], $value['rows']) : [],
            'infographic' => $value['data']['items'] ?? $value['data']['value'] ?? null,
            default => $value,
        };
    }
}
