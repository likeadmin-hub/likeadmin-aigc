<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Checks that Standard data layouts preserve the source's associations. */
final class PptStandardEvidence
{
    public static function measureCategory(string $label, string $value, string $evidence): ?string
    {
        $categories = [];
        $value = (string)preg_replace('/\s+/u', '', self::cell($value));
        foreach (self::tables($evidence) as $table) {
            $column = array_search(self::cell($label), $table[0], true);
            if ($column === false || $column === 0) continue;
            foreach (array_slice($table, 1) as $row) {
                if ($value === preg_replace('/\s+/u', '', $row[$column])) $categories[$row[0]] = $row[0];
            }
        }
        return count($categories) === 1 ? reset($categories) : null;
    }

    public static function singleTable(string $evidence): array
    {
        $tables = self::tables($evidence);
        if (count($tables) !== 1 || count($tables[0]) > 5 || count($tables[0][0]) > 4) return [];
        $table = $tables[0];
        foreach ($table as $row) {
            foreach ($row as $cell) {
                if (PptDeck::text($cell, 30) !== $cell) return [];
            }
        }
        return $table;
    }

    public static function hasSourceTable(string $evidence): bool
    {
        return self::tables($evidence) !== [];
    }

    /** Recover a chart only when the page names one exact source column with comparable numeric cells. */
    public static function catalogChart(string $title, string $evidence): array
    {
        $matches = [];
        foreach (self::tables($evidence) as $table) {
            foreach (array_slice($table[0], 1, null, true) as $column=>$heading) {
                if (self::matchesCatalogHeading($title, $heading)) $matches[] = [$table, $column];
            }
        }
        if (count($matches) !== 1) return [];
        return self::chartColumn(...$matches[0]);
    }

    private static function chartColumn(array $table, int $column): array
    {
        $rows = array_slice($table, 1);
        $categories = array_column($rows, 0);
        if (in_array('', $categories, true) || count($categories) < 2 || count($categories) > 14 || count($categories) !== count(array_unique($categories))) return [];
        $values = [];
        $unit = null;
        foreach ($rows as $row) {
            $measure = self::catalogMeasure($row[$column]);
            if ($measure === null || ($unit !== null && $measure['unit'] !== $unit)) return [];
            $unit = $measure['unit'];
            $values[] = $measure['value'];
        }
        $heading = $table[0][$column];
        $headerUnit = self::headingUnit($heading);
        if ($headerUnit !== '' && $unit !== '' && $unit !== $headerUnit) return [];
        $label = $unit !== '' && $headerUnit === '' ? "$heading ($unit)" : $heading;
        return ['categories'=>$categories, 'series'=>[['name'=>$heading, 'values'=>$values]], 'label'=>$label];
    }

    /** Recover one or more model-selected series only when all point to the same source matrix and unit. */
    public static function sourceSeries(array $names, array $categories, string $evidence): array
    {
        if (!$names || count(array_unique($names)) !== count($names)) return [];
        $matches = [];
        foreach (self::tables($evidence) as $original) {
            foreach ([$original, self::transpose($original)] as $table) {
                if ($categories !== array_column(array_slice($table, 1), 0)) continue;
                $series = [];
                $units = [];
                foreach ($names as $name) {
                    $indices = array_keys(array_slice($table[0], 1, null, true), $name, true);
                    if (count($indices) !== 1) continue 2;
                    $chart = self::chartColumn($table, $indices[0]);
                    if (!$chart) continue 2;
                    $units[] = self::headingUnit($chart['label']);
                    $series[] = ['name'=>$chart['label'], 'values'=>$chart['series'][0]['values']];
                }
                if (count(array_unique($units)) === 1) $matches[] = [
                    'categories'=>$categories, 'series'=>$series, 'label'=>count($series) === 1 ? $series[0]['name'] : '',
                ];
            }
        }
        return count($matches) === 1 ? $matches[0] : [];
    }

