<?php

namespace app\common\service\case_gallery;

use app\common\service\FileService;
use think\facade\Cache;
use app\common\service\home\PublicCoverImage;

/** Read-only, tenant-scoped palette for public gallery cards. Never accepts a client URL. */
class CasePaletteService
{
    public static function color(int $tenantId, int $id): string
    {
        if ($tenantId <= 0 || $id <= 0) return '';
        try {
            $case = CaseGalleryService::detail($tenantId, $id);
            if ((int)($case['status'] ?? 0) !== 1) return '';
            $uri = (string)($case['cover_path'] ?? '');
            if ($uri === '' && ($case['media_type'] ?? '') === 'image') $uri = (string)($case['media_path'] ?? '');
            if ($uri === '' || preg_match('~uploads/app_case/[^/]+/default/~', $uri)) return '';
            $url = FileService::getFileUrl($uri);
            $key = 'case_palette_v1:' . $tenantId . ':' . $id . ':' . sha1($url . ':' . ($case['update_time'] ?? ''));
            $cached = Cache::get($key);
            if (is_string($cached)) return $cached;
            $bytes = PublicCoverImage::read($uri, $url);
            $color = $bytes === '' ? '' : self::sample($bytes);
            Cache::set($key, $color, $color === '' ? 300 : 86400);
            return $color;
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** Match card-util's final min(10% of height, 5px), every 50th pixel. */
    public static function sample(string $bytes): string
    {
        if (strlen($bytes) > PublicCoverImage::MAX_BYTES || !function_exists('imagecreatefromstring')) return '';
        $size = @getimagesizefromstring($bytes);
        if (!$size || $size[0] * $size[1] > 20000000 || !in_array($size['mime'] ?? '', ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) return '';
        $image = @imagecreatefromstring($bytes);
        if (!$image) return '';
        $width = imagesx($image);
        $height = imagesy($image);
        $strip = max(1, min(5, (int)floor($height * .1)));
        $rgb = [0, 0, 0];
        $weight = 0;
        for ($i = 0; $i < $width * $strip; $i += 50) {
            $pixel = imagecolorsforindex($image, imagecolorat($image, $i % $width, $height - $strip + intdiv($i, $width)));
            $alpha = 1 - $pixel['alpha'] / 127;
            foreach (['red', 'green', 'blue'] as $index => $channel) $rgb[$index] += $pixel[$channel] * $alpha;
            $weight += $alpha;
        }
        imagedestroy($image);
        if (!$weight) return '';
        return 'rgb(' . implode(', ', array_map(static fn($n) => (int)round($n / $weight), $rgb)) . ')';
    }
}
