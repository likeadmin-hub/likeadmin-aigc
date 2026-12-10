<?php
declare(strict_types=1);
namespace app\common\service\storage;

use app\common\model\tenant\Tenant;
use app\common\service\app\AppAccessService;
use app\common\service\FileService;
use RuntimeException;
use think\facade\Db;

final class TenantBuiltinMedia
{
    private const TABLE = 'tenant_builtin_media';

    public static function destination(array $config): string
    {
        $engine = $config['default'];
        $bucket = $config['engine'][$engine];
        return hash('sha256', json_encode([$engine, $bucket['bucket'], $bucket['region'] ?? '']));
    }

    private static function applicable(int $tenant): array
    {
        $apps = AppAccessService::enabledTenantAppCodes($tenant);
        return array_filter(BuiltinMediaCatalog::entries(), static fn($a) => !$a['apps'] || array_intersect($a['apps'], $apps));
    }

    private static function query(int $tenant, array $config)
    {
        return Db::name(self::TABLE)->where(['tenant_id' => $tenant, 'destination' => self::destination($config)]);
    }

    public static function status(int $tenant): array
    {
        $config = StorageConfigService::tenantBucket($tenant);
        if (!$config) return ['state' => 'waiting_storage', 'total' => 0, 'ready' => 0, 'retry' => 0];
        $assets = self::applicable($tenant);
        $rows = self::query($tenant, $config)->whereIn('asset_id', array_keys($assets))
            ->field('asset_id,status,object_key')->select();
        $ready = $retry = $missing = 0;
        foreach ($rows as $row) {
            if ($row['status'] === 'ready' && self::matchesRevision($row['object_key'], $assets[$row['asset_id']])) $ready++;
            if ($row['status'] === 'retry') $retry++;
            if ($row['status'] === 'missing') $missing++;
        }
        $finished = $ready + $missing === count($assets);
        return ['state' => $finished ? ($missing ? 'partial' : 'ready') : ($retry ? 'retry' : 'syncing'),
            'total' => count($assets), 'ready' => $ready, 'retry' => $retry, 'missing' => $missing];
    }

    private static function matchesRevision(?string $key, array $asset): bool
    {
        return $key !== null && $key !== '' && (!isset($asset['sha256']) || pathinfo($key, PATHINFO_FILENAME) === $asset['sha256']);
    }

    public static function receipt(int $tenant, array $asset): ?array
    {
        $config = StorageConfigService::tenantBucket($tenant);
        if (!$config) return null;
        $key = self::query($tenant, $config)->where(['asset_id' => $asset['id'], 'status' => 'ready'])->value('object_key');
        if (!self::matchesRevision($key, $asset)) return null;
        return self::coordinates($config, $key);
    }

    private static function coordinates(array $config, string $key): array
    {
        return ['uri' => $key, 'storage_scope' => 'tenant', 'storage_engine' => $config['default'],
            'storage_domain' => StorageConfigService::getStorageDomain($config)];
    }

    public static function url(array $receipt, int $tenant): string
    {
        return FileService::getFileUrlByStorage($receipt['uri'], 'tenant', $receipt['storage_engine'], $receipt['storage_domain'], $tenant);
    }

    /** Queue only missing identities. A new bucket or asset revision gets a separate immutable row. */
    private static function enqueue(int $tenant, array $config, array $assets): void
    {
        $existing = self::query($tenant, $config)->column('object_key', 'asset_id');
        foreach ($assets as $id => $asset) {
            $key = $existing[$id] ?? '';
            if ($key !== '' && !self::matchesRevision($key, $asset)) {
                self::query($tenant, $config)->where(['asset_id'=>$id, 'status'=>'ready', 'object_key'=>$key])
                    ->update(['status'=>'pending','object_key'=>'','attempts'=>0,'available_at'=>0]);
            }
        }
        $missing = array_diff(array_keys($assets), array_keys($existing));
        $table = Db::name(self::TABLE)->getTable();
        foreach (array_chunk($missing, 150) as $chunk) {
            $params = [];
            foreach ($chunk as $id) array_push($params, $tenant, self::destination($config), $id);
            $values = implode(',', array_fill(0, count($chunk), '(?,?,?)'));
            Db::execute("INSERT INTO " . $table . " (tenant_id,destination,asset_id) VALUES $values ON DUPLICATE KEY UPDATE id=id", $params);
        }
    }

