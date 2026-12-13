<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Use only free space inside authored frames. Keep component positions and data intact. */
final class PptCatalogSpacing
{
    public static function balance(array $layout): array
    {
        $data = $steps = false;
        $original = $layout;
        $layout = PptCatalogSlide::mapLayout($layout, static function (array $node) use (&$data, &$steps): array {
            if (!empty($node['decorative'])) return $node;
            if ($node['type'] === 'chart' && !empty($node['series'])) $data = true;
            if ($node['type'] !== 'flex' || ($node['direction'] ?? '') !== 'column'
                || !empty($node['wrap']) || !empty($node['padding']) || isset($node['row_gap'])
                || ($node['justify_content'] ?? '') !== 'center') return $node;
            $items = $node['children'] ?? [];
            $count = count($items);
            $height = (float)($node['size']['height'] ?? 0);
            $gap = (float)($node['gap'] ?? 0);
            if ($count < 2 || !array_is_list($items) || $height <= 0 || $gap < 0) return $node;
            $used = 0;
            foreach ($items as $item) {
                if (!empty($item['margin']) || !empty($item['rotation']) || empty($item['size']['height'])) return $node;
                $used += $item['size']['height'];
            }
            $spare = $height - $used - ($count - 1) * $gap;
            if ($spare < $height * .18 || $spare < 2) return $node;

            // Distribute numbered rows across the existing rail. The marker and its
            // text move together. Leave breathing room at both ends of the rail.
            if (($items[0]['type'] ?? '') === 'flex') {
                foreach ($items as &$row) if (!self::step($row)) return $node;
                unset($row);
                $steps = true;
                $node['children'] = $items;
                $node['gap'] = round(($height - $used) / $count, 2);
                return $node;
            }
            // A simple decorative fill may follow a taller card. Do not stretch
            // pictures, icons, arbitrary shapes or a group with additional content.
            $extra = floor($spare * .8 / $count);
            foreach ($items as &$card) if (!self::card($card, $extra)) return $node;
            unset($card);
            $node['children'] = $items;
            return $node;
        });
        if (!$data && !$steps) return $original;
        return PptCatalogSlide::mapLayout($layout, static function (array $node) use ($data): array {
            if (!empty($node['decorative']) || !empty($node['rotation'])) return $node;
            if ($data && $node['type'] === 'group') self::inset($node);
            if ($data && $node['type'] === 'table') self::tableText($node);
            if ($node['type'] !== 'flex' || ($node['direction'] ?? '') !== 'column'
                || count($node['children'] ?? []) !== 2 || !array_is_list($node['children'])) return $node;
            [$heading,$detail] = $node['children'];
            if (($heading['type'] ?? '') !== 'text' || ($detail['type'] ?? '') !== 'text'
                || !preg_match('/(?:^|_)(title|headline)$/iD',$heading['name'] ?? '')
                || !preg_match('/(?:^|_)(description|subtitle|summary)$/iD',$detail['name'] ?? '')
                || !empty($heading['decorative']) || !empty($detail['decorative'])
                || self::copy($heading) === '' || self::copy($detail) !== '') return $node;
            $height = (float)($node['size']['height'] ?? 0);
            if ($height > 0 && ($heading['size']['height'] ?? 0) >= $height * .5) {
                // Keep the empty slot editable, but centre the visible title in its own frame.
                $node['children'][0]['alignment']['vertical'] = 'center';
            }
            return $node;
        });
    }

    private static function copy(array $node): string
    {
        return trim(implode('', array_column($node['runs'] ?? [], 'text')));
    }

    private static function enlarge(array &$node, float $limit): void
    {
        $text = self::copy($node);
        $size = (float)($node['font']['size'] ?? 0);
        $line = (float)($node['font']['line_height'] ?? 1.25);
        if ($size < 8 || $line < .8 || $text === '' || preg_match('/\R/u', $text)) return;
        foreach ($node['runs'] as $run) if ((float)($run['font']['size'] ?? $size) !== $size) return;
        $width = (float)($node['size']['width'] ?? 0);
        $height = (float)($node['size']['height'] ?? 0);
        $spacing = max(0, (float)($node['font']['letter_spacing'] ?? 0));
        $target = floor(min($limit, $height / $line, $width / max(1, mb_strwidth($text) * .57) - $spacing));
        if ($target <= $size) return;
        $node['font']['size'] = $target;
        foreach ($node['runs'] as &$run) if (isset($run['font']['size'])) $run['font']['size'] = $target;
        unset($run);
    }

