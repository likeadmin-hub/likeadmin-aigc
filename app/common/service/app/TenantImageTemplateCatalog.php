<?php
declare(strict_types=1);

namespace app\common\service\app;

use app\common\enum\FileEnum;
use InvalidArgumentException;
use think\facade\Db;

abstract class TenantImageTemplateCatalog
{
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

    public static function remove(int $tenant, array $params, array $defaults): void
    {
        $id = self::text($params, 'id', 60);
        if ($id === '') throw new InvalidArgumentException('请选择要删除的模板');
        self::write($tenant, $id, $params, $defaults, static fn(array $current): array => ['status' => -1] + $current);
    }

    protected static function write(int $tenant, string $id, array $params, array $defaults, callable $changes): string
    {
        return Db::transaction(static function () use ($tenant, $id, $params, $defaults, $changes): string {
            Db::name('tenant')->where('id', $tenant)->lock(true)->find();
            $current = $id !== '' ? static::find($tenant, $id, $defaults) : null;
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
                'tenant_id' => $tenant, 'type' => static::TYPE, 'name' => $key, 'value' => $value,
                'create_time' => time(), 'update_time' => time(),
            ]);
            return $key;
        });
    }

    protected static function query(int $tenant)
    {
        return Db::name('tenant_config')->where(['tenant_id' => $tenant, 'type' => static::TYPE]);
    }

    protected static function files(int $tenant)
    {
        return Db::name('tenant_file')->where(['tenant_id' => $tenant, 'source' => FileEnum::SOURCE_ADMIN, 'type' => FileEnum::IMAGE_TYPE])
            ->whereRaw('(delete_time IS NULL OR delete_time = 0)');
    }

    protected static function text(array $params, string $key, int $max): string
    {
        $value = $params[$key] ?? '';
        if (!is_string($value) || mb_strlen($value) > $max) throw new InvalidArgumentException('模板字段格式或长度不正确');
        return trim($value);
    }

    protected static function integer(array $params, string $key, int $min, int $max): int
    {
        $value = filter_var($params[$key] ?? 0, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]);
        if ($value === false) throw new InvalidArgumentException('模板字段格式不正确');
        return $value;
    }
}
