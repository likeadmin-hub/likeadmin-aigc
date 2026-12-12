<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Bind otherwise empty quantitative card fields to the same source matrix as the editable chart. */
final class PptCatalogDataCards
{
    public static function complete(array $layout, array $outline, string $source): array
    {
        $topic = $outline['title']."\n".($outline['summary'] ?? '');
        $overview = (bool)preg_match('/概况|概览|概觀|综述|总览|總覽|\boverview\b|\bat a glance\b/iu', $outline['title']);
        $table = PptStandardEvidence::catalogTable($topic, $source, 13, 9, !$overview);
        if (!$table) return $layout;
        $facts = [];
        $categories = array_slice($table[0], 1);
        foreach (array_slice($table, 1) as $row) {
            $chart = PptStandardEvidence::sourceSeries([$row[0]], $categories, $source);
            if (!$chart) continue;
            $details = [];
            foreach ($categories as $i=>$category) $details[] = $category.' '.$row[$i+1];
            $units = array_map(static function (string $heading): string {
                return preg_match('/[(（]([^()（）]+)[)）]$/u', $heading, $m) ? $m[1] : '';
            }, $categories);
            $facts[] = ['label'=>$row[0], 'text'=>implode(' · ', $details),
                'chart'=>count(array_unique($units)) === 1 ? $chart : []];
        }
        if (!$facts) return $layout;
        $fill = static function (array &$node, array $fact) use (&$fill): void {
            $name = $node['name'] ?? '';
            if (($node['type'] ?? '') === 'text' && empty($node['decorative'])) {
                $old = trim(implode('', array_column($node['runs'] ?? [], 'text')));
                $value = '';
                if (preg_match('/heading|label|title/i', $name)) $value = $fact['label'];
                elseif (preg_match('/description|detail|body/i', $name)) $value = $fact['text'];
                if ($value !== '' && mb_strlen($value) <= ($node['max_length'] ?? 120) && $old === '') {
                    $node['runs'] = [array_replace($node['runs'][0] ?? [], ['text'=>$value])];
                }
            } elseif (($node['type'] ?? '') === 'chart' && empty($node['series'])
                && $fact['chart'] && in_array($node['chart_type'] ?? '', ['line','bar','horizontal_bar','area'], true)) {
                $node['categories'] = $fact['chart']['categories'];
                $node['series'] = $fact['chart']['series'];
            }
            foreach (['children','elements'] as $key) {
                if (isset($node[$key])) foreach ($node[$key] as &$child) $fill($child, $fact);
            }
            if (isset($node['child'])) $fill($node['child'], $fact);
        };
        $text = static function (array $node) use (&$text): array {
            $lines = [];
            if (($node['type'] ?? '') === 'text') {
                $copy = trim(implode('', array_column($node['runs'] ?? [], 'text')));
                if ($copy !== '') $lines[] = $copy;
            }
            foreach (['children','elements'] as $key) foreach ($node[$key] ?? [] as $child) array_push($lines, ...$text($child));
            if (isset($node['child'])) array_push($lines, ...$text($node['child']));
            return $lines;
        };
        $visit = static function (array &$node) use (&$visit, $fill, $text, $facts, $topic): void {
            foreach (['elements','children'] as $key) {
                if (!isset($node[$key])) continue;
                $unassigned = $facts;
                $empty = [];
                foreach ($node[$key] as $index=>&$child) {
                    if (!preg_match('/^(?:metric|summary)_(?:item|card)_\d+$/i', $child['name'] ?? '')) {
                        $visit($child);
                        continue;
                    }
                    $current = $text($child);
                    if (!$current && !self::containsExhibit($child)) {
                        $empty[] = $index;
                        continue;
                    }
                    // The source row belongs to its existing label even if the model reorders cards.
                    foreach ($unassigned as $i=>$fact) {
                        if (!in_array($fact['label'], $current, true)) continue;
                        $compatible = !array_filter($current, static fn(string $v): bool =>
                            !str_contains($fact['label'].' '.$fact['text'], $v) && $v !== trim($topic));
                        if ($compatible) $fill($child, $fact);
                        unset($unassigned[$i]);
                        break;
                    }
                }
                unset($child);
                foreach ($empty as $index) {
                    $fact = array_shift($unassigned);
                    if ($fact) $fill($node[$key][$index], $fact);
                    elseif (($node['type'] ?? '') === 'grid') unset($node[$key][$index]);
                }
                $node[$key] = array_values($node[$key]);
            }
            if (isset($node['child'])) $visit($node['child']);
        };
        if (isset($layout['components'])) foreach ($layout['components'] as &$component) $visit($component);
        if (isset($layout['elements'])) $visit($layout);
        return $layout;
    }

    private static function containsExhibit(array $node): bool
    {
        $type = $node['type'] ?? '';
        if (($type === 'chart' && !empty($node['series'])) || ($type === 'table' && !empty($node['rows']))
            || ($type === 'image' && empty($node['decorative']) && empty($node['is_icon']))
            || in_array($type, ['text-list','infographic'], true)) return true;
        foreach (['elements','children'] as $key) {
            foreach ($node[$key] ?? [] as $child) if (self::containsExhibit($child)) return true;
        }
        return isset($node['child']) && self::containsExhibit($node['child']);
    }
}
