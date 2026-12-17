<?php
namespace app\common\service\home;

use app\common\model\TenantConfig;
use app\common\service\app\AppRegistryService;
use app\common\service\app\TenantToolCatalogue;
use app\common\service\FileService;
use RuntimeException;
use think\facade\Db;

final class HomeHighlightsService
{
    private const DEFAULT_ORDER = [
        'aigc_image', 'aigc_video', 'aigc_product_image', 'aigc_music', 'aigc_short_drama', 'aigc_canvas',
        'aigc_local_redraw', 'smart_clip', 'aigc_pic_lipsync', 'aigc_photo_restore', 'aigc_fitting', 'aigc_background_removal',
    ];

    public static function store(int $tenantId, string $section, array $rows): void
    {
        $value = json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        if (strlen($value) > 65000) { throw new RuntimeException('配置过长，请减少条目或缩短文案'); }
        Db::transaction(function () use ($tenantId, $section, $value) {
            if (!Db::name('tenant')->where('id', $tenantId)->lock(true)->find()) {
                throw new RuntimeException('租户不存在');
            }
            $where = ['tenant_id' => $tenantId, 'type' => 'system_default', 'name' => $section];
            $record = TenantConfig::where($where)->findOrEmpty();
            if ($record->isEmpty()) { TenantConfig::create($where + ['value' => $value]); }
            else { $record->save(['value' => $value]); }
        });
    }

    public static function initialBanners(?string $legacy): array
    {
        if ($legacy !== null) {
            $old = json_decode($legacy, true) ?: [];
            if (!$old) { return []; }
            // Only inherit tenant content. Historical showcase media stay in the original feed.
            $owned = array_values(array_filter($old, static function ($row) {
                $stock = LatestNewsService::defaultsById()[$row['id'] ?? ''] ?? null;
                if ($stock && (($row['media_url'] ?? '') === $stock['media_url'] || ($row['poster'] ?? '') === $stock['poster'])) {
                    return false;
                }
                foreach ([$row['media_url'] ?? '', $row['poster'] ?? '', $row['link']['path'] ?? ''] as $url) {
                    $host = (string)parse_url($url, PHP_URL_HOST);
                    if (preg_match('/(^|\.)(imagine\.art|imagine\.animagic\.art)$/i', $host)) { return false; }
                }
                return !empty($row['media_url']);
            }));
            if ($owned) { return $owned; }
        }
        return [
            ['id' => 'home-product-video', 'title' => '商品视频',
                'media_url' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/37c54f7106344d8c22bf39e3b43763a218d109419993904726e96bc6aa3488d6.webp', 'media_type' => 'image',
                'poster' => '', 'enabled' => 1, 'link' => ['kind' => 'internal', 'path' => '/ai/tools/aigc_product_video']],
            ['id' => 'home-short-drama', 'title' => '短剧创作',
                'media_url' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/53210465aa48b8d92df7ed640ac936973f70a7993af704cf1861cf820e6b55b1.webp', 'media_type' => 'image',
                'poster' => '', 'enabled' => 1, 'link' => ['kind' => 'internal', 'path' => '/ai/short-drama']],
        ];
    }

    private static function catalogue(int $tenantId): array
    {
        $options = [];
        foreach (AppRegistryService::frontendEntries($tenantId, 'pc') as $entry) {
            $code = $entry['app_code'];
            if (!TenantToolCatalogue::isStandalone($code)) continue;
            $path = $entry['path'] ?? '';
            if ($code === 'system_default' || !preg_match('~^/(?:app|ai)/[^\\\\\s]+$~', $path)) { continue; }
            if (!isset($options[$code]) || $entry['entry_key'] === $code) {
                $options[$code] = ['app_code' => $code, 'name' => $entry['name'], 'path' => $path];
            }
        }
        return $options;
    }

    private static function savedTools(int $tenantId): ?array
    {
        $value = TenantConfig::where(['tenant_id' => $tenantId, 'type' => 'system_default', 'name' => 'home_tools'])->value('value');
        return $value === null ? null : (json_decode($value, true) ?: []);
    }

    public static function tools(int $tenantId, bool $public = false): array
    {
        $options = $tenantId > 0 ? self::catalogue($tenantId) : [];
        $rows = $tenantId > 0 ? self::savedTools($tenantId) : [];
        if ($rows === null) {
            $codes = array_intersect(self::DEFAULT_ORDER, array_keys($options));
            $codes = array_slice(array_unique(array_merge($codes, array_keys($options))), 0, 12);
            $rows = array_map(fn($code) => ['app_code' => $code, 'enabled' => 1], $codes);
        }
        $items = [];
        foreach ($rows as $row) {
            if (!TenantToolCatalogue::isStandalone((string)($row['app_code'] ?? ''))) continue;
            $option = $options[$row['app_code']] ?? [];
            if ($public && (!$option || empty($row['enabled']))) { continue; }
            if (!empty($row['cover'])) { $row['cover'] = FileService::getFileUrlByStorage($row['cover'], '', '', '', $tenantId); }
            $items[] = $row + $option;
        }
        return $public ? $items : ['items' => $items, 'options' => array_values($options)];
    }

    public static function saveTools(int $tenantId, array $rows): void
    {
        $allowed = self::catalogue($tenantId) + array_flip(array_column(self::savedTools($tenantId) ?? [], 'app_code'));
        $clean = [];
        foreach ($rows as $row) {
            $code = $row['app_code'] ?? '';
            if (!is_string($code) || !TenantToolCatalogue::isStandalone($code) || !isset($allowed[$code]) || isset($clean[$code])) {
                throw new RuntimeException('请选择可用的工具，同一工具只能添加一次');
            }
            $title = trim((string)($row['title'] ?? ''));
            $description = trim((string)($row['description'] ?? ''));
            $cover = trim((string)($row['cover'] ?? ''));
            if (mb_strlen($title) > 120 || mb_strlen($description) > 200) { throw new RuntimeException('工具文案过长'); }
            if ($cover !== '' && !LatestNewsService::safeMedia($cover)) { throw new RuntimeException('请选择有效的工具封面'); }
            $clean[$code] = ['app_code' => $code, 'enabled' => empty($row['enabled']) ? 0 : 1,
                'title' => $title, 'description' => $description, 'cover' => $cover];
        }
        self::store($tenantId, 'home_tools', array_values($clean));
    }
}
