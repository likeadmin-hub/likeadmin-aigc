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
            $heading = PptDeck::text($block['heading'] ?? '',48,true);
            $text = PptDeck::text($block['text'] ?? '',240);
            if (mb_strwidth($heading)>$w*10 || mb_strwidth($text)>$w*$h*7) throw new InvalidArgumentException('区块内容超过版面容量，请精简文字');
            $style = $block['style'] ?? 'plain';
            if (!in_array($style,['plain','card','accent'],true)) throw new InvalidArgumentException('页面区块样式无效');
            $blocks[$id] = compact('id','col','row','w','h','heading','text','style');
        }
        return ['version'=>2,'blocks'=>array_values($blocks)];
    }
}
