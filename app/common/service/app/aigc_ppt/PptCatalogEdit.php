<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Maps a selected Template V2 text or label to an existing field in the saved slide. */
final class PptCatalogEdit
{
    private const PREFIX = 'catalog:';
    private const SELECTION_ERROR = '所选元素已变化，请重新选择';

    public static function target(string $target): string
    {
        if (!str_starts_with($target, self::PREFIX) || strlen($target) > 600) {
            throw new InvalidArgumentException(self::SELECTION_ERROR);
        }
        return substr($target, strlen(self::PREFIX));
    }

    public static function fields(array $slide): array
    {
        return array_column(self::editable($slide['presenton_layout'] ?? []), 'text', 'path');
    }

    /** A copy is validated before the caller commits the revision. Client object edits use a bounded geometry and plain-text contract. */
    public static function applyRows(array $slides, array $patches, ?callable $receipt = null): array
    {
        if (!array_is_list($patches) || $patches === [] || count($patches) > 96) {
            throw new InvalidArgumentException('请选择要保存的模板文字');
        }
        $visited = [];
        foreach ($patches as $patch) {
            if (!is_array($patch) || count($patch) !== 4 || !is_int($patch['index'] ?? null)
                || !is_string($patch['target'] ?? null) || !is_string($patch['text'] ?? null)
                || !is_string($patch['previous'] ?? null) || !isset($slides[$patch['index']])) {
                throw new InvalidArgumentException(self::SELECTION_ERROR);
            }
            $index = $patch['index'];
            if ($patch['target'] === 'catalog-layout') {
                if (isset($visited[$index])) throw new InvalidArgumentException(self::SELECTION_ERROR);
                PptCanvasLayout::apply($slides[$index], $patch['previous'], $patch['text'], $receipt);
                $visited[$index]['layout'] = true;
                continue;
            }
            if (isset($visited[$index]['layout'])) throw new InvalidArgumentException(self::SELECTION_ERROR);
            if ($patch['target'] === 'catalog-objects') {
                if (isset($visited[$index]['objects'])) throw new InvalidArgumentException(self::SELECTION_ERROR);
                $visited[$index]['objects'] = true;
                self::editObjects($slides[$index], $patch['previous'], $patch['text']);
                continue;
            }
            if (str_starts_with($patch['target'], 'catalog-exhibit:')) {
                $path = substr($patch['target'], strlen('catalog-exhibit:'));
                if (isset($visited[$index][$path])) throw new InvalidArgumentException(self::SELECTION_ERROR);
                $visited[$index][$path] = true;
                PptExhibitEdit::apply($slides[$index], $path, $patch['previous'], $patch['text']);
                continue;
            }
            $data = str_starts_with($patch['target'], 'catalog-data:');
            $path = $data ? substr($patch['target'], strlen('catalog-data:')) : self::target($patch['target']);
            if (isset($visited[$index][$path])) throw new InvalidArgumentException(self::SELECTION_ERROR);
            $visited[$index][$path] = true;
            if ($data) self::editData($slides[$index]['presenton_layout'], $path, $patch['previous'], $patch['text']);
            else $slides[$index] = self::apply($slides[$index], $path, $patch['text'], $patch['previous']);
        }
        return $slides;
    }

