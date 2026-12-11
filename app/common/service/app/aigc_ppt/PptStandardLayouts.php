<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/**
 * Adapts selected Presenton Template V2 layouts to the native editable slide grid.
 * The profiles record the upstream template, layout and component identifiers.
 */
final class PptStandardLayouts
{
    public static function catalog(array $template, array $allowedNative, bool $images): array
    {
        $preferred = match ($template['frame'] ?? 'classic') {
            'rail' => ['visual-left', 'step-cards', 'vertical-timeline', 'summary-split', 'cover-visual-left'],
            'band' => ['evidence-chart', 'evidence-chart-wide', 'evidence-table', 'comparison-cards', 'cover-visual-right'],
            default => ['comparison-cards', 'feature-cards', 'visual-right', 'paired-image-cards', 'cover-visual-right'],
        };

        $result = [];
        foreach (array_unique([...$preferred, ...array_keys(self::profiles())]) as $id) {
            $profile = self::find($id);
            if (in_array($profile['layout'], $allowedNative, true) && ($images || !$profile['assets'])) {
                $result[] = $profile;
            }
        }
        return $result;
    }

    public static function find(string $id): ?array
    {
        $profiles = self::profiles();
        return isset($profiles[$id]) ? ['id'=>$id] + $profiles[$id] : null;
    }

    public static function blockCapacity(array $profile, int $count): array
    {
        if ($count === 0) return [];
        $positions = self::positions($profile['composition'], $count);
        $limits = [];
        foreach ($profile['slots'] as $group) {
            for ($i = 0; $i < $group['max'] && count($limits) < $count; ++$i) {
                [, , $width, $height] = $positions[count($limits)];
                $limits[] = [
                    'heading_chars'=>$group['heading_chars'], 'body_chars'=>$group['body_chars'],
                    'heading_width'=>min(50, $width * 8), 'body_width'=>min(150, $width * $height * 6),
                ];
            }
        }
        return $limits;
    }

    public static function compose(array $outline, array $content, string $id, bool $images): array
    {
        $profile = self::find($id);
        if (!$profile || $profile['layout'] !== ($outline['layout'] ?? '') || (!$images && $profile['assets'])) {
            return $content;
        }

        $layout = $profile['composition'];
        $content['layout_id'] = $id;
        unset($content['scene'], $content['figures']);

        if ($layout === 'paired-image-cards') {
            $items = self::items($content, $outline, count($profile['assets']));
            unset($content['image_brief']);
            if (count($items) !== count($profile['assets'])) {
                unset($content['layout_id']);
                return $content;
            }
            foreach ($profile['assets'] as $index => $asset) {
                [$heading, $text] = $items[$index];
                $brief = PptStandardVisuals::brief($content['visual_scenes'][$asset['id']] ?? null)
                    ?: self::defaultBrief($heading, $asset['role']);
                $content['figures'][] = ['id'=>$asset['id'], 'heading'=>$heading, 'text'=>$text, 'brief'=>$brief];
            }
            return $content;
        }

        if (!$profile['assets']) {
            unset($content['image_brief']);
        } else {
            $asset = $profile['assets'][0];
            $brief = PptStandardVisuals::brief($content['visual_scene'] ?? null) ?: PptDeck::text($content['image_brief'] ?? '', 400);
            $content['image_brief'] = $brief ?: self::defaultBrief(PptDeck::text($outline['title'] ?? '', 75), $asset['role']);
        }
        if ($profile['layout'] === 'cover') {
            $content['media_side'] = $layout === 'cover-left' ? 'left' : 'right';
            return $content;
        }

        $maximum = array_sum(array_column($profile['slots'], 'max'));
        $items = self::items($content, $outline, $maximum);
        if (!$items) {
            unset($content['image_brief']);
            return $content;
        }

        $slots = self::positions($layout, count($items));
        $blocks = [];
        foreach ($items as $index => [$heading, $text]) {
            [$x, $y, $width, $height, $style] = $slots[$index];
            $blocks[] = [
                'id'=>'content-'.($index + 1),
                'col'=>$x, 'row'=>$y, 'w'=>$width, 'h'=>$height,
                'heading'=>self::fit($heading, min(50, $width * 8)),
                'text'=>self::fit($text, min(150, $width * $height * 6)),
                'style'=>$style,
            ];
        }

        $caption = PptDeck::text($content['image_caption'] ?? '', 42)
            ?: PptDeck::text($outline['title'] ?? '', 42, true);
        $visual = match ($layout) {
            'split-image-left' => ['type'=>'image', 'col'=>0, 'row'=>0, 'w'=>6, 'h'=>6, 'caption'=>$caption],
            'split-image-right' => ['type'=>'image', 'col'=>5, 'row'=>0, 'w'=>7, 'h'=>6, 'caption'=>$caption],
            'chart' => ['type'=>'chart', 'col'=>0, 'row'=>0, 'w'=>8, 'h'=>6],
            'chart-wide' => ['type'=>'chart', 'col'=>0, 'row'=>2, 'w'=>12, 'h'=>4],
            'table' => ['type'=>'table', 'col'=>0, 'row'=>0, 'w'=>12, 'h'=>4],
            default => null,
        };
        $content['scene'] = ['version'=>2, 'blocks'=>$blocks] + ($visual ? ['visuals'=>[$visual]] : []);
        return $content;
    }

