<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class PalaceSkincareRecipe
{
    public const ID = 'palace-skincare-reversal';
    public const PRODUCT_FIELDS = [
        'spoken_name'=>'仅从主图读取简短中文品名，文字不清时用可确认的商品品类。不可猜测成分或功效。',
        'product_details'=>'仅从主图用一句短语描述商品可见的颜色、形态和表面细节，适合演员直接口述。不得推测功效或包装内部。',
        'product_kind'=>'主图能确认是护肤品时填 skincare，其他商品或用途不清填 other。',
        'presentation'=>'主图商品适合单手拿起展示时填 handheld，大件或不确定时填 placed。',
    ];

    public static function prepare(array $row, array $parts, array $values, array $facts, bool $productChanged,
        array $ids, bool $submit): array
    {
        if (($facts['detail_match'] ?? '') === 'different') throw new InvalidArgumentException('商品细节图与主图不一致，请重新选择');
        $defaults = array_column($row['variables'], 'default', 'key');
        $name = trim($values['spoken_name'] ?? '');
        if ($name === '' || $name === '待识别商品名称') {
            $name = $productChanged ? ($facts['spoken_name'] ?? '') : ($defaults['spoken_name'] ?? '');
        }
        $details = $productChanged ? ($facts['product_details'] ?? '') : ($defaults['product_details'] ?? '');
        if ($submit && ($name === '' || $details === '')) throw new InvalidArgumentException('请提供清晰的商品主图并填写口播品名');
        $values['spoken_name'] = $name ?: '商品';
        $overrides = [];
        if ($productChanged) {
            $inHand = ($facts['presentation'] ?? '') === 'handheld';
            $overrides['product_details'] = $details ?: '商品正面';
            $overrides['reveal_action'] = $inHand ? '她拿起商品，将正面转向镜头。' : '她侧身让出视线，手势引导镜头移向身边的商品。';
            $overrides['closing_action'] = $inHand ? '贵妃将手中商品举到皇后面前。' : '贵妃指向商品，皇后的视线跟着她的手势移过去。';
            if (($facts['product_kind'] ?? '') !== 'skincare') {
                $overrides += [
                    'opening_line'=>'冷宫最磨人，瞧瞧你这里，还能有什么好东西？',
                    'reaction_visual'=>'贵妃神色自若，皇后的目光随她的手势转开。',
                    'reaction_line'=>'你竟还藏着好东西？这到底是什么？',
                    'closing_line'=>'这点阵仗就坐不住了？姐姐可要坐稳后位呀，哈哈哈！',
                ];
            }
        }

        $sampleDetail = !$productChanged && empty($row['model_reference_file_id']) && in_array('template:detail', $ids, true);
        if (!$sampleDetail) {
            $detail = ($facts['detail_match'] ?? '') === 'compatible' ? trim($facts['detail_view'] ?? '') : '';
            $overrides['detail_shot'] = $detail === '' ? '' : '微距对准局部，拍清'.self::phrase($detail).'。';
            $overrides['feature_line'] = self::phrase($detail ?: ($details ?: '你且细看'));
        }
        $feature = trim($values['approved_feature'] ?? '');
        $values['approved_feature'] = in_array($feature, ['不添加','无','待确认'], true) ? '' : $feature;
        if ($values['approved_feature'] !== '') $overrides['feature_line'] = self::phrase($feature);
        foreach ($row['variables'] as &$variable) {
            if (array_key_exists($variable['key'], $overrides)) $variable['default'] = $overrides[$variable['key']];
        }
        [$brief] = CaseRemixTemplates::resolveBrief($row, $parts, $values, [], false);
        if ($values['approved_feature'] === '') {
            $brief = preg_replace('/\n本次确认的卖点：\s*(?:不添加|无|待确认)?\s*。/u', '', $brief);
        }
        return [$row, trim($brief), $values];
    }

    private static function phrase(string $text): string
    {
        return preg_replace('/[。！？.!?]+$/u', '', trim($text));
    }
}
