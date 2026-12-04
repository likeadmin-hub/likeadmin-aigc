<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class PerfumeUgcRecipe
{
    public const ID = 'premium-perfume-ugc';

    public static function prepare(array $row, array $assetIds, array $facts, bool $submit): array
    {
        $values = [];
        $changedProduct = !empty($row['reference_file_id']) || !in_array('template', $assetIds, true);
        $changedModel = !empty($row['model_reference_file_id']) || !in_array(CaseRemixReferenceRecipe::TEMPLATE_IDS['model'], $assetIds, true);
        if ($changedProduct) {
            $values['product_details'] = trim((string)($facts['product_details'] ?? ''));
            if ($submit && $values['product_details'] === '') {
                throw new InvalidArgumentException('请提供主体清晰的商品参考图');
            }
            $values['brand_mark'] = $facts['brand_mark'] ?? '保持实物表面，不添加文字或商标';
            $spray = ($facts['demo_action'] ?? '') === 'spray_perfume';
            $values['demo_action'] = $spray ? '向手腕轻喷一次，抬腕轻闻后自然微笑。' : '用手轻转商品展示侧面，指向一处可见细节，再将正面朝向镜头。';
            $values['opening_line'] = $spray ? 'I found my new signature scent.' : 'Take a closer look at this.';
        }
        if ($changedModel) {
            foreach (['model_appearance', 'model_styling'] as $field) {
                $values[$field] = trim((string)($facts[$field] ?? ''));
                if ($submit && $values[$field] === '') {
                    throw new InvalidArgumentException('请提供能看清人物外观和穿搭的模特参考图');
                }
            }
        }
        foreach ($row['variables'] as &$variable) {
            if (array_key_exists($variable['key'], $values)) {
                $variable['default'] = $values[$variable['key']];
            }
        }
        return $row;
    }
}
