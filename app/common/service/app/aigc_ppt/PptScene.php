<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Narrative content on a 12-column, 6-row grid, shared by browser and PowerPoint. */
final class PptScene
{
    /** Compose labelled comparisons when the model supplies evidence but omits coordinates. */
    public static function comparison(array $points): ?array
    {
        if (count($points) < 2 || count($points) > 4) return null;
        $blocks = [];
        foreach ($points as $index => $point) {
            if (!preg_match('/^([^：:\n]{1,28})[：:]\s*(.+)$/us', $point, $parts)) return null;
            $blocks[] = ['id'=>'point-'.($index+1), 'heading'=>trim($parts[1]), 'text'=>trim($parts[2]), 'style'=>'card'];
        }
        // Two long comparisons read better side by side. Four entries use two rows.
        $columns = count($blocks) === 3 ? 3 : 2;
        $width = intdiv(12, $columns);
        $height = count($blocks) === 4 ? 3 : 6;
        foreach ($blocks as $index => &$block) {
            $block += ['col'=>($index % $columns)*$width, 'row'=>intdiv($index,$columns)*$height, 'w'=>$width, 'h'=>$height];
        }
        unset($block);
        try {
            return self::normalize(['version'=>2, 'blocks'=>$blocks]);
        } catch (InvalidArgumentException) {
            return null; // Keep the complete editable points when text exceeds the grid.
        }
    }

    /** Pair native evidence with the observations actually supplied for the page. */
    public static function evidence(string $layout, array $points): ?array
    {
        if (!in_array($layout,['chart','table'],true) || !$points || count($points) > 3) return null;
        $height = intdiv(6,count($points));
        $blocks = [];
        foreach ($points as $i=>$point) {
            $parts = preg_split('/[：:，,。]|(?<=\.)\s/u',$point,2);
            $heading = trim($parts[0]);
            $text = trim($parts[1] ?? '');
            if (!$heading || mb_strwidth($heading)>40 || mb_strwidth($text)>4*$height*7) return null;
            $blocks[] = ['id'=>'observation-'.($i+1),'col'=>8,'row'=>$i*$height,'w'=>4,'h'=>$height,
                'heading'=>$heading,'text'=>$text,'style'=>$i === 0 ? 'accent' : 'plain'];
        }
        return self::normalize(['version'=>2,'blocks'=>$blocks,'visuals'=>[['type'=>$layout,'col'=>0,'row'=>0,'w'=>8,'h'=>6]]]);
    }

    /** Add a photo to a narrative page whose original scene only allocated text boxes. */
    public static function placeImage(array $page): array
    {
        $scene = $page['scene'] ?? [];
        $blocks = $scene['blocks'] ?? [];
        if (!$blocks || count($blocks) > 3 || !empty($scene['visuals']) || !empty($page['figures'])
            || !in_array($page['layout'], ['list','compare','timeline'], true)) return $scene;
        $side = ($page['media_side'] ?? '') === 'left' ? 'image-left' : 'image-right';
        $arranged = PptSmartComposer::arrange($side, $blocks);
        foreach ($blocks as $i => $block) {
            $arranged['blocks'][$i] = array_replace($block, array_intersect_key($arranged['blocks'][$i], array_flip(['col','row','w','h'])));
        }
        try {
            return self::normalize($arranged);
        } catch (InvalidArgumentException $error) {
            return $scene; // Keep the complete text and use the existing image-and-text renderer.
        }
    }

    /** Extend neighbours on one edge into a missing image's rectangle; keep all other evidence in place. */
    public static function imageFreeBlocks(array $scene): array
    {
        $image = array_column($scene['visuals'] ?? [], null, 'type')['image'] ?? null;
        if (!$image) return [];
        $best = [];
        $bestArea = 0;
        foreach ([['col','w','row','h'], ['row','h','col','w']] as [$main,$size,$cross,$span]) {
            foreach ([true,false] as $before) {
                $boxes = [];
                $area = 0;
                foreach ($scene['blocks'] as $block) {
                    $touches = $before ? $block[$main]+$block[$size] === $image[$main] : $image[$main]+$image[$size] === $block[$main];
                    if (!$touches || $block[$cross] < $image[$cross] || $block[$cross]+$block[$span] > $image[$cross]+$image[$span]) continue;
                    $box = array_intersect_key($block,array_flip(['col','row','w','h']));
                    if (!$before) $box[$main] = $image[$main];
                    $box[$size] += $image[$size];
                    $boxes[$block['id']] = $box;
                    $area += $image[$size]*$block[$span];
                }
                if ($area > $bestArea) {
                    $best = $boxes;
                    $bestArea = $area;
                }
            }
        }
        return $best;
    }

