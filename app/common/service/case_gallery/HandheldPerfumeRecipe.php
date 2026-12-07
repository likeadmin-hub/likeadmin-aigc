<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

final class HandheldPerfumeRecipe
{
    public const ID = 'handheld-perfume-closeup';

    /** Product and set dressing recur independently across the four photographic directions. */
    public static function adapt(array $values, array $stock, bool $replaced, string $brief): array
    {
        $name = $values['product_name'] ?? '';
        $details = $values['product_details'] ?? '';
        $style = $values['visual_style'] ?? '';
        $nameInBrief = $name !== '' && str_contains($brief, $name);
        $newProduct = $replaced || !$nameInBrief || $name !== $stock['product_name']
            || $details !== $stock['product_details'] || !str_contains($brief, $details);
        $newStyle = $style !== $stock['visual_style'] || !str_contains($brief, $style);

        if ($newProduct) {
            $values['hero'] = $values['product_name'] = $nameInBrief ? $name : '参考图中的商品';
            $values['main_object'] = '商品';
            $values['grip'] = '轻柔握住主体，拇指从上侧稳定商品，其余手指沿实物轮廓自然托住下缘，避开正面展示区域。';
            $values['focus'] = '商品正面的可辨细节为焦点中心';
            $values['hand_position'] = '手从左侧中部进入，顺着实物外形握持，指尖向下方中心偏左延伸。';
            $values['label_layout'] = '保留参考图上清晰可读的原有文字与标识，位置、字体与排列对应实物。留白处保持空白。';
            $values['lighting'] = '光线为温暖方向性，在手和商品边缘产生柔和高光，同时让周围织物褶皱处于深阴影中。';
            $values['layering'] = '深色西装外套及翻领褶占据上方和两侧，浅棕色长裤在手和商品下方形成较亮基底。前景仅有手和商品，背景是连续的织物。';
        }
        if ($newStyle) {
            $values['backdrop'] = '所选风格的拍摄布景';
            $values['wardrobe'] = '';
            $values['lighting'] = '布景与布光遵循本次风格，保持手部和商品轮廓清楚。';
            $values['layering'] = '背景占据上方及两侧并延伸到手和主体下方，前景仅有手和商品。';
        }
        if ($newProduct || $newStyle) {
            $values['depth_of_field'] = '使商品与手部纹理保持清晰，背景逐渐柔和虚化。';
        }
        return $values;
    }
}
