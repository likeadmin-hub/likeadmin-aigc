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
        $editable = array_intersect_key([
            'product_name' => '用简体中文填写图中可辨认的商品名称或品类。无法确认填 null，不推测型号或功率。',
            'brand_colors' => '用简体中文列出主商品表面可见的主要颜色。忽略背景，无法确认填 null。',
        ], array_column($row['variables'], null, 'key'));
        // These observations are private to the generation request. A null value means unknown.
        return $editable + [
            'product_kind' => '仅填写“墙插充电器”或“其他商品”。只判断本次主商品，不把移动电源、无线充电板当成墙充。品类不明填 null。',
            'output_ports' => '仅对墙充填写输出接口总数，用数字字符串。仅当全部接口面可见且能确认总数，或用户明确给出时填写。单看侧面或只看到一根线填 null。',
            'folding_prongs' => '仅当参考图清楚展示折叠机构，或用户明确确认本次墙充的插脚可折叠时，填“可折叠”。仅见普通插脚或无法判断填 null。',
            'use_action' => '对其他商品，用简体中文动宾短语写一个在家和酒店都适用的真实使用动作，如“拿起杯子喝水”。只采用可确认的用途，不添加场景、字幕、规格、配件或功效。墙充或用途不明填 null。',
        ];
    }

    public static function prepare(array $row, array $values, array $facts, bool $replacement, bool $submit): array
    {
        if (self::usesLegacyShots($row)) {
            $row = self::prepareLegacyShots($row, $values, $facts, $replacement, $submit);
        } elseif ($replacement) {
            $row['story'] = self::replacementStory($row, $values, $facts);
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

    /** Rebind only the bundled product passages. Keep the administrator's source and other edits intact. */
    private static function replacementStory(array $row, array $values, array $facts): string
    {
        $kind = $facts['product_kind'] ?? '';
        $charger = $kind === '墙插充电器' || ($kind === '' && preg_match('/墙充|墙插(?:式)?充电器|充电头/u', $values['product_name'] ?? ''));
        $description = '保持参考图中可见的形状、材质和配色';
        $use = preg_replace('/[。；]+$/u', '', trim($facts['use_action'] ?? '')) ?: '展示这件商品在日常生活中的实际用法';
        $pack = '将商品收好，放进随身包';
        $detail = '近拍商品实际使用时可见的细节，再拉回到手持商品的画面';
        $caption = '在家用，出门也用';
        if ($charger) {
            $ports = $facts['output_ports'] ?? '';
            $face = '充电头与线缆连接的位置';
            $description = '插入墙上插座使用的充电头';
            if (preg_match('/^[1-9][0-9]?$/D', $ports)) {
                $description .= '，有'.$ports.'个输出接口';
                $face = $ports === '1' ? '唯一的输出接口' : '充电头的输出接口面';
            }
            $use = '把充电头插进墙上插座，用一根线接上手机';
            $pack = ($facts['folding_prongs'] ?? '') === '可折叠'
                ? '拔下充电头，折起插脚，放进随身包' : '拔下充电头，放进随身包';
            $detail = '近拍'.$face.'，画面中一根线连着手机；随后拔下充电头，托在掌心展示';
            $caption = '一根线，接上手机';
        }

        $fallbacks = $row['product_replacement_fallbacks'] ?? [];
        $usp = trim($values['usp'] ?? '');
        if ($usp !== '' && $usp !== ($fallbacks['usp'] ?? '')) $caption = '{{usp}}';
        $passages = [
            '小巧的墙插式充电器，插脚可以折平收起，只有插在墙上插座时才能供电' => $description,
            '在家时，充电器插在墙上，一根USB-C线连着笔记本电脑，另一根线连着手机' => '在家时，'.$use,
            '出发前，办公者拔下充电器，折平插脚，放进包上的口袋' => '出发前，'.$pack,
            '到酒店后，从包里取出充电器，插进墙上插座，接上笔记本电脑、手机和耳机，再坐下来工作' => '到酒店后，从包里取出同一件商品，'.$use,
            '拍家中书桌旁的充电器，它插在墙上，充电线已接好' => '在家中书桌旁，'.$use,
            '拔下充电器，折平插脚，装进包里；抵达酒店，插上充电器，接好三台设备' => $pack.'；抵达酒店，取出商品，'.$use,
            '先特写插在墙上、连着三根线的充电器，再拍一只手将它拔下、折平插脚，托在掌心展示' => $detail,
            '字幕：“65W，比一副扑克牌还小。”。' => '字幕：“'.$caption.'”。',
        ];
        if (!$charger) {
            $passages += [
                '家中的书桌紧邻厨房台面，墙上插座清晰可见；旅行场景设在酒店客房的书桌边，床头柜旁的墙上有插座' => '家中的书桌紧邻厨房台面；旅行场景设在酒店客房的书桌边',
                '除收纳或取用时外，充电器都应插在墙上。不要把它当成移动电源，随手搁在桌上供电' => '前后镜头中商品的外观和使用状态连贯',
                '不要把充电器拍成移动电源，拔离插座后绝不能表现为仍在供电' => '所有动作均须符合参考商品的结构与实际用途',
            ];
        }
        $offer = trim($values['offer'] ?? '');
        if ($offer === '' || $offer === ($fallbacks['offer'] ?? '')) {
            $passages['借助限时优惠（{{offer}}）提升购买意愿。优惠只作为营销目标，'] = '通过展示商品的实际用途提升购买意愿。';
        }
        return strtr($row['story'], $passages);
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
