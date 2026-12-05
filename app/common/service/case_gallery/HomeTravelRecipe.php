<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class HomeTravelRecipe
{
    public const ID = 'home-travel-product-comparison';

    // These observations are substituted into the same full-length storyboard as the sample.
    public const FIELDS = [
        'product_details' => '用简短英文描述图中主商品的品类、形状、颜色和可辨结构。忽略背景道具。不明确的规格不能推断，主商品无法确认填 null。',
        'home_shot' => '用一句英文描述在家使用当前商品的可拍摄动作，动作与图中可辨认的结构相符，不添加未经证实的功效。',
        'travel_sequence' => '用一句英文描述同一件商品如何结束使用、安全收好、装包、在酒店取出。仅在图中有对应结构时才描述折叠、旋盖、插拔等动作。',
        'actions' => '用一句英文写出取出当前商品后在酒店使用它的具体动作，与居家镜头用途一致，不臆测配件或隐藏功能。',
        'detail_shot' => '用一句英文描述使用后可拍到的商品真实细节和结尾特写，只描述可见特征，不猜测性能、尺寸或品牌。',
    ];

    public static function prepare(array $row, array $values, array $facts, bool $replacement, bool $submit): array
    {
        $defaults = array_column($row['variables'], 'default', 'key');
        $overrides = [];
        if ($replacement) {
            $shots = [];
            foreach (self::FIELDS as $key => $_) {
                $shot = trim($facts[$key] ?? '');
                if ($submit && $shot === '') {
                    throw new InvalidArgumentException('请提供能看清商品及其使用方式的参考图');
                }
                $shots[$key] = $shot;
            }
            // Quotes do not run recognition. They must still exclude actions specific to the sample.
            $overrides = [
                'product_details' => $shots['product_details'] ?: 'the current product with its visible shape and finish',
                'locations' => 'a home desk beside the kitchen counter and a hotel desk near the window',
                'actions' => implode(' ', array_filter([$shots['home_shot'], $shots['travel_sequence'], $shots['actions']])) ?: 'Use the product at home, put it away for travel, then use it again in the hotel.',
                'continuity' => 'Keep the same person and the same product throughout. Preserve the sequence of use, storage, unpacking and use again.',
                'home_shot' => $shots['home_shot'] ?: 'show the person using the product at home',
                'travel_sequence' => trim($shots['travel_sequence'].' '.$shots['actions']) ?: 'pack the product, take it out in the hotel, then use it again',
                'detail_shot' => $shots['detail_shot'] ?: 'show a close-up of the same product and its visible details',
                'physical_rule' => 'respect the actual product structure and show only supported uses',
            ];
        }

        $offer = trim($values['offer'] ?? '');
        if ($offer === '' || $offer === ($row['product_replacement_fallbacks']['offer'] ?? '')) {
            $row['story'] = str_replace(' with limited-time {{offer}}', ' without a promotional offer', $row['story']);
        }
        $sellingPoint = trim($values['usp'] ?? '');
        if ($replacement || $sellingPoint !== ($defaults['usp'] ?? '')) {
            $overrides['caption'] = ($sellingPoint !== '' && $sellingPoint !== ($row['product_replacement_fallbacks']['usp'] ?? ''))
                ? $sellingPoint : 'At home. On the go.';
        }
        foreach ($row['variables'] as &$field) {
            $key = $field['key'];
            if (isset($overrides[$key])) $field['default'] = $overrides[$key];
            // A deleted chip no longer confirms the example's name, offer or product claims.
            if (isset($row['product_replacement_fallbacks'][$key]) && trim($values[$key] ?? '') === '') {
                $field['default'] = $row['product_replacement_fallbacks'][$key];
            }
        }
        unset($field);
        return $row;
    }
}
