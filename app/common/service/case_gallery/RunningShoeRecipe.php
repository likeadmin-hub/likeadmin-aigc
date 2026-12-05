<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class RunningShoeRecipe
{
    public const ID = 'running-shoe-unboxing';
    public const PROFILE = 'product_detail';
    public const LABELS = ['product'=>'商品主图', 'detail'=>'商品细节图'];
    private const FIELDS = [
        'spoken_name'=>'主图商品的简短中文品名或可见品类。不得沿用旧商品名。',
        'product_details'=>'按主图写清具体配色、结构和材质纹理；细节图只补充同件商品可见事实。不得推断性能。',
        'product_kind'=>'按本次商品选一项：跑鞋 running_shoe、休闲鞋 casual_shoe、背包 backpack、其他 display。运动用途不明确的鞋选 casual_shoe。',
        'boxed'=>'主图中实际出现可掀开的商品盒填 yes，否则填 no。',
        'detail_match'=>'只有细节图明显是另一件商品时填 different，否则填 compatible。',
    ];

    public static function visionPlan(array $row, array $ids, array $roles, bool $enhance): array
    {
        $changed = false;
        $selected = [];
        foreach ($roles as $index=>$role) {
            if (!isset(self::LABELS[$role])) continue;
            $selected[$index] = $role;
            if ($ids[$index] !== CaseRemixReferenceRecipe::TEMPLATE_IDS[$role] || !empty($row[CaseRemixReferenceRecipe::FILE_FIELDS[$role]])) $changed = true;
        }
        return [$changed ? self::FIELDS : [], $enhance ? $roles : ($changed ? $selected : [])];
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

    public static function prepare(array $row, array $parts, array $values, array $facts, bool $changed, bool $submit): array
    {
        if (($facts['detail_match'] ?? '') === 'different') throw new InvalidArgumentException('商品细节图与主图不一致，请重新选择');
        $defaults = array_column($row['variables'], 'default', 'key');
        $name = trim($values['spoken_name'] ?? '');
        if ($name === '' || $name === '待识别商品名称') $name = $changed ? ($facts['spoken_name'] ?? '') : $defaults['spoken_name'];
        $details = $facts['product_details'] ?? ($changed ? '' : $defaults['product_details']);
        if ($submit && ($name === '' || $details === '')) throw new InvalidArgumentException('请提供清晰的商品主图并填写商品名称');
        $values['spoken_name'] = $name ?: '商品';
        $feature = trim($values['approved_feature'] ?? '');
        $hasFeature = $feature !== '' && $feature !== '不添加';
        $values['approved_feature'] = $hasFeature ? $feature : '';
        [$brief] = CaseRemixTemplates::resolveBrief($row, $parts, $values, [], false);
        if ($changed && ($facts['boxed'] ?? '') !== 'yes') $brief = str_replace('的开箱体验视频', '的商品体验视频', $brief);
        if (!$hasFeature) $brief = str_replace(["\n本次确认的卖点：。","\n本次确认的卖点：不添加。"], '', $brief);

        $overrides = [];
        if ($changed) {
            [$inspect,$trial,$voice,$close] = match ($facts['product_kind'] ?? '') {
                'running_shoe'=>['依次给鞋面纹理、鞋底侧面近景。','阳光下的跑道，低机位拍脚部踮脚、慢走和短距离慢跑。','穿上走两步，再去跑道上跑一段。','定格穿着鞋子的脚部正面。'],
                'casual_shoe'=>['将鞋侧和鞋头转向镜头，近拍鞋面的纹理和接缝。','切到阳光下的人行道，低机位跟拍上脚步行，再停步侧转。','穿上走一走，侧面的样子也给你看。','定格上脚后的鞋头正面。'],
                'backpack'=>['转动背包展示正面和侧面，再给肩带连接处一个特写。','阳光下的街道，人物背上背包向前走，镜头从身后跟拍再绕到侧面。','背上走一段，看看背起来的样子。','给背包正面一个定格特写。'],
                default=>['手指沿商品外轮廓移动，转向侧面展示一处可见细节。','切到日光下的展示台，双手将商品侧转再放回台面。','换个角度，再看看它的细节。','定格商品正面。'],
            };
            $overrides = ['product_details'=>$details ?: '商品正面','inspection_action'=>$inspect,'trial_action'=>$trial,
                'trial_line'=>$voice,'closing_action'=>$close,'closing_line'=>'细节都给你看过了，喜欢就看看吧！',
                'opening_action'=>($facts['boxed'] ?? '') === 'yes' ? '掀开盒盖，让商品进入画面。' : '双手从桌面拿起商品，将正面转向镜头。'];
        }
        if ($changed || $name !== $defaults['spoken_name']) $overrides['hook_line'] = '今天来看看这款'.$values['spoken_name'].'！';
        if (!$changed && $name !== $defaults['spoken_name']) $overrides['trial_line'] = '穿上走两步，再到跑道上跑一段。';
        if ($changed || $feature !== $defaults['approved_feature']) $overrides['feature_line'] = $hasFeature
            ? preg_replace('/[。！？]+$/u', '', $feature).'。' : '转过来看，正面和侧面的细节都能看清。';
        foreach ($row['variables'] as &$var) {
            if (isset($overrides[$var['key']])) $var['default'] = $overrides[$var['key']];
        }
        return [$row, trim($brief), $values];
    }
}
