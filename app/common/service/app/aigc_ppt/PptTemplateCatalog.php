<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;
use think\facade\Db;

/** Immutable bundled template content with separately managed catalogue placement. */
final class PptTemplateCatalog
{
    public const VERSION = '2c232599d';
    private const CONFIG_TYPE = 'aigc_ppt_templates';
    private const ASSET_ROUTE = '/api/app.aigc_ppt.template_catalog/asset';
    private const CATEGORIES = [
        'civic'=>'business', 'dynamic'=>'creative', 'editorial'=>'creative', 'executive'=>'business',
        'general'=>'general', 'horizon'=>'general', 'landmark'=>'business', 'modern'=>'creative',
        'momentum'=>'business', 'mosaic'=>'creative', 'nova'=>'creative', 'pulse'=>'business',
        'signal'=>'business', 'standard'=>'general', 'swift'=>'creative', 'verdant'=>'creative',
    ];
    private const MIME_TYPES = [
        'png'=>'image/png', 'jpg'=>'image/jpeg', 'jpeg'=>'image/jpeg', 'svg'=>'image/svg+xml',
        'ttf'=>'font/ttf',
    ];

    public static function lists(bool $admin = false): array
    {
        $settings = self::settings();
        $items = [];
        foreach (self::CATEGORIES as $key => $category) {
            $item = self::summary($key, $settings[$key] ?? []);
            if ($admin || $item['status'] === 1) $items[] = $item;
        }
        usort($items, static fn(array $left, array $right): int => [$left['sort'], $left['key']] <=> [$right['sort'], $right['key']]);
        return $items;
    }

    public static function detail(string $key, bool $admin = false, bool $includeComponents = false): array
    {
        $template = self::template($key);
        $summary = self::summary($key, self::settings($key)[$key] ?? []);
        if (!$admin && $summary['status'] !== 1) throw new InvalidArgumentException('当前模板不可用');
        if ($includeComponents) $summary['merged_components'] = self::components($key);
        return $summary + ['layouts'=>array_map(static fn(array $layout): array => [
            'id'=>(string)$layout['id'],
            'name'=>(string)($layout['name'] ?? $layout['id']),
            'description'=>(string)($layout['description'] ?? ''),
        ], self::layouts($template))];
    }

    private static function components(string $key): array
    {
        return self::rewriteAssets(self::template($key)['merged_components'] ?? [], $key);
    }

    /** Allow only local image assets shipped in this project's selected version. */
    public static function componentAssets(array $selection): array
    {
        $key = $selection['catalog_key'] ?? null;
        if (!is_string($key) || !isset(self::CATEGORIES[$key]) || ($selection['catalog_version'] ?? null) !== self::VERSION) return [];
        $assets = [];
        $components = self::components($key);
        array_walk_recursive($components, static function ($value, $name) use (&$assets): void {
            if ($name === 'data' && is_string($value) && str_starts_with($value, self::ASSET_ROUTE.'?')) $assets[$value] = true;
        });
        return $assets;
    }

    public static function layout(string $key, string $id, bool $admin = false): array
    {
        $template = self::template($key);
        if (!$admin && (self::settings($key)[$key]['status'] ?? 1) !== 1) {
            throw new InvalidArgumentException('当前模板不可用');
        }
        foreach (self::layouts($template) as $layout) {
            if (($layout['id'] ?? null) !== $id) continue;
            $layout = self::rewriteAssets($layout, $key);
            $layout['fonts'] = self::fonts($key, $template['fonts'] ?? []);
            return $layout;
        }
        throw new InvalidArgumentException('未找到模板版式');
    }

    /** Resolve an already selected, immutable version, including historical off-shelf projects. */
    public static function presentationTheme(array $selection): ?array
    {
        $key = $selection['catalog_key'] ?? null;
        if (!is_string($key) || !isset(self::CATEGORIES[$key]) || ($selection['catalog_version'] ?? null) !== self::VERSION) {
            return null;
        }
        $template = self::template($key);
        $theme = $template['theme'] ?? [];
        if (empty($theme['colors'])) return null;
        $result = ['colors'=>$theme['colors']];
        $font = $theme['fonts']['textFont'] ?? [];
        $family = $font['name'] ?? '';
        if ($family !== '') {
            $files = self::fonts($key, [$family=>$font['url'] ?? ''] + ($template['fonts'] ?? []));
            if (isset($files[$family])) $result['fonts'] = ['textFont'=>['name'=>$family,'url'=>$files[$family]]];
        }
        return $result;
    }

    public static function contentContract(string $key, string $layoutId): array
    {
        if (!isset(self::CATEGORIES[$key])) throw new InvalidArgumentException('未找到内置模板');
        static $lastKey = null;
        static $schemas = [];
        if ($lastKey !== $key) {
            $schemas = json_decode((string)file_get_contents(self::root().'/'.$key.'/content-schemas.json'), true, 512, JSON_THROW_ON_ERROR);
            $lastKey = $key;
        }
        return $schemas[$layoutId] ?? throw new InvalidArgumentException('未找到模板版式');
    }

