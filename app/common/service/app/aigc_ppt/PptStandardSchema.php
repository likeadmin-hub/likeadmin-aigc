<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Editable content contract derived from the selected Standard layout. */
final class PptStandardSchema
{
    private const LEGACY_FIELDS = [
        'title', 'layout', 'layout_id', 'style', 'frame', 'eyebrow', 'points', 'blocks', 'rows', 'chart', 'series',
        'chart_type', 'unit', 'source_label', 'metrics', 'scene', 'figures', 'media_side', 'image_brief', 'visual_scene', 'visual_scenes',
        'image_caption', 'heading_x', 'heading_y', 'font_size',
    ];

    public static function schema(array $profile): array
    {
        $layout = $profile['layout'];
        $slots = $profile['slots'];
        $fields = ['subtitle'=>self::text(84, $layout === 'cover' ? 1 : 0), 'notes'=>self::text(1500, 0)];
        $required = $layout === 'cover' ? ['subtitle'] : ['blocks'];
        if ($slots) {
            $block = self::object([
                'heading'=>self::text(max(array_column($slots, 'heading_chars'))),
                'text'=>self::text(max(array_column($slots, 'body_chars'))),
            ], ['heading', 'text']);
            $fields['blocks'] = self::items($block, array_sum(array_column($slots, 'min')), array_sum(array_column($slots, 'max')));
        }
        if ($layout === 'table') {
            $fields['rows'] = self::items(self::items(self::text(30), 2, 4), 2, 5);
            $required[] = 'rows';
        }
        if ($layout === 'chart') {
            $number = ['type'=>'number'];
            $fields['chart'] = self::items(self::object(['label'=>self::text(21), 'value'=>$number], ['label', 'value']), 2, 8);
            $fields['series'] = self::items(self::object(['name'=>self::text(40), 'values'=>self::items($number, 2, 8)], ['name', 'values']), 0, 3);
            $fields['chart_type'] = ['type'=>'string', 'enum'=>['bar', 'line']];
            $fields['unit'] = self::text(24, 0);
            $fields['source_label'] = self::text(96, 0);
            $required[] = 'chart';
        }
        $imageSlots = array_column($profile['assets'], 'id');
        if ($imageSlots) {
            $scene = self::object([
                'subject'=>self::text(65), 'scene'=>self::text(120), 'focus'=>self::text(90), 'framing'=>self::text(55),
            ], ['subject', 'scene', 'focus', 'framing']);
            if (count($imageSlots) === 1) {
                $fields['visual_scene'] = $scene;
                $fields['image_caption'] = self::text(42, 0);
                $required[] = 'visual_scene';
            } else {
                $fields['visual_scenes'] = self::object(array_fill_keys($imageSlots, $scene), $imageSlots);
                $required[] = 'visual_scenes';
            }
        }
        return self::object($fields, $required);
    }

    public static function responseFormat(array $schema, array $model): array
    {
        // Marketplace "structured output" also covers JSON mode. Only send
        // the native schema format when the product explicitly advertises it.
        $setting = $model['params_schema']['properties']['response_format'] ?? $model['params_schema']['response_format'] ?? [];
        $formats = $setting['properties']['type']['enum'] ?? $setting['enum'] ?? [];
        $default = $model['default_params']['response_format']['type'] ?? '';
        if (($model['capabilities']['supports_json_schema'] ?? false) === true || $default === 'json_schema'
            || in_array('json_schema', (array)$formats, true)) {
            return ['type'=>'json_schema', 'json_schema'=>['name'=>'ppt_standard_slide', 'schema'=>$schema, 'strict'=>false]];
        }
        return ['type'=>'json_object'];
    }

    public static function normalize(array $row, array $profile, string $evidence): array
    {
        $properties = self::schema($profile)['properties'];
        $stale = array_diff_key(array_fill_keys(self::LEGACY_FIELDS, true), $properties);
        $row = array_diff_key($row, $stale);
        if ($profile['layout'] !== 'chart') return $row;

        $row = self::compactChart($row);
        return PptStandardEvidence::normalizeSeriesNames($row, $evidence);
    }

