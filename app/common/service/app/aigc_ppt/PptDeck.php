<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Validated document shared by the workspace and the PowerPoint writer. */
final class PptDeck
{
    public const MAX_PAGES = 50;
    public const MAX_SOURCE = 30000;
    public const LAYOUTS = ['cover', 'list', 'compare', 'timeline', 'table', 'chart'];
    public const THEMES = [
        'business' => ['background' => 'F3F7FC', 'ink' => '142940', 'accent' => '086A9F', 'panel' => 'DDECF7'],
        'minimal' => ['background' => 'FAF8F3', 'ink' => '272820', 'accent' => '526C44', 'panel' => 'E8EDDF'],
        'technology' => ['background' => '111E35', 'ink' => 'F5F8FD', 'accent' => '64DEEF', 'panel' => '233651'],
    ];

    public static function outline(array $rows, ?int $expected = null): array
    {
        if (!array_is_list($rows) || count($rows) < 1 || count($rows) > self::MAX_PAGES || ($expected !== null && count($rows) !== $expected)) {
            throw new InvalidArgumentException('大纲页数不符合要求');
        }
        return array_map([self::class, 'outlinePage'], $rows);
    }

    public static function outlinePage(mixed $row): array
    {
        if (!is_array($row)) throw new InvalidArgumentException('大纲内容格式有误');
        return [
            'title' => self::text($row['title'] ?? '', 100, true),
            'summary' => self::text($row['summary'] ?? $row['subtitle'] ?? '', 500),
            'layout' => in_array($row['layout'] ?? null, self::LAYOUTS, true) ? $row['layout'] : 'list',
        ];
    }

    public static function slide(array $outline, array $content): array
    {
        $points = self::texts($content['points'] ?? [], 4, 100);
        $rows = [];
        foreach (array_slice(is_array($content['rows'] ?? null) ? $content['rows'] : [], 0, 5) as $row) {
            $cells = self::texts($row, 4, 30);
            if ($cells) $rows[] = $cells;
        }
        if ($rows) {
            $columns = count($rows[0]);
            $rows = array_values(array_filter($rows, static fn(array $row): bool => count($row) === $columns));
        }
        $chart = [];
        foreach (array_slice(is_array($content['chart'] ?? null) ? $content['chart'] : [], 0, 8) as $row) {
            if (!is_array($row) || !is_numeric($row['value'] ?? null)) continue;
            $label = self::text($row['label'] ?? '', 21);
            $value = (float)$row['value'];
            if ($label !== '' && is_finite($value)) $chart[$label] = ['label' => $label, 'value' => $value];
        }
        $series = [];
        foreach (array_slice((array)($content['series'] ?? []),0,3) as $group) {
            if (!is_array($group) || !is_array($group['values'] ?? null) || count($group['values']) !== count($chart)) continue;
            $values = array_filter($group['values'],static fn($v) => is_numeric($v) && is_finite((float)$v));
            if (count($values) === count($chart)) $series[] = ['name'=>self::text($group['name'] ?? '',40),'values'=>array_values(array_map('floatval',$values))];
        }
        $metrics = [];
        foreach (array_slice((array)($content['metrics'] ?? []),0,3) as $item) {
            if (!is_array($item)) continue;
            $value = self::text((string)($item['value'] ?? ''),40);
            if ($value !== '') $metrics[] = ['label'=>self::text($item['label'] ?? '',40),'value'=>$value,'detail'=>self::text($item['detail'] ?? '',80)];
        }
        $layout = $outline['layout'];
        if (($layout === 'table' && count($rows) < 2) || ($layout === 'chart' && count($chart) < 2)) $layout = 'list';
        $scene = [];
        if (isset($content['scene']) && $layout !== 'cover') {
            $candidate = PptScene::normalize($content['scene']);
            if (PptScene::fitsLayout($candidate,$layout)) {
                $scene['scene'] = $candidate;
            }
        }
        if (!empty($content['figures']) && in_array($layout, ['list','compare','timeline'], true)) {
            $scene = ['figures' => PptFigures::normalize($content['figures'])];
        }
        $layoutId = is_string($content['layout_id'] ?? null) ? $content['layout_id'] : '';
        $profile = $layoutId !== '' ? PptStandardLayouts::find($layoutId) : null;
        $profileMeta = ($profile['layout'] ?? null) === $layout ? ['layout_id'=>$layoutId] : [];
        $planned = $content['planned_layout_id'] ?? null;
        $warning = $content['layout_warning'] ?? null;
        if (is_string($planned) && PptStandardLayouts::find($planned)
            && in_array($warning, ['layout_fallback', 'source_table', 'chart_evidence'], true)) {
            $profileMeta += ['planned_layout_id'=>$planned, 'layout_warning'=>$warning];
        }
        $slots = [];
        $slotIds = ['main-image', ...array_column($scene['figures'] ?? [], 'id')];
        foreach (array_slice((array)($content['asset_slots'] ?? []), 0, count($slotIds)) as $slot) {
            if (!is_array($slot)) continue;
            $id = $slot['id'] ?? null;
            $status = $slot['status'] ?? null;
            if (in_array($id, $slotIds, true) && in_array($status, ['success', 'failed'], true)) {
                $slots[$id] = ['id'=>$id, 'status'=>$status];
            }
        }
        if ($slots) $profileMeta['asset_slots'] = array_values($slots);
        return $scene + $profileMeta + [
            'title' => $outline['title'], 'layout' => $layout,
            'media_side' => ($content['media_side'] ?? '') === 'left' ? 'left' : 'right',
            'subtitle' => self::text($content['subtitle'] ?? '', 84),
            'points' => $points ?: self::texts([$outline['summary'] ?? ''], 1, 100),
            'rows' => $rows, 'chart' => array_values($chart),
            'heading_x' => max(0,min(55,(float)($content['heading_x'] ?? 6))),
            'heading_y' => max(0,min(65,(float)($content['heading_y'] ?? ($layout === 'cover' ? 25 : 6.5)))),
            'font_size' => max(16,min(56,(int)($content['font_size'] ?? (mb_strwidth($outline['title']) > 72 ? 25 : ($layout === 'cover' ? 44 : 32))))),
            'metrics' => $metrics, 'series' => $series,
            'chart_type' => ($content['chart_type'] ?? '') === 'line' ? 'line' : 'bar',
            'unit' => self::text($content['unit'] ?? '', 24),
            'image_brief' => self::text($content['image_brief'] ?? '',400),
            'source_label' => self::text($content['source_label'] ?? '', 96),
            'eyebrow' => self::text($content['eyebrow'] ?? '', 45),
            'notes' => self::text($content['notes'] ?? '', 1500),
            'frame' => in_array($content['frame'] ?? '', PptWorkflow::FRAMES, true) ? $content['frame'] : 'classic',
        ];
    }