    /** Factual captions often replace a much longer template paragraph.
     * Estimate line count from the actual copy, including explicit breaks. */
    public static function caption(array &$node): void
    {
        $w = $node['size']['width'] ?? 0;
        $h = $node['size']['height'] ?? 0;
        $size = $node['font']['size'] ?? 0;
        $line = $node['font']['line_height'] ?? 1.3;
        if ($w < 200 || $h < 75 || $size < 8 || $line < .8 || count($node['runs'] ?? []) !== 1) return;
        $lines = preg_split('/\R/u',self::copy($node));
        $spacing = max(0,$node['font']['letter_spacing'] ?? 0);
        for ($target=26; $target>$size; --$target) {
            $chars = max(1, floor($w / ($target+$spacing)));
            $display = [];
            foreach ($lines as $text) {
                if (mb_strwidth($text)*.56 <= $chars) {
                    $display[] = $text;
                    continue;
                }
                // Break only at an existing clause boundary. A period or label
                // must remain on the same line as its value.
                $parts = preg_split('/(?<=[：，])|(?<=[,:])\s+/u',$text);
                $current = '';
                foreach ($parts as $part) {
                    $joined = $current.($current !== '' && preg_match('/[,:]$/D',$current) ? ' ' : '').$part;
                    if ($current !== '' && mb_strwidth($joined)*.56 > $chars) {
                        $display[] = $current;
                        $current = $part;
                    } else $current = $joined;
                }
                $display[] = $current;
            }
            if (count($display) * $line * $target > $h || max(array_map('mb_strwidth',$display))*.56 > $chars) continue;
            $copy = implode("\n",$display);
            if (mb_strlen($copy) > ($node['max_length'] ?? 120)) continue;
            $node['runs'][0]['text'] = $copy;
            $node['font']['size'] = $target;
            if (isset($node['runs'][0]['font'])) $node['runs'][0]['font']['size'] = $target;
            $node['alignment']['vertical'] = 'center';
            break;
        }
    }

    private static function step(array &$row): bool
    {
        if (($row['type'] ?? '') !== 'flex' || ($row['direction'] ?? '') !== 'row' || count($row['children'] ?? []) !== 2
            || !array_is_list($row['children'])) return false;
        [$marker,$copy] = $row['children'];
        if (($copy['type'] ?? '') !== 'flex' || ($copy['direction'] ?? '') !== 'column'
            || count($copy['children'] ?? []) !== 2 || !array_is_list($copy['children'])) return false;
        [$title,$detail] = $copy['children'];
        if (($title['type'] ?? '') !== 'text' || ($detail['type'] ?? '') !== 'text'
            || !preg_match('/^(step|stage)_(heading|title)$/iD',$title['name'] ?? '',$match)
            || ($detail['name'] ?? '') !== $match[1].'_description'
            || !empty($title['decorative']) || !empty($detail['decorative']) || self::copy($title) === '') return false;
        if (self::copy($detail) !== '') return true;
        $available = ($title['size']['height'] ?? 0) + ($detail['size']['height'] ?? 0);
        $target = min($available - 16, (float)($marker['size']['height'] ?? 0));
        if ($target < ($title['size']['height'] ?? 0) || $target <= 0) return true;
        $title['size']['height'] = $target;
        $title['alignment']['vertical'] = 'center';
        $detail['size']['height'] = $available - $target;
        self::enlarge($title, min(36, $target * .52));
        $row['children'][1]['children'] = [$title,$detail];
        return true;
    }

    private static function card(array &$card, float $extra): bool
    {
        if (($card['type'] ?? '') !== 'group' || count($card['children'] ?? []) !== 3
            || !array_is_list($card['children'])) return false;
        [$surface,$title,$detail] = $card['children'];
        $height = $card['size']['height'];
        if (!self::surface($surface, $card) || $extra < 1 || $extra > $height
            || ($title['type'] ?? '') !== 'text' || ($detail['type'] ?? '') !== 'text'
            || !empty($title['decorative']) || !empty($detail['decorative'])
            || self::copy($title) === '' || self::copy($detail) === ''
            || !preg_match('/(?:^|_)(heading|title)$/iD', $title['name'] ?? '')
            || !preg_match('/(?:^|_)(body|description|summary)$/iD', $detail['name'] ?? '')) return false;
        $factor = ($height + $extra) / $height;
        foreach ([1=>24,2=>19] as $index=>$cap) {
            $field = &$card['children'][$index];
            if (!isset($field['position']['y'], $field['size']['height']) || !empty($field['rotation'])) return false;
            $field['position']['y'] = round($field['position']['y'] * $factor, 2);
            $field['size']['height'] = round($field['size']['height'] * $factor, 2);
            self::enlarge($field, $cap);
            unset($field);
        }
        $card['size']['height'] = $card['children'][0]['size']['height'] = $height + $extra;
        return true;
    }

