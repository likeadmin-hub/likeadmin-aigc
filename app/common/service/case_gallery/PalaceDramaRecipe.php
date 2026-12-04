<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class PalaceDramaRecipe
{
    public const ID = 'palace-drama-product-ad';

    private const CUTS = [
        15 => [0, 2.5, 4.5, 7.5, 9, 12, 15],
        25 => [0, 4, 7, 12, 15, 22, 25],
        30 => [0, 5, 8, 15, 19, 27, 30],
    ];
    private const DISPLAY_ACTION = 'B将实物轻转半圈展示侧面，再转回正面。';

    public static function durations(array $row): array
    {
        // A tenant can author its own cut in the editor.
        foreach (self::markers(25) as $marker) {
            if (!str_contains($row['story'], $marker)) return [(int)$row['duration']];
        }
        return array_keys(self::CUTS);
    }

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
        $story = $row['story'];
        if (self::durations($row) === array_keys(self::CUTS)) {
            if (!isset(self::CUTS[$duration])) throw new InvalidArgumentException('请选择分镜支持的时长');
            $story = strtr($story, array_combine(self::markers(25), self::markers($duration)));
            if ($duration === 30) {
                $story = str_replace('最迟8秒前', '镜3开始时', $story);
            }
            if (!$replacement && $duration !== 15) {
                $story = str_replace(self::DISPLAY_ACTION, 'B从盒顶抽出一张面纸，展开给A看，盒身正面朝向镜头。', $story);
            } elseif ($duration === 15) {
                $story = str_replace(self::DISPLAY_ACTION, '', $story);
            }
        }
        foreach (['approved_feature_one', 'approved_feature_two'] as $key) {
            $feature = trim((string)($values[$key] ?? ''));
            if ($feature === '' || in_array($feature, ['不添加', '待确认', '无'], true)) {
                $values[$key] = '';
                $slot = '{{'.$key.'}}';
                $story = str_replace(['B用同一声线接着说「'.$slot.'。」', 'B用同一声线画外说「'.$slot.'」。', '，'.$slot, '「'.$slot.'」', $slot], '', $story);
            }
        }
        if ($duration === 15) {
            $story = str_replace('B用同一声线接着说「{{approved_feature_two}}。」', '', $story);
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

    private static function markers(int $duration): array
    {
        $points = self::CUTS[$duration];
        $markers = [];
        for ($i = 0; $i < count($points) - 1; $i++) {
            $markers[] = '镜'.($i + 1).'（'.$points[$i].'–'.$points[$i + 1].'秒）';
        }
        return $markers;
    }
}
