<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class ProductModelTrialRecipe
{
    public const SELFIE = 'selfie-dodge-product-trial';
    public const HOVER = 'rainy-street-product-hover';
    public const IDS = [PerfumeUgcRecipe::ID, self::SELFIE, self::HOVER, KitchenUnpackingRecipe::ID];

    public static function actionField(string $id): string
    {
        if ($id === PerfumeUgcRecipe::ID) {
            return '仅当图中明确为带喷头的香水时填 spray_perfume，其他商品填 display。不得根据标题推断品类或用途。';
        }
        return '只看商品图的结构和明确用途，饮品且有吸管填 straw；可直接饮用且有瓶盖填 capped_drink；敞口饮品填 open_drink；头戴式耳机填 headphones；手提包填 handbag；其他商品或无法确认用途填 display。不要仅凭容器或包装图案判断可食用。';
    }

    private static function selfieAction(string $action): string
    {
        return match ($action) {
            'straw' => '博主通过吸管喝一口，吞咽时停话，再将商品正面朝向镜头。',
            'capped_drink' => '博主打开瓶盖，通过瓶口喝一口，吞咽时停话。',
            'open_drink' => '博主从敞口轻饮一口，吞咽时停话。',
            'headphones' => '博主将耳罩轻轻戴到双耳上，调整位置并对镜头点头。',
            'handbag' => '博主握住提手，提起手包展示上手效果，再转向镜头。',
            default => '博主用手轻转实物，指向可见的结构细节，将正面展示给镜头。',
        };
    }

    public static function prepare(array $row, array $assetIds, array $facts, bool $submit): array
    {
        $values = [];
        $changedProduct = !empty($row['adapt_builtin_product']) || !empty($row['reference_file_id']) || !in_array('template', $assetIds, true);
        $changedModel = !empty($row['model_reference_file_id']) || !in_array(CaseRemixReferenceRecipe::TEMPLATE_IDS['model'], $assetIds, true);
        if ($changedProduct) {
            $values['product_details'] = trim((string)($facts['product_details'] ?? ''));
            if ($submit && $values['product_details'] === '') {
                throw new InvalidArgumentException('请提供主体清晰的商品参考图');
            }
            $values['brand_mark'] = $facts['brand_mark'] ?? '保持实物表面，不添加文字或商标';
            $action = (string)($facts['demo_action'] ?? '');
            if ($row['id'] === self::SELFIE) {
                $values['demo_action'] = self::selfieAction($action);
            } elseif ($row['id'] === KitchenUnpackingRecipe::ID) {
                $values += KitchenUnpackingRecipe::actions($action);
            } elseif ($row['id'] === PerfumeUgcRecipe::ID) {
                $spray = $action === 'spray_perfume';
                $values['demo_action'] = $spray ? '向手腕轻喷一次，抬腕轻闻后自然微笑。' : '用手轻转商品展示侧面，指向一处可见细节，再将正面朝向镜头。';
                $values['opening_line'] = $spray ? 'I found my new signature scent.' : 'Take a closer look at this.';
            }
        }
        if ($changedModel) {
            $fields = $row['id'] === KitchenUnpackingRecipe::ID ? ['model_appearance'] : ['model_appearance', 'model_styling'];
            foreach ($fields as $field) {
                $values[$field] = trim((string)($facts[$field] ?? ''));
                if ($submit && $values[$field] === '') {
                    throw new InvalidArgumentException($row['id'] === KitchenUnpackingRecipe::ID
                        ? '请提供能看清面孔和发型的模特参考图' : '请提供能看清人物外观和穿搭的模特参考图');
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
