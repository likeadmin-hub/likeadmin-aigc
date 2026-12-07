<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class ProductDetailReferences
{
    public const PROFILE = 'product_detail';
    public const LABELS = ['product'=>'商品主图', 'detail'=>'商品细节图'];
    private const PRODUCT_FIELDS = [
        'spoken_name'=>'主图商品的简短中文品名或可见品类。不得沿用旧商品名。',
        'product_details'=>'仅从主图提取配色、结构或纹理，用一句可直接口播的中文短句描述可见外观，不推断性能。',
        'product_kind'=>'仅按主图商品选一项：跑鞋 running_shoe、休闲鞋 casual_shoe、背包 backpack、其他 display。运动用途不明确的鞋选 casual_shoe。',
        'boxed'=>'主图中实际出现可掀开的商品盒填 yes，否则填 no。',
    ];
    private const DETAIL_FIELDS = [
        'detail_match'=>'只有细节图明显是另一件商品时填 different，否则填 compatible。',
        'detail_view'=>'对照主图，只从同件商品的细节图提取一处清晰可见的局部特征。用一句简短中文说明部位及其可见形态、颜色或纹理，不推断性能或编写运镜。没有可确认的局部特征填 null。',
    ];

    public static function visionPlan(array $row, array $ids, array $roles, bool $enhance): array
    {
        $productFields = match ($row['id'] ?? '') {
            RunningShoeRecipe::ID => RunningShoeRecipe::PRODUCT_FIELDS,
            PalaceSkincareRecipe::ID => PalaceSkincareRecipe::PRODUCT_FIELDS,
            default => self::PRODUCT_FIELDS,
        };
        $schema = [];
        $references = array_intersect($roles, array_keys(self::LABELS));
        foreach ($references as $index=>$role) {
            if ($ids[$index] !== CaseRemixReferenceRecipe::TEMPLATE_IDS[$role] || !empty($row[CaseRemixReferenceRecipe::FILE_FIELDS[$role]])) {
                $schema += $role === 'detail' ? self::DETAIL_FIELDS : $productFields;
            }
        }
        return [$schema, $enhance ? $roles : ($schema ? $references : [])];
    }

    public static function validateReferences(array $ids, array $roles, array $row): void
    {
        $main = array_search('product', $roles, true);
        if ($main === false) throw new InvalidArgumentException('请上传或选择商品参考图');
        if (in_array('template:detail', $ids, true) && ($ids[$main] !== 'template'
            || (!empty($row['reference_file_id']) && empty($row['model_reference_file_id'])))) {
            throw new InvalidArgumentException('更换商品主图后，请移除旧细节图或选择新的商品细节图');
        }
    }
}
