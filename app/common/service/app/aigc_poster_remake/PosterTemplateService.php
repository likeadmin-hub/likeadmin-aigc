<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_poster_remake;

use app\common\enum\FileEnum;
use app\common\service\FileService;
use InvalidArgumentException;
use think\facade\Db;

final class PosterTemplateService
{
    private const TYPE = 'aigc_poster_remake_template';
    private const LOCAL_COVER_DIR = '/resource/image/apps/aigc_poster_remake/templates/';
    private const PUBLIC_COVER_ORIGIN = 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com';
    private const COVERS = [
        'pop_print' => self::PUBLIC_COVER_ORIGIN.'/poster-templates/pop-print/v3-1322c7adadb1.webp',
        'studio_still_life' => self::LOCAL_COVER_DIR.'studio-still-life.jpg',
        'pace_shift' => self::LOCAL_COVER_DIR.'pace-shift.jpg',
    ];

    public static function catalog(int $tenant, array $defaults): array
    {
        foreach (self::query($tenant)->column('value', 'name') as $id => $value) {
            $row = json_decode((string)$value, true);
            if (is_array($row)) $defaults[$id] = $row;
        }
        $rows = array_filter($defaults, static fn(array $row): bool => $row['status'] >= 0);
        uasort($rows, static fn(array $a, array $b): int => $b['sort'] <=> $a['sort'] ?: strcmp($a['id'], $b['id']));
        return $rows;
    }

    public static function find(int $tenant, string $id, array $defaults): ?array
    {
        $value = self::query($tenant)->where('name', $id)->value('value');
        return $value === null ? ($defaults[$id] ?? null) : json_decode((string)$value, true);
    }

    public static function covers(int $tenant, array $rows): array
    {
        $ids = array_values(array_unique(array_filter(array_column($rows, 'cover_file_id'))));
        $files = $ids ? self::files($tenant)->whereIn('id', $ids)
            ->column('uri,storage_scope,storage_engine,storage_domain', 'id') : [];
        return array_map(static function (array $row) use ($tenant, $files): array {
            $id = (int)($row['cover_file_id'] ?? 0);
            $file = $files[$id] ?? null;
            $bundled = self::COVERS[$row['id']] ?? '';
            $url = $id
                ? ($file ? FileService::getFileUrlByStorage($file['uri'], (string)$file['storage_scope'], (string)$file['storage_engine'], (string)$file['storage_domain'], $tenant) : '')
                : $bundled;
            return $row + ['cover_url' => $url];
        }, $rows);
    }

    public static function snapshot(array $template): array
    {
        return array_intersect_key($template, array_flip(['id', 'version', 'name', 'ratio', 'quality', 'copy_enabled', 'cover_file_id']));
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
        $fileId = self::integer($params, 'cover_file_id', 0, PHP_INT_MAX);
        $fields = [
            'name' => $name, 'description' => self::text($params, 'description', 250), 'prompt' => $prompt,
            'ratio' => $ratio, 'quality' => $quality, 'cover_file_id' => $fileId, 'status' => $status,
            'copy_enabled' => (bool)self::integer($params, 'copy_enabled', 0, 1),
            'sort' => self::integer($params, 'sort', 0, 999999),
        ];
        $id = self::text($params, 'id', 60);
        return self::write($tenant, $id, $params, $defaults, static function () use ($tenant, $id, $fileId, $fields): array {
            if ((!$fileId && !isset(self::COVERS[$id])) || ($fileId && !self::files($tenant)->where('id', $fileId)->find())) {
                throw new InvalidArgumentException('请选择本租户素材库中的图片封面');
            }
            return $fields;
        });
    }

    public static function remove(int $tenant, array $params, array $defaults): void
    {
        $id = self::text($params, 'id', 60);
        if ($id === '') throw new InvalidArgumentException('请选择要删除的模板');
        self::write($tenant, $id, $params, $defaults, static fn(array $current): array => ['status' => -1] + $current);
    }

    private static function write(int $tenant, string $id, array $params, array $defaults, callable $changes): string
    {
        return Db::transaction(static function () use ($tenant, $id, $params, $defaults, $changes): string {
            Db::name('tenant')->where('id', $tenant)->lock(true)->find();
            $current = $id !== '' ? self::find($tenant, $id, $defaults) : null;
            if ($id !== '' && (!$current || $current['status'] < 0)) throw new InvalidArgumentException('灵感模板不存在');
            if ($current && self::integer($params, 'version', 1, PHP_INT_MAX) !== $current['version']) {
                throw new InvalidArgumentException('灵感模板已更新，请刷新后重试');
            }
            $key = $id !== '' ? $id : 'custom_'.bin2hex(random_bytes(12));
            $row = ['id' => $key, 'version' => ($current['version'] ?? 0) + 1] + $changes($current);
            $value = json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
            $stored = self::query($tenant)->where('name', $key)->value('id');
            if ($stored) self::query($tenant)->where('id', $stored)->update(['value' => $value, 'update_time' => time()]);
            else Db::name('tenant_config')->insert([
                'tenant_id' => $tenant, 'type' => self::TYPE, 'name' => $key, 'value' => $value,
                'create_time' => time(), 'update_time' => time(),
            ]);
            return $key;
        });
    }

    private static function query(int $tenant)
    {
        return Db::name('tenant_config')->where(['tenant_id' => $tenant, 'type' => self::TYPE]);
    }

    private static function files(int $tenant)
    {
        return Db::name('tenant_file')->where(['tenant_id' => $tenant, 'source' => FileEnum::SOURCE_ADMIN, 'type' => FileEnum::IMAGE_TYPE])
            ->whereRaw('(delete_time IS NULL OR delete_time = 0)');
    }

    private static function text(array $params, string $key, int $max): string
    {
        $value = $params[$key] ?? '';
        if (!is_string($value) || mb_strlen($value) > $max) throw new InvalidArgumentException('模板字段格式或长度不正确');
        return trim($value);
    }

    private static function integer(array $params, string $key, int $min, int $max): int
    {
        $value = filter_var($params[$key] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($value === false) throw new InvalidArgumentException('模板字段格式不正确');
        return $value;
    }
}
