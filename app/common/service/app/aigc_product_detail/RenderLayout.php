<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use InvalidArgumentException;
use Normalizer;

final class RenderLayout
{
    public const PROFILE = 'detail_1080_v1';
    private const MODULES = ['brand', 'hero', 'details', 'scene', 'specification'];

    public static function normalize(array $layout): array
    {
        self::fields($layout, ['schema_version', 'template', 'output_profile', 'sections'],
            ['aspect_ratio', 'language', 'logos', 'background', 'background_section', 'generated', 'reference_panels']);
        $template = $layout['template'];
        $version = match ($template) {
            DetailPlan::TEMPLATE => 1,
            DetailComposition::TEMPLATE => 2,
            DetailPanelMarket::TEMPLATE => 3,
            default => throw new InvalidArgumentException('不支持的模板'),
        };
        if ($layout['schema_version'] !== $version || $layout['output_profile'] !== self::PROFILE) {
            throw new InvalidArgumentException('不支持的模板或尺寸');
        }
        DetailCreationForm::dimensions($layout['aspect_ratio'] ?? '4:5');
        self::items($layout['sections'], 1, 10, '每套需要 1 至 10 屏');
        $logos = $layout['logos'] ?? [];
        self::items($logos, 0, 5, '品牌 Logo 引用无效');
        foreach ($logos as $name) {
            if (!is_string($name) || !preg_match('/\Alogo-[1-5]\.img\z/D', $name)) {
                throw new InvalidArgumentException('品牌 Logo 引用无效');
            }
        }
        if (count(array_unique($logos)) !== count($logos) || ($layout['background'] ?? 'background.img') !== 'background.img') {
            throw new InvalidArgumentException('背景或 Logo 素材引用无效');
        }
        $keys = [];
        $sections = [];
        foreach ($layout['sections'] as $index => $section) {
            $normalized = self::section($section, $version, $index);
            $key = $normalized['key'];
            if (isset($keys[$key])) {
                throw new InvalidArgumentException('分屏标识重复');
            }
            $keys[$key] = $normalized;
            $sections[] = $normalized;
        }
        $layout['sections'] = $sections;
        if ($version > 1 && (isset($layout['background']) || isset($layout['background_section']))) {
            $target = $layout['background_section'] ?? '';
            if (!isset($layout['background'], $keys[$target])
                || !in_array('scene', array_column($keys[$target]['blocks'], 'module'), true)) {
                throw new InvalidArgumentException('场景背景必须绑定到场景分屏');
            }
        } elseif ($version === 1 && isset($layout['background_section'])) {
            throw new InvalidArgumentException('背景归属与模板不匹配');
        }
        if ($version === 3) {
            $generated = $layout['generated'] ?? null;
            $references = $layout['reference_panels'] ?? [];
            self::items($references, 0, 10, '参考分屏集合无效');
            if (!is_array($generated) || count($generated) !== count($keys) || isset($layout['background'])) {
                throw new InvalidArgumentException('必须为每一屏提供一张独立生图结果');
            }
            foreach (array_keys($keys) as $key) {
                if (($generated[$key] ?? '') !== "generated-$key.img") {
                    throw new InvalidArgumentException('分屏生图素材引用无效');
                }
            }
            foreach ($references as $reference) {
                if (!is_string($reference) || !isset($keys[$reference])) {
                    throw new InvalidArgumentException('参考分屏标识无效');
                }
            }
        } elseif (isset($layout['generated']) || isset($layout['reference_panels'])) {
            throw new InvalidArgumentException('生图结果与模板不匹配');
        }
        return $layout;
    }

