<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

final class TakeawayPosterRecipe
{
    public const ID = 'chocolate-takeaway-poster';

    public static function story(string $story, array $values, array $builtin, bool $replaced): string
    {
        $sample = array_column($builtin['variables'], 'default', 'key');
        $name = $values['spoken_name'];
        $details = $values['product_details'];
        $newProduct = $replaced || $name !== $sample['spoken_name'];
        $newStyle = !in_array($values['visual_style'], [$sample['visual_style'], $builtin['product_replacement_fallbacks']['visual_style']], true);
        if ($newProduct) {
            $story = strtr($story, [
                '杯子以粗白色' => '商品以粗白色',
                '巧克力棒' => '商品局部细节',
                '额外的泰文促销文字沿饮品和右侧的棕色椭圆文字徽章弯曲排列。' => '用弧形图案呼应商品和右侧的棕色椭圆徽章。',
                '透明塑料巧克力饮品' => '商品主体',
                '饮品是焦点中心' => '商品是焦点中心',
                '强调饮品。' => '强调商品。',
                '杯后方' => '商品后方', '杯右侧' => '商品右侧', '杯区域' => '商品区域',
                '一个带有堆叠白色泰文文字的棕色椭圆文字徽章' => '一个带有白色装饰图形的棕色椭圆徽章',
                '一个小型品牌字标出现在右上角。' => '右上角保留小型装饰图形。',
                '右上角一个小型品牌标志读作"mheenimal"，其上方较小的文字读作"studio"。' => '',
                '左上的弯曲泰文文字读作"นมหมีปั่นโกโก้"。右侧的弯曲泰文文字读作"รสโกโก้เข้มข้น"。右侧的棕色椭圆徽章包含堆叠白色泰文文字："ผงโกโก้ แท้ 100% หอม มัน อร่อย"。' => '左上与右侧的弧形装饰和徽章采用图形排列。',
                '"MILK SHAKE"' => '"'.$name.'"',
            ]);
        }
        if ($newProduct || $newStyle) {
            $story = strtr($story, [
                '蓝色"BEAR"文字横跨左上至上中区域，"MILK"位于右上至右中区域。' => '标题横跨左上至上中区域，延伸至右上和右中。',
                '读作"BEAR MILK"' => $newStyle ? '按本次风格文案排字' : '读作"'.$name.'"',
            ]);
        }
        if ($newStyle) {
            // Only the graphic palette changes. Product colours still belong to the reference.
            $story = strtr($story, [
                '干净的灰白色区域' => '干净的留白区域',
                '棕色字母' => '装饰字母', '棕色抽象字母' => '抽象装饰字母', '棕色闪电' => '闪电',
                '棕色椭圆' => '椭圆', '蓝色装饰' => '装饰', '蓝色标题' => '标题', '蓝色涂鸦' => '涂鸦',
                '循环蓝色' => '循环', '粗体蓝色' => '粗体', '蓝色星爆' => '星爆', '蓝色棋盘' => '棋盘',
                '手绘蓝色' => '手绘', '颜色为鲜艳蓝色' => '颜色按本次风格配色',
            ]);
        }
        if ($newProduct || $details !== $sample['product_details']) {
            $story = strtr($story, [
                '一杯巧克力混合饮品，装在透明塑料外带杯中' => $name,
                '饮品顶部有圆顶堆状的碎巧克力冰沙，上面淋上光泽黑巧克力糖浆滴在顶部，并以松散的螺旋线沿杯内壁涂抹。杯正面贴有小型插画动物标志标签，呈黄色、蓝色和白色。' => $details.'。',
            ]);
        }
        return $story;
    }
}
