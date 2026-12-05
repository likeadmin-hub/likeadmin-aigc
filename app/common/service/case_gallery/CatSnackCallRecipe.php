<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class CatSnackCallRecipe
{
    public const ID = 'kitten-snack-phone-call';
    public const PROFILE = 'product_cat';
    public const VISION_FIELDS = [
        'product'=>[
            'spoken_name'=>'适合在普通话问句中直接念出的商品短名。只用可辨品名或用户明确指定的品名；不确定填 null。',
            'product_details'=>'当前商品及包装的可见颜色、材质、形状、清楚可读的品牌和字样，不推断成分或功效。',
            'table_display'=>'一句确定的桌面陈列描述。可见散装内容物才具体展示它的形状和颜色。内容不明时只陈列实物或包装，不臆造散落物。',
            'ask_phrase'=>'从商品而非剧情判断，仅明确属于可食用的猫零食时返回 cat_snack，其他商品或用途不明时返回 display。',
        ],
        'model'=>['cat_appearance'=>'只看小猫参考图，描述猫的毛色、花纹、脸型、眼睛和可见体态。若图中不是猫或无法看清，填 null。'],
    ];

    public static function prepare(array $row, array $parts, array $values, array $facts, array $ids, bool $submit): array
    {
        $defaults = array_column($row['variables'], 'default', 'key');
        $productChanged = !empty($row['adapt_builtin_product']) || !empty($row['reference_file_id']) || !in_array('template', $ids, true);
        $catChanged = !empty($row['model_reference_file_id']) || !in_array('template:model', $ids, true);
        $name = trim((string)($values['spoken_name'] ?? ''));
        if ($name === '' || $name === '待识别商品名称') {
            $name = $productChanged ? trim((string)($facts['spoken_name'] ?? '')) : ($defaults['spoken_name'] ?? '');
        }
        if ($submit && $name === '') throw new InvalidArgumentException('请填写本次口播商品名称');
        $values['spoken_name'] = $name;
        [$brief] = CaseRemixTemplates::resolveBrief($row, $parts, $values, [], false);

        $resolved = [];
        if ($productChanged) {
            $resolved['product_details'] = trim((string)($facts['product_details'] ?? ''));
            if ($submit && $resolved['product_details'] === '') throw new InvalidArgumentException('请提供主体清晰的商品参考图');
            $resolved['table_display'] = $facts['table_display'] ?? '桌上陈列同款商品，正面清晰可见。';
            $snack = ($facts['ask_phrase'] ?? '') === 'cat_snack';
            $resolved['ask_phrase'] = $snack ? '我能再吃一点' : '我可以再要一份';
            if (!$snack) {
                $row['story'] = strtr($row['story'], [
                    '早上不是刚吃过了？'=>'早上不是刚要过了？',
                    '我还想吃嘛'=>'我还想要嘛',
                    '用爪子轻碰肚子'=>'用爪子轻碰商品',
                ]);
                $brief = str_replace('小猫打电话讨零食视频', '小猫打电话讨商品视频', $brief);
            }
        }
        if ($catChanged) {
            $resolved['cat_appearance'] = trim((string)($facts['cat_appearance'] ?? ''));
            if ($submit && $resolved['cat_appearance'] === '') throw new InvalidArgumentException('请提供清晰的小猫参考图');
        }
        foreach ($row['variables'] as &$field) {
            if (array_key_exists($field['key'], $resolved)) $field['default'] = $resolved[$field['key']];
        }
        return [$row, $brief, $values];
    }
}