    private static function surface(array $image, array $group): bool
    {
        if (($image['type'] ?? '') !== 'image' || empty($image['decorative']) || !empty($image['is_icon'])
            || ($image['fit'] ?? '') !== 'fill' || !empty($image['rotation'])
            || !empty($image['position']['x']) || !empty($image['position']['y'])) return false;
        foreach (['width','height'] as $axis) {
            if (empty($group['size'][$axis]) || abs(($image['size'][$axis] ?? 0) - $group['size'][$axis]) > .5) return false;
        }
        return true;
    }

    /** Reduce large symmetric insets around stacked native data without changing the outer panel. */
    private static function inset(array &$panel): void
    {
        if (count($panel['children'] ?? []) !== 2 || !array_is_list($panel['children'])) return;
        [$surface,$group] = $panel['children'];
        if (!self::surface($surface,$panel) || ($group['type'] ?? '') !== 'group' || !empty($group['rotation'])
            || array_column($group['children'] ?? [],'type') !== ['chart','table']
            || count($group['children']) !== 2 || !array_is_list($group['children'])) return;
        [$chart,$table] = $group['children'];
        $width = $group['size']['width'] ?? 0;
        $height = $group['size']['height'] ?? 0;
        $w = $panel['size']['width'];
        $h = $panel['size']['height'];
        $x = $group['position']['x'] ?? 0;
        $y = $group['position']['y'] ?? 0;
        if ($x < $w * .09 || $y < $h * .09 || abs($width + 2*$x - $w) > $w * .04
            || abs($height + 2*$y - $h) > $h * .04 || !empty($chart['position']['x']) || !empty($chart['position']['y'])
            || !empty($table['position']['x']) || !empty($chart['rotation']) || !empty($table['rotation'])
            || abs(($table['size']['width'] ?? 0) - $width) > 1 || abs(($chart['size']['width'] ?? 0) - $width) > 1
            || ($table['position']['y'] ?? 0) <= ($chart['size']['height'] ?? 0)
            || abs($table['position']['y'] + ($table['size']['height'] ?? 0) - $height) > 1) return;
        $pad = round(min($w, $h) * .055);
        $delta = $h - 2*$pad - $height;
        $group['position']['x'] = $group['position']['y'] = $pad;
        $chart['size']['width'] = $table['size']['width'] = $group['size']['width'] = $w - 2*$pad;
        $group['size']['height'] = $h - 2*$pad;
        $chart['size']['height'] += $delta;
        $table['position']['y'] += $delta;
        $group['children'] = [$chart,$table];
        $panel['children'][1] = $group;
    }

    private static function tableText(array &$table): void
    {
        $columns = count($table['columns'] ?? []);
        $rows = $table['rows'] ?? [];
        if (!$columns || !$rows || !empty($table['column_widths']) || !empty($table['row_heights'])) return;
        $width = ($table['size']['width'] ?? 0) / $columns;
        $height = ($table['size']['height'] ?? 0) / (count($rows)+1);
        if ($width < 90 || $height < 70) return;
        $target = min(23, floor($height*.32));
        foreach ([$table['columns'],...$rows] as $row) {
            if (!array_is_list($row) || count($row) !== $columns) return;
            foreach ($row as $cell) {
                if (count($cell['runs'] ?? []) !== 1 || !empty($cell['col_span']) || !empty($cell['row_span'])) return;
                $units = max(1, mb_strwidth($cell['runs'][0]['text'] ?? '')*.56);
                // Allow at most two lines per cell, including the text inset.
                $target = min($target, floor(($width-20)*2/$units));
            }
        }
        $fit = static function (array $cell) use ($target): array {
            $size = $cell['runs'][0]['font']['size'] ?? $cell['font']['size'] ?? null;
            if ($size && $size<$target) {
                $cell['font']['size']=$target;
                $cell['runs'][0]['font']['size']=$target;
            }
            return $cell;
        };
        $table['columns']=array_map($fit,$table['columns']);
        foreach ($rows as $i=>$row) $table['rows'][$i]=array_map($fit,$row);
    }