    /** Keep the surrounding Smart deck usable when one proposed data visual lacks evidence. */
    public static function smartSlide(array $plan, array $content, string $source): array
    {
        if (isset($content['figures'])) {
            try {
                $content['figures'] = PptFigures::normalize($content['figures']);
            } catch (InvalidArgumentException) {
                unset($content['figures']);
            }
        }
        if (!empty($content['figures'])) unset($content['scene']);
        if (isset($content['scene'])) {
            $scene = $content['scene'];
            $blocks = is_array($scene['blocks'] ?? null) ? $scene['blocks'] : [];
            foreach ($blocks as $i => $block) {
                if (!is_array($block) || !is_int($block['w'] ?? null) || !is_int($block['h'] ?? null)) continue;
                $width = max(1, min(12, $block['w']));
                $height = max(1, min(6, $block['h']));
                $scene['blocks'][$i]['heading'] = mb_strimwidth(self::text($block['heading'] ?? '',48), 0, $width*10, '…', 'UTF-8');
                $scene['blocks'][$i]['text'] = mb_strimwidth(self::text($block['text'] ?? '',240), 0, $width*$height*7, '…', 'UTF-8');
            }
            try {
                $content['scene'] = PptScene::normalize($scene);
            } catch (InvalidArgumentException) {
                unset($content['scene']);
            }
        }
        $slide = self::slide($plan, $content);
        if ($slide['layout'] === 'compare' && empty($slide['scene']) && empty($slide['figures']) && empty($slide['image_brief'])) {
            $scene = PptScene::comparison($slide['points']);
            if ($scene) $slide['scene'] = $scene;
        }
        if ($slide['layout'] === $plan['layout']) {
            try {
                self::checkChartEvidence($slide, $source);
                if (!empty($content['points']) && empty($slide['scene']) && !$slide['metrics'] && !$slide['image_brief']) {
                    $scene = PptScene::evidence($slide['layout'],$slide['points']);
                    if ($scene) $slide['scene'] = $scene;
                }
                return $slide;
            } catch (InvalidArgumentException) {
                // The title and qualitative explanation can still be used.
            }
        }

        $plan['layout'] = 'list';
        if (isset($content['scene']['visuals'])) {
            $content['scene']['visuals'] = array_values(array_filter($content['scene']['visuals'],static fn(array $v): bool => $v['type'] === 'image'));
        }
        unset($content['chart'], $content['series'], $content['metrics'], $content['rows'], $content['unit'], $content['source_label']);
        return self::slide($plan, $content);
    }

    /** Require the data points on a generated quantitative page to be present in the supplied material. */
    public static function checkChartEvidence(array $page, string $source): void
    {
        if ($page['layout'] !== 'chart') return;
        $normalize = static fn(string $text): string => str_replace(['−','，'],['-',','],mb_convert_kana($text,'n','UTF-8'));
        preg_match_all('/[+\-]?(?:\d{1,3}(?:,\d{3})+|\d+)(?:\.\d+)?/u',$normalize($source),$matches);
        $available = array_map(static fn(string $number): float => (float)str_replace(',','',$number),$matches[0]);
        $datasets = $page['series'] ? array_column($page['series'],'values') : [array_column($page['chart'],'value')];
        foreach ($datasets as $values) {
            foreach ($values as $value) {
                if (!in_array((float)$value,$available,true)) throw new InvalidArgumentException('材料中找不到图表数值，请核对原始数据');
            }
        }
    }

    public static function text(mixed $value, int $limit, bool $required = false): string
    {
        $value = is_string($value) ? trim($value) : '';
        $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $value) ?? '';
        if ($required && $value === '') throw new InvalidArgumentException('请填写必填内容');
        return mb_substr($value, 0, $limit);
    }

    private static function texts(mixed $value, int $count, int $limit): array
    {
        if (!is_array($value)) return [];
        return array_values(array_filter(array_map(static fn($item) => self::text($item, $limit), array_slice($value, 0, $count)), static fn($item) => $item !== ''));
    }

    public static function theme(string $selection): array
    {
        return self::THEMES[$selection] ?? self::THEMES['business'];
    }
}
