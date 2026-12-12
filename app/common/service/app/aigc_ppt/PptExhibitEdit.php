<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Edits the data and presentation properties of a single existing Template V2 chart or table. */
final class PptExhibitEdit
{
    private const TYPES = ['bar','horizontal_bar','stacked_bar','horizontal_stacked_bar','line','area','pie','donut','scatter','radar','polar_area'];

    private static function require(bool $valid): void
    {
        if (!$valid) throw new InvalidArgumentException('图表或表格数据已变化，请核对后重新保存');
    }

    private static function string(mixed $value): bool
    {
        return is_string($value) && mb_strlen($value) <= 1200 && !preg_match('/[\x00-\x08\x0b-\x1f\x7f]/u', $value);
    }

    private static function sequence(mixed $value, int $limit): bool
    {
        return is_array($value) && array_is_list($value) && count($value) <= $limit;
    }

    private static function hex(mixed $value): bool
    {
        return is_string($value) && (bool)preg_match('/^#[a-f0-9]{6}$/iD', $value);
    }

    private static function canonical(mixed $value): mixed
    {
        if (!is_array($value)) return $value;
        if (!array_is_list($value)) ksort($value);
        return array_map([self::class, 'canonical'], $value);
    }

    private static function signature(mixed $value): string
    {
        return hash('sha256', json_encode(self::canonical($value), JSON_THROW_ON_ERROR));
    }

    /** Only formatting already present in this document may travel with moved cells, runs or series. */
    private static function styles(array $node): array
    {
        $styles = [];
        $record = static function (string $kind, array $item, array $omit = []) use (&$styles) {
            $styles[$kind][self::signature(array_diff_key($item, array_flip($omit)))] = true;
        };
        $cells = $node['columns'] ?? [];
        foreach ($node['rows'] ?? [] as $row) {
            if (!is_array($row)) continue;
            if (isset($row['cells'])) $record('row', $row, ['cells']);
            array_push($cells, ...array_values($row['cells'] ?? $row));
        }
        foreach ($cells as $cell) {
            if (!is_array($cell)) continue;
            $record('cell', $cell, ['runs','alignment','color']);
            foreach (['color','alignment'] as $field) {
                if (isset($cell[$field])) $styles[$field][self::signature($cell[$field])] = true;
            }
            foreach ($cell['runs'] ?? [] as $run) if (is_array($run)) $record('run', $run, ['text']);
        }
        foreach ($node['series'] ?? [] as $series) if (is_array($series)) $record('series', $series, ['name','values']);
        return $styles;
    }

    public static function apply(array &$slide, string $path, string $previous, string $text): void
    {
        self::require(strlen($path) <= 240 && max(strlen($previous), strlen($text)) <= 500000
            && (bool)preg_match('/^(?:components\.\d{1,4}\.)?elements\.\d{1,4}(?:\.child|\.children\.\d{1,4})*$/D',$path));
        $node = &$slide['presenton_layout'];
        foreach (explode('.', $path) as $part) {
            self::require(is_array($node) && empty($node['decorative']) && isset($node[$part]));
            $node = &$node[$part];
        }
        self::require(empty($node['decorative']) && in_array($node['type'] ?? '', ['chart','table'], true));
        $old = json_decode($previous, true);
        $new = json_decode($text, true);
        self::require(is_array($old) && is_array($new) && $new && !array_diff_key($old,$new) && !array_diff_key($new,$old));
        foreach ($old as $key => $value) self::require(self::signature($value) === self::signature($node[$key] ?? null));
        $styles = $slide['_exhibit_styles'][$path] ?? self::styles($node);
        self::validate($node['type'], $new, $styles);
        $slide['_exhibit_styles'][$path] = $styles;
        foreach ($new as $key => $value) {
            if ($value === null) unset($node[$key]);
            else $node[$key] = $value;
        }
    }

    public static function validate(string $type, array $changes, array $styles = []): void
    {
        $allowed = $type === 'chart'
            ? ['chart_type','categories','series','title','colors','legend','legend_position','x_axis','y_axis','x_axis_title','y_axis_title','x_axis_grid','y_axis_grid','data_labels']
            : ['columns','rows','row_heights','column_widths'];
        foreach ($changes as $key => $value) {
            self::require(in_array($key,$allowed,true));
            if ($value === null) continue;
            switch ($key) {
                case 'chart_type': self::require(in_array($value,self::TYPES,true)); break;
                case 'legend_position': self::require(in_array($value,['top','left','bottom','right'],true)); break;
                case 'data_labels': self::require(is_bool($value) || in_array($value,['base','mid','top','outside'],true)); break;
                case 'title': case 'x_axis_title': case 'y_axis_title': self::require(self::string($value)); break;
                case 'categories': case 'colors':
                    self::require(self::sequence($value, $key === 'colors' ? 128 : 200));
                    foreach ($value as $item) self::require($key === 'colors' ? self::hex($item) : self::string($item));
                    break;
                case 'series':
                    self::require(self::sequence($value,64));
                    foreach ($value as $item) {
                        self::require(is_array($item) && self::string($item['name'] ?? '') && self::sequence($item['values'] ?? null,200));
                        foreach ($item['values'] as $v) self::require($v === null || (is_int($v) || is_float($v)) && is_finite((float)$v));
                        self::known($styles,'series',array_diff_key($item,['name'=>1,'values'=>1]));
                    }
                    break;
                case 'rows':
                    self::require(self::sequence($value,200));
                    foreach ($value as $row) {
                        self::require(is_array($row));
                        if (isset($row['cells'])) self::known($styles,'row',array_diff_key($row,['cells'=>1]));
                        self::cells($row['cells'] ?? $row,$styles);
                    }
                    break;
                case 'columns': self::cells($value,$styles); break;
                case 'row_heights': case 'column_widths':
                    self::require(self::sequence($value,201));
                    foreach ($value as $v) self::require((is_float($v) || is_int($v)) && $v>0 && $v<=32768);
                    break;
                default: self::require(is_bool($value));
            }
        }
    }

    private static function known(array $styles, string $kind, mixed $value): void
    {
        self::require($value === [] || isset($styles[$kind][self::signature($value)]));
    }

    private static function cells(mixed $cells, array $styles): void
    {
        self::require(self::sequence($cells,64));
        foreach ($cells as $cell) {
            self::require(is_array($cell) && self::sequence($cell['runs'] ?? [],128));
            self::known($styles,'cell',array_diff_key($cell,['runs'=>1,'color'=>1,'alignment'=>1]));
            foreach ($cell['runs'] ?? [] as $run) {
                self::require(is_array($run) && self::string($run['text'] ?? ''));
                self::known($styles,'run',array_diff_key($run,['text'=>1]));
            }
            if (isset($cell['alignment']) && !in_array($cell['alignment'],['left','center','right'],true)) self::known($styles,'alignment',$cell['alignment']);
            if (isset($cell['color'])) {
                $fill = $cell['color'];
                if (!is_array($fill) || count($fill)!==1 || !self::hex($fill['color'] ?? null)) self::known($styles,'color',$fill);
            }
        }
    }
}