    public static function issue(array $row, array $copy, array $profile, string $evidence): string
    {
        // Notes are optional. Clean or discard them without rejecting a valid visible page.
        $validated = array_replace($row, ['notes'=>$copy['notes']]);
        foreach (['subtitle'=>84, 'image_caption'=>42] as $field=>$limit) {
            if (is_string($row[$field] ?? null) && mb_strlen($row[$field]) <= $limit) {
                $validated[$field] = $copy[$field];
            }
        }
        $blocks = $row['blocks'] ?? [];
        if (is_array($blocks) && array_is_list($blocks)) {
            if (count($copy['blocks']) !== count($blocks)) {
                return 'Every editable block needs a supported, audience-facing heading and complete body copy.';
            }
            foreach ($blocks as $index=>$block) {
                if (is_array($block) && is_string($block['heading'] ?? null) && is_string($block['text'] ?? null)) {
                    $validated['blocks'][$index] = array_replace($block, $copy['blocks'][$index]);
                }
            }
        }
        $shape = self::violation($validated, self::schema($profile), 'slide');
        if ($shape !== '') return $shape;

        foreach (['rows', 'chart'] as $key) {
            if (isset($row[$key]) && self::withoutWhitespace($row[$key]) !== self::withoutWhitespace($copy[$key])) {
                return "{$key} contains a label or value that was changed by source validation. Copy the original labels and values.";
            }
        }
        $capacity = PptStandardLayouts::blockCapacity($profile, count($copy['blocks']));
        foreach ($copy['blocks'] as $index=>$block) {
            $limit = $capacity[$index];
            if (mb_strlen($block['heading']) > $limit['heading_chars'] || mb_strlen($block['text']) > $limit['body_chars']
                || mb_strwidth($block['heading']) > $limit['heading_width'] || mb_strwidth($block['text']) > $limit['body_width']) {
                $slot = $index + 1;
                return "Block {$slot} exceeds its editable slot. Heading: up to {$limit['heading_chars']} characters and {$limit['heading_width']} display units. Text: up to {$limit['body_chars']} characters and {$limit['body_width']} display units. Wide characters count as two display units. Rephrase as a complete statement.";
            }
        }
        return PptStandardEvidence::issue($row, $profile['layout'], $evidence);
    }

    private static function compactChart(array $row): array
    {
        $chart = $row['chart'] ?? null;
        $series = $row['series'] ?? null;
        if (!is_array($chart) || !array_is_list($chart) || !is_array($series) || !array_is_list($series)
            || count($series) < 2 || count($series) > 3 || count($chart) > 8 * count($series)) {
            return $row;
        }

        $byCategory = [];
        foreach ($chart as $point) {
            if (!is_array($point) || count($point) !== 2 || !is_string($point['label'] ?? null) || !self::isNumber($point['value'] ?? null)) {
                return $row;
            }
            $byCategory[$point['label']][] = $point;
        }
        if (count($byCategory) === count($chart) || count($byCategory) < 2 || count($byCategory) > 8) return $row;

        foreach ($series as $dataset) {
            $values = is_array($dataset) ? ($dataset['values'] ?? null) : null;
            if (!is_array($values) || !array_is_list($values) || count($values) !== count($byCategory)
                || count(array_filter($values, self::isNumber(...))) !== count($values)) return $row;
        }
        $compact = [];
        foreach (array_values($byCategory) as $index=>$points) {
            $actual = array_map('floatval', array_column($points, 'value'));
            $expected = array_map(static fn(array $dataset): float => (float)$dataset['values'][$index], $series);
            if ($actual !== $expected) return $row;
            $compact[] = $points[0];
        }
        // This removes a redundant representation only. Evidence still checks all series.
        $row['chart'] = $compact;
        return $row;
    }

