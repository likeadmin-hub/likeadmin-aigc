<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

final class PptDesign
{
    public const PROMPT = '作为演示稿设计师，根据本次材料提出三种明显不同且适合此主题的设计方向。输出 JSON 对象，directions 是正好三项的数组。每项含 name、type（字体排印建议）、layout（网格和页面构成）、treatment（视觉处理）、feel（整体感受），这五项用材料语言。colors 是六个不同的六位十六进制颜色，顺序为背景、正文、主强调、面板、次强调、弱化文字，确保文字对比度。heading_font 和 body_font 各选 Arial、Georgia、Microsoft YaHei、SimSun、Verdana、Trebuchet MS、Courier New 之一。pattern 选 grid、rules 或 plain；除非主题适合工程制图，优先采用 plain，再通过墨色、点睛色、文字层级和版心体现风格。每组写明封面与内页如何共享风格并变化构图。不要输出正文幻灯片。';

    public static function choices(mixed $directions): array
    {
        if (!is_array($directions) || !array_is_list($directions) || count($directions) !== 3) throw new InvalidArgumentException('设计方向生成不完整，可重试或跳过');
        $result = [];
        foreach ($directions as $row) {
            if (!is_array($row) || !is_array($row['colors'] ?? null) || count($row['colors']) !== 6) throw new InvalidArgumentException('设计配色无效，可重试或跳过');
            $choice = [];
            foreach (['name','type','layout','treatment','feel'] as $key) $choice[$key] = PptDeck::text($row[$key] ?? '',180,true);
            foreach ($row['colors'] as $color) {
                if (!is_string($color) || !preg_match('/^#?([a-f0-9]{6})$/iD',trim($color),$match)) throw new InvalidArgumentException('设计配色无效，可重试或跳过');
                $choice['colors'][] = strtoupper($match[1]);
            }
            foreach (['heading_font','body_font'] as $key) {
                $font = $row[$key] ?? '';
                $choice[$key] = in_array($font,['Arial','Georgia','Microsoft YaHei','SimSun','Verdana','Trebuchet MS','Courier New'],true) ? $font : 'Microsoft YaHei';
            }
            $choice['pattern'] = in_array($row['pattern'] ?? '',['grid','rules','plain'],true) ? $row['pattern'] : 'plain';
            $result[] = $choice;
        }
        return $result;
    }

    public static function palette(array $choice): array
    {
        return array_combine(['background','ink','accent','panel','secondary','muted'],$choice['colors'])
            + array_intersect_key($choice,array_flip(['heading_font','body_font','pattern']));
    }
}
