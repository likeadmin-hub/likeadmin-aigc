<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class PalaceDramaRecipe
{
    public const ID = 'palace-drama-product-ad';

    public static function prepare(array $row, array $parts, array $values, array $facts, bool $replacement, bool $submit, int $duration): array
    {
        $defaults = array_column($row['variables'], 'default', 'key');
        $name = trim((string)($values['spoken_name'] ?? ''));
        if ($name === '' || $name === '待识别商品名称') {
            $name = trim((string)($facts['spoken_name'] ?? ($replacement ? '' : ($defaults['spoken_name'] ?? ''))));
        }
        $details = trim((string)($replacement ? ($facts['product_details'] ?? '') : ($defaults['product_details'] ?? '')));
        if ($submit && ($name === '' || $details === '' || preg_match('/待确认|待识别|取决于|无法(?:确认|识别)|以图为准|[{}]/u', $name.$details))) {
            throw new InvalidArgumentException('请填写本次口播商品名称，并提供主体清晰的商品参考图');
        }
        // Empty facts during a quote are intentional. Only a submission requires the recognized product.
        $values['spoken_name'] = $name;
        $story = self::timeline($row['story'], $duration);
        foreach (['approved_feature_one', 'approved_feature_two'] as $key) {
            $feature = trim((string)($values[$key] ?? ''));
            if ($feature === '' || in_array($feature, ['不添加', '待确认', '无'], true)) {
                $values[$key] = '';
                $slot = '{{'.$key.'}}';
                $story = str_replace(['B用同一声线画外说「'.$slot.'」。', '，'.$slot, '「'.$slot.'」', $slot], '', $story);
            }
        }
        foreach ($row['variables'] as &$variable) {
            if ($variable['key'] === 'product_details') $variable['default'] = $details;
            elseif (array_key_exists($variable['key'], $values)) $variable['default'] = $values[$variable['key']];
        }
        unset($variable);
        $row['story'] = $story;
        [$brief] = CaseRemixTemplates::resolveBrief($row, $parts, $values, [], false);
        // A manually cleared chip can also arrive as literal text in the editable brief.
        $brief = preg_replace('/核准卖点[12]：\s*(?:不添加|待确认|无)?\s*[；。]/u', '', $brief);
        $brief = preg_replace('/；\s*$/u', '。', trim($brief));
        $brief = preg_replace('/按上传商品图制作\d+秒宫廷反差剧情广告/u', '按上传商品图制作'.$duration.'秒宫廷反差剧情广告', $brief);
        return [$row, $brief, $values];
    }

    private static function timeline(string $story, int $duration): string
    {
        $original = [0, 1, 2, 4.4, 5.2, 7, 10];
        // The public source supplies these three cuts. The 10s cut matches the source site's Generate control.
        $cuts = match ($duration) {
            15 => [0, 2.5, 4.5, 7.5, 9, 12, 15],
            25 => [0, 4, 7, 12, 15, 22, 25],
            30 => [0, 5, 8, 15, 19, 27, 30],
            default => array_map(static fn($point) => $point === 10 ? $duration : round($point * max(1, $duration - 3) / 7, 1), $original),
        };
        $changes = [];
        for ($i = 0; $i < 6; $i++) {
            $changes['镜'.($i+1).'（'.$original[$i].'–'.$original[$i+1].'秒）'] = '镜'.($i+1).'（'.$cuts[$i].'–'.$cuts[$i+1].'秒）';
        }
        if ($duration >= 15) {
            $changes += ['「就这？」'=>'「就这，也敢呈到本宫面前？」', '「先瞧瞧。」'=>'「姐姐，先瞧瞧这个。」',
                '「好物？」'=>'「竟有这等好物？」', '「何必争？」'=>'「好物在此，何必争？」'];
        } elseif ($duration < 10) {
            // Keep the name audible across the end card when the selected cut has less dialogue time.
            $changes += ['说「先瞧瞧。」'=>'抬眼示意', '说「{{spoken_name}}，{{approved_feature_one}}。」'=>'将正面转向A',
                '说「好物？」'=>'露出惊讶神情', '说「何必争？」'=>'与A相视一笑', 'B用同一声线画外说「{{approved_feature_two}}」。'=>'B用同一声线画外说「{{spoken_name}}」。'];
        }
        return strtr($story, $changes);
    }
}