    public static function setup(string $key, array $input): array
    {
        self::template($key);
        $category = $input['category'] ?? '';
        $status = $input['status'] ?? null;
        $sort = filter_var($input['sort'] ?? null, FILTER_VALIDATE_INT);
        if (!is_string($category) || trim($category) === '' || mb_strlen(trim($category)) > 40
            || preg_match('/[\x00-\x1f\x7f]/', $category) || !in_array($status, [0, 1, '0', '1'], true)
            || $sort === false || $sort < 0 || $sort > 9999) {
            throw new InvalidArgumentException('请选择模板状态，填写分类和 0 至 9999 的排序值');
        }
        $settings = ['status'=>(int)$status, 'sort'=>$sort, 'category'=>trim($category)];
        Db::transaction(static function () use ($key, $settings): void {
            // Config rows are key-value entries. Lock the installed app to serialize first writes.
            if (!Db::name('app')->where('code', 'aigc_ppt')->lock(true)->find()) {
                throw new InvalidArgumentException('请先安装 AI PPT 工作室');
            }
            $identity = ['type'=>self::CONFIG_TYPE, 'name'=>$key];
            $existing = Db::name('config')->where($identity)->value('id');
            $values = [
                'value'=>json_encode($settings, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
                'update_time'=>time(),
            ];
            if ($existing === null) {
                Db::name('config')->insert($identity + $values + ['create_time'=>$values['update_time']]);
            } else {
                Db::name('config')->where('id', $existing)->update($values);
            }
        });
        return self::summary($key, $settings);
    }

    /** Only original, immutable assets in the known bundled directories are public. */
    public static function asset(string $key, string $file, string $version): ?array
    {
        if ($version !== self::VERSION || ($key !== 'shared' && !isset(self::CATEGORIES[$key]))) return null;
        $limit = $key === 'shared' ? '~\A(?:fonts/)?[^/\\\\]+\z~uD' : '~\Astatic/[^/\\\\]+\z~uD';
        $mime = self::MIME_TYPES[strtolower(pathinfo($file, PATHINFO_EXTENSION))] ?? null;
        if ($mime === null || str_contains($file, "\0") || !preg_match($limit, $file)) return null;
        $base = realpath(self::root().'/'.$key);
        if ($base === false) return null;
        $path = realpath($base.DIRECTORY_SEPARATOR.$file);
        if ($path === false || !str_starts_with($path, $base.DIRECTORY_SEPARATOR) || !is_file($path)) return null;
        return ['path'=>$path, 'mime'=>$mime];
    }

    private static function root(): string
    {
        return dirname(__DIR__, 4).'/apps/aigc_ppt/resources/presenton/'.self::VERSION;
    }

    private static function template(string $key): array
    {
        if (!isset(self::CATEGORIES[$key])) throw new InvalidArgumentException('未找到内置模板');
        static $lastKey = null;
        static $template = [];
        if ($lastKey !== $key) {
            $template = json_decode((string)file_get_contents(self::root().'/'.$key.'/template.json'), true, 512, JSON_THROW_ON_ERROR);
            $lastKey = $key;
        }
        return $template;
    }

    private static function layouts(array $template): array
    {
        return $template['layouts']['layouts'] ?? $template['layouts'];
    }

    private static function summary(string $key, array $settings): array
    {
        $template = self::template($key);
        $rank = array_search($key, array_keys(self::CATEGORIES), true);
        return [
            'key'=>$key,
            'version'=>self::VERSION,
            'name'=>(string)$template['name'],
            'description'=>(string)($template['description'] ?? ''),
            'category'=>$settings['category'] ?? self::CATEGORIES[$key],
            'status'=>$settings['status'] ?? 1,
            'sort'=>$settings['sort'] ?? (int)$rank * 10,
            'layout_count'=>count(self::layouts($template)),
            'thumbnail'=>self::assetUrl($key, (string)$template['thumbnail']),
        ];
    }

    /** Platform settings also apply to readers in other terminals. */
    private static function settings(?string $key = null): array
    {
        $query = Db::name('config')->where('type', self::CONFIG_TYPE);
        if ($key !== null) $query->where('name', $key);
        $rows = $query->column('value', 'name');
        $settings = [];
        foreach ($rows as $name => $value) {
            $row = json_decode((string)$value, true);
            if (is_array($row)) $settings[$name] = $row;
        }
        return $settings;
    }

    private static function assetUrl(string $key, string $file): string
    {
        return self::ASSET_ROUTE.'?'.http_build_query(['key'=>$key, 'file'=>$file, 'version'=>self::VERSION], '', '&', PHP_QUERY_RFC3986);
    }

    private static function rewriteAssets(mixed $value, string $key): mixed
    {
        if (is_array($value)) return array_map(static fn(mixed $item): mixed => self::rewriteAssets($item, $key), $value);
        if (!is_string($value)) return $value;
        if ($value === 'Proxima Nova Bold') return 'Arimo Bold';
        if (str_starts_with($value, 'static/')) return self::assetUrl($key, $value);
        if ($value === '/static/icons/placeholder.svg' || str_starts_with($value, 'https://presenton-public-eu.s3.eu-central-1.amazonaws.com/')) {
            return self::assetUrl('shared', 'placeholder.svg');
        }
        if ($value === '/static/images/replaceable_template_image.png') return self::assetUrl('shared', 'replaceable_template_image.png');
        return $value;
    }

    private static function fonts(string $key, array $fonts): array
    {
        $shared = [
            'DM Sans'=>'DMSans.ttf', 'Montserrat'=>'Montserrat.ttf', 'Playfair Display'=>'PlayfairDisplay.ttf',
            'Poppins'=>'Poppins.ttf', 'Albert Sans'=>'AlbertSans.ttf',
        ];
        $result = [];
        foreach ($fonts as $family => $url) {
            if ($family === 'Proxima Nova Bold') continue;
            if (is_string($url) && str_starts_with($url, 'static/')) {
                $result[$family] = self::assetUrl($key, $url);
            } elseif (isset($shared[$family])) {
                $result[$family] = self::assetUrl('shared', 'fonts/'.$shared[$family]);
            }
        }
        return $result;
    }
}
