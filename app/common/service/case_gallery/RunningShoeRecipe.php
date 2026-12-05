<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class RunningShoeRecipe
{
    public const ID = 'running-shoe-unboxing';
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
        $schema = [];
        $references = array_intersect($roles, array_keys(self::LABELS));
        foreach ($references as $index=>$role) {
            if ($ids[$index] !== CaseRemixReferenceRecipe::TEMPLATE_IDS[$role] || !empty($row[CaseRemixReferenceRecipe::FILE_FIELDS[$role]])) {
                $schema += $role === 'product' ? self::PRODUCT_FIELDS : self::DETAIL_FIELDS;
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

    public static function prepare(array $row, array $parts, array $values, array $facts, bool $productChanged, bool $submit): array
    {
        if (($facts['detail_match'] ?? '') === 'different') throw new InvalidArgumentException('商品细节图与主图不一致，请重新选择');
        $defaults = array_column($row['variables'], 'default', 'key');
        $originalName = $defaults['spoken_name'] ?? '';
        $originalFeature = $defaults['approved_feature'] ?? '';
        $name = trim($values['spoken_name'] ?? '');
        if ($name === '' || $name === '待识别商品名称') $name = $productChanged ? ($facts['spoken_name'] ?? '') : $originalName;
        $details = $productChanged ? ($facts['product_details'] ?? '') : ($defaults['product_details'] ?? '');
        if ($submit && ($name === '' || $details === '')) throw new InvalidArgumentException('请提供清晰的商品主图并填写商品名称');
        $values['spoken_name'] = $name ?: '商品';
        $feature = trim($values['approved_feature'] ?? '');
        $hasFeature = $feature !== '' && $feature !== '不添加';
        $values['approved_feature'] = $hasFeature ? $feature : '';
        [$brief] = CaseRemixTemplates::resolveBrief($row, $parts, $values, [], false);
        if ($productChanged && ($facts['boxed'] ?? '') !== 'yes') $brief = str_replace('的开箱体验视频', '的商品体验视频', $brief);
        if (!$hasFeature) $brief = str_replace(["\n本次确认的卖点：。","\n本次确认的卖点：不添加。"], '', $brief);

        $overrides = [];
        if ($productChanged) {
            [$inspect,$trial,$voice,$close] = match ($facts['product_kind'] ?? '') {
                'running_shoe'=>['依次给鞋面纹理、鞋底侧面近景。','阳光下的跑道，低机位拍脚部踮脚、慢走和短距离慢跑。','穿上走两步，再去跑道上跑一段。','定格穿着鞋子的脚部正面。'],
                'casual_shoe'=>['将鞋侧和鞋头转向镜头，近拍鞋面的纹理和接缝。','切到阳光下的人行道，低机位跟拍上脚步行，再停步侧转。','穿上走一走，侧面的样子也给你看。','定格上脚后的鞋头正面。'],
                'backpack'=>['转动背包展示正面和侧面，再给肩带连接处一个特写。','阳光下的街道，人物背上背包向前走，镜头从身后跟拍再绕到侧面。','背上走一段，看看背起来的样子。','给背包正面一个定格特写。'],
                default=>['手指沿商品外轮廓移动，转向侧面展示一处可见细节。','切到日光下的展示台，双手将商品侧转再放回台面。','换个角度，再看看它的细节。','定格商品正面。'],
            };
            $overrides = ['product_details'=>$details ?: '商品正面','inspection_action'=>$inspect,'trial_action'=>$trial,
                'hook_line'=>'今天来看看这款'.$values['spoken_name'].'！',
                'feature_line'=>$details !== '' ? self::sentence($details) : '一起来看看它的细节。',
                'trial_line'=>$voice,'closing_action'=>$close,'closing_line'=>'细节都给你看过了，喜欢就看看吧！',
                'opening_action'=>($facts['boxed'] ?? '') === 'yes' ? '掀开盒盖，让商品进入画面。' : '双手从桌面拿起商品，将正面转向镜头。'];
        }
        $detail = ($facts['detail_match'] ?? '') === 'compatible' ? trim($facts['detail_view'] ?? '') : '';
        if ($detail !== '') {
            $line = self::sentence($detail);
            $inspection = $overrides['inspection_action'] ?? $defaults['inspection_action'] ?? '';
            $overrides['inspection_action'] = $inspection.'近景对焦这一处细节。'.$line;
            $overrides['feature_line'] = $line;
        }
        $editedFeature = !in_array(['field'=>'approved_feature'], $parts, true) || $feature !== $originalFeature;
        if ($hasFeature && ($productChanged || $editedFeature)) {
            $overrides['feature_line'] = self::sentence($feature);
        } elseif (!$hasFeature && !isset($overrides['feature_line']) && $feature !== $originalFeature) {
            $overrides['feature_line'] = '转过来看，正面和侧面的细节都能看清。';
        }
        foreach ($row['variables'] as &$var) {
            $key = $var['key'];
            if (isset($overrides[$key])) {
                $var['default'] = $overrides[$key];
            } elseif (!$productChanged && $originalName !== '' && $name !== $originalName && (str_ends_with($key, '_line') || str_ends_with($key, '_action'))) {
                $var['default'] = str_replace($originalName, $values['spoken_name'], $var['default']);
            }
        }
        return [$row, trim($brief), $values];
    }

    private static function sentence(string $text): string
    {
        return preg_replace('/[。！？.!?]+$/u', '', $text).'。';
    }
}
