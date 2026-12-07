<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class ProductModelTrialRecipe
{
    public const SELFIE = 'selfie-dodge-product-trial';
    public const HOVER = 'rainy-street-product-hover';
    public const TUMBLER = 'tulip-tumbler-ugc';
    public const IDS = [PerfumeUgcRecipe::ID, self::SELFIE, self::HOVER, KitchenUnpackingRecipe::ID, self::TUMBLER, DrinkTastingRecipe::ID, ...GarmentTryOnRecipe::IDS];

    public static function actionField(string $id): string
    {
        if (in_array($id, GarmentTryOnRecipe::IDS, true)) return GarmentTryOnRecipe::ACTION_FIELD;
        if ($id === DrinkTastingRecipe::ID) return DrinkTastingRecipe::ACTION_FIELD;
        if ($id === self::TUMBLER) {
            return '确认图中为可饮水的杯具，按可以看清的饮用结构返回一项：带吸管填 straw，直饮嘴填 spout，敞口杯填 open_rim，可取下整个杯盖露出杯口填 removable_lid。非杯具或结构不清填 unknown。';
        }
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
            } elseif (in_array($row['id'], GarmentTryOnRecipe::IDS, true)) {
                $values['demo_action'] = GarmentTryOnRecipe::displayAction($action, $submit);
                if ($row['id'] === GarmentTryOnRecipe::UNBOXING_ID) {
                    $values['first_pose'] = ($facts['first_pose'] ?? '') === 'pockets'
                        ? '单手插进服装原有的侧兜' : '单手轻扶腰侧展示服装轮廓';
                }
            } elseif ($row['id'] === DrinkTastingRecipe::ID) {
                $values['demo_action'] = DrinkTastingRecipe::drink($action, $submit);
                $values['surface_detail'] = DrinkTastingRecipe::surface((string)($facts['surface_detail'] ?? ''));
            } elseif ($row['id'] === self::TUMBLER) {
                $values['demo_action'] = match ($action) {
                    'straw' => '单手稳住杯子，通过吸管轻吸一口，停顿吞咽。',
                    'spout' => '单手把已打开的直饮嘴送到唇边，微微倾杯饮一口，停顿吞咽。',
                    'open_rim' => '单手将敞开的杯沿贴近嘴唇，倾杯轻饮一口，停顿吞咽。',
                    'removable_lid' => '杯盖从首镜起放在台面上。单手端起杯子，从杯沿轻饮一口，停顿吞咽。',
                    default => $submit ? throw new InvalidArgumentException('请提供能看清杯口或吸管的杯具参考图') : '',
                };
            } elseif ($row['id'] === KitchenUnpackingRecipe::ID) {
                $values += KitchenUnpackingRecipe::actions($action);
            } elseif ($row['id'] === PerfumeUgcRecipe::ID) {
                $spray = $action === 'spray_perfume';
                $values['demo_action'] = $spray ? '向手腕轻喷一次，抬腕轻闻后自然微笑。' : '用手轻转商品展示侧面，指向一处可见细节，再将正面朝向镜头。';
                $values['opening_line'] = $spray ? 'I found my new signature scent.' : 'Take a closer look at this.';
            }
        }
        if ($changedModel) {
            $appearanceOnly = in_array($row['id'], [KitchenUnpackingRecipe::ID, GarmentTryOnRecipe::UNBOXING_ID], true);
            $fields = $appearanceOnly ? ['model_appearance'] : ['model_appearance', 'model_styling'];
            foreach ($fields as $field) {
                $values[$field] = trim((string)($facts[$field] ?? ''));
                if ($row['id'] === GarmentTryOnRecipe::ID && $field === 'model_styling' && $values[$field] === '') {
                    $values[$field] = '米色长袖睡衣套装';
                }
                if ($row['id'] === DrinkTastingRecipe::ID && $field === 'model_styling' && $values[$field] === '') {
                    $values[$field] = array_column($row['variables'], 'default', 'key')['model_styling'] ?? '';
                }
                if ($submit && $values[$field] === '') {
                    throw new InvalidArgumentException($appearanceOnly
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
