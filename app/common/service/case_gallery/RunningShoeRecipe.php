<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class RunningShoeRecipe
{
    public const ID = 'running-shoe-unboxing';
    public const PRODUCT_FIELDS = [
        'product_kind'=>'只凭商品主图判断主体是否为鞋。跑鞋和休闲鞋等鞋款都填 shoe，能看清为其他商品填 other，看不清填 unclear。',
        'spoken_name'=>'从主图读取简短品名，品牌或型号不清时采用可确认的鞋款类别。',
        'product_details'=>'用一句适合口播的中文短句描述主图可见的颜色、结构或纹理。只描述看得见的特征。',
    ];

    /** Inline the eight retired slots in saved tenant copies, including their locally edited text. */
    public static function inlineLegacyShots(array $row, array $latest): array
    {
        $keys = ['opening_action','inspection_action','trial_action','closing_action','hook_line','feature_line','trial_line','closing_line'];
        if (!array_intersect($keys, array_column($row['variables'], 'key'))) return $row;
        $slots = [];
        $keep = [];
        $originalStory = $row['story'];
        $firstEdition = hash('sha256', $originalStory) === '01554c731e8de4d693582057a6211c1414cbde6dd03ee28920be82555b91eb89';
        $newText = [
            '掀开鞋盒，露出盒内的跑鞋。'=>'掀开素色鞋盒，露出盒内的鞋。',
            '用手指轻按鞋面展示网眼，再分别握住鞋头和鞋跟，轻轻向内弯折后松手，拍下鞋底形态变化。'=>'手指轻按鞋面，近拍表面纹理，再分别握住鞋头和鞋跟，轻轻向内弯折后松手，拍下鞋底形态变化。',
            '定格穿着跑鞋的脚部正面特写。'=>'定格上脚后的鞋头正面。',
            '我们女孩子也能拥有高颜值的跑鞋啦！'=>'来，开盒看看今天这双{{spoken_name}}。',
            '来，开盒看看今天这双跑鞋。'=>'来，开盒看看今天这双{{spoken_name}}。',
            '粉蓝渐变配色，鞋面有细密的网眼纹理。'=>'{{approved_feature}}。再轻轻弯一下鞋头。',
            '先看鞋侧的粉蓝渐变，鞋面上是细密的网眼。再轻轻弯一下鞋头，看看鞋底的变化。'=>'{{approved_feature}}。再轻轻弯一下鞋头。',
            '穿上这双跑鞋，走两步，再到跑道上跑一段。'=>'先踮一下脚，再走几步，跟我沿跑道小跑一段。',
            '这双配色很亮眼，喜欢的赶紧入手！'=>'最后看看上脚的正面，这双你会怎么搭？',
        ];
        $defined = array_column($row['variables'], 'default', 'key');
        foreach ($row['variables'] as $var) {
            if ($var['key'] === 'product_details' && $var['label'] === '商品外观') $var['label'] = '可见商品外观';
            $slot = '{{'.$var['key'].'}}';
            if (!in_array($var['key'], $keys, true) || !str_contains($originalStory, $slot) || str_contains($row['brief'], $slot)) {
                $keep[] = $var;
                continue;
            }
            $text = $newText[$var['default']] ?? $var['default'];
            $slots[$slot] = ((str_contains($text, '{{approved_feature}}') && !isset($defined['approved_feature']))
                || (str_contains($text, '{{spoken_name}}') && !isset($defined['spoken_name']))) ? $var['default'] : $text;
        }
        if (!$slots) return $row;
        if ($firstEdition) {
            $row['story'] = strstr($latest['story'], '【0', true).strstr($originalStory, '【0');
        }
        $row['story'] = strtr($row['story'], $slots);
        $row['variables'] = $keep;
        $row['version'] += $firstEdition ? 2 : 1;
        return $row;
    }

    public static function prepare(array $row, array $parts, array $values, array $facts, bool $productChanged, bool $submit): array
    {
        if ($submit && $productChanged) {
            $kind = $facts['product_kind'] ?? '';
            if (in_array($kind, ['other','backpack','display'], true)) throw new InvalidArgumentException('跑鞋开箱测评仅适用于鞋类，请更换鞋类商品主图');
            if (!in_array($kind, ['shoe','running_shoe','casual_shoe'], true)) throw new InvalidArgumentException('未能看清鞋款，请更换清晰的鞋类商品主图');
        }
        if (($facts['detail_match'] ?? '') === 'different') throw new InvalidArgumentException('商品细节图与主图不一致，请重新选择');
        $defaults = array_column($row['variables'], 'default', 'key');
        $name = trim($values['spoken_name'] ?? '');
        if ($name === '' || $name === '待识别商品名称') {
            $name = $productChanged ? ($facts['spoken_name'] ?? '') : ($defaults['spoken_name'] ?? '');
        }
        $appearance = $productChanged ? ($facts['product_details'] ?? '') : ($defaults['product_details'] ?? '');
        if ($submit && ($name === '' || $appearance === '')) throw new InvalidArgumentException('请提供清晰的鞋类主图并填写商品名称');
        $values['spoken_name'] = $name ?: '鞋款';
        $feature = trim($values['approved_feature'] ?? '');
        $values['approved_feature'] = $feature === '不添加' ? '' : $feature;
        foreach ($row['variables'] as &$var) {
            if ($var['key'] === 'product_details') $var['default'] = self::phrase($appearance) ?: '本次参考鞋款';
            if ($var['key'] === 'approved_feature') $var['default'] = $values['approved_feature'];
        }
        unset($var);
        $row['detail_view'] = ($facts['detail_match'] ?? '') === 'compatible' ? self::phrase($facts['detail_view'] ?? '') : '';
        [$brief] = CaseRemixTemplates::resolveBrief($row, $parts, $values, [], false);
        if ($values['approved_feature'] === '') $brief = str_replace(["\n本次确认的卖点：。","\n本次确认的卖点：不添加。"], '', $brief);
        return [$row, trim($brief), $values];
    }

    public static function renderStory(array $row, array $values): string
    {
        $slots = [];
        foreach ($values as $key=>$value) $slots['{{'.$key.'}}'] = $value;
        $scenes = preg_split('/(?=【)/u', trim($row['story']));
        foreach ($scenes as &$scene) {
            // Scope the speech budget to a timed line containing the selling-point slot.
            if (preg_match('/^(【(\d+)\s*[–—-]\s*(\d+)秒[^】]*】.*?)口播：“([^”]*\{\{approved_feature\}\}[^”]*)”(.*)$/usD', $scene, $shot)
                && $shot[3] > $shot[2]) {
                $action = strtr($shot[1], $slots);
                $detail = $row['detail_view'] ?? '';
                if ($detail !== '') $action .= '近景对焦这一处细节。'.$detail.'。';
                $fixed = strtr($shot[4], ['{{approved_feature}}'=>''] + $slots);
                $line = self::detailNarration($values['approved_feature'] ?? '', $detail, $values['product_details'] ?? '',
                    (int)$shot[3] - (int)$shot[2], self::spokenLength($fixed));
                $script = $line === '' ? preg_replace('/\{\{approved_feature\}\}[。，、]?/u', '', $shot[4]) : $shot[4];
                $scene = $action.'口播：“'.strtr($script, ['{{approved_feature}}'=>$line] + $slots).'”'.strtr($shot[5], $slots);
            } else {
                $opening = '来，开盒看看今天这双{{spoken_name}}。';
                if (str_contains($scene, $opening) && self::spokenLength(strtr($opening, $slots)) > 12) {
                    $short = self::spokenLength($values['spoken_name']) <= 7 ? '开盒看看这双{{spoken_name}}。' : '来，开盒看看今天这双鞋。';
                    $scene = str_replace($opening, $short, $scene);
                }
                $scene = strtr($scene, $slots);
            }
        }
        return implode('', $scenes);
    }

    private static function phrase(string $text): string
    {
        return preg_replace('/[。！？；.!?]+$/u', '', trim($text));
    }

    private static function spokenLength(string $text): int
    {
        return preg_match_all('/[\p{L}\p{N}]/u', preg_replace('/[a-z]+/i', '音音音', $text));
    }

    private static function detailNarration(string $feature, string $detail, string $appearance, int $seconds, int $fixedLength): string
    {
        $target = (int)ceil($seconds * 3.5) - $fixedLength;
        $max = (int)ceil($seconds * 4.4) - $fixedLength;
        $sellingPoints = self::spokenLength($feature) > $max ? preg_split('/(?<=[。！？])\s*/u', $feature) : [$feature];
        if (self::spokenLength($feature.$detail) > $max && preg_match('/^(.+?)[，,]且(.+)$/u', $detail, $views)) {
            $detail = $views[2];
        }
        $sentences = array_merge($sellingPoints, [$detail, $appearance, '把鞋侧慢慢转过来。', '我把这个角度再靠近一点。', '这里看得更清楚。', '看这里。']);
        $line = '';
        foreach ($sentences as $sentence) {
            $text = self::phrase($sentence);
            if ($text === '' || str_contains($line, $text) || self::spokenLength($line.$text) > $max) continue;
            $line .= $text.'。';
            if (self::spokenLength($line) >= $target) break;
        }
        return self::phrase($line);
    }
}
