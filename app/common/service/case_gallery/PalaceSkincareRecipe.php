<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class PalaceSkincareRecipe
{
    public const ID = 'palace-skincare-reversal';
    public const PRODUCT_FIELDS = [
        'spoken_name'=>'仅从主图读取简短中文护肤品名，文字不清时用可确认的品类。不可猜测成分或功效。',
        'product_details'=>'用一句短语描述主图可见的包装形态、配色或结构。不要推测未展示的内容物、成分或使用效果。',
        'product_kind'=>'仅凭主图判断。可确认是护肤品填 skincare，能看清是其他商品填 other，品类无法确定填 unclear。',
        'presentation'=>'主图商品适合单手拿起展示时填 handheld，套装、大件或不确定时填 placed。',
    ];
    private const REVEAL = '她拿起护肤品，将包装正面转向镜头。';
    private const CLOSEUP = '切商品微距，拍清{{product_details}}。';
    private const SIGNATURE = '本宫也依旧是皇上心头好。';

    /** Inline retired story slots without losing a tenant's own dialogue, actions or public chips. */
    public static function inlineLegacyShots(array $row): array
    {
        $stock = [
            'opening_line'=>['冷宫最磨人，瞧瞧你这脸，怕是比树皮还干吧？', '冷宫磨人，你这脸怕比树皮还干吧？'],
            'reaction_visual'=>['她下颌线清晰，面容饱满。', '她下颌线清晰，面容饱满。'],
            'reaction_line'=>['你怎么一点没老？这皮肤怎么回事？', '你怎么一点没老？这皮肤怎么回事？'],
            'reveal_action'=>['贵妃优雅地拿起蓝色面霜罐，将罐身转向镜头，银盖映出窗光。', self::REVEAL],
            'detail_shot'=>['切开盖微距，指尖轻挑乳白色膏体，表面形成柔软的小尖峰。', ''],
            'feature_line'=>['瞧这乳白细腻的膏体', '{{approved_feature}}'],
            'closing_action'=>['贵妃把手中的面霜罐举到皇后面前。', '贵妃示意皇后看清面前的护肤品。'],
            'closing_line'=>['你这脸都垂成这样了，后位怕是也坐不稳了吧，哈哈哈！', '这后位，姐姐还坐得稳吗？'],
        ];
        $slots = [];
        $keep = [];
        $keys = array_column($row['variables'], 'key');
        foreach ($row['variables'] as $variable) {
            $key = $variable['key'];
            $slot = '{{'.$key.'}}';
            if ($key === 'product_details' && $variable['label'] === '商品外观') $variable['label'] = '可见商品外观';
            if (!isset($stock[$key]) || !str_contains($row['story'], $slot) || str_contains($row['brief'], $slot)) {
                $keep[] = $variable;
                continue;
            }
            [$old, $new] = $stock[$key];
            $useStock = $variable['default'] === $old && ($key !== 'feature_line' || in_array('approved_feature', $keys, true));
            $slots[$slot] = $useStock ? $new : $variable['default'];
        }
        if (!$slots) return $row;
        $row['story'] = strtr($row['story'], $slots);
        $row['story'] = str_replace('{{approved_feature}}。就算在冷宫，'.self::SIGNATURE, '{{approved_feature}}。'.self::SIGNATURE, $row['story']);
        $row['variables'] = $keep;
        $row['version']++;
        return $row;
    }

    public static function prepare(array $row, array $parts, array $values, array $facts, bool $productChanged,
        array $ids, bool $submit): array
    {
        if ($submit && $productChanged) {
            $kind = $facts['product_kind'] ?? '';
            if ($kind === 'other') throw new InvalidArgumentException('宫斗剧植入护肤品仅适用于护肤品，请更换商品主图');
            if ($kind !== 'skincare') throw new InvalidArgumentException('无法确认护肤品类别，请上传包装或品名清晰的护肤品主图');
        }
        if (($facts['detail_match'] ?? '') === 'different') throw new InvalidArgumentException('商品细节图与主图不一致，请重新选择');

        $defaults = array_column($row['variables'], 'default', 'key');
        $name = trim($values['spoken_name'] ?? '');
        if ($name === '' || $name === '待识别商品名称') {
            $name = $productChanged ? ($facts['spoken_name'] ?? '') : ($defaults['spoken_name'] ?? '');
        }
        $appearance = $productChanged ? ($facts['product_details'] ?? '') : ($defaults['product_details'] ?? '');
        if ($submit && ($name === '' || $appearance === '')) throw new InvalidArgumentException('请提供清晰的护肤品主图并填写口播品名');
        $values['spoken_name'] = $name ?: '护肤品';
        $feature = trim($values['approved_feature'] ?? '');
        $values['approved_feature'] = in_array($feature, ['不添加','无','待确认'], true) ? '' : $feature;
        foreach ($row['variables'] as &$variable) {
            if ($variable['key'] === 'product_details') $variable['default'] = self::phrase($appearance) ?: '本次护肤品的包装';
            if ($variable['key'] === 'approved_feature') $variable['default'] = $values['approved_feature'];
        }
        unset($variable);

        $sampleDetail = !$productChanged && empty($row['model_reference_file_id']) && in_array('template:detail', $ids, true);
        $detail = ($facts['detail_match'] ?? '') === 'compatible' ? self::phrase($facts['detail_view'] ?? '') : '';
        $row['detail_shot'] = $sampleDetail ? '切开盖微距，指尖轻挑乳白色膏体，表面形成柔软的小尖峰。'
            : ($detail === '' ? '' : '局部特写对准'.$detail.'。');
        $row['sample_detail'] = $sampleDetail;
        if ($productChanged && ($facts['presentation'] ?? '') !== 'handheld') {
            $row['story'] = str_replace(self::REVEAL, '她侧身让开，用手势将皇后的视线引向护肤品。', $row['story']);
        }
        [$brief] = CaseRemixTemplates::resolveBrief($row, $parts, $values, [], false);
        if ($values['approved_feature'] === '') $brief = str_replace("\n本次确认的卖点：。", '', $brief);
        return [$row, trim($brief), $values];
    }

    public static function renderStory(array $row, array $values): string
    {
        $slots = [];
        foreach ($values as $key=>$value) $slots['{{'.$key.'}}'] = $value;
        $appearance = self::phrase($values['product_details'] ?? '');
        $slots[self::CLOSEUP] = '切商品微距，拍清'.$appearance.'。'.($row['detail_shot'] ?? '');

        // Fit the stock product line into its eight seconds. Tenant-authored dialogue renders literally.
        $stockLine = '“{{spoken_name}}，{{approved_feature}}。'.self::SIGNATURE.'”';
        $name = $values['spoken_name'] ?? '';
        $feature = self::phrase($values['approved_feature'] ?? '');
        if (in_array($feature, ['不添加','无','待确认'], true)) $feature = '';
        if (self::spokenLength($name) > 15) $name = '这款护肤品';
        if ($feature === '' && !empty($row['sample_detail'])) $feature = '瞧这细腻膏体';
        if ($feature !== '' && self::spokenLength($name.$feature.self::SIGNATURE) <= 30) {
            $line = $name.'，'.$feature.'。';
        } else {
            // A visual description such as “瓶口的玻璃滴管” belongs in the close-up, not verbatim in dialogue.
            $line = '我用的就是'.$name.'。';
            if (self::spokenLength('姐姐瞧'.$line.self::SIGNATURE) <= 30) $line = '姐姐瞧，'.$line;
            if (self::spokenLength($line.'在这冷宫'.self::SIGNATURE) <= 30) $line .= '在这冷宫，';
        }
        $slots[$stockLine] = '“'.$line.self::SIGNATURE.'”';
        return strtr(trim($row['story']), $slots);
    }

    private static function phrase(string $text): string
    {
        return preg_replace('/[。！？；.!?]+$/u', '', trim($text));
    }

    private static function spokenLength(string $text): int
    {
        return preg_match_all('/[\p{L}\p{N}]/u', preg_replace('/[a-z]+/i', '音音音', $text));
    }
}