    public static function tick(int $limit = 16): int
    {
        $candidates = [];
        $tenants = Tenant::where('allow_custom_storage', 1)->column('id');
        foreach ($tenants as $tenant) {
            $tenant = (int)$tenant;
            $config = StorageConfigService::tenantBucket($tenant);
            if (!$config) continue;
            $assets = self::applicable($tenant);
            self::enqueue($tenant, $config, $assets);
            $rows = self::query($tenant, $config)->whereIn('asset_id', array_keys($assets))
                ->whereIn('status', ['pending', 'copying', 'retry'])->where('available_at', '<=', time())
                ->order('available_at,id')->limit($limit)->select()->toArray();
            array_push($candidates, ...$rows);
        }
        usort($candidates, static fn($a, $b) => [$a['available_at'], $a['id']] <=> [$b['available_at'], $b['id']]);
        $stop = microtime(true) + 35;
        $done = 0;
        foreach ($candidates as $row) {
            if ($done >= $limit || microtime(true) >= $stop) break;
            if (self::copy($row)) $done++;
        }
        return $done;
    }

    private static function copy(array $row): bool
    {
        $tenant = (int)$row['tenant_id'];
        $config = StorageConfigService::tenantBucket($tenant);
        if (!$config || self::destination($config) !== $row['destination']) return false;
        $lease = bin2hex(random_bytes(16));
        $claim = Db::name(self::TABLE)->where('id', $row['id'])->whereIn('status', ['pending', 'copying', 'retry'])
            ->where('available_at', '<=', time())->update(['lease' => $lease, 'status' => 'copying', 'available_at' => time()+600]);
        if (!$claim) return false;
        $owned = static fn() => Db::name(self::TABLE)->where(['id' => $row['id'], 'lease' => $lease]);
        try {
            $asset = BuiltinMediaCatalog::entries()[$row['asset_id']];
            [$path, $sha] = BuiltinMediaSource::file($asset);
            $size = filesize($path);
            $name = $sha.'.'.pathinfo($asset['key'], PATHINFO_EXTENSION);
            $dir = 'uploads/tenant-builtin/'.$tenant.'/'.substr($sha, 0, 2);
            $key = $dir.'/'.$name;
            $config['engine'][$config['default']]['operation_timeout'] = 75;
            $driver = new Driver($config);
            $driver->setUploadFileByReal($path, $name);
            if (!$driver->uploadManaged($dir, $sha, $size)) throw new RuntimeException('租户存储写入失败');
            $bytes = ManagedStorageReader::read(self::coordinates($config, $key), $tenant, $size, 60);
            if (strlen($bytes) !== $size || !hash_equals($sha, hash('sha256', $bytes))) throw new RuntimeException('租户副本校验失败');
            $current = StorageConfigService::tenantBucket($tenant);
            if (!$current || self::destination($current) !== $row['destination']) throw new RuntimeException('租户存储已切换');
            $owned()->update(['object_key' => $key, 'status' => 'ready', 'lease' => '', 'available_at' => 0]);
        } catch (BuiltinSourceMissing $error) {
            $owned()->update(['status' => 'missing', 'lease' => '', 'available_at' => 0]);
        } catch (\Throwable $error) {
            $attempt = (int)$row['attempts'] + 1;
            $owned()->update(['status' => 'retry', 'lease' => '', 'attempts' => $attempt,
                'available_at' => time() + min(86400, 60 * (2 ** min($attempt, 11)))]);
        }
        return true;
    }
}