    /** Use source order and cells. Never choose arbitrarily between different matching tables. */
    public static function catalogTable(string $title, string $evidence, int $rowLimit = 13, int $columnLimit = 9, bool $requireMatch = false): array
    {
        $tables = self::tables($evidence);
        $matches = array_values(array_filter($tables, static function (array $table) use ($title): bool {
            foreach ($table[0] as $heading) {
                if (self::matchesCatalogHeading($title, $heading)) return true;
            }
            return false;
        }));
        if (!$matches && !$requireMatch) $matches = $tables;
        if (count($matches) !== 1) return [];
        [$table] = $matches;
        if (count($table) > $rowLimit || count($table[0]) > $columnLimit) return [];
        foreach ($table as $row) {
            foreach ($row as $cell) {
                if (PptDeck::text($cell, 55) !== $cell) return [];
            }
        }
        return $table;
    }

    /** A title can identify a measure even when the summary mentions other columns for context. */
    public static function exhibits(array $outline, string $evidence): array
    {
        $title = (string)($outline['title'] ?? '');
        $topic = $title."\n".($outline['summary'] ?? '');
        $chart = self::catalogChart($title, $evidence) ?: self::catalogChart($topic, $evidence);
        $table = self::catalogTable($title, $evidence, 13, 9, true) ?: self::catalogTable($topic, $evidence, 13, 9, true);
        if (!$table && !self::hasSourceTable($evidence)) {
            $table = self::writtenTable((string)($outline['summary'] ?? ''), $evidence);
            if ($table && count($table[0]) === 2) $chart = self::chartColumn($table, 1);
        }
        return ['chart'=>$chart, 'table'=>$table];
    }

    /** Accept a proposed table only when one literal source record confirms every group, label, amount and unit in order. */
    private static function writtenTable(string $summary, string $evidence): array
    {
        $candidates = self::tables($summary);
        if (count($candidates) !== 1) return [];
        $table = $candidates[0];
        $width = count($table[0]);
        if ($width < 2 || $width > 4 || count($table) < 3 || count($table) > 13) return [];
        $metric = $table[0][$width-1];
        $group = array_slice($table[1],0,$width-2);
        $prefix = preg_quote($metric,'~').'[\s,:，：]+';
        $glue = '[\s,，、:：=]*';
        if ($group) $prefix .= implode($glue,array_map(static fn($s)=>preg_quote($s,'~'),$group)).$glue;
        $parts = []; $labels = [];
        foreach (array_slice($table,1) as $n=>$row) {
            $label = $row[$width-2];
            if ($group !== array_slice($row,0,$width-2) || $label === '' || isset($labels[$label])
                || !preg_match('~^[-+]?\d+(?:\.\d+)?$~D',$row[$width-1])) return [];
            $labels[$label] = true;
            $parts[] = preg_quote($label,'~').$glue.preg_quote($row[$width-1],'~')
                .($n ? '\k<unit>' : '(?<unit>[%％\p{L}]{0,8})');
        }
        $pattern = '~(?:^|[。；;\n:：])\s*'.$prefix.implode('[\s,，、]+',$parts).'\s*(?=[。；;\n]|$)~u';
        if (preg_match_all($pattern,$evidence,$matches) !== 1) return [];
        $unit = $matches['unit'][0];
        if ($unit !== '') foreach ($table as $i=>&$row) { if ($i) $row[$width-1] .= $unit; }
        return $table;
    }

    /** Convert source data only when it fits the historical native page contract without truncation. */
    public static function nativeExhibit(array $data, string $layout): array
    {
        if ($layout === 'table') {
            $rows = $data['table'];
            if (!$rows || count($rows) > 5 || count($rows[0]) > 4
                || array_filter(array_merge(...$rows), static fn(string $v): bool => $v === '' || mb_strlen($v) > 30)) return [];
            return ['rows'=>$rows];
        }
        $chart = $data['chart'];
        if ($layout !== 'chart' || !$chart || count($chart['categories']) > 8
            || array_filter($chart['categories'], static fn(string $v): bool => mb_strlen($v) > 21)
            || mb_strlen($chart['series'][0]['name']) > 40) return [];
        return [
            'chart'=>array_map(static fn(string $label, float $value): array => ['label'=>$label, 'value'=>$value],
                $chart['categories'], $chart['series'][0]['values']),
            'series'=>$chart['series'], 'unit'=>self::headingUnit($chart['label']), 'source_label'=>'',
        ];
    }

