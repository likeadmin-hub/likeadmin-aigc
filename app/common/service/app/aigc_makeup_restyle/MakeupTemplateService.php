<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_makeup_restyle;

use app\common\service\app\TenantImageTemplateCatalog;
use app\common\service\FileService;
use app\common\service\storage\Driver;
use app\common\service\storage\StorageConfigService;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Cache;

final class MakeupTemplateService extends TenantImageTemplateCatalog
{
    protected const TYPE = 'aigc_makeup_restyle_template';
    public const BUILTIN_ID = 'terracotta';
    private const BUILTIN_URI = 'resource/image/apps/aigc_makeup_restyle/terracotta.webp';

    public static function defaults(): array
    {
        return [self::BUILTIN_ID => [
            'id' => self::BUILTIN_ID, 'version' => 1, 'name' => '陶土红唇', 'description' => '暖调红唇、低盘发和缎面衬衫。',
            'prompt' => '按妆造图迁移陶土色眼妆、红唇、低盘发、耳饰与缎面上衣，贴合人物原有肤色与光线。',
            'ratio' => '3:4', 'quality' => '2k', 'copy_enabled' => true, 'sort' => 10, 'status' => 1,
            'reference_file_id' => 0, 'cover_file_id' => 0,
        ]];
    }

    public static function media(int $tenant, array $rows): array
    {
        $ids = array_unique(array_filter(array_merge(array_column($rows, 'reference_file_id'), array_column($rows, 'cover_file_id'))));
        $files = $ids ? self::files($tenant)->whereIn('id', $ids)->column('uri,storage_scope,storage_engine,storage_domain', 'id') : [];
        $url = static function (?array $file) use ($tenant): string {
            return $file ? FileService::getFileUrlByStorage($file['uri'], $file['storage_scope'], $file['storage_engine'], $file['storage_domain'], $tenant) : '';
        };
        foreach ($rows as &$row) {
            $file = $files[$row['reference_file_id']] ?? null;
            $uri = $row['reference_file_id'] ? ($file['uri'] ?? '') : ($row['id'] === self::BUILTIN_ID ? self::BUILTIN_URI : '');
            $row['reference_uri'] = $uri;
            $row['reference_url'] = $file ? $url($file) : ($uri ? '/'.$uri : '');
            $row['cover_url'] = $row['cover_file_id'] ? $url($files[$row['cover_file_id']] ?? null) : $row['reference_url'];
        }
        return $rows;
    }

    /** Resolve after quote confirmation. The model must receive an original at a reachable URL. */
    public static function providerReference(int $tenant, array $template): string
    {
        $row = self::media($tenant, [$template])[0];
        if (!$row['reference_url']) throw new InvalidArgumentException('妆造参考图已失效，请重新选择');
        if ($row['reference_uri'] !== self::BUILTIN_URI) return $row['reference_url'];

        $storage = StorageConfigService::getEffectiveConfig($tenant);
        $engine = $storage['default'];
        if ($engine === 'local') return FileService::getFileUrlByStorage(self::BUILTIN_URI, 'platform', 'local', '', $tenant);

        $path = public_path().self::BUILTIN_URI;
        $checksum = hash_file('sha256', $path);
        $name = $checksum.'.webp';
        $dir = 'uploads/builtin/aigc_makeup_restyle';
        $domain = StorageConfigService::getStorageDomain($storage);
        $cacheKey = 'makeup-restyle-art:'.hash('sha256', serialize([$tenant, $checksum, $storage]));
        if (!Cache::get($cacheKey)) {
            $driver = new Driver($storage);
            $driver->setUploadFileByReal($path, $name);
            if (!$driver->uploadManaged($dir, $checksum, filesize($path))) throw new RuntimeException('内置妆造参考图暂时无法同步至存储');
            Cache::set($cacheKey, true, 86400);
        }
        return FileService::getFileUrlByStorage($dir.'/'.$name, $storage['scope'], $engine, $domain, $tenant);
    }

    public static function save(int $tenant, array $params, array $defaults, array $outputOptions): string
    {
        $name = self::text($params, 'name', 60);
        $prompt = self::text($params, 'prompt', 4000);
        if ($name === '' || $prompt === '') throw new InvalidArgumentException('请填写模板名称和提示词');
        $ratio = self::text($params, 'ratio', 12);
        $quality = self::text($params, 'quality', 32);
        $status = self::integer($params, 'status', 0, 1);
        if (!preg_match('/^[1-9]\d?:[1-9]\d?$/D', $ratio) || $quality === ''
            || ($status === 1 && !in_array($quality, $outputOptions[$ratio] ?? [], true))) {
            throw new InvalidArgumentException('请选择可用的尺寸和分辨率');
        }
        $referenceId = self::integer($params, 'reference_file_id', 0, PHP_INT_MAX);
        $fileId = self::integer($params, 'cover_file_id', 0, PHP_INT_MAX);
        $fields = [
            'name' => $name, 'description' => self::text($params, 'description', 250), 'prompt' => $prompt,
            'ratio' => $ratio, 'quality' => $quality, 'reference_file_id' => $referenceId, 'cover_file_id' => $fileId, 'status' => $status,
            'copy_enabled' => (bool)self::integer($params, 'copy_enabled', 0, 1),
            'sort' => self::integer($params, 'sort', 0, 999999),
        ];
        $id = self::text($params, 'id', 60);
        return self::write($tenant, $id, $params, $defaults, static function () use ($tenant, $id, $fileId, $referenceId, $fields): array {
            if ((!$referenceId && $id !== self::BUILTIN_ID) || ($referenceId && !self::files($tenant)->where('id', $referenceId)->find())) {
                throw new InvalidArgumentException('请选择本租户素材库中的妆造参考图');
            }
            if ($fileId && !self::files($tenant)->where('id', $fileId)->find()) {
                throw new InvalidArgumentException('请选择本租户素材库中的图片封面');
            }
            return $fields;
        });
    }
}