    private static function section(mixed $input, int $version, int $index): array
    {
        $optional = $version > 1 ? ['photo', 'composition', 'blocks'] : ['photo', 'rows'];
        if ($version === 3) {
            $optional = [...$optional, 'direction', 'style'];
        }
        self::fields($input, ['key', 'kind', 'label', 'title', 'body'], $optional);
        $key = $input['key'];
        $kind = $input['kind'];
        if (!is_string($key) || !preg_match('/\A[a-z][a-z0-9_-]{0,31}\z/D', $key)
            || !in_array($kind, $version > 1 ? ['photo'] : ['photo', 'cards', 'table'], true)) {
            throw new InvalidArgumentException('分屏标识或版式无效');
        }
        $section = ['key' => $key, 'kind' => $kind];
        foreach (['label' => 28, 'title' => 100, 'body' => $version > 1 ? 2100 : 180] as $field => $limit) {
            $section[$field] = self::text($input[$field], $limit, "$key $field");
        }
        if ($kind === 'photo') {
            self::fields($input['photo'] ?? null, ['file'], ['crop']);
            $file = $input['photo']['file'];
            $crop = $input['photo']['crop'] ?? [0, 0, 1000, 1000];
            $valid = is_array($crop) && array_is_list($crop) && count($crop) === 4
                && count(array_filter($crop, 'is_int')) === 4
                && min($crop) >= 0 && max($crop) <= 1000 && $crop[0] < $crop[2] && $crop[1] < $crop[3];
            if (!$valid || !is_string($file) || !preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,95}\z/D', $file)
                || array_key_exists('rows', $input)) {
                throw new InvalidArgumentException("$key 的素材或裁切区域无效");
            }
            $section['photo'] = ['file' => $file, 'crop' => $crop];
        } else {
            $rows = $input['rows'] ?? null;
            self::items($rows, 1, $kind === 'cards' ? 2 : 4, "$key 的文案条目数量无效");
            if (array_key_exists('photo', $input)) {
                throw new InvalidArgumentException("$key 的素材与版式不一致");
            }
            foreach ($rows as $row) {
                self::fields($row, ['label', 'value']);
                $section['rows'][] = ['label' => self::text($row['label'], 24), 'value' => self::text($row['value'], 72)];
            }
        }
        if ($version > 1) {
            $blocks = $input['blocks'] ?? null;
            self::items($blocks, 1, count(self::MODULES), "$key 的内容模块无效");
            $modules = [];
            foreach ($blocks as $block) {
                self::fields($block, ['module', 'label', 'copy']);
                $module = $block['module'];
                if (!in_array($module, self::MODULES, true) || isset($modules[$module])) {
                    throw new InvalidArgumentException("$key 的内容模块无效或重复");
                }
                $modules[$module] = true;
                self::items($block['copy'], 0, 4, "$key 的模块文案无效");
                $section['blocks'][] = [
                    'module' => $module, 'label' => self::text($block['label'], 28),
                    'copy' => array_map(static fn($line) => self::text($line, 1000), $block['copy']),
                ];
            }
            $section['composition'] = $input['composition'] ?? '';
            if ($section['composition'] !== ($index === 0 ? 'cover' : $blocks[0]['module'])) {
                throw new InvalidArgumentException("$key 的构图无效");
            }
        }
        return $section;
    }

    public static function fields(mixed $value, array $required, array $optional = []): void
    {
        if (!is_array($value) || array_diff($required, array_keys($value))
            || array_diff(array_keys($value), [...$required, ...$optional])) {
            throw new InvalidArgumentException('布局字段不完整或含有未支持的字段');
        }
    }

    private static function items(mixed $value, int $min, int $max, string $error): void
    {
        if (!is_array($value) || !array_is_list($value) || count($value) < $min || count($value) > $max) {
            throw new InvalidArgumentException($error);
        }
    }

    public static function text(mixed $value, int $limit, string $field = '文字'): string
    {
        if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || trim($value) === ''
            || mb_strlen($value, 'UTF-8') > $limit || preg_match('/\p{C}/u', str_replace("\n", '', $value))) {
            throw new InvalidArgumentException("$field 包含无效文字或超出长度");
        }
        $text = trim($value);
        return class_exists(Normalizer::class) ? (Normalizer::normalize($text) ?: $text) : $text;
    }
}