    private static function matchesCatalogHeading(string $title, string $heading): bool
    {
        $normalize = static function (string $text): string {
            $text = mb_convert_kana(trim($text), 'as', 'UTF-8');
            $text = preg_replace('~\([^()]+\)$~u', '', $text) ?? $text;
            return mb_strtolower((string)preg_replace('/[\p{Z}\p{P}\s]+/u', '', $text));
        };
        $header = $normalize($heading);
        if (mb_strlen($header) < 2) return false;
        $normalizedTitle = $normalize($title);
        if ($normalizedTitle === $header
            || (preg_match('/^\p{Han}{2,}$/uD', $header) === 1 && str_contains($normalizedTitle, $header))) return true;
        $name = trim((string)preg_replace('~[（(][^()（）]+[）)]$~u', '', $heading));
        if (preg_match('/^[a-z][a-z0-9 -]*$/iD', $name)
            && preg_match('~(?<![\\p{L}\\d])'.preg_quote($name, '~').'(?![\\p{L}\\d])~iu', $title)) return true;
        $parts = preg_split('~[:：，、,；;|｜/—–]|(?:与|和|及|的)|\b(?:and|versus|vs\.?|of|by)\b~iu', $title) ?: [];
        return in_array($header, array_map($normalize, $parts), true);
    }

    private static function headingUnit(string $heading): string
    {
        return preg_match('~[\(（]([^()（）]+)[\)）]$~u', $heading, $parts) ? trim($parts[1]) : '';
    }

    private static function catalogMeasure(string $cell): ?array
    {
        $number = self::number($cell);
        if ($number === null || !is_finite($number)) return null;
        $syntax = '~^([¥￥$€]?)\s*[+\-−]?(?:\p{Nd}{1,3}(?:[,，]\p{Nd}{3})+|\p{Nd}+)(?:\.\p{Nd}+)?\s*'
            .'([a-zA-Zµμ°²³/%‰℃℉·]+|[％元斤只件台人次岁枚部套张辆箱本组户份批瓶包]|(?:万|亿)?元|公里|英里|米|厘米|毫米|英寸|克|千克|吨|毫安时?|瓦时?|千瓦时?|赫兹|小时|分钟|毫秒|秒钟?|天|年|个月|倍)?$~uD';
        if (!preg_match($syntax, $cell, $parts)) return null;
        $suffix = $parts[2] ?? '';
        if ($parts[1] !== '' && $suffix !== '') return null;
        return ['value'=>$number, 'unit'=>$parts[1] ?: $suffix];
    }

    public static function normalizeSeriesNames(array $page, string $evidence): array
    {
        $unit = is_string($page['unit'] ?? null) ? self::cell($page['unit']) : '';
        if ($unit === '' || !is_array($page['series'] ?? null)) return $page;
        $literalUnit = preg_quote($unit, '~');
        if (!preg_match('~(?:单位|\bunits?)\s*[:：=]\s*'.$literalUnit.'(?=$|[\s,，。;；、|）)])~iu', $evidence)) return $page;

        $headers = [];
        foreach (self::tables($evidence) as $table) {
            // Chart data may take categories from either table orientation.
            $headers = [...$headers, ...$table[0], ...array_column($table, 0)];
        }
        foreach ($page['series'] as &$dataset) {
            if (!is_array($dataset) || !is_string($dataset['name'] ?? null)) continue;
            $name = self::cell($dataset['name']);
            if (!in_array($name, $headers, true) && preg_match('/^(.+?)[(（]([^()（）]+)[)）]$/u', $name, $parts)
                && self::cell($parts[2]) === $unit && in_array(self::cell($parts[1]), $headers, true)) {
                $dataset['name'] = self::cell($parts[1]);
            }
        }
        unset($dataset);
        return $page;
    }

