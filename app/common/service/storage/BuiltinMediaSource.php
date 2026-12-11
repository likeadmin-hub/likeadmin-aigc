<?php
declare(strict_types=1);

namespace app\common\service\storage;

use app\common\service\FileService;
use RuntimeException;

/** Read factory media from the public files installed with the site or media archive. */
final class BuiltinMediaSource
{
    public static function relative(array $asset): ?string
    {
        $host = (string)parse_url($asset['origin'] ?? BuiltinMediaCatalog::ORIGIN, PHP_URL_HOST);
        $key = (string)($asset['key'] ?? '');
        if ($host === '' || !preg_match('/^[a-z0-9.-]+$/iD', $host)
            || !preg_match('~^[a-zA-Z0-9_./+-]+$~D', $key)
            || preg_match('~(?:^|/)(?:\.|\.\.)(?:/|$)|//~', $key)) {
            return null;
        }
        $relative = 'uploads/aigc-builtin/'.$host.'/'.preg_replace('~^uploads/~', '', $key);
        if (self::path($relative) !== null) return $relative;

        $original = $asset['file'] ?? '';
        if (str_starts_with($original, 'public/') && self::path(substr($original, 7)) !== null) {
            return substr($original, 7);
        }
        return null;
    }

    public static function url(array $asset): ?string
    {
        $path = self::relative($asset);
        return $path === null ? null : FileService::format(request()->domain(), $path);
    }

    public static function file(array $asset): array
    {
        $path = self::requirePath($asset);
        return [$path, hash_file('sha256', $path)];
    }

    public static function read(array $asset, int $maxBytes): string
    {
        if ($maxBytes <= 0 || $maxBytes > 268435456) {
            throw new RuntimeException('内置素材读取上限无效');
        }
        $path = self::requirePath($asset);
        if (filesize($path) > $maxBytes) throw new StorageReadLimitExceeded();
        $bytes = file_get_contents($path, false, null, 0, $maxBytes + 1);
        if (!is_string($bytes) || $bytes === '') throw new RuntimeException('读取站点内置素材失败');
        if (strlen($bytes) > $maxBytes) throw new StorageReadLimitExceeded();
        return $bytes;
    }

    private static function requirePath(array $asset): string
    {
        $relative = self::relative($asset);
        $path = $relative === null ? null : self::path($relative);
        if ($path === null) throw new BuiltinSourceMissing('站点尚未安装该内置素材');
        return $path;
    }

    private static function path(string $relative): ?string
    {
        $root = realpath(public_path());
        $path = realpath(public_path().$relative);
        return $root && $path && str_starts_with($path, $root.DIRECTORY_SEPARATOR) && is_file($path)
            ? $path : null;
    }
}
