<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

final class OsmanthusProductRecipe
{
    public const FALLBACKS = [
        'product_name' => '参考图中的商品',
        'packaging' => '商品的实际包装',
        'selling_points' => '展示可见的商品细节',
    ];

    public static function adapt(array $row, array $values, string $brief, bool $freeBrief, bool $productImage, bool $resolvedFields): array
    {
        $defaults = array_column($row['variables'], 'default', 'key');
        $name = $values['product_name'];
        $newName = $name !== $defaults['product_name'];
        $nameMissing = $freeBrief && !str_contains($brief, $name);
        $newSubject = $productImage || $newName || $nameMissing;
        $detailChanged = $values['packaging'] !== $defaults['packaging'] || $values['selling_points'] !== $defaults['selling_points'];
        if (!$newSubject && !$detailChanged && !$freeBrief) return [$brief, $values];

        if ($newSubject && !$resolvedFields) {
            self::replaceDemoFields($row['brief'], $defaults, $values, $brief);
        }
        $source = $productImage ? '用户说明和商品参考图' : '用户说明';
        $values['botanical'] = "工匠移动一面小反光板，照亮{$source}中有依据的表面细节。只写风味时保留为风味描述，原料和制作过程须有明确依据。";
        $values['candy_color'] = "以{$source}中给出的实物颜色布光，颜色不明时用中性柔光照亮外轮廓。";
        $values['cutting_tool'] = '工匠用小灯引导视线，沿实物外缘移动；根据商品的用途安排动作，保持商品完整。';
        $values['candy_shape'] = "按{$source}展示实际形状与表面质感，只有外包装资料时对准包装轮廓。";
        $values['cross_section'] = $productImage ? "若{$source}已明确展示或描述内部细节，移焦到该细节；否则沿商品或包装表面移焦，保留外观特写。" : '沿商品或包装表面移焦，保留外观特写。';
        // Carry confirmed words into the relevant shot verbatim. Flavor alone supplies no ingredient evidence.
        $facts = [];
        foreach ([$values['selling_points'], $values['packaging'], $brief] as $sourceText) {
            if (!str_contains($brief, $sourceText)) continue;
            foreach (preg_split('/[，,。；;、\n]+/u', $sourceText, -1, PREG_SPLIT_NO_EMPTY) as $fact) {
                $fact = trim(preg_replace('/^(商品卖点|包装细节|商品特点)[：:]\s*/u', '', trim($fact)));
                if (mb_strlen($fact) > 80 || preg_match('/请为.+制作|不可见|看不清|未|无|未知|不确定|不要|没有|勿|不含|不做|避免|可能|猜测|是否/u', $fact)) continue;
                $facts[$fact] = $fact;
            }
        }
        $color = self::fact($facts, '/(?:色|透明|哑光|磨砂|金属光泽)/u');
        $shape = self::fact($facts, '/(?:[形型]状|[形型]软糖|[形型]糖|[形型]$|球状|方块|圆片)/u');
        $interior = self::fact($facts, '/(?:夹心|夹层|内馅|切面)/u');
        $ingredient = self::fact($facts, '/(?:配料[：:]|原料[：:]|内含|加入了)/u');
        if ($ingredient !== '') $values['botanical'] = '师傅把小灯转向与「'.$ingredient.'」对应的细节，保持实物形态。';
        if ($color !== '') $values['candy_color'] = '用中性柔光呈现「'.$color.'」所指部位的色彩与质感。';
        if ($shape !== '') $values['candy_shape'] = '微距沿「'.$shape.'」的实际外轮廓缓缓移动。';
        if (preg_match('/(?:不切|别切|不要切|保持完整|不展示内部|不展示切面|仅拍外盒|只拍包装)/u', $brief)) {
            $values['cross_section'] = '保持商品完整，沿外表面纹理移焦。';
        } elseif ($interior !== '') {
            $values['cross_section'] = '移焦到已说明的「'.$interior.'」，仅展示已有依据的内部细节。';
        }
        // Free-form edits can remove the labelled chips completely. Never reinsert their old facts.
        if ($nameMissing || $values['product_name'] === self::FALLBACKS['product_name']) $values['product_name'] = '收工，刚刚好';
        if ($freeBrief && !str_contains($brief, $values['packaging'])) $values['packaging'] = self::FALLBACKS['packaging'];
        if (str_contains($values['packaging'], '抽屉') && !preg_match('/(?:未打开|勿开|不要打开|不开|仅拍外盒|只拍包装)/u', $brief)) {
            $values['packaging'] .= '，工匠沿抽屉方向缓缓拉开包装';
        }
        return [$brief, $values];
    }

    private static function fact(array $facts, string $pattern): string
    {
        foreach ($facts as $fact) {
            if (preg_match($pattern, $fact)) return $fact;
        }
        return '';
    }

    /** Older clients submit demo values after a reference swap. Replace only their original chip positions. */
    private static function replaceDemoFields(string $template, array $defaults, array &$values, string &$brief): void
    {
        $parts = preg_split('/(\{\{[a-z][a-z0-9_]{0,39}\}\})/', $template, -1, PREG_SPLIT_DELIM_CAPTURE);
        foreach (self::FALLBACKS as $key => $fallback) {
            if ($values[$key] !== $defaults[$key]) continue;
            for ($i = 1; $i < count($parts); $i += 2) {
                if ($parts[$i] !== '{{'.$key.'}}') continue;
                $before = $parts[$i-1];
                $after = $parts[$i+1];
                $brief = str_replace($before.$defaults[$key].$after, $before.$fallback.$after, $brief);
            }
            $values[$key] = $fallback;
        }
    }
}