    public static function issue(array $page, string $layout, string $evidence): string
    {
        if (!in_array($layout, ['chart', 'table'], true)) return '';

        $tables = self::tables($evidence);
        if ($layout === 'table') {
            foreach ($tables as $table) {
                if (self::tableMatches($page['rows'], $table)) return '';
            }
            return 'Copy the original table header and rows from the same source table. Preserve the order, column widths, labels, values and units.';
        }

        foreach (['unit', 'source_label'] as $field) {
            if (!empty($page[$field]) && !str_contains(self::cell($evidence), self::cell($page[$field]))) {
                return "Use only a {$field} that appears in the supplied source.";
            }
        }
        $labels = array_map(self::cell(...), array_column($page['chart'], 'label'));
        $series = $page['series'] ?? [];
        if (count(array_unique($labels)) !== count($labels) || count(array_unique(array_map(self::cell(...), array_column($series, 'name')))) !== count($series)) {
            return 'Each chart category and series name must be distinct.';
        }
        $mainValues = array_column($page['chart'], 'value');
        if ($series && array_map('floatval', $series[0]['values']) !== array_map('floatval', $mainValues)) {
            return 'The chart values must match the first comparison series, with one value for each category.';
        }
        $datasets = $series ?: [['name'=>'', 'values'=>$mainValues]];
        foreach ($datasets as $dataset) {
            if (count($labels) !== count($dataset['values'])) return 'Use exactly one value per category in every series.';
        }
        foreach ($tables as $table) {
            if (self::chartMatches($labels, $datasets, $table) || self::chartMatches($labels, $datasets, self::transpose($table))) return '';
        }
        if (!$series && self::matchesWrittenPairs($labels, $mainValues, $evidence)) return '';

        return 'Each chart value must match its exact category and series in the source. Copy all series from the same source table or use clearly paired category and value statements.';
    }

    /** A unit on a row or column heading qualifies every cell below that pair of axes.
     * If a model moves it, emit the source matrix, never the model's rewritten headings.
     */
    public static function originalMatrix(array $draft, array $sources): array
    {
        $transposed = self::transpose($draft);
        if (in_array($draft, $sources, true) || in_array($transposed, $sources, true)) return $draft;
        $direct = self::qualifiedCells($draft);
        $pivot = self::qualifiedCells($transposed);
        $match = [];
        foreach ($sources as $source) {
            $cells = self::qualifiedCells($source);
            if ($cells !== $direct && $cells !== $pivot) continue;
            if ($match) return [];
            $match = $source;
        }
        return $match;
    }

    private static function qualifiedCells(array $table): array
    {
        $axis = static function (string $name): array {
            if (preg_match('/^(.+?)\s*[(（]([^()（）]+)[)）]$/uD', $name, $parts)) return [trim($parts[1]), trim($parts[2])];
            return [$name, ''];
        };
        $columns = array_map($axis, $table[0]);
        $cells = [$table[0][0]];
        foreach (array_slice($table, 1) as $row) {
            [$item, $rowUnit] = $axis($row[0]);
            $values = [];
            foreach (array_slice($row, 1, null, true) as $i=>$value) {
                [$label, $columnUnit] = $columns[$i];
                $qualifiers = [$rowUnit, $columnUnit];
                sort($qualifiers, SORT_STRING);
                $values[] = [$item, $label, $qualifiers, $value];
            }
            $cells[] = $values;
        }
        return $cells;
    }

    private static function tableMatches(array $rows, array $table): bool
    {
        $rows = array_map(static fn(array $row): array => array_map(self::cell(...), $row), $rows);
        $columns = [];
        $nextColumn = 0;
        foreach ($rows[0] as $heading) {
            $offset = array_search($heading, array_slice($table[0], $nextColumn, null, true), true);
            if ($offset === false) return false;
            $columns[] = $offset;
            $nextColumn = $offset + 1;
        }
        $nextRow = 1;
        foreach (array_slice($rows, 1) as $row) {
            $found = false;
            for (; $nextRow < count($table); ++$nextRow) {
                $cells = array_map(static fn(int $column): string => $table[$nextRow][$column], $columns);
                if ($cells === $row) {
                    ++$nextRow;
                    $found = true;
                    break;
                }
            }
            if (!$found) return false;
        }
        return true;
    }