    public static function violation(mixed $value, array $shape, string $path): string
    {
        return self::errors($value, $shape, $path)->current() ?? '';
    }

    /** Match the validation feedback order by field path. Keep the first-error API for legacy callers. */
    public static function violations(mixed $value, array $shape): array
    {
        $errors = iterator_to_array(self::errors($value, $shape, '$', true), false);
        sort($errors, SORT_STRING);
        return $errors;
    }

    private static function errors(mixed $value, array $shape, string $path, bool $catalog = false): \Generator
    {
        if (array_key_exists('const', $shape) && $value !== $shape['const']) yield "{$path}: expected the declared constant.";
        $type = $shape['type'] ?? '';
        if ($type === 'object' && is_array($value) && (!$value || !array_is_list($value))) {
            foreach ($shape['required'] ?? [] as $key) {
                if (!array_key_exists($key, $value)) yield "{$path}: '{$key}' is a required property";
            }
            foreach ($value as $key=>$item) {
                if (isset($shape['properties'][$key])) {
                    yield from self::errors($item, $shape['properties'][$key], "{$path}.{$key}", $catalog);
                } elseif (!($shape['additionalProperties'] ?? $catalog)) {
                    yield "{$path}: unexpected field ".mb_substr((string)$key, 0, 80);
                }
            }
            return;
        }
        if ($type === 'array' && is_array($value) && array_is_list($value)) {
            if (count($value) < ($shape['minItems'] ?? 0)) yield "{$path}: minimum items ".$shape['minItems'];
            if (count($value) > ($shape['maxItems'] ?? PHP_INT_MAX)) yield "{$path}: maximum items ".$shape['maxItems'];
            if (isset($shape['items'])) foreach ($value as $index=>$item) {
                yield from self::errors($item, $shape['items'], "{$path}[{$index}]", $catalog);
            }
            return;
        }
        if ($type === 'string' && is_string($value)) {
            if (mb_strlen($catalog ? $value : trim($value)) < ($shape['minLength'] ?? 0)) {
                yield $catalog ? "{$path}: ".PptPresentonRequest::quoted($value).' is too short' : "{$path}: minimum length ".$shape['minLength'];
            }
            if (mb_strlen($value) > ($shape['maxLength'] ?? PHP_INT_MAX)) {
                yield $catalog ? "{$path}: ".PptPresentonRequest::quoted($value).' is too long' : "{$path}: maximum length ".$shape['maxLength'];
            }
            if (isset($shape['enum']) && !in_array($value, $shape['enum'], true)) yield "{$path}: choose a declared enum value.";
            return;
        }
        if (($type === 'integer' && is_int($value)) || ($type === 'number' && self::isNumber($value))) {
            if ($value < ($shape['minimum'] ?? -INF)) yield "{$path}: minimum ".$shape['minimum'];
            if ($value > ($shape['maximum'] ?? INF)) yield "{$path}: maximum ".$shape['maximum'];
            return;
        }
        if ($type === 'boolean' && is_bool($value)) return;
        yield "{$path}: expected {$type}.";
    }

    private static function isNumber(mixed $value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value));
    }

    private static function object(array $properties, array $required): array
    {
        return ['type'=>'object', 'properties'=>$properties, 'required'=>$required, 'additionalProperties'=>false];
    }

    private static function withoutWhitespace(mixed $value): mixed
    {
        if (is_array($value)) return array_map(self::withoutWhitespace(...), $value);
        return is_string($value) ? preg_replace('/\s+/u', '', $value) : $value;
    }

    private static function text(int $max, int $min = 1): array
    {
        return ['type'=>'string', 'minLength'=>$min, 'maxLength'=>$max];
    }

    private static function items(array $shape, int $min, int $max): array
    {
        return ['type'=>'array', 'items'=>$shape, 'minItems'=>$min, 'maxItems'=>$max];
    }
}
