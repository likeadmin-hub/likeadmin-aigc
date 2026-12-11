<?php
declare(strict_types=1);

namespace app\common\service\storage;

use app\common\service\FileService;
use RuntimeException;
use think\facade\Cache;

/** Publish bundled original artwork using the same storage as the generating tenant. */
final class BuiltinReferenceImage
{
    public static function providerUrl(int $tenant, string $uri, string $directory, string $cachePrefix, string $failure): string
    {
        if ($stock = BuiltinMediaCatalog::identify($uri)) {
            return BuiltinMediaSource::url($stock) ?? throw new RuntimeException('站点尚未安装该内置素材');
        }
        $storage = StorageConfigService::tenantBucket($tenant);
        if (!$storage) throw new RuntimeException('请先配置租户对象存储');
        $engine = $storage['default'];

        $path = public_path().$uri;
        $checksum = hash_file('sha256', $path);
        $name = $checksum.'.'.pathinfo($uri, PATHINFO_EXTENSION);
        $cacheKey = $cachePrefix.hash('sha256', serialize([$tenant, $checksum, $storage]));
        if (!Cache::get($cacheKey)) {
            $driver = new Driver($storage);
            $driver->setUploadFileByReal($path, $name);
            if (!$driver->uploadManaged($directory, $checksum, filesize($path))) throw new RuntimeException($failure);
            Cache::set($cacheKey, true, 86400);
        }
        return FileService::getFileUrlByStorage($directory.'/'.$name, $storage['scope'], $engine, StorageConfigService::getStorageDomain($storage), $tenant);
    }
}
