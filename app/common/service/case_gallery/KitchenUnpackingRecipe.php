<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class KitchenUnpackingRecipe
{
    public const ID = 'everyday-mango-unpacking';
    public const ACTION_FIELD = '只按商品图可确认的用途和包装返回一项。可撕袋且明确供人直接食用的片状或颗粒零食填 snack_pouch；明确即饮的带瓶盖饮料填 bottled_drink；头戴耳机填 headphones；其他商品、宠物食品、需要加工或用途不明填 display。包装图案不证明内容物、口感或可食性。';

    public static function actions(string $action): array
    {
        [$opening, $demo] = match ($action) {
            'snack_pouch' => ['沿封口撕开袋子，从开口取出一小块零食，举到镜头前。',
                '博主轻尝一口，咀嚼后自然点头，将零食放在白色小碟中，与打开的包装同框。'],
            'bottled_drink' => ['展示瓶身后，握稳瓶身旋开瓶盖。','博主从瓶口轻饮一口，停顿吞咽，将瓶子正面朝向镜头放回台面。'],
            'headphones' => ['双手托起耳机，转动头梁，展示耳罩和接缝。','博主短暂戴上耳机，再取下放在台面上，耳罩正面朝向镜头。'],
            default => ['双手稳住实物，转动到侧面展示一处清楚可见的细节。','博主将商品轻放在干净的台面上，把正面转向镜头。'],
        };
        return ['opening_action'=>$opening, 'demo_action'=>$demo];
    }

    public static function brief(array $row, array $parts, array $values, array $facts, bool $productChanged, bool $submit): array
    {
        $defaults = array_column($row['variables'], 'default', 'key');
        $name = trim((string)($values['spoken_name'] ?? ''));
        if ($name === '' || $name === '待识别商品名称') {
            $name = $productChanged ? trim((string)($facts['spoken_name'] ?? '')) : ($defaults['spoken_name'] ?? '');
        }
        if ($submit && $name === '') throw new InvalidArgumentException('请填写本次商品简称');
        $values['spoken_name'] = $name;
        $feature = trim((string)($values['approved_feature'] ?? ($productChanged ? '' : ($defaults['approved_feature'] ?? ''))));
        $values['approved_feature'] = in_array($feature, ['不添加','待确认','无'], true) ? '' : $feature;
        [$brief] = CaseRemixTemplates::resolveBrief($row, $parts, $values, [], false);
        if ($productChanged && ($facts['demo_action'] ?? '') !== 'snack_pouch') {
            $brief = str_replace('的生活分享开袋视频', '的生活分享展示视频', $brief);
        }
        if ($values['approved_feature'] === '') {
            $brief = preg_replace('/[；;]\s*真实特点[：:]\s*(?:不添加|待确认|无)?\s*。/u', '。', $brief);
        }
        return [trim($brief), $values];
    }
}
