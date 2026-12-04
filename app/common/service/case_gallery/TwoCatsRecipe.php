<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class TwoCatsRecipe
{
    public const ID = 'two-cats-stock-up';
    public const PROFILE = 'product_cat_pair';
    public const ROLE_LABELS = ['product'=>'商品图', 'model'=>'右侧提问猫参考图', 'second_model'=>'左侧回答猫参考图'];

    public static function prepare(array $row, array $parts, array $values, array $facts, array $changed, bool $submit, string $ratio): array
    {
        $defaults = array_column($row['variables'], 'default', 'key');
        $name = trim((string)($values['spoken_name'] ?? ''));
        $productChanged = in_array('product', $changed, true);
        if ($name === '' || $name === '待识别商品名称') {
            $name = $productChanged ? ($facts['spoken_name'] ?? '') : ($defaults['spoken_name'] ?? '');
        }
        $resolved = ['spoken_name'=>$name];
        foreach (['product'=>'product_details','model'=>'cat_a','second_model'=>'cat_b'] as $role=>$field) {
            if (!in_array($role, $changed, true)) continue;
            $resolved[$field] = $facts[$field] ?? '';
            if ($submit && $resolved[$field] === '') {
                throw new InvalidArgumentException('请更换清晰的'.self::ROLE_LABELS[$role]);
            }
        }
        if ($submit && $name === '') throw new InvalidArgumentException('请填写本次口播商品简称');
        if ($productChanged || $name !== ($defaults['spoken_name'] ?? '')) $resolved['dialogue_name'] = $name;
        if ($productChanged) $resolved['closing_detail'] = $facts['closing_detail'] ?? ($resolved['product_details'] ?? $name);
        $values['spoken_name'] = $name;
        $feature = trim((string)($values['approved_feature'] ?? ''));
        if (in_array($feature, ['', '不添加', '待确认', '无'], true)) {
            $values['approved_feature'] = $resolved['approved_feature'] = '';
        }
        foreach ($row['variables'] as &$field) {
            if (array_key_exists($field['key'], $resolved)) $field['default'] = $resolved[$field['key']];
        }
        unset($field);
        [$brief] = CaseRemixTemplates::resolveBrief($row, $parts, $values, [], false);
        $brief = preg_replace('/[；;]?\s*真实特点[：:]\s*(?:不添加|待确认|无)?\s*。/u', '。', $brief);
        $settings = $row['duration'].'秒、'.$ratio;
        $brief = str_replace('制作10秒、3:4的宠物拟人', '制作'.$settings.'的宠物拟人', $brief);
        $row['story'] = str_replace('【0–10秒】', '【0–'.$row['duration'].'秒】', $row['story']);
        return [$row, $brief, $values];
    }
}
