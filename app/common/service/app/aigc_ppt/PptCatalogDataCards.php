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
            $facts[] = ['label'=>$row[0], 'text'=>implode(' · ', $details), 'chart'=>$chart];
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
                && in_array($node['chart_type'] ?? '', ['line','bar','horizontal_bar','area'], true)) {
                $node['categories'] = $fact['chart']['categories'];
                $node['series'] = $fact['chart']['series'];
            }
            foreach (['children','elements'] as $key) {
                if (isset($node[$key])) foreach ($node[$key] as &$child) $fill($child, $fact);
            }
            if (isset($node['child'])) $fill($node['child'], $fact);
        };
        $visit = static function (array &$node) use (&$visit, $fill, $facts): void {
            foreach (['elements','children'] as $key) {
                if (!isset($node[$key])) continue;
                $card = 0;
                foreach ($node[$key] as &$child) {
                    if (preg_match('/^(?:metric|summary)_(?:item|card)_\d+$/i', $child['name'] ?? '') && isset($facts[$card])) {
                        $fill($child, $facts[$card++]);
                    } else $visit($child);
                }
            }
            if (isset($node['child'])) $visit($node['child']);
        };
        foreach ($layout['components'] as &$component) $visit($component);
        return $layout;
    }
}
