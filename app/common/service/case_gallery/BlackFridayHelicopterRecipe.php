<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class BlackFridayHelicopterRecipe
{
    public const ID = 'black-friday-helicopter-fooh';
    public const FIELDS = [
        'product_details' => '只看商品图，写出供分镜直接使用的主商品名词短语，含具体品类、可见颜色、轮廓和可辨认的标志。示例：钴蓝色圆柱形保温杯，带白色旋盖。无法确认品类填 null，不输出参考图说明。',
        'box_primary_color' => '商品主体面积最大的实际颜色，忽略背景、阴影、反光和小标识。只输出一个 #RRGGBB 色值，无法确认填 null。',
        'box_accent_color' => '商品上与主色不同、清晰可见的辅色，如边饰、部件或图案颜色，忽略背景和光斑。只输出一个 #RRGGBB 色值；商品为单色或没有可辨辅色时填 null。',
    ];

    public static function applies(array $template): bool
    {
        return ($template['id'] ?? '') === self::ID
            && !empty($template['role_based_references'])
            && ($template['reference_profile'] ?? '') === CaseRemixReferenceRecipe::PRODUCT_PROFILE
            && !array_diff(array_keys(self::FIELDS), array_column($template['variables'], 'key'));
    }

    public static function resolvedFields(array $facts): array
    {
        $product = trim((string)($facts['product_details'] ?? ''));
        $primary = self::color($facts['box_primary_color'] ?? '');
        if ($product === '' || preg_match('/参考图|以图为准|当前商品|同款商品|取决于|视情况|无法|待确认|不确定|[{}]/u', $product)
            || $primary === '') {
            throw new InvalidArgumentException('无法确认商品或主体颜色，请更换主体清晰的商品参考图');
        }
        $accent = self::color($facts['box_accent_color'] ?? '');
        if ($accent === '' || $accent === $primary) {
            $channels = array_map('hexdec', str_split(substr($primary, 1), 2));
            $target = array_sum($channels) > 384 ? 0 : 255;
            $accent = sprintf('#%02X%02X%02X', ...array_map(
                static fn(int $channel): int => (int)round($channel + ($target - $channel) * 0.24),
                $channels
            ));
        }
        return ['product_details'=>$product, 'box_primary_color'=>$primary, 'box_accent_color'=>$accent];
    }

    private static function color(string $value): string
    {
        return preg_match('/^#[\da-f]{6}$/iD', trim($value)) ? strtoupper(trim($value)) : '';
    }
}
