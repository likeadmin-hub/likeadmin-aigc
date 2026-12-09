<?php
declare(strict_types=1);
// Real queue SQL inside a rolled-back transaction. Two simulated tenant buckets, no cloud calls.
namespace app\common\model\tenant {
    final class Tenant {
        public static function where(...$args): self { return new self; }
        public function column(string $key): array { return [2147483601, 2147483602]; }
    }
}
namespace app\common\service\app {
    final class AppAccessService {
        public static array $disabled = [];
        public static function enabledTenantAppCodes(int $tenant): array { return isset(self::$disabled[$tenant]) ? [] : ['fixture']; }
    }
}
namespace app\common\service\open_platform {
    final class OpenSafeHttp {
        public static int $reads = 0;
        public static string $revision = '';
        public static function get(...$args): array {
            self::$reads++;
            return ['body'=>base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jC1sAAAAASUVORK5CYII=').self::$revision];
        }
    }
}
namespace app\common\service\storage {
    final class BuiltinMediaCatalog {
        public const ORIGIN = 'https://fixture.invalid';
        public static array $revision = [];
        public static function entries(): array {
            $id = hash('sha256', 'fixture');
            return [$id=>['id'=>$id, 'key'=>'factory.png', 'apps'=>['fixture']] + self::$revision];
        }
    }
    final class StorageConfigService {
        public static array $buckets = [];
        public static function tenantBucket(int $tenant): ?array {
            if (!isset(self::$buckets[$tenant])) return null;
            $bucket = self::$buckets[$tenant];
            return ['default'=>'qcloud','engine'=>['qcloud'=>['bucket'=>$bucket,'region'=>'one','domain'=>'https://'.$bucket.'.invalid']]];
        }
        public static function getStorageDomain(array $config): string { return $config['engine']['qcloud']['domain']; }
    }
    final class Driver {
        private string $path;
        private string $name;
        public static array $objects = [];
        public static int $writes = 0;
        public function __construct(private array $config) {}
        public function setUploadFileByReal(string $path, string $name): void { $this->path=$path; $this->name=$name; }
        public function uploadManaged(string $dir, string $sha, int $size): bool {
            self::$writes++;
            self::$objects[StorageConfigService::getStorageDomain($this->config)][$dir.'/'.$this->name] = file_get_contents($this->path);
            return true;
        }
    }
    final class ManagedStorageReader {
        public static bool $corrupt = false;
        public static function read(array $receipt, int $tenant, int $limit, int $timeout): string {
            if ($receipt['storage_scope'] !== 'tenant' || !str_starts_with($receipt['uri'], "uploads/tenant-builtin/$tenant/")) throw new \LogicException('wrong owner');
            return self::$corrupt ? 'bad' : Driver::$objects[$receipt['storage_domain']][$receipt['uri']];
        }
    }
}
namespace {
    use app\common\service\storage\{BuiltinMediaCatalog, Driver, ManagedStorageReader, StorageConfigService, TenantBuiltinMedia};
    use app\common\service\open_platform\OpenSafeHttp;
    use think\facade\Db;
    require dirname(__DIR__, 2).'/vendor/autoload.php';
    (new think\App(dirname(__DIR__, 2)))->initialize();
    function check(bool $ok, string $label): void { if (!$ok) throw new RuntimeException($label); }
    $cache = sys_get_temp_dir().'/builtin-fixture-'.bin2hex(random_bytes(8));
    $GLOBALS['AIGC_RUNTIME_SITE_ROOT'] = $cache;
    $a = 2147483601; $b = 2147483602;
    $asset = array_values(BuiltinMediaCatalog::entries())[0];
    Db::startTrans();
    try {
        check(!Db::name('tenant_builtin_media')->whereIn('tenant_id', [$a, $b])->count(), 'fixture IDs already in use');
        check(TenantBuiltinMedia::tick()===0 && OpenSafeHttp::$reads===0 && TenantBuiltinMedia::status($a)['state']==='waiting_storage','unconfigured tenant made I/O');
        StorageConfigService::$buckets[$a] = 'first';
        TenantBuiltinMedia::tick();
        check(TenantBuiltinMedia::status($a)['state']==='ready' && !TenantBuiltinMedia::receipt($b,$asset),'configured tenant only');
        StorageConfigService::$buckets[$b]='second';
        \app\common\service\app\AppAccessService::$disabled[$b] = true;
        check(TenantBuiltinMedia::tick() === 0 && TenantBuiltinMedia::status($b)['total'] === 0, 'disabled app enqueued');
        unset(\app\common\service\app\AppAccessService::$disabled[$b]);
        ManagedStorageReader::$corrupt=true;
        TenantBuiltinMedia::tick();
        check(TenantBuiltinMedia::status($b)['retry']===1 && !TenantBuiltinMedia::receipt($b,$asset),'corrupt copy exposed');
        ManagedStorageReader::$corrupt=false;
        Db::name('tenant_builtin_media')->where('tenant_id',$b)->update(['available_at'=>0]);
        TenantBuiltinMedia::tick();
        check(TenantBuiltinMedia::receipt($b,$asset)['storage_domain']==='https://second.invalid','retry failed');
        check(TenantBuiltinMedia::tick()===0 && Driver::$writes===3 && OpenSafeHttp::$reads===1,'repeat distribution or source traffic');
        StorageConfigService::$buckets[$b]='replacement';
        check(!TenantBuiltinMedia::receipt($b,$asset),'old bucket remained visible');
        TenantBuiltinMedia::tick();
        check(TenantBuiltinMedia::receipt($b,$asset)['storage_domain']==='https://replacement.invalid' && OpenSafeHttp::$reads===1,'bucket replacement');
        $old = TenantBuiltinMedia::receipt($a,$asset);
        OpenSafeHttp::$revision = 'v2';
        $newBytes = Driver::$objects[$old['storage_domain']][$old['uri']].OpenSafeHttp::$revision;
        BuiltinMediaCatalog::$revision = ['sha256'=>hash('sha256', $newBytes)];
        $revision = array_values(BuiltinMediaCatalog::entries())[0];
        check(!TenantBuiltinMedia::receipt($a,$revision), 'stale bytes exposed after upgrade');
        check(TenantBuiltinMedia::status($a)['state'] === 'syncing' && TenantBuiltinMedia::status($a)['ready'] === 0, 'stale revision reported ready');
        TenantBuiltinMedia::tick();
        check(TenantBuiltinMedia::receipt($a,$revision)['uri'] !== $old['uri'] && OpenSafeHttp::$reads===2, 'incremental version delivery');
    } finally {
        Db::rollback();
        if (is_dir($cache)) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($cache, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            rmdir($cache);
        }
    }
    echo "PASS waiting, automatic enrollment, two tenant buckets, source cache, checksum rejection, retry, repeat sync and bucket replacement\n";
}