    private static function profiles(): array
    {
        static $profiles;
        return $profiles ??= json_decode(
            (string)file_get_contents(__DIR__.'/presenton/standard-layout-profiles.json'),
            true,
            16,
            JSON_THROW_ON_ERROR
        );
    }

    /** Retain only written copy. Short output should fill fewer blocks. */
    private static function items(array $content, array $outline, int $maximum): array
    {
        $items = [];
        foreach (is_array($content['blocks'] ?? null) ? $content['blocks'] : [] as $block) {
            if (!is_array($block)) continue;
            $heading = PptDeck::text($block['heading'] ?? '', 48);
            $text = PptDeck::text($block['text'] ?? '', 200);
            if ($heading !== '') $items[] = [$heading, $text];
            elseif ($text !== '') $items[] = self::split($text);
            if (count($items) === $maximum) break;
        }
        if ($items) return $items;

        foreach (is_array($content['points'] ?? null) ? $content['points'] : [] as $point) {
            $point = PptDeck::text($point, 180);
            if ($point !== '') $items[] = self::split($point);
            if (count($items) === $maximum) break;
        }
        if ($items) return $items;

        $summary = PptDeck::text($outline['summary'] ?? '', 160);
        return $summary !== '' ? [self::split($summary)] : [];
    }

    private static function split(string $text): array
    {
        $parts = preg_split('/[：:，,。；;]|(?<=\.)\s/u', $text, 2) ?: [];
        $lead = trim($parts[0] ?? '');
        if (isset($parts[1]) && $lead !== '' && mb_strwidth($lead) <= 34) {
            return [$lead, trim($parts[1])];
        }
        $lead = self::fit($text, 32);
        if ($lead === $text) return [$lead, ''];
        $head = str_ends_with($lead, '…') ? substr($lead, 0, -strlen('…')) : $lead;
        return [$head, trim(mb_substr($text, mb_strlen($head)))];
    }

    /** The native grid permits two rows at minimum height per content band. */
    private static function positions(string $layout, int $count): array
    {
        if ($layout === 'table') return [[0, 4, 12, 2, 'plain']];
        if ($layout === 'focus') return [[1, 1, 10, 4, 'accent']];
        if ($layout === 'chart-wide') {
            $width = intdiv(12, $count);
            return array_map(static fn(int $i) => [$i * $width, 0, $width, 2, 'plain'], range(0, $count - 1));
        }
        if ($layout === 'vertical-timeline') {
            $height = intdiv(6, $count);
            return array_map(static fn(int $i) => [($i % 2) * 4, $i * $height, 8, $height, $i === 0 ? 'accent' : 'card'], range(0, $count - 1));
        }

        $vertical = match ($layout) {
            'split-image-left' => [6, 6],
            'split-image-right' => [0, 5],
            'chart' => [8, 4],
            default => null,
        };
        if ($vertical) {
            $height = intdiv(6, $count);
            return array_map(static fn(int $i) => [$vertical[0], $i * $height, $vertical[1], $height, 'card'], range(0, $count - 1));
        }
        if ($layout === 'summary' && $count > 1) {
            $height = intdiv(6, $count - 1);
            return [[0, 0, 6, 6, 'accent'], ...array_map(static fn(int $i) => [6, $i * $height, 6, $height, 'card'], range(0, $count - 2))];
        }
        if ($count === 1) return [[0, 0, 12, 6, 'accent']];

        if ($layout === 'comparison' || ($layout === 'cards' && $count === 4)) {
            $height = $count > 2 ? 3 : 6;
            return array_map(static fn(int $i) => [($i % 2) * 6, intdiv($i, 2) * $height, 6, $height, $i === 0 ? 'accent' : 'card'], range(0, $count - 1));
        }

        $width = intdiv(12, $count);
        return array_map(static fn(int $i) => [$i * $width, 0, $width, 6, $layout === 'steps' && $i === 0 ? 'accent' : 'card'], range(0, $count - 1));
    }

    private static function fit(string $text, int $width): string
    {
        return rtrim(mb_strimwidth($text, 0, $width, '…', 'UTF-8'));
    }

    private static function defaultBrief(string $subject, string $role): string
    {
        return 'Editorial visual for '.$subject.'. '.$role
            .' Show an illustrative concept unless the source specifies the actual subject appearance. Exclude text and logos.';
    }
}
