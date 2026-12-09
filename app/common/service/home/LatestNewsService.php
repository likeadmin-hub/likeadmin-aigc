<?php
namespace app\common\service\home;

use app\common\model\TenantConfig;
use app\common\service\FileService;
use RuntimeException;

class LatestNewsService
{
    public static function defaultsById(): array
    {
        static $defaults;
        return $defaults ??= array_column(json_decode(file_get_contents(__DIR__ . '/latest-news-defaults.json'), true), null, 'id');
    }

    public static function lists(int $tenantId, bool $public = false, bool $home = false): array
    {
        if ($tenantId <= 0) { return []; }
        $where = ['tenant_id' => $tenantId, 'type' => 'system_default'];
        $raw = TenantConfig::where($where + ['name' => $home ? 'home_banners' : 'latest_news'])->value('value');
        if ($home) {
            $rows = $raw === null
                ? HomeHighlightsService::initialBanners(TenantConfig::where($where + ['name' => 'latest_news'])->value('value'))
                : json_decode($raw, true);
        } else {
            $rows = $raw === null ? array_values(self::defaultsById()) : json_decode($raw, true);
            $rows = self::curateReferenceNews(is_array($rows) ? $rows : []);
        }
        $rows = is_array($rows) ? $rows : [];
        if ($public) { $rows = array_values(array_filter($rows, fn($row) => !empty($row['enabled']))); }
        foreach ($rows as &$row) {
            $row['media_url'] = FileService::getFileUrlByStorage($row['media_url'], $row['storage_scope'] ?? '', $row['storage_engine'] ?? '', $row['storage_domain'] ?? '', $tenantId);
            $row['poster'] = empty($row['poster']) ? '' : FileService::getFileUrl($row['poster']);
        }
        return $rows;
    }

    public static function save(int $tenantId, array $rows, bool $home = false): void
    {
        if ($tenantId <= 0) { throw new RuntimeException('租户不存在'); }
        if (count($rows) > 100) { throw new RuntimeException('最多配置100条动态'); }
        $clean = [];
        foreach ($rows as $row) {
            $title = trim((string)($row['title'] ?? ''));
            $media = trim((string)($row['media_url'] ?? ''));
            $type = (string)($row['media_type'] ?? 'image');
            $link = $row['link'] ?? [];
            $path = trim((string)($link['path'] ?? ''));
            $kind = (string)($link['kind'] ?? 'none');
            if ($kind === 'none') { $path = ''; }
            if (!$title || mb_strlen($title) > 120) { throw new RuntimeException('标题必填且不能超过120字'); }
            if (!in_array($type, ['image', 'video'], true) || !self::safeMedia($media)) { throw new RuntimeException('请选择有效素材'); }
            if ($kind === 'none') {
                // A news card can be display-only.
            } elseif ($kind === 'external') {
                if (!preg_match('~^https?://~i', $path) || !filter_var($path, FILTER_VALIDATE_URL)) { throw new RuntimeException('外部链接必须为完整的http或https地址'); }
            } elseif ($kind !== 'internal' || !preg_match('~^/(?!/)[^\\\\\x00-\x20]*$~', $path)) {
                throw new RuntimeException('请选择有效的站内页面');
            }
            $extension = strtolower(pathinfo((string)parse_url($media, PHP_URL_PATH), PATHINFO_EXTENSION));
            $extensions = $type === 'video' ? ['mp4', 'webm', 'mov', 'm4v', 'avi', 'mkv', 'flv'] : ['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg', 'avif', 'bmp', 'ico'];
            if ($extension !== '' && !in_array($extension, $extensions, true)) { throw new RuntimeException('素材仅支持所选类型的图片或视频'); }
            $poster = trim((string)($row['poster'] ?? ''));
            if ($poster !== '' && !self::safeMedia($poster)) { throw new RuntimeException('封面地址无效'); }
            $item = [
                'id' => substr((string)($row['id'] ?? bin2hex(random_bytes(8))), 0, 64),
                'title' => $title, 'media_url' => $media, 'media_type' => $type, 'poster' => $poster,
                'enabled' => empty($row['enabled']) ? 0 : 1,
                'link' => ['kind' => $kind, 'path' => $path],
                'storage_scope' => substr((string)($row['storage_scope'] ?? ''), 0, 32),
                'storage_engine' => substr((string)($row['storage_engine'] ?? ''), 0, 32),
                'storage_domain' => substr((string)($row['storage_domain'] ?? ''), 0, 255),
            ];
            $clean[] = $item;
        }
        if ($home) {
            HomeHighlightsService::store($tenantId, 'home_banners', $clean);
            return;
        }
        $where = ['tenant_id' => $tenantId, 'type' => 'system_default', 'name' => 'latest_news'];
        $record = TenantConfig::where($where)->findOrEmpty();
        $value = json_encode(self::curateReferenceNews($clean), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($record->isEmpty()) { TenantConfig::create($where + ['value' => $value]); }
        else { $record->save(['value' => $value]); }
    }

    /** Apply the current selection to legacy samples without replacing tenant content or enabled states. */
    private static function curateReferenceNews(array $rows): array
    {
        $defaults = self::defaultsById();
        $legacy = require __DIR__ . '/latest-news-legacy-media.php';
        $result = [];
        foreach ($rows as $row) {
            $id = (string)($row['id'] ?? '');
            $host = strtolower((string)parse_url($row['media_url'] ?? '', PHP_URL_HOST));
            $isReference = preg_match('/^reference-\d+$/', $id)
                && preg_match('/(^|\.)(imagine\.art|imagine\.animagic\.art)$/', $host);
            if ($isReference) {
                if (!isset($defaults[$id])) { continue; }
                $row['title'] = $defaults[$id]['title'];
            }
            foreach ($legacy[$id] ?? [] as $field => $previousUrl) {
                if (isset($defaults[$id]) && ($row[$field] ?? '') === $previousUrl) {
                    $row[$field] = $defaults[$id][$field];
                }
            }
            $result[] = $row;
        }
        return $result;
    }

    public static function safeMedia(string $url): bool
    {
        return $url !== '' && !preg_match('~[\\\\\x00-\x20]~', $url) && (preg_match('~^https?://~i', $url) ? (bool)filter_var($url, FILTER_VALIDATE_URL) : (bool)preg_match('~^/?(?:uploads|storage|resource)/~', $url));
    }
}