    private static function chartMatches(array $labels, array $datasets, array $table): bool
    {
        $rows = array_slice($table, 1);
        $keys = array_column($rows, 0);
        $positions = array_map(static fn(string $label) => array_search($label, $keys, true), $labels);
        if (in_array(false, $positions, true) || count(array_unique($keys)) !== count($keys)) return false;
        $ordered = $positions;
        sort($ordered);
        if ($positions !== $ordered) return false;
        $axisUnit = null;
        foreach ($datasets as $dataset) {
            $columns = $dataset['name'] === ''
                ? range(1, count($table[0]) - 1)
                : array_keys($table[0], self::cell($dataset['name']), true);
            $matched = false;
            foreach ($columns as $column) {
                if ($column === 0) continue;
                $cells = array_map(static fn(int $position): ?array => self::catalogMeasure($rows[$position][$column]), $positions);
                if (in_array(null, $cells, true) || array_column($cells, 'value') !== array_map('floatval', $dataset['values'])) continue;
                $units = array_unique(array_column($cells, 'unit'));
                $headerUnit = self::headingUnit($table[0][$column]);
                if (count($units) !== 1 || ($headerUnit !== '' && $units[0] !== '' && $units[0] !== $headerUnit)) continue;
                $unit = $headerUnit !== '' ? $headerUnit : $units[0];
                if ($axisUnit !== null && $unit !== $axisUnit) continue;
                $axisUnit = $unit;
                $matched = true;
                break;
            }
            if (!$matched) return false;
        }
        return true;
    }

    private static function matchesWrittenPairs(array $labels, array $values, string $evidence): bool
    {
        $parts = preg_split('/[。；;]|\R|，(?=\D)|,(?=\s*[^\d\s])|、/u', $evidence) ?: [];
        $axisUnit = null;
        foreach ($labels as $index=>$label) {
            $prefix = '~^'.preg_quote($label, '~').'(?:\s*[:：=为是]\s*|\s+)~u';
            $present = false;
            foreach ($parts as $part) {
                $part = ltrim(self::cell($part), "-* ");
                $tail = preg_replace($prefix, '', $part, 1, $matches);
                if (!$matches) continue;
                $cell = self::catalogMeasure(trim($tail ?? ''));
                if (!$cell || $cell['value'] !== (float)$values[$index] || ($axisUnit !== null && $axisUnit !== $cell['unit'])) return false;
                $axisUnit = $cell['unit'];
                $present = true;
            }
            if (!$present) return false;
        }
        return true;
    }

    public static function tables(string $evidence): array
    {
        $tables = [];
        $rows = [];
        foreach ([...(preg_split('/\R/u', $evidence) ?: []), ''] as $line) {
            $line = trim($line, ' ');
            $parts = str_contains($line, "\t") ? explode("\t", $line)
                : explode('|', preg_replace('/^\||\|$/u', '', $line) ?? '');
            $cells = array_map(self::cell(...), $parts);
            if (count($cells) > 1 && ($rows || !in_array('', $cells, true))) {
                if (count(array_filter($cells, static fn(string $cell): bool => preg_match('/^:?-{3,}:?$/D', $cell) === 1)) === count($cells)) continue;
                if ($rows && count($rows[0]) !== count($cells)) {
                    if (count($rows) > 1) $tables[] = $rows;
                    $rows = [];
                }
                $rows[] = $cells;
            } else {
                if (count($rows) > 1) $tables[] = $rows;
                $rows = [];
            }
        }
        return $tables;
    }

    private static function transpose(array $table): array
    {
        return array_map(null, ...$table);
    }

    private static function cell(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', trim($value, " \t\n\r*`")) ?? '');
    }

    private static function number(string $value): ?float
    {
        $value = str_replace(['−', '，'], ['-', ','], mb_convert_kana($value, 'n', 'UTF-8'));
        if (!preg_match('/^\s*[¥￥$€]?([+-]?(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?)[^\d.,+−-]*$/u', $value, $match)) return null;
        return (float)str_replace(',', '', $match[1]);
    }
}
