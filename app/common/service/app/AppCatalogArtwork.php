<?php

namespace app\common\service\app;

use app\common\service\update\AppPackageUpdateService;
use app\common\service\update\SystemUpdateProtocol;
use app\common\service\update\UpdateLicenseService;
use app\common\service\update\UpdateSourceClient;
use think\cache\driver\File;
use Throwable;

final class AppCatalogArtwork
{
    private const FRESH_FOR = 21600;
    private const KEEP_FOR = 86400;
    private const RETRY_AFTER = 60;

    // Older installations can still have these stock covers in the app or tenant record.
    private const BUNDLED_VIDEO_COVERS = [
        'aigc_sale_video' => [],
        'aigc_depth_replication' => [],
        'aigc_video_replication' => ['resource/image/apps/aigc_short_drama/style-covers/cinematic.webp'],
    ];

    private const BUNDLED_COVER_URLS = [
        'aigc_sale_video' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/28b59cc200d2c1bfba1baa25ecceb7e8cd92dfeeb3f97999628a59f5bc247c5f.webp',
        'aigc_depth_replication' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/17c38bdd3aa3c8abe0612d68c292b8e5a26607a4a60f0f268f2ee8079fae0284.webp',
        'aigc_video_replication' => 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/cdaf052c343406db20b6667953058ad5a5496dd02603e6f3145c483142502af3.webp',
    ];

    private static function stockCovers(): array
    {
        static $covers;
        return $covers ??= require __DIR__ . '/catalog-stock-covers.php';
    }

    public static function factoryCovers(): array
    {
        $defaults = [];
        foreach (self::stockCovers() as $code => $covers) {
            if (isset($covers['factory'])) {
                $defaults[$code] = $covers['factory']['url'];
            }
        }
        return $defaults;
    }

    private static function resolveStockCover(string $code, string $url): string
    {
        foreach (self::stockCovers()[$code] ?? [] as $cover) {
            if ($url === $cover['source']) {
                return $cover['url'];
            }
        }
        return $url;
    }

    public static function bundledCoverUri(string $code, string $configuredUri): string
    {
        if (!isset(self::BUNDLED_VIDEO_COVERS[$code])) {
            return '';
        }
        $uri = 'resource/image/apps/' . $code . '/cover.webp';
        $defaults = ['', $uri, self::BUNDLED_COVER_URLS[$code], 'resource/image/common/menu_generator.png', 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/d/menu_generator.png', ...self::BUNDLED_VIDEO_COVERS[$code]];
        $site = rtrim(request()->domain(), '/') . '/';
        if (str_starts_with($configuredUri, $site)) {
            $configuredUri = substr($configuredUri, strlen($site));
        }
        $configuredUri = ltrim($configuredUri, '/');
        if (preg_match('~^' . preg_quote($uri, '~') . '\?v=[0-9a-f]{12}$~D', $configuredUri)) {
            return $uri;
        }
        return in_array($configuredUri, $defaults, true) ? $uri : '';
    }

    public static function bundledCoverUrl(string $code, string $configuredUri): string
    {
        $uri = self::bundledCoverUri($code, $configuredUri);
        if ($uri === '') {
            return '';
        }
        return self::BUNDLED_COVER_URLS[$code];
    }

    /** Same-app artwork for admin catalogs, even when the cloud cannot be reached. */
    public static function byCode(bool $refresh = true): array
    {
        $live = [];
        try {
            $key = self::cacheKey();
            if ($key !== '') {
                $cache = self::cache();
                $cached = (array)$cache->get($key, []);
                $live = (array)($cached['artwork'] ?? []);
                if ($refresh && (int)($cached['refresh_at'] ?? 0) <= time() && !$cache->get($key . ':retry')) {
                    $lock = fopen(root_path() . 'runtime/app-catalog-artwork.lock', 'c');
                    if ($lock !== false) {
                        try {
                            if (flock($lock, LOCK_EX | LOCK_NB)) {
                                $cached = (array)$cache->get($key, []);
                                $live = (array)($cached['artwork'] ?? []);
                                if ((int)($cached['refresh_at'] ?? 0) <= time() && !$cache->get($key . ':retry')) {
                                    $cache->set($key . ':retry', true, self::RETRY_AFTER);
                                    (new AppPackageUpdateService())->cloudLists([], 3);
                                    $live = (array)($cache->get($key, [])['artwork'] ?? []);
                                }
                            }
                        } finally {
                            fclose($lock);
                        }
                    }
                }
            }
        } catch (Throwable) {
            // The last successfully verified artwork is display-only.
        }
        foreach ($live as $code => $url) {
            if (is_string($url)) {
                $live[$code] = self::resolveStockCover((string)$code, $url);
            }
        }
        return $live + (array)config('app_catalog_artwork', []);
    }

    public static function fromCloud(array $row, string $sourceUrl = ''): string
    {
        $latest = (array)($row['latest_version_info'] ?? []);
        $manifest = (array)($row['manifest'] ?? []);
        $latestManifest = (array)($latest['manifest'] ?? []);
        $source = parse_url($sourceUrl);
        $origin = !empty($source['scheme']) && !empty($source['host'])
            ? $source['scheme'] . '://' . $source['host'] . (isset($source['port']) ? ':' . $source['port'] : '')
            : '';
        foreach ([$row['cover_url'] ?? '', $row['cover'] ?? '', $latest['cover_url'] ?? '',
            $latest['cover'] ?? '', $manifest['cover_url'] ?? '', $manifest['cover'] ?? '',
            $latestManifest['cover_url'] ?? '', $latestManifest['cover'] ?? '',
            $row['icon_url'] ?? '', $row['icon'] ?? '', $latest['icon_url'] ?? '', $latest['icon'] ?? '',
            $manifest['icon'] ?? '', $latestManifest['icon'] ?? ''] as $value) {
            if (!is_string($value)) continue;
            $url = trim($value);
            if ($origin !== '' && preg_match('#^/?(?:uploads|resource|storage)/#', $url)) {
                $url = $origin . '/' . ltrim($url, '/');
            }
            $parts = parse_url($url);
            if (in_array(strtolower($parts['scheme'] ?? ''), ['https', 'http'], true)
                && !empty($parts['host']) && !isset($parts['user']) && !isset($parts['pass'])
                && strtolower(basename(rawurldecode($parts['path'] ?? ''))) !== 'menu_generator.png') {
                return self::resolveStockCover((string)($row['app_code'] ?? $row['code'] ?? ''), $url);
            }
        }
        return '';
    }

    /** Only successful reads of the unfiltered cloud catalog populate the shared display cache. */
    public static function rememberCloudCatalog(string $key, array $artwork): void
    {
        try {
            if ($key !== '' && self::cacheKey() === $key) {
                self::cache()->set($key, ['artwork' => $artwork, 'refresh_at' => time() + self::FRESH_FOR], self::KEEP_FOR);
            }
        } catch (Throwable) {
            // The catalog remains available when the display cache is not writable.
        }
    }

    public static function cacheKey(): string
    {
        $source = UpdateSourceClient::appSource();
        if (empty($source['active_base_url']) || empty($source['active_api_key']) || empty($source['public_key'])) return '';
        $context = (new UpdateLicenseService())->verifiedSiteContext();
        if (empty($context['verified']) || $context['status'] !== 'active') return '';
        return SystemUpdateProtocol::contextKey($context, $source);
    }

    private static function cache(): File
    {
        return new File(app(), ['path' => root_path() . 'runtime/app-catalog-artwork']);
    }
}
