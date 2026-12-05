<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

final class RemixCanvasFormat
{
    /** Normalize previously saved template copy before interpolating editable titles and descriptions. */
    public static function omit(string $text): string
    {
        // Protect literal captions, dialogue, and quoted strings inside structured prompts.
        $chunks = preg_split('/(“[^”]*”|「[^」]*」|"[^"\n]*"|\x27[^\x27\n]*\x27)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
        $ratio = '[1-9]\d?\h*[:：]\h*[1-9]\d?';
        $orientation = '(?:竖版|横版|竖屏|横屏|竖幅|横幅)';
        $label = '(?:画面比例|画幅比例|宽高比|长宽比)\h*(?:为|[：:])?\h*';
        $rules = [
            '/(?<=秒)[、，]\h*'.$ratio.'\h*(?:'.$orientation.')?\h*(?=[的，。])/u' => '',
            '/(?<=秒)、'.$ratio.$orientation.'(?=室内)/u' => '，',
            '/(?<=秒的)(?:'.$ratio.')?'.$orientation.'/u' => '',
            '/(?<=一张)\h*'.$ratio.'\h*(?:的|'.$orientation.')/u' => '',
            '/，'.$ratio.'\h*(?:画幅|'.$orientation.')(?=[，。])/u' => '',
            '/，'.$label.$ratio.'(?=。|$)/u' => '',
            '/(?:^|(?<=[。；\n]))'.$label.$ratio.'(?:[，。；]|$)/mu' => '',
            '/, (?:portrait|landscape) orientation '.$ratio.'\b/i' => '',
            '/(Create an?) '.$ratio.' (?=premium editorial portrait poster)/i' => '$1 ',
            '/(?:^|(?<=[.!?]\s))aspect ratio\h*[:=]?\h*'.$ratio.'(?:[.,]\h*|$)/mi' => '',
        ];
        foreach ($chunks as $i => $chunk) {
            if ($i % 2) continue;
            $chunks[$i] = strtr(preg_replace(array_keys($rules), array_values($rules), $chunk), [
                '制作一张竖幅、' => '制作一张',
                '精修的竖版夏日' => '精修的夏日',
                '主体位于竖屏中下部' => '主体位于画面中下部',
                'Create a realistic vertical photo' => 'Create a realistic photo',
            ]);
        }
        return implode('', $chunks);
    }
}
