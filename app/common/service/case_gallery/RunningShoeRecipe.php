<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class RunningShoeRecipe
{
    public const ID = 'running-shoe-unboxing';
    public const PRODUCT_FIELDS = [
        'spoken_name'=>'主图商品的简短中文品名或可见品类。不得沿用旧商品名。',
        'product_details'=>'仅从主图提取配色、结构或纹理，用一句可直接口播的中文短句描述可见外观，不推断性能。',
        'product_kind'=>'仅按主图商品选一项：跑鞋 running_shoe、休闲鞋 casual_shoe、背包 backpack、其他 display。运动用途不明确的鞋选 casual_shoe。',
        'boxed'=>'主图中实际出现可掀开的商品盒填 yes，否则填 no。',
    ];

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
        if (!$hasFeature) $brief = str_replace(["\n本次确认的卖点：。","\n本次确认的卖点：不添加。"], '', $brief);

        $overrides = [];
        $kind = $productChanged ? ($facts['product_kind'] ?? 'running_shoe') : 'running_shoe';
        $shoe = in_array($kind, ['running_shoe', 'casual_shoe'], true);
        if ($productChanged && $shoe) {
            $overrides['product_details'] = preg_replace('/[。！？.!?]+$/u', '', $details) ?: '本次参考鞋款';
            $hook = str_replace($originalName, $values['spoken_name'], $defaults['hook_line'] ?? '');
            $overrides['hook_line'] = self::spokenLength($hook) <= 15 ? $hook : '来，开盒看看今天这双鞋。';
        }
        if ($productChanged && !$shoe) {
            if (($facts['boxed'] ?? '') !== 'yes') $brief = str_replace('的开箱体验视频', '的商品体验视频', $brief);
            [$inspect,$trial,$voice,$close,$closingLine] = match ($kind) {
                'backpack'=>['转动背包展示正面和侧面，再给肩带连接处一个特写。','阳光下的街道，人物背上背包向前走，镜头从身后跟拍再绕到侧面。','我背上走几步，你从背后看，再转到侧面看看包的位置。','给背包正面一个定格特写。','最后看看包的正面，你会配哪件衣服？'],
                default=>['手指沿商品外轮廓移动，转向侧面展示一处可见细节。','切到日光下的展示台，双手将商品侧转再放回台面。','我把它放到自然光下，慢慢转一圈，再放回桌上给你看。','定格商品正面。','最后给你看一眼正面，你喜欢哪个角度？'],
            };
            $hook = self::spokenLength($values['spoken_name']) < 5
                ? '我手上这款'.$values['spoken_name'].'，咱们一起看看。'
                : '今天来看看这款'.$values['spoken_name'].'！';
            $overrides = ['product_details'=>preg_replace('/[。！？.!?]+$/u', '', $details) ?: '商品正面','inspection_action'=>$inspect,'trial_action'=>$trial,
                'hook_line'=>self::spokenLength($hook) <= 15 ? $hook : '来，一起看看我手上的这一款。',
                'trial_line'=>$voice,'closing_action'=>$close,'closing_line'=>$closingLine,
                'opening_action'=>($facts['boxed'] ?? '') === 'yes' ? '掀开盒盖，让商品进入画面。' : '双手从桌面拿起商品，将正面转向镜头。'];
        }
        $detail = ($facts['detail_match'] ?? '') === 'compatible' ? trim($facts['detail_view'] ?? '') : '';
        if ($detail !== '') {
            $line = self::sentence($detail);
            $inspection = $overrides['inspection_action'] ?? $defaults['inspection_action'] ?? '';
            $overrides['inspection_action'] = $inspection.'近景对焦这一处细节。'.$line;
        }
        $editedFeature = !in_array(['field'=>'approved_feature'], $parts, true) || $feature !== $originalFeature;
        if ($productChanged || $detail !== '' || $editedFeature) {
            $overrides['feature_line'] = self::detailNarration($kind, $hasFeature && ($productChanged || $editedFeature) ? $feature : '',
                $detail, $productChanged || $hasFeature ? $details : '', $row['story']);
        }
        foreach ($row['variables'] as &$var) {
            $key = $var['key'];
            if (isset($overrides[$key])) {
                $var['default'] = $overrides[$key];
            } elseif ((!$productChanged || $shoe) && $originalName !== '' && $name !== $originalName && (str_ends_with($key, '_line') || str_ends_with($key, '_action'))) {
                $var['default'] = str_replace($originalName, $values['spoken_name'], $var['default']);
            }
        }
        return [$row, trim($brief), $values];
    }

    private static function sentence(string $text): string
    {
        return preg_replace('/[。！？.!?]+$/u', '', $text).'。';
    }

    private static function spokenLength(string $text): int
    {
        // Approximate Mandarin syllables. A printed Latin product name is usually read as one short name.
        return preg_match_all('/[\p{L}\p{N}]/u', preg_replace('/[a-z]+/i', '音音音', $text));
    }

    private static function detailNarration(string $kind, string $feature, string $detail, string $appearance, string $story): string
    {
        // The bundled detail shot lasts nine seconds. Respect a tenant's edited timecodes when present.
        $seconds = 9;
        if (preg_match('/【(\d+)\s*[–—-]\s*(\d+)秒[^】]*】[^\n【]*\{\{feature_line\}\}/u', $story, $time) && $time[2] > $time[1]) {
            $seconds = (int)$time[2] - (int)$time[1];
        }
        $target = (int)ceil($seconds * 3.7);
        $max = (int)ceil($seconds * 4.4);
        $actions = match ($kind) {
            'running_shoe', 'casual_shoe' => ['再轻轻弯一下鞋头。', '看看鞋底弯起来的样子。'],
            'backpack' => ['我把包侧过来给你看。', '再靠近点，看肩带和包身相接的地方。'],
            default => ['我慢慢转给你看。', '先看正面，再顺着边缘看到侧面。'],
        };
        $line = '';
        // Keep observations and their qualifiers together. The brief retains the full confirmed selling point.
        $sellingPoints = self::spokenLength($feature) > $max ? preg_split('/(?<=[。！？])\s*/u', $feature) : [$feature];
        // A close-up may describe two separate visible details. Keep one when both exceed the speaking time.
        if (self::spokenLength($feature.$detail) > $max && preg_match('/^(.+?)[，,]且(.+)$/u', $detail, $views)) {
            $detail = $views[2];
        }
        if ($detail !== '' && self::spokenLength($feature.'靠近一点看'.$detail) <= $target) $detail = '靠近一点看，'.$detail;
        $sentences = array_merge($sellingPoints, [$detail, $appearance], $actions, ['我把这个角度再靠近一点。', '这里看得更清楚。', '看这里。']);
        foreach ($sentences as $sentence) {
            $text = preg_replace('/[。！？；.!?]+$/u', '', trim($sentence));
            if ($text === '' || str_contains($line, $text) || self::spokenLength($line.$text) > $max) continue;
            $line .= self::sentence($text);
            if (self::spokenLength($line) >= $target) break;
        }
        return $line;
    }
}
