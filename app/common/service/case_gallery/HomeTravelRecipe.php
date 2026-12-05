<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class HomeTravelRecipe
{
    public const ID = 'home-travel-product-comparison';

    // Saved custom storyboards from earlier releases can still use individual shot fields.
    private const LEGACY_SHOT_FIELDS = [
        'product_details' => '用简体中文简述图中主商品的品类、形状、颜色和可辨结构。忽略背景道具。不推断规格，主商品无法确认填 null。',
        'home_shot' => '用一句简体中文描述在家使用当前商品的动作，须与可辨认的结构相符，不添加未经证实的功效。',
        'travel_sequence' => '用一句简体中文描述如何结束使用、安全收好商品、装包、到酒店取出。仅在有对应结构时描述折叠、旋盖或插拔。',
        'actions' => '用一句简体中文描述取出商品后在酒店使用它的动作，与居家镜头用途一致，不臆测配件或隐藏功能。',
        'detail_shot' => '用一句简体中文描述结尾特写可拍到的商品细节。不猜测性能、尺寸或品牌。',
    ];

    /** Upgrade bundled text independently of tenant edits to the brief, shots or product defaults. */
    public static function upgrade(array $row, array $latest): array
    {
        $briefEdition = [
            'df528a24b615d3ba92ace72f077cc228c9896f64351249561f880ed1049f91c4' => 1,
            '97d0348c6b545b2c1e5344a95d725ea41a78621417c61b60dbc8ceeb52a6035c' => 2,
            '3793927c767d63987d2dffaadb33a0c4938486557638e63018df2b23e26f9c48' => 3,
        ][hash('sha256', $row['brief'])] ?? 0;
        $storyHash = hash('sha256', $row['story']);
        $fields = array_column($row['variables'], null, 'key');
        $latestFields = array_column($latest['variables'], null, 'key');
        $jsonFlags = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;
        $english = $storyHash === 'abc45c7d2ed318d4c05b5cdab0786e55fd505d251a33b295cafe3535e79ddfe5'
            && hash('sha256', json_encode($row['variables'], $jsonFlags)) === '016d3d72129136e258914155ba8c206d2969822ca6f690634813e860d5cfbb01';
        $versionFourStory = $storyHash === 'e0fd9bb884f4d44baa5c5c1246ee1f843d3044ac0e50b292679f727181c2fb57';
        $stockShots = false;
        if ($storyHash === 'c3855fdb0d0ceff8d0debef9b4109893e4f48a08f0c425acc1eb0ef57e26207a') {
            $shots = array_column(array_diff_key($fields, $latestFields, ['cta'=>true]), 'default', 'key');
            ksort($shots);
            $stockShots = hash('sha256', json_encode($shots, $jsonFlags)) === 'ad426d4f475d5612ca3f56d0d71256f2e04e9f33025897e62924b6b31f9e5914';
        }
        if (!$briefEdition && !$english && !$stockShots && !$versionFourStory) return $row;
        if ($briefEdition) $row['brief'] = $latest['brief'];
        if ($english || $stockShots || $versionFourStory) $row['story'] = $latest['story'];
        if ($english) {
            $fields = $latestFields + $fields;
            $row['product_replacement_fallbacks'] = $latest['product_replacement_fallbacks'] + ($row['product_replacement_fallbacks'] ?? []);
        }
        if ($versionFourStory && ($fields['usp']['default'] ?? '') === '65W，比一副扑克牌还小') {
            $fields['usp']['default'] = $latestFields['usp']['default'];
        }
        if ($briefEdition) {
            $oldLabels = ['product_name'=>'商品','audience'=>'目标受众','benefit'=>'产品好处','usp'=>'核心卖点','offer'=>'活动优惠','brand_colors'=>'品牌色'];
            foreach ($oldLabels as $key => $label) {
                if (($fields[$key]['label'] ?? '') === $label) $fields[$key]['label'] = $latestFields[$key]['label'];
            }
        }
        // Keep any additional slots a site's own brief or storyboard still uses.
        preg_match_all('/\{\{(\w+)\}\}/', $row['brief']."\n".$row['story'], $matches);
        $used = array_flip($matches[1]);
        $row['variables'] = array_values(array_intersect_key(array_replace($latestFields, $fields), $used));
        $row['product_replacement_fallbacks'] = array_intersect_key($row['product_replacement_fallbacks'] ?? [], $used);
        $row['version'] += $briefEdition ? 5 - $briefEdition : ($english || $stockShots ? 2 : 1);
        return $row;
    }

    /** Keep the editable CTA line in the user's draft and history, for the editor to add in post. */
    public static function generationBrief(string $template, string $brief, string $cta): string
    {
        foreach (explode("\n", $template) as $line) {
            if (!str_contains($line, '{{cta}}') || substr_count($line, '{{') !== 1) continue;
            $note = str_replace('{{cta}}', $cta, $line);
            if ($note !== '') $brief = preg_replace('/^'.preg_quote($note, '/').'/mu', '', $brief);
        }
        return trim($brief);
    }

    private static function usesLegacyShots(array $row): bool
    {
        return (bool)preg_match('/^商品使用细节：|\{\{(?:product_details|locations|actions|continuity|home_shot|travel_sequence|detail_shot|caption|physical_rule)\}\}/mu', $row['story']);
    }

    public static function visionFields(array $row): array
    {
        if (self::usesLegacyShots($row)) return self::LEGACY_SHOT_FIELDS;
        return array_intersect_key([
            'product_name' => '用简体中文填写图中可辨认的商品名称或品类。无法确认填 null，不推测型号或功率。',
            'brand_colors' => '用简体中文列出主商品表面可见的主要颜色。忽略背景，无法确认填 null。',
        ], array_column($row['variables'], null, 'key'));
    }

    public static function prepare(array $row, array $values, array $facts, bool $replacement, bool $submit): array
    {
        if (self::usesLegacyShots($row)) {
            $row = self::prepareLegacyShots($row, $values, $facts, $replacement, $submit);
        }
        foreach ($row['variables'] as &$field) {
            $key = $field['key'];
            // A deleted chip no longer confirms the example's name, offer or product claims.
            if (isset($row['product_replacement_fallbacks'][$key]) && trim($values[$key] ?? '') === '') {
                $field['default'] = $row['product_replacement_fallbacks'][$key];
            }
        }
        unset($field);
        return $row;
    }

    private static function prepareLegacyShots(array $row, array $values, array $facts, bool $replacement, bool $submit): array
    {
        $defaults = array_column($row['variables'], 'default', 'key');
        $overrides = [];
        if ($replacement) {
            $shots = [];
            foreach (self::LEGACY_SHOT_FIELDS as $key => $_) {
                $shot = trim($facts[$key] ?? '');
                if ($submit && $shot === '') {
                    throw new InvalidArgumentException('请提供能看清商品及其使用方式的参考图');
                }
                $shots[$key] = preg_replace('/[。；]+$/u', '', $shot);
            }
            // The simplified storyboard has a single product-specific paragraph. Older tenant-authored
            // scripts may still use the individual shot slots below.
            $details = implode('。', array_filter($shots)) ?: '参照当前商品的外观与结构，拍摄实际使用、收纳和取用的动作。';
            $paragraph = '商品使用细节：'.$details;
            $row['story'] = preg_replace_callback('/^商品使用细节：[^\r\n]*/mu',
                static fn() => $paragraph, $row['story'], 1, $replaced);
            if (!$replaced && !isset($defaults['product_details'])) $row['story'] .= "\n".$paragraph;
            // Quotes do not run recognition. They must still exclude actions specific to the sample.
            $overrides = [
                'product_details' => $shots['product_details'] ?: '外形和表面质感以当前参考图为准',
                'locations' => '居家场景设在厨房台面旁的书桌边，旅行场景设在酒店窗旁的书桌边',
                'actions' => implode('；', array_filter([$shots['home_shot'], $shots['travel_sequence'], $shots['actions']])) ?: '先在家中使用商品，收好带上，到酒店后再次使用',
                'continuity' => '两个场景使用同一件商品，由同一人使用、收纳、取出、再次使用',
                'home_shot' => $shots['home_shot'] ?: '拍摄在家中使用商品的动作',
                'travel_sequence' => implode('；', array_filter([$shots['travel_sequence'], $shots['actions']])) ?: '把商品收进包里，到酒店后取出使用',
                'detail_shot' => $shots['detail_shot'] ?: '特写展示同一件商品及其可见细节',
                'physical_rule' => '动作须符合商品的实际结构与用途',
            ];
        }

        $offer = trim($values['offer'] ?? '');
        if ($offer === '' || $offer === ($row['product_replacement_fallbacks']['offer'] ?? '')) {
            $row['story'] = str_replace('借助限时优惠（{{offer}}）提升购买意愿。优惠只作为营销目标，', '通过展示商品的实际用途提升购买意愿。', $row['story']);
            $row['story'] = str_replace(' with limited-time {{offer}}', ' without a promotional offer', $row['story']);
        }
        $sellingPoint = trim($values['usp'] ?? '');
        if ($replacement || $sellingPoint !== ($defaults['usp'] ?? '')) {
            $overrides['caption'] = ($sellingPoint !== '' && $sellingPoint !== ($row['product_replacement_fallbacks']['usp'] ?? ''))
                ? $sellingPoint : '在家用，出门也用。';
        }
        if ($sellingPoint === '' || $sellingPoint === ($row['product_replacement_fallbacks']['usp'] ?? '')) {
            $row['story'] = str_replace('字幕：“{{usp}}”', '字幕：“在家用，出门也用。”', $row['story']);
        }
        foreach ($row['variables'] as &$field) {
            $key = $field['key'];
            if (isset($overrides[$key])) $field['default'] = $overrides[$key];
        }
        unset($field);
        return $row;
    }
}
