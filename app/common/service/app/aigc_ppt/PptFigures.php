<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

final class PptFigures
{
    public static function normalize(mixed $items): array
    {
        if (!is_array($items) || !array_is_list($items) || count($items) > 3) {
            throw new InvalidArgumentException('图文区块格式无效');
        }
        $figures = [];
        foreach ($items as $item) {
            $id = $item['id'] ?? '';
            if (!is_string($id) || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $id) || isset($figures[$id])) {
                throw new InvalidArgumentException('图文区块标识无效');
            }
            $figures[$id] = [
                'id' => $id,
                'heading' => PptDeck::text($item['heading'] ?? '', 40, true),
                'text' => PptDeck::text($item['text'] ?? '', 100),
                'brief' => PptDeck::text($item['brief'] ?? '', 400),
            ];
        }
        return array_values($figures);
    }

    /** Only stored receipts or an upload owned by the editing user may be attached. */
    public static function attach(array &$page, array $request, array $owned, callable $lookup): void
    {
        $key = PptDeck::text($request['asset_key'] ?? '', 100);
        if ($key !== '') {
            $page['asset'] = $owned[$key] ?? $lookup($key);
            $page['asset_key'] = $key;
        }
    }

    public static function owned(array $slides): array
    {
        $assets = [];
        foreach ($slides as $slide) {
            foreach ([$slide, ...($slide['figures'] ?? [])] as $item) {
                if (isset($item['asset_key'], $item['asset'])) $assets[$item['asset_key']] = $item['asset'];
            }
        }
        return $assets;
    }

    /** Collect real, unfilled visual requests in reading order. */
    public static function plan(array $slides, bool $hasCover): array
    {
        $jobs = [];
        foreach ($slides as $page => $slide) {
            if (!empty($slide['figures'])) {
                foreach ($slide['figures'] as $figure) {
                    if (!empty($figure['brief']) && empty($figure['asset'])) {
                        $jobs[] = ['page'=>$page, 'figure'=>$figure['id'], 'prompt'=>$figure['brief']];
                    }
                }
            } elseif ((!in_array($slide['layout'], ['chart','table'], true) || in_array('image',array_column($slide['scene']['visuals'] ?? [],'type'),true)) && !empty($slide['image_brief'])
                && empty($slide['asset']) && !($hasCover && $page === 0 && $slide['layout'] === 'cover')) {
                $jobs[] = ['page'=>$page, 'figure'=>'', 'prompt'=>$slide['image_brief']];
            }
        }
        return $jobs;
    }

    /** Give each page a visual before spending the remaining slots on detail images. */
    public static function automaticPlan(array $slides, int $limit): array
    {
        $rounds = [];
        $counts = [];
        foreach (self::plan($slides, false) as $job) {
            $page = $job['page'];
            $round = $counts[$page] ?? 0;
            $rounds[$round][] = $job;
            $counts[$page] = $round + 1;
        }
        return array_slice(array_merge([], ...$rounds), 0, $limit);
    }
}
