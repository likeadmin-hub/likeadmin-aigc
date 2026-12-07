<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class BillboardPosterRecipe
{
    public const ID = 'black-friday-billboard-reach';
    public const PROFILE = 'billboard_pair';
    public const ROLES = ['product','model'];
    private const FIELDS = [
        'product' => [
            'product_details'=>'只描述商品图中单件商品的形状、包装、材质和可见图案。主体不清楚填 null。',
            'palette'=>'根据商品本身的可见主色，给出广告牌底色与辅色。忽略商品图背景。',
            'brand_mark'=>'逐字抄录商品上清晰可读的品牌名。只有图形或无法辨认文字请填 null。',
            'grip'=>'根据该完整商品的尺寸比例和形状，写出右手单手递向镜头的具体握持动作，保留完整包装并露出商品正面。',
        ],
        'model' => ['portrait'=>'描述人物图中可见的面部特征、发型、肤色和服装，保持同一人物。看不清人物时填 null。'],
    ];

    public static function visionPlan(array $row, array $ids): array
    {
        $schema = $references = [];
        foreach (self::ROLES as $i => $role) {
            if ($ids[$i] !== CaseRemixReferenceRecipe::TEMPLATE_IDS[$role] || !empty($row[CaseRemixReferenceRecipe::FILE_FIELDS[$role]])) {
                $schema += self::FIELDS[$role];
                $references[$i] = $role;
            }
        }
        return [$schema, $references];
    }

    public static function directions(array $row, array $defaults, array $ids, array $observed, bool $submit): string
    {
        [, $changed] = self::visionPlan($row, $ids);
        $facts = [];
        foreach (self::ROLES as $i => $role) {
            $uri = $defaults['shared_media'][$role]['uri'] ?? '';
            $input = isset($changed[$i]) ? $observed : ($defaults['sample_reference_facts'][$uri] ?? []);
            $facts += array_intersect_key($input, self::FIELDS[$role]);
        }
        if ($submit && (empty($facts['product_details']) || empty($facts['grip']) || empty($facts['palette']))) {
            throw new InvalidArgumentException('请换用能看清商品外形和配色的商品图');
        }
        if ($submit && empty($facts['portrait'])) throw new InvalidArgumentException('请换用能看清人物的参考图');
        $lines = [];
        foreach (['product_details'=>'前景唯一商品', 'palette'=>'广告牌配色', 'grip'=>'右手握法', 'portrait'=>'广告牌人物'] as $key => $label) {
            if (!empty($facts[$key])) $lines[] = $label.'：'.$facts[$key];
        }
        $lines[] = empty($facts['brand_mark']) ? '广告牌顶角留空。' : '广告牌顶角品牌文字：'.$facts['brand_mark'];
        return implode("\n", $lines);
    }
}