    /** Only reflow a list when its headings reproduce the reviewed actions in order. */
    public static function actions(array &$page, array $actions): void
    {
        $layout = &$page['presenton_layout'];
        $headings = [];
        PptCatalogSlide::mapLayout($layout, static function(array $node) use (&$headings): array {
            if (self::isAction($node)) $headings[] = self::copy($node);
            return $node;
        });
        if ($headings !== array_values($actions) || count($actions) < 2) return;
        $index = 0;
        $layout = PptCatalogSlide::mapLayout($layout, static function (array $node) use (&$index, $actions, &$page): array {
            if (!empty($node['decorative'])) return $node;
            if ($node['type'] === 'text' && preg_match('/^(body|intro)_(paragraph|description)$/iD',$node['name'] ?? '')) {
                $parts = preg_split('/[、，,；;]\s*/u',rtrim(self::copy($node),'。.!！'));
                if ($parts === array_values($actions)) {
                    foreach ($node['runs'] as &$run) $run['text'] = '';
                    unset($run);
                }
            }
            if (!in_array($node['type'], ['flex','group'], true) || !array_is_list($node['children'] ?? [])) return $node;
            $items = $node['children'] ?? [];
            if (count($items) === count($actions)) self::spread($node);
            $titles = array_keys(array_filter($items,[self::class,'isAction']));
            if (count($titles) !== 1) return $node;
            $index++;
            $at = $titles[0];
            $heading = $items[$at];
            $prefix = explode('_',$heading['name'])[0];
            $details = array_keys(array_filter($items,static fn($n)=>$n['type']==='text'
                && empty($n['decorative']) && ($n['name'] ?? '') === $prefix.'_description'));
            if (count($details)!==1) return $node;
            $below = $details[0];
            $detail = $items[$below];
            $fragment = self::copy($detail);
            if ($fragment !== '') {
                if (!str_contains(self::copy($heading),$fragment)) return $node;
                foreach ($detail['runs'] as &$run) $run['text'] = '';
                unset($run);
                if (trim($page['notes'] ?? '') === $fragment) $page['notes'] = implode("\n",$actions);
            }
            $height = (float)($heading['size']['height'] ?? 0);
            $spare = (float)($detail['size']['height'] ?? 0);
            if ($height<=0 || $spare<=0) return $node;
            if ($node['type']==='flex' && ($node['direction'] ?? '')==='column' && $below===$at+1
                && !empty($node['size']['height']) && count($items)===2) {
                $target = min($height+$spare-18, $node['size']['height']*.70);
                if ($target>$height) {
                    $heading['size']['height'] = $target;
                    $detail['size']['height'] = $height+$spare-$target;
                    $heading['alignment']['vertical'] = 'center';
                    self::enlarge($heading,32);
                }
            } elseif ($node['type']==='group' && isset($detail['position']['y'],$heading['position']['y'])) {
                $gap = $detail['position']['y'] - $heading['position']['y'] - $height;
                if ($gap < 0 || $detail['position']['y']+$spare > ($node['size']['height'] ?? 0)+1) return $node;
                // Preserve a live detail box. For a caption outside the card,
                // keep the heading inside the original visual surface.
                if ($gap < 16 && $spare > 18) {
                    $heading['size']['height'] += $spare-18;
                    $detail['position']['y'] += $spare-18;
                    $detail['size']['height'] = 18;
                }
                $heading['alignment']['vertical'] = 'center';
                self::enlarge($heading,32);
                foreach ($items as $i=>$icon) {
                    if ($icon['type']!=='image' || empty($icon['is_icon']) || !empty($icon['asset_slot'])
                        || !empty($icon['decorative']) || !preg_match('/[?&]file=placeholder\.svg(?:&|$)/D',$icon['data'] ?? '')
                        || !isset($icon['position'],$icon['size']['width'],$icon['size']['height'])) continue;
                    $size = floor(min($icon['size']['width'],$icon['size']['height'])*.7);
                    if ($size < 12) continue;
                    $ink = $icon['color'] ?? $heading['font']['color'] ?? '#182438';
                    if (!is_string($ink) || !preg_match('/^#[a-f0-9]{6}$/iD',$ink)) continue;
                    $font = ['family'=>$heading['font']['family'] ?? 'Arial','size'=>$size,'bold'=>true,'color'=>$ink,'line_height'=>1];
                    $node['children'][$i] = [
                        'type'=>'text','name'=>'step_number','position'=>$icon['position'],'size'=>$icon['size'],
                        'font'=>$font,'alignment'=>['horizontal'=>'center','vertical'=>'center'],
                        'runs'=>[['text'=>(string)$index,'font'=>$font]],'decorative'=>false,
                    ];
                }
            }
            $node['children'][$at]=$heading;
            $node['children'][$below]=$detail;
            return $node;
        });
        if (!empty($layout['components'])) self::centreTitle($layout);
    }

