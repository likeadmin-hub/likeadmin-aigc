<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class HomeTravelRecipe
{
    public const ID = 'home-travel-product-comparison';

    // These observations are substituted into the same full-length storyboard as the sample.
    public const FIELDS = [
        'product_details' => '用简体中文简述图中主商品的品类、形状、颜色和可辨结构。忽略背景道具。不推断规格，主商品无法确认填 null。',
        'home_shot' => '用一句简体中文描述在家使用当前商品的动作，须与可辨认的结构相符，不添加未经证实的功效。',
        'travel_sequence' => '用一句简体中文描述如何结束使用、安全收好商品、装包、到酒店取出。仅在有对应结构时描述折叠、旋盖或插拔。',
        'actions' => '用一句简体中文描述取出商品后在酒店使用它的动作，与居家镜头用途一致，不臆测配件或隐藏功能。',
        'detail_shot' => '用一句简体中文描述结尾特写可拍到的商品细节。不猜测性能、尺寸或品牌。',
    ];

    /** Keep the editable CTA line in the user's draft and history, for the editor to add in post. */
    public static function generationBrief(string $template, string $brief, string $cta): string
    {
        foreach (explode("\n", $template) as $line) {
            if (!str_contains($line, '{{cta}}') || substr_count($line, '{{') !== 1) continue;
            $note = str_replace('{{cta}}', $cta, $line);
            if ($note !== '') $brief = preg_replace('/^'.preg_quote($note, '/').'/mu', '', $brief);
        }
        return trim($brief);
    }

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
                $shots[$key] = preg_replace('/[。；]+$/u', '', $shot);
            }
            // Quotes do not run recognition. They must still exclude actions specific to the sample.
            $overrides = [
                'product_details' => $shots['product_details'] ?: '外形和表面质感以当前参考图为准',
                'locations' => '居家场景设在厨房台面旁的书桌边，旅行场景设在酒店窗旁的书桌边',
                'actions' => implode('；', array_filter([$shots['home_shot'], $shots['travel_sequence'], $shots['actions']])) ?: '先在家中使用商品，收好带上，到酒店后再次使用',
                'continuity' => '两个场景使用同一件商品，由同一人使用、收纳、取出、再次使用',
                'home_shot' => $shots['home_shot'] ?: '拍摄在家中使用商品的动作',
                'travel_sequence' => implode('；', array_filter([$shots['travel_sequence'], $shots['actions']])) ?: '把商品收进包里，到酒店后取出使用',
                'detail_shot' => $shots['detail_shot'] ?: '特写展示同一件商品及其可见细节',
                'physical_rule' => '动作须符合商品的实际结构与用途',
            ];
        }

        $offer = trim($values['offer'] ?? '');
        if ($offer === '' || $offer === ($row['product_replacement_fallbacks']['offer'] ?? '')) {
            $row['story'] = str_replace('借助限时优惠（{{offer}}）提升购买意愿。优惠只作为营销目标，', '通过展示商品的实际用途提升购买意愿。', $row['story']);
            $row['story'] = str_replace(' with limited-time {{offer}}', ' without a promotional offer', $row['story']);
        }
        $sellingPoint = trim($values['usp'] ?? '');
        if ($replacement || $sellingPoint !== ($defaults['usp'] ?? '')) {
            $overrides['caption'] = ($sellingPoint !== '' && $sellingPoint !== ($row['product_replacement_fallbacks']['usp'] ?? ''))
                ? $sellingPoint : '在家用，出门也用。';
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
