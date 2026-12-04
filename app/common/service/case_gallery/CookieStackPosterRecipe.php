<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

final class CookieStackPosterRecipe
{
    public const ID = 'chocolate-cookie-stack-poster';

    /** Adapt the sample-specific phrases in the imported composition to the current brief. */
    public static function adapt(string $brief, string $story, array $values, array $sample, bool $replaced): array
    {
        $productChanged = $replaced || ($values['product_details'] ?? '') !== $sample['product_details'];
        if ($productChanged) {
            $brief = str_replace('一张巧克力曲奇促销海报图片', '一张本次商品的促销海报图片', $brief);
            $story = strtr($story, [
                '五块巧克力曲奇堆叠成不均匀的高垂直堆，位于中下方附近，可见融化的黑巧克力块、焦脆边缘、碎屑纹理和层间的轻微阴影'
                    => '主体位于画面中下方，按本次商品细节与参考图表现真实结构、材质和阴影，适合堆叠时采用竖直堆叠',
                '包括断裂曲奇画和左侧散落的碎屑' => '包括与本次商品呼应的轮廓线描',
                '左侧包含两个部分断裂曲奇插图和碎屑碎片' => '左侧以与本次商品呼应的线描点缀',
                '五块曲奇堆居中于下半部分，从底部边缘向上堆叠，底部曲奇部分被裁切' => '商品主体居中于下半部分，保留正面主要识别特征',
                '曲奇插图' => '商品插图',
                '曲奇图画' => '商品图画',
                '曲奇图像' => '商品图像',
                '曲奇堆' => '商品主体',
                '堆叠曲奇' => '商品主体',
                '叠放在曲奇上' => '叠放在商品主体右侧',
                '居中的英文文字层' => '居中的文字层，语言以本次文案为准',
                '为"by eman"' => '仅在提供署名时显示',
                '读作"SWEET MOMENTS"分两行' => '按本次填写的标题分两行，标题缺省时用清晰可辨的商品名',
                '包含小写白色无衬线文字"wikipedal"' => '仅在提供行动文案时显示白色无衬线文字',
            ]);
        }

        if ($productChanged || ($values['selling_points'] ?? '') !== $sample['selling_points']) {
            $story = strtr($story, [
                '为"Crispy Cookies with Special Taste"' => '只使用本次填写的卖点，缺省时留白',
                '包含大号蓝色文字"25%"和下方较小文字"OFF"' => '只使用用户填写的优惠，缺省时省略徽章',
                '折扣徽章' => '可选促销徽章',
            ]);
        }

        if (($values['visual_style'] ?? '') !== $sample['visual_style']) {
            $story = strtr($story, [
                '蓝白方格边框' => '方格边框',
                '扁平蓝白品牌设计' => '本次选用的品牌配色',
                '漫画风格强调标记' => '与本次风格协调的强调标记',
                '蓝色' => '',
            ]);
        }

        return [$brief, $story];
    }
}