    public static function normalize(mixed $scene): array
    {
        if (!is_array($scene) || ($scene['version'] ?? null) !== 2 || !is_array($scene['blocks'] ?? null)
            || !array_is_list($scene['blocks']) || !count($scene['blocks']) || count($scene['blocks']) > 6) {
            throw new InvalidArgumentException('页面区块格式无效');
        }
        $blocks = [];
        $occupied = [];
        foreach ($scene['blocks'] as $block) {
            $id = $block['id'] ?? null;
            if (!is_string($id) || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/D',$id) || isset($blocks[$id])) throw new InvalidArgumentException('页面区块标识无效');
            ['col'=>$col,'row'=>$row,'w'=>$w,'h'=>$h] = self::reserve($block,$occupied);
            $heading = PptDeck::text($block['heading'] ?? '',48,true);
            $text = PptDeck::text($block['text'] ?? '',240);
            if (mb_strwidth($heading)>$w*10 || mb_strwidth($text)>$w*$h*7) throw new InvalidArgumentException('区块内容超过版面容量，请精简文字');
            $style = $block['style'] ?? 'plain';
            if (!in_array($style,['plain','card','accent'],true)) throw new InvalidArgumentException('页面区块样式无效');
            $blocks[$id] = compact('id','col','row','w','h','heading','text','style');
        }
        $normalized = ['version'=>2,'blocks'=>array_values($blocks)];
        if (!isset($scene['visuals'])) return $normalized;
        if (!is_array($scene['visuals']) || !array_is_list($scene['visuals']) || count($scene['visuals']) > 2) {
            throw new InvalidArgumentException('视觉区域格式无效');
        }
        $visuals = [];
        foreach ($scene['visuals'] as $visual) {
            $type = $visual['type'] ?? '';
            if (!in_array($type,['chart','table','image'],true) || isset($visuals[$type])) throw new InvalidArgumentException('视觉区域类型无效');
            $box = self::reserve($visual,$occupied);
            if ($type !== 'image' && ($box['w'] < 6 || $box['h'] < 4)) throw new InvalidArgumentException('数据区域空间不足');
            $visuals[$type] = $box + ['type'=>$type,'caption'=>PptDeck::text($visual['caption'] ?? '',42,$type === 'image')];
        }
        if ($visuals) $normalized['visuals'] = array_values($visuals);
        return $normalized;
    }

    public static function fitsLayout(array $scene, string $layout): bool
    {
        $types = array_column($scene['visuals'] ?? [],'type');
        $data = array_values(array_intersect($types,['chart','table']));
        return $layout !== 'cover' && $data === (in_array($layout,['chart','table'],true) ? [$layout] : []);
    }

    private static function reserve(array $block, array &$occupied): array
    {
        foreach (['col','row','w','h'] as $key) {
            if (!isset($block[$key]) || !is_int($block[$key])) throw new InvalidArgumentException('页面区块位置无效');
        }
        ['col'=>$col,'row'=>$row,'w'=>$w,'h'=>$h] = $block;
        if ($col<0 || $row<0 || $w<3 || $h<2 || $col+$w>12 || $row+$h>6) throw new InvalidArgumentException('页面区块超出版心');
        for ($y=$row; $y<$row+$h; $y++) {
            for ($x=$col; $x<$col+$w; $x++) {
                $cell = $y*12+$x;
                if (isset($occupied[$cell])) throw new InvalidArgumentException('页面区块发生重叠');
                $occupied[$cell] = true;
            }
        }
        return compact('col','row','w','h');
    }
}
