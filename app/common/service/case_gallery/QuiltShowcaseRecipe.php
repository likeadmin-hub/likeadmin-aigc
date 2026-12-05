<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

final class QuiltShowcaseRecipe
{
    public const ID = 'quilt-sale-showcase';
    public const FIELDS = [
        'product_details' => '识别主图中本次展示的商品，概括可见颜色、形状、纹样、缝线或表面质地。补图仅用于确认同款细节。不从道具、光泽或包装插画推断内部填充、材质成分或功能。',
        'touch_action' => '为实物设计一个能拍到可见质地的近景动作。依照可见结构选择轻抚、轻压或沿轮廓展示；看不出厚度或弹性时仅轻触，硬质商品不压出回弹，不剖开商品。',
        'display_scene' => '为主商品选择合理的使用或陈列场景，用一句话描述商品放在哪里、如何摆放，以及全景里能看到的可见细节。主图确定主体，环境补图只供构图参考。',
    ];
    // Unknown details on a replacement must never fall back to the bundled quilt.
    public const FALLBACKS = [
        'product_details' => '第1张图中的主商品，保留实际外形、颜色与表面特征',
        'touch_action' => '指尖轻触可见表面，镜头沿实际轮廓移动，不表现未经确认的形变',
        'display_scene' => '当前商品在简洁自然光环境中的整体陈列，完整呈现外形和比例',
    ];

    public static function visionPlan(array $row, array $ids, array $roles, bool $enhance): array
    {
        if ($ids === ['template'] && empty($row['reference_file_id']) && !$enhance) return [[], []];
        $schema = array_intersect_key(self::FIELDS, array_column($row['variables'], 'key', 'key'));
        return [$schema, $roles];
    }
}