    /** Geometry addresses original siblings. Insertions carry plain data only, never HTML or URLs. */
    private static function editObjects(array &$slide, string $previous, string $text): void
    {
        if (max(strlen($text), strlen($previous)) > 120000 || empty($slide['presenton_layout'])) {
            throw new InvalidArgumentException(self::SELECTION_ERROR);
        }
        $old = json_decode($previous, true);
        $edits = json_decode($text, true);
        if (!is_array($old) || $old != ($slide['object_edits'] ?? []) || !is_array($edits)
            || !array_is_list($edits) || count($edits) > 100) throw new InvalidArgumentException(self::SELECTION_ERROR);
        $layout = $slide['presenton_layout'];
        $seen = [];
        foreach ($edits as $edit) {
            if (!is_array($edit) || !is_string($edit['key'] ?? null) || isset($seen[$edit['key']])) throw new InvalidArgumentException(self::SELECTION_ERROR);
            $key = $edit['key'];
            $seen[$key] = true;
            $fields = ['key','x','y','w','h','z'];
            if (preg_match('/^new-[a-f0-9-]{8,40}$/D', $key)) {
                $fields = array_merge($fields, ['kind','content','color']);
                if (!in_array($edit['kind'] ?? '', ['text','rect','ellipse','chart','table'], true)
                    || !is_string($edit['color'] ?? null) || !preg_match('/^#[a-f0-9]{6}$/iD', $edit['color'])
                    || !is_string($edit['content'] ?? null) || mb_strlen($edit['content']) > 4000
                    || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u',$edit['content'])) throw new InvalidArgumentException(self::SELECTION_ERROR);
                if (in_array($edit['kind'], ['chart','table'], true)) {
                    if (array_key_exists('sheet', $edit)) {
                        if (!is_array($edit['sheet'])) throw new InvalidArgumentException(self::SELECTION_ERROR);
                        PptExhibitEdit::validate($edit['kind'], $edit['sheet']);
                        $fields[] = 'sheet';
                    }
                    $rows = explode("\n",$edit['content']);
                    $columns = count(explode("\t",$rows[0]));
                    if (count($rows) > 40 || $columns > 16) throw new InvalidArgumentException('表格数据超出范围');
                    foreach ($rows as $i=>$row) {
                        $cells = explode("\t",$row);
                        if (count($cells) !== $columns) throw new InvalidArgumentException('每行的列数需要一致');
                        if ($edit['kind'] === 'chart' && $i) foreach (array_slice($cells,1) as $value) {
                            if ($value !== '' && (!is_numeric($value) || !is_finite((float)$value))) throw new InvalidArgumentException('请填写有效数值');
                        }
                    }
                }
            } else {
                if (!preg_match('/^(?:components\.(0|[1-9]\d{0,3})\.)?elements\.(0|[1-9]\d{0,3})$/D',$key,$m)) throw new InvalidArgumentException(self::SELECTION_ERROR);
                $nodes = $m[1] === '' ? ($layout['elements'] ?? []) : ($layout['components'][(int)$m[1]]['elements'] ?? []);
                if (!isset($nodes[(int)$m[2]])) throw new InvalidArgumentException(self::SELECTION_ERROR);
            }
            if (array_diff(array_keys($edit), $fields) || array_diff($fields, array_keys($edit))) throw new InvalidArgumentException(self::SELECTION_ERROR);
            foreach (['x','y','w','h','z'] as $field) {
                $v = $edit[$field];
                if ((!is_int($v) && !is_float($v)) || !is_finite((float)$v) || abs($v)>32768
                    || (in_array($field,['w','h'],true) && $v<=0) || ($field==='z' && !is_int($v))) throw new InvalidArgumentException(self::SELECTION_ERROR);
            }
        }
        if ($edits) $slide['object_edits'] = $edits;
        else unset($slide['object_edits']);
    }

    /** Manual changes address existing source-data cells. The copy-editing agent has a separate text contract. */
    private static function editData(array &$layout, string $path, string $previous, string $text): void
    {
        $index = '(?:0|[1-9]\d{0,3})';
        if (strlen($path) > 240 || !preg_match("~^((?:components\.$index\.)?elements\.$index(?:\.children\.$index|\.child)*)\.(.+)$~D", $path, $parts)) {
            throw new InvalidArgumentException(self::SELECTION_ERROR);
        }
        $value = &$layout;
        foreach (explode('.', $parts[1]) as $key) {
            if (!is_array($value) || !empty($value['decorative']) || !array_key_exists($key, $value)) throw new InvalidArgumentException(self::SELECTION_ERROR);
            $value = &$value[$key];
        }
        $numeric = false;
        if (!empty($value['decorative'])) throw new InvalidArgumentException(self::SELECTION_ERROR);
        if (($value['type'] ?? '') === 'chart') {
            $numeric = (bool)preg_match("~^series\.$index\.values\.$index$~D", $parts[2]);
            $allowed = $numeric || preg_match("~^(?:categories\.$index|series\.$index\.name)$~D", $parts[2]);
        } else {
            $allowed = ($value['type'] ?? '') === 'table' && preg_match("~^(?:columns\.$index|rows\.$index(?:\.cells)?\.$index)\.runs\.$index\.text$~D", $parts[2]);
        }
        if (!$allowed) throw new InvalidArgumentException(self::SELECTION_ERROR);
        foreach (explode('.', $parts[2]) as $key) {
            if (!is_array($value) || !array_key_exists($key, $value)) throw new InvalidArgumentException(self::SELECTION_ERROR);
            $value = &$value[$key];
        }
        if ($numeric) {
            if (!(($value === null && $previous === '') || ((is_int($value) || is_float($value)) && is_numeric($previous) && (float)$value === (float)$previous))) throw new InvalidArgumentException(self::SELECTION_ERROR);
            if ($text !== '' && (!is_numeric($text) || !is_finite((float)$text))) throw new InvalidArgumentException('请填写有效数值');
            $value = $text === '' ? null : (float)$text;
        } else {
            if ($previous !== $value || !mb_check_encoding($text,'UTF-8') || mb_strlen($text) > 1200 || preg_match('/[\x00-\x1f\x7f]/u',$text)) throw new InvalidArgumentException(self::SELECTION_ERROR);
            $value = $text;
        }
    }

    public static function apply(array $slide, string $path, string $text, ?string $previous = null, ?string $evidence = null): array
    {
        $layout = $slide['presenton_layout'] ?? [];
        $field = self::editable($layout)[$path] ?? null;
        if ($field === null || ($previous !== null && $previous !== $field['text'])) {
            throw new InvalidArgumentException(self::SELECTION_ERROR);
        }
        if ($text === $field['text']) return $slide;
        if (!mb_check_encoding($text, 'UTF-8') || strlen($text) > 4800
            || preg_match('~[\x00-\x08\x0B\x0C\x0E-\x1F]|</?[a-z][^>]*>|(?:https?|data|javascript):\S+~iu', $text)) {
            throw new InvalidArgumentException('请填写不含代码或链接的纯文本');
        }
        if (mb_strlen($text) > max($field['max'], mb_strlen($field['text']))) {
            throw new InvalidArgumentException('文字超出当前元素的长度，请缩短后重试');
        }
        if (self::measurements($field['text']) !== self::measurements($text)) {
            throw new InvalidArgumentException('请保留原有数字和单位');
        }
        if ($evidence !== null && $text !== ''
            && PptStandardCopy::line($text, $evidence."\n".$field['text'], 1200) !== $text) {
            throw new InvalidArgumentException('编辑内容需要保留资料中的事实并使用面向观众的文案');
        }
        $isTitle = PptCatalogSlide::profile($layout)['title_path'] === $path;
        if ($isTitle && trim($text) === '') throw new InvalidArgumentException('幻灯片标题不能为空');
        $value = &$slide['presenton_layout'];
        foreach (explode('.', $path) as $part) $value = &$value[$part];
        $value = $text;
        if ($isTitle) $slide['title'] = $text;
        return $slide;
    }

    private static function measurements(string $text): array
    {
        preg_match_all('~[+-]?\d+(?:[.,]\d+)*(?:[ \t]*(?:%|％|°[CF]?|英寸|毫米|厘米|\s?毫安时?|毫秒|分钟|小时|公里|亿元?|万元?|元|倍|赫兹|mAh|GHz|MHz|Hz|GB|TB|MP|mm|cm|ms|W\b))?|百分之[零一二三四五六七八九十百千两点]+|[零一二三四五六七八九十百千两点]+\s*(?:倍|毫米|厘米|公里|英寸|瓦|毫安|赫兹|分钟|小时|万元|亿元)~iu',
            mb_convert_kana($text, 'n', 'UTF-8'), $matches);
        return $matches[0];
    }

    private static function editable(array $layout): array
    {
        $fields = [];
        $record = static function (string $path, mixed $value, int $max) use (&$fields): void {
            if (is_string($value)) $fields[$path] = ['path'=>$path, 'text'=>$value, 'max'=>max(1, min(450, $max))];
        };
        $runs = static function (array $values, string $path, int $max) use ($record): void {
            foreach ($values as $index=>$run) $record("$path.$index.text", $run['text'] ?? null, $max);
        };
        $children = static function (array $items, string $path, callable $visit): void {
            foreach ($items as $index=>$child) {
                if (is_int($index) && is_array($child)) $visit($child, "$path.$index");
            }
        };
        $visit = static function (array $item, string $path) use (&$visit, $children, $record, $runs): void {
            if (!empty($item['decorative'])) return;
            switch ($item['type'] ?? '') {
                case 'text':
                    $runs($item['runs'] ?? [], $path.'.runs', (int)($item['max_length'] ?? 120));
                    break;
                case 'text-list':
                    $children($item['items'] ?? [], $path.'.items', static fn(array $value, string $key) =>
                        $runs($value, $key, (int)($item['max_item_length'] ?? 110)));
                    break;
                case 'table':
                    $children($item['columns'] ?? [], $path.'.columns', static fn(array $value, string $key) =>
                        $runs($value['runs'] ?? [], $key.'.runs', 55));
                    break;
                case 'chart':
                    if (empty($item['series']) || empty($item['categories'])) break;
                    $record($path.'.title', $item['title'] ?? null, 96);
                    if (!in_array($item['chart_type'] ?? '', ['pie', 'donut'], true)) {
                        foreach (['x_axis', 'y_axis'] as $axis) {
                            if (($item[$axis] ?? true) !== false) $record("$path.{$axis}_title", $item[$axis.'_title'] ?? null, 60);
                        }
                    }
                    break;
                case 'infographic':
                    $data = $item['data'] ?? $item;
                    $children($data['items'] ?? [], $path.(isset($item['data']) ? '.data.items' : '.items'),
                        static function (array $value, string $key) use ($record): void {
                            if (!empty($value['decorative'])) return;
                            foreach (['heading', 'title', 'label', 'description', 'focus'] as $field) {
                                $record("$key.$field", $value[$field] ?? null, 110);
                            }
                        });
                    break;
                case 'group':
                case 'flex':
                case 'grid':
                    $children($item['children'] ?? [], $path.'.children', $visit);
                    break;
                case 'container':
                    if (is_array($item['child'] ?? null)) $visit($item['child'], $path.'.child');
                    break;
            }
        };
        $children($layout['components'] ?? [], 'components', static function (array $component, string $path) use ($children, $visit): void {
            if (empty($component['decorative'])) $children($component['elements'] ?? [], $path.'.elements', $visit);
        });
        $children($layout['elements'] ?? [], 'elements', $visit);
        return $fields;
    }
}