    private static function centreTitle(array &$layout): void
    {
        foreach ($layout['components'] as &$component) {
            if (count($component['elements'] ?? []) !== 2 || !array_is_list($component['elements'])) continue;
            [$title,$body]=$component['elements'];
            if ($title['type']!=='text' || $body['type']!=='text' || !empty($title['decorative']) || !empty($body['decorative'])
                || !preg_match('/(?:^|_)(title|heading)$/iD',$title['name'] ?? '')
                || !preg_match('/(?:^|_)(paragraph|description)$/iD',$body['name'] ?? '')
                || self::copy($title)==='' || self::copy($body)!=='' || !empty($title['rotation']) || !empty($body['rotation'])
                || !isset($body['position']['y'],$title['position']['y'],$title['size']['height'],$body['size']['height'])) continue;
            $space=$body['size']['height'];
            if ($space < 80 || $body['position']['y'] < $title['position']['y']+$title['size']['height']) continue;
            $title['size']['height']+=$space-30;
            $body['position']['y']+=$space-30;
            $body['size']['height']=30;
            $title['alignment']['vertical']='center';
            self::enlarge($title,60);
            $component['elements']=[$title,$body];
        }
        unset($component);
    }

    private static function isAction(array $node): bool
    {
        return ($node['type'] ?? '')==='text' && empty($node['decorative'])
            && preg_match('/^(step|stage|item|card)_(heading|title)$/iD',$node['name'] ?? '') === 1;
    }

    private static function spread(array &$node): void
    {
        $items=$node['children'];
        $height=$node['size']['height'] ?? 0;
        $width=$node['size']['width'] ?? 0;
        if (!$height || !$width || !empty($node['padding']) || !empty($node['wrap'])) return;
        $used=0;
        foreach ($items as $item) {
            if ($item['type']!=='group' || empty($item['size']['height']) || !empty($item['margin'])
                || !empty($item['rotation'])) return;
            $used+=$item['size']['height'];
        }
        if ($node['type']==='flex' && ($node['direction'] ?? '')==='column'
            && ($node['justify_content'] ?? '')==='flex-start' && !isset($node['row_gap'])) {
            foreach ($items as $item) if (!array_filter($item['children'] ?? [],[self::class,'isAction'])) return;
            $gap=($height-$used)/count($items);
            if ($gap>($node['gap'] ?? 0)) {
                $node['gap']=round($gap,2);
                $node['justify_content']='center';
            }
            return;
        }
        if ($node['type']!=='group' || !empty($items[0]['position']['x']) || !empty($items[0]['position']['y'])) return;
        // Only redistribute a staircase of self-contained numbered groups
        // with no independent connector, image or other sibling to displace.
        $bottom=0;
        $right=0;
        foreach ($items as $item) {
            $x=$item['position']['x'] ?? -1;
            $y=$item['position']['y'] ?? -1;
            if ($x<0 || $y<$bottom || empty($item['size']['width'])
                || $x+$item['size']['width']<=$right || !array_filter($item['children'] ?? [],
                    static fn($n)=>preg_match('/^(item|step|stage)_number$/iD',$n['name'] ?? ''))) return;
            $right=$x+$item['size']['width'];
            $bottom=$y+$item['size']['height'];
        }
        if ($bottom>=$height*.8 || $right>=$width*.85) return;
        foreach ($items as $i=>$item) {
            $ratio=($i+.5)/count($items);
            $node['children'][$i]['position']['x']+=round(($width-$right)*$ratio,2);
            $node['children'][$i]['position']['y']+=round(($height-$bottom)*$ratio,2);
        }
    }
}
