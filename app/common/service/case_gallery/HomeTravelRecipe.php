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
            '571cf390ffa5f8b98467256bad15ae1c3553c181cda053df629aa24d983d8097' => 5,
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
        $storyEdition = $english ? ($briefEdition ?: 2) : ($stockShots ? 3 : ($versionFourStory ? 4 : 0));
        if ($storyEdition) {
            $row['story'] = $latest['story'];
        } elseif (!str_contains($row['story'], '{{scene_') && !self::usesLegacyShots($row)) {
            // Convert stock v5 passages even when the tenant has added their own directions.
            $slots = [];
            foreach ($latestFields as $key => $field) {
                if (str_starts_with($key, 'scene_') && !isset($fields[$key])) {
                    $slots[$field['default']] = '{{'.$key.'}}';
                }
            }
            $converted = strtr($row['story'], $slots);
            if ($converted !== $row['story']) {
                $row['story'] = $converted;
                $storyEdition = 5;
            }
        }
        if (!$briefEdition && !$storyEdition) return $row;
        if ($briefEdition) $row['brief'] = $latest['brief'];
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
        $row['version'] += 6 - min($briefEdition ?: 6, $storyEdition ?: 6);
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

    /** Match the selected SKU format while preserving the pacing of the authored shots. */
    public static function formatStory(string $story, int $duration, string $ratio): string
    {
        if (in_array($ratio, ['adaptive','auto'], true)) {
            $orientation = '自适应画幅';
            $ratio = '自适应';
        } elseif (preg_match('/^([1-9]\d?):([1-9]\d?)$/D', $ratio, $sides)) {
            $orientation = $sides[1] == $sides[2] ? '方形' : ((int)$sides[1] > (int)$sides[2] ? '横屏' : '竖屏');
        } else {
            throw new InvalidArgumentException('请选择有效的视频画幅');
        }
        $story = preg_replace('/^制作一条[\d.]+秒的(?:竖屏|横屏|方形|自适应画幅)/u', '制作一条'.$duration.'秒的'.$orientation, $story);
        $story = preg_replace('/画面比例为(?:\d+:\d+|自适应)/u', '画面比例为'.$ratio, $story);
        $cue = '/^(\h*\d+[.、]\h*)(\d+(?:\.\d+)?)([–—-])(\d+(?:\.\d+)?)(秒)/mu';
        if (preg_match_all($cue, $story, $cues)) {
            $end = max(array_map('floatval', $cues[4]));
            if ($end > 0 && $end != $duration) {
                $scale = static fn(string $seconds): float => round((float)$seconds * $duration / $end, 2);
                $story = preg_replace_callback($cue, static fn($m) => $m[1].$scale($m[2]).$m[3].$scale($m[4]).$m[5], $story);
            }
        }
        return $story;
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
            'product_appearance' => '描述主商品的可见形状、材质或辨识细节。只写图中能确认的事实，不能确认填 null。',
            'home_setting' => '为此商品选择合理的日常使用地点和光线，例如玄关自然光。只写场景短语，不预设书桌。',
            'away_setting' => '为同一商品选择合理的外出或旅行使用地点和光线，例如车站出发厅。若商品不宜携带，给出符合其用途的第二个使用场景。',
            'transition_action' => '描述从日常场景切换至第二场景的一个可拍动作，符合商品尺寸与可见结构。不要默认装包、折叠或手持；无法确认时填 null。',
            'away_action' => '第二场景中合理的实际使用动作，写动宾短语。不虚构功能、效果、配件或规格，不确定填 null。',
            'detail_view' => '给出可拍摄的产品细节特写，只描述图中可见的部位与拍法，不预设托在掌心，不推断性能。',
            'use_action' => '对其他商品，用简体中文动宾短语写一个在家和酒店都适用的真实使用动作，如“拿起杯子喝水”。只采用可确认的用途，不添加场景、字幕、规格、配件或功效。墙充或用途不明填 null。',
        ];
    }

    public static function prepare(array $row, array $values, array $facts, bool $replacement, bool $submit): array
    {
        $scenes = [];
        if (self::usesLegacyShots($row)) {
            $row = self::prepareLegacyShots($row, $values, $facts, $replacement, $submit);
        } elseif ($replacement) {
            $scenes = self::replacementScenes($row, $values, $facts);
        }
        $offer = trim($values['offer'] ?? '');
        if ($offer === '' || $offer === ($row['product_replacement_fallbacks']['offer'] ?? '')) {
            $row['story'] = str_replace('借助限时优惠（{{offer}}）提升购买意愿。优惠只作为营销目标，', '通过展示商品的实际用途提升购买意愿。', $row['story']);
        }
        foreach ($row['variables'] as &$field) {
            $key = $field['key'];
            if (isset($scenes[$key])) $field['default'] = $scenes[$key];
            // A deleted chip no longer confirms the example's name, offer or product claims.
            if (isset($row['product_replacement_fallbacks'][$key]) && trim($values[$key] ?? '') === '') {
                $field['default'] = $row['product_replacement_fallbacks'][$key];
            }
        }
        unset($field);
        return $row;
    }

    /** Resolve the private storyboard slots once for this reference. Shared actions recur in each shot. */
    private static function replacementScenes(array $row, array $values, array $facts): array
    {
        $facts = array_map(static fn(string $text): string => preg_replace('/[。；]+$/u', '', trim($text)), $facts);
        $kind = $facts['product_kind'] ?? '';
        $charger = $kind === '墙插充电器' || ($kind === '' && preg_match('/墙充|墙插(?:式)?充电器|充电头/u', $values['product_name'] ?? ''));
        $home = $facts['home_setting'] ?? ($charger ? '家中书桌旁' : '适合这件商品的日常使用地点');
        $away = $facts['away_setting'] ?? ($charger ? '酒店房间' : '适合这件商品的第二个使用地点');
        $description = $facts['product_appearance'] ?? '保持参考图中可见的形状、材质和配色';
        $use = $facts['use_action'] ?? '展示这件商品在日常生活中的实际用法';
        $secondUse = $facts['away_action'] ?? $use;
        $transition = $facts['transition_action'] ?? '从日常使用的动作切到第二个场景';
        $detail = $facts['detail_view'] ?? '近拍参考图中可辨认的外形细节，再拉回实际使用场景';
        $limit = '所有动作均须符合参考商品的结构与实际用途';
        $hook = '换个地方，怎么用？';
        $caption = '两个场景，同一件商品';
        if ($charger) {
            $ports = $facts['output_ports'] ?? '';
            $face = '充电头与线缆连接的位置';
            $description .= '，插入墙上插座使用';
            if (preg_match('/^[1-9][0-9]?$/D', $ports)) {
                $description .= '，有'.$ports.'个输出接口';
                $face = $ports === '1' ? '唯一的输出接口' : '充电头的输出接口面';
            }
            $use = $secondUse = '把充电头插进墙上插座，用一根线接上手机';
            $transition = ($facts['folding_prongs'] ?? '') === '可折叠'
                ? '拔下充电头，折起插脚，放进随身包' : '拔下充电头，放进随身包';
            $detail = '近拍'.$face.'，画面中一根线连着手机；随后拔下充电头，展示实物';
            $limit = '充电头只有插入供电插座时才给设备充电';
            $hook = '居家旅行，一个就够';
            $caption = '一根线，接上手机';
        }

        $usp = trim($values['usp'] ?? '');
        if ($usp !== '' && $usp !== ($row['product_replacement_fallbacks']['usp'] ?? '')) $caption = $usp;
        return [
            'scene_product' => $description.'。突出商品在两处场景中的实际用法',
            'scene_setting' => '第一处选在'.$home.'，第二处选在'.$away.'，根据各自环境布光',
            'scene_actions' => '在'.$home.'，'.$use.'。随后'.$transition.'。在'.$away.'，'.$secondUse.'。保持商品外观和使用状态连贯',
            'scene_open' => '在'.$home.'，'.$use,
            'scene_hook' => $hook,
            'scene_travel' => $transition.'；切到'.$away.'，'.$secondUse,
            'scene_detail' => $detail,
            'scene_caption' => $caption,
            'scene_limits' => $limit,
        ];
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
