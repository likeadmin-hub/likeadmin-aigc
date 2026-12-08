<?php

namespace app\common\service\home;

use app\common\service\case_gallery\CaseGalleryService;
use app\common\service\case_gallery\CaseRemixTemplates;
use think\facade\Cache;
use think\Response;

final class HomeCoverThumbnail
{
    public static function source(array $row, string $collection): string
    {
        return match ($collection) {
            'news' => ($row['poster'] ?? '') ?: (($row['media_type'] ?? '') === 'image' ? ($row['media_url'] ?? '') : ''),
            'remix' => ($row['preview_poster_url'] ?? '') ?: (($row['preview_kind'] ?? '') === 'image' ? ($row['preview_url'] ?? '') : '') ?: (array_values(array_filter($row['default_references'] ?? [], static fn(array $asset): bool => $asset['type'] === 'image'))[0]['url'] ?? '') ?: ($row['reference_url'] ?? ''),
            default => ($row['cover_url'] ?? '') ?: (($row['media_type'] ?? '') === 'image' ? ($row['media_url'] ?? '') : ''),
        };
    }

    public static function url(array $row, string $collection, int $tenant): string
    {
        $url = self::source($row, $collection);
        if ($url === '' || $tenant <= 0) return '';
        $width = $collection === 'news' ? 800 : 640;
        // Public COS image operations preserve the original. Signed URLs must remain intact.
        if (preg_match('~^https://[a-z0-9-]+\.cos\.[a-z0-9-]+\.myqcloud\.com/[^?#]+\.(?:jpe?g|png|webp)$~iD', $url)) {
            return $url . '?imageMogr2/thumbnail/' . $width . 'x%3E/format/webp/quality/80';
        }
        return '/api/case_gallery.case/thumbnail?' . http_build_query([
            'tenant_id' => $tenant, 'collection' => $collection, 'id' => $row['id'], 'v' => self::version($url),
        ]);
    }

    private static function version(string $url): string
    {
        return substr(hash('sha256', $url), 0, 24);
    }

    public static function response(int $tenant, string $collection, string $id, string $version): Response
    {
        $missing = response('', 404)->header(['Cache-Control' => 'no-store']);
        if ($tenant <= 0 || $id === '' || strlen($id) > 120 || !preg_match('/^[a-f0-9]{24}$/D', $version)) return $missing;
        try {
            $row = match ($collection) {
                'news' => array_column(LatestNewsService::lists($tenant, true), null, 'id')[$id] ?? [],
                'remix' => array_column(CaseRemixTemplates::rows($tenant, true), null, 'id')[$id] ?? [],
                'case' => ctype_digit($id) ? CaseGalleryService::detail($tenant, (int)$id) : [],
                default => [],
            };
            if (!$row || ($collection === 'case' && (int)($row['status'] ?? 0) !== 1)) return $missing;
            $url = self::source($row, $collection);
            if ($url === '' || self::version($url) !== $version) return $missing;
            $width = $collection === 'news' ? 800 : 640;
            $key = "home_cover_webp_v1:$tenant:$width:$version";
            $bytes = Cache::get($key);
            if (!is_string($bytes)) {
                $uri = $collection === 'case' ? (($row['cover_path'] ?? '') ?: ($row['media_path'] ?? '')) : $url;
                if ($uri === $url && parse_url($uri, PHP_URL_HOST) === request()->host(true)) {
                    $uri = (string)parse_url($uri, PHP_URL_PATH);
                }
                $bytes = self::resize(PublicCoverImage::read($uri, $url), $width);
                if ($bytes === '') return $missing;
                Cache::set($key, $bytes, 86400);
            }
            return response($bytes)->contentType('image/webp')->header(['Cache-Control' => 'private, max-age=86400', 'X-Content-Type-Options' => 'nosniff']);
        } catch (\Throwable $e) {
            return $missing;
        }
    }

    private static function resize(string $bytes, int $width): string
    {
        $size = $bytes !== '' ? @getimagesizefromstring($bytes) : false;
        if (!$size || $size[0] * $size[1] > 20000000 || !function_exists('imagewebp')
            || !in_array($size['mime'], ['image/jpeg', 'image/png', 'image/webp', 'image/gif'], true)) return '';
        $source = @imagecreatefromstring($bytes);
        if (!$source) return '';
        $scale = min(1, $width / $size[0], 1600 / $size[1]);
        $w = max(1, (int)round($size[0] * $scale));
        $h = max(1, (int)round($size[1] * $scale));
        $image = imagecreatetruecolor($w, $h);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagecopyresampled($image, $source, 0, 0, 0, 0, $w, $h, $size[0], $size[1]);
        ob_start();
        try {
            return imagewebp($image, null, 80) ? (string)ob_get_contents() : '';
        } finally {
            ob_end_clean();
            imagedestroy($source);
            imagedestroy($image);
        }
    }
}
