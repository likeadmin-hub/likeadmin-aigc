<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

final class DetailCreationForm
{
    public static function schema(): array
    {
        static $schema;
        return $schema ??= DetailPlan::decode((string)file_get_contents(
            dirname(__DIR__, 4) . '/apps/aigc_product_detail/creation_form.json'
        ));
    }

    public static function dimensions(string $ratio): array
    {
        if (!in_array($ratio, array_column(self::schema()['options']['aspect_ratio'], 'value'), true)) {
            throw new DetailError('INPUT_INVALID', '画面比例无效');
        }
        [$horizontal, $vertical] = array_map('intval', explode(':', $ratio));
        $scale = min(intdiv(1080, $horizontal), intdiv(1920, $vertical));
        return [$horizontal * $scale, $vertical * $scale];
    }

    public static function normalize(array $input): array
    {
        $schema = self::schema();
        $values = array_replace($schema['defaults'], array_intersect_key($input, $schema['defaults']));
        foreach ($schema['options'] as $field => $options) {
            $allowed = array_column($options, 'value');
            if ($field === 'modules') {
                $selected = $values[$field];
                if (!is_array($selected) || !array_is_list($selected) || !$selected || count($selected) > count($allowed)) {
                    throw new DetailError('INPUT_INVALID', '请选择详情页模块');
                }
                foreach ($selected as $module) {
                    if (!in_array($module, $allowed, true)) {
                        throw new DetailError('INPUT_INVALID', '请选择受支持的详情页模块');
                    }
                }
                $values[$field] = array_values(array_unique($selected));
            } elseif (!in_array($values[$field], $allowed, true)) {
                throw new DetailError('INPUT_INVALID', '请选择支持的平台、市场、语言和画面比例');
            }
        }
        if (!is_int($values['section_count']) || $values['section_count'] < $schema['limits']['min_sections']
            || $values['section_count'] > $schema['limits']['max_sections']) {
            throw new DetailError('INPUT_INVALID', '请选择 1 至 10 屏');
        }
        $sceneMode = array_key_exists('scene_mode', $input) ? self::sceneMode($input['scene_mode']) : null;
        foreach (['product_name', 'selling_points', 'requirements'] as $field) {
            $value = $input[$field] ?? '';
            $required = $field === 'product_name' || ($field === 'selling_points' && $sceneMode !== 'generated');
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8')
                || preg_match('/[\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F\\x7F]/u', $value)
                || mb_strlen($value) > $schema['limits'][$field]
                || ($required && trim($value) === '')) {
                throw new DetailError('INPUT_INVALID', $sceneMode === 'generated'
                    ? '请填写商品名称，并检查输入长度' : '请填写商品名称和真实卖点，并检查输入长度');
            }
            $values[$field] = trim($value);
        }
        if (preg_match('/[\\r\\n]/', $values['product_name'])) {
            throw new DetailError('INPUT_INVALID', '商品名称应为单行文字');
        }
        if ($sceneMode !== null) {
            $values['scene_mode'] = $sceneMode;
            if ($sceneMode === 'ai' && !in_array('scene', $values['modules'], true)) {
                throw new DetailError('INPUT_INVALID', '请先勾选使用场景模块');
            }
        }
        return $values;
    }

    public static function sceneMode(mixed $value): string
    {
        if (!in_array($value, ['original', 'ai', 'generated'], true)) {
            throw new DetailError('INPUT_INVALID', '请选择使用场景的素材方式');
        }
        return $value;
    }
}
