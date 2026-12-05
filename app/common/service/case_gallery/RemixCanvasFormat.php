<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

final class RemixCanvasFormat
{
    /** Remove authored output-format clauses before substituting product names, headlines or dialogue. */
    public static function omit(string $text): string
    {
        // Width/height written on a product, a clock, or an individual design element is not a canvas setting.
        $ratio = '[1-9]\d?\h*[:：]\h*[1-9]\d?';
        $orientation = '(?:竖版|横版|竖屏|横屏|竖幅|横幅)';
        $text = preg_replace([
            '/(?<=秒)[、，]\h*'.$ratio.'\h*(?:'.$orientation.')?\h*(?=[的，。])/u',
            '/(?<=秒)、'.$ratio.$orientation.'(?=室内)/u',
            '/(?<=秒的)(?:'.$ratio.')?'.$orientation.'/u',
            '/(?<=一张)\h*'.$ratio.'\h*(?:的|'.$orientation.')/u',
            '/，'.$ratio.'\h*(?:画幅|'.$orientation.')(?=[，。])/u',
            '/，(?:画面比例|宽高比)(?:为|[：:])\h*'.$ratio.'(?=。)/u',
            '/(?:画面比例|宽高比)(?:为|[：:])\h*'.$ratio.'[，。]/u',
            '/, (?:portrait|landscape) orientation '.$ratio.'\b/i',
            '/\b(Create an?) '.$ratio.' (?=premium editorial portrait poster)/i',
        ], ['', '，', '', '', '', '', '', '', '$1 '], $text);
        return strtr($text, [
            '制作一张竖幅、' => '制作一张',
            '精修的竖版夏日' => '精修的夏日',
            '主体位于竖屏中下部' => '主体位于画面中下部',
            'Create a realistic vertical photo' => 'Create a realistic photo',
        ]);
    }
}
