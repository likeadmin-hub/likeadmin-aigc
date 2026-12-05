<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class LipstickFilmRecipe
{
    public const ID = 'french-lipstick-film';
    public const PROFILE = 'lipstick_product';
    private const FIELDS = [
        'shade'=>'只描述图中外露的固体口红膏体的实际颜色。仅看到包装、液体唇釉或其他商品时填 null。',
        'bullet'=>'描述外露膏体的可见切面形状、表面纹理和光泽。看不清填 null。',
        'packaging'=>'只描述商品图中可见的内管、底座、外壳及盖子的形状、色泽和材质观感。',
        'brand_mark'=>'逐字抄录包装上清晰可读的品牌名。无字、只有图标或无法辨认时填 null。',
    ];

    public static function visionPlan(array $row, array $ids): array
    {
        if ($ids === ['template'] && empty($row['reference_file_id'])) return [[], []];
        $roles = array_fill(0, count($ids), 'extra');
        $roles[0] = 'product';
        return [self::FIELDS, $roles];
    }

    public static function directions(array $row, array $builtin, array $ids, array $observed, bool $submit): string
    {
        [$schema] = self::visionPlan($row, $ids);
        $uri = $builtin['shared_media']['product']['uri'];
        $facts = $schema ? $observed : ($builtin['sample_reference_facts'][$uri] ?? []);
        if ($submit && (empty($facts['shade']) || empty($facts['bullet']) || empty($facts['packaging']))) {
            throw new InvalidArgumentException('请使用能看清膏体颜色、切面和包装的打开口红图');
        }
        $lines = [];
        foreach (['shade'=>'全片膏体和上妆后的唇色', 'bullet'=>'膏体特写', 'packaging'=>'开场、梳妆与片尾包装'] as $key => $label) {
            if (!empty($facts[$key])) $lines[] = $label.'：'.$facts[$key];
        }
        $lines[] = empty($facts['brand_mark']) ? '片尾上方品牌区留白。' : '片尾上方居中使用白色品牌字：'.$facts['brand_mark'];
        return implode("\n", $lines);
    }
}
