<?php
declare(strict_types=1);

use app\common\cache\UserTokenCache;
use app\common\service\app\aigc_product_detail\{ProjectWorker, Projects};
use app\common\service\storage\StorageConfigService;
use think\facade\Db;

require dirname(__DIR__, 2) . '/runtime-loader.php';
(new AigcRuntimeApp(dirname(__DIR__, 2)))->initialize();

$config = config('database.connections.mysql');
if (getenv('AIGC_PRODUCT_DETAIL_LOCAL_TEST') !== 'x_cn' || $config['hostname'] !== '127.0.0.1'
    || $config['database'] !== 'x_cn' || $config['prefix'] !== 'la_' || PHP_SAPI !== 'cli') {
    throw new RuntimeException('Requires the explicitly selected local x_cn database');
}
$marker = $argv[2] ?? '';
if (preg_match('/\Aa-plus-test-[a-f0-9]{16}\z/', $marker) !== 1) {
    throw new RuntimeException('Invalid fixture marker');
}
$now = time();
switch ($argv[1] ?? '') {
    case 'create':
        if (StorageConfigService::getEffectiveDefault(0) !== 'local') {
            throw new RuntimeException('HTTP upload fixture requires local storage');
        }
        $fixture = Db::transaction(function () use ($marker, $now): array {
            $tenant = (int)Db::name('tenant')->insertGetId([
                'sn' => $marker, 'name' => $marker, 'access_mode' => 'id', 'create_time' => $now,
            ]);
            Db::name('tenant_app')->insert([
                'tenant_id' => $tenant, 'app_code' => Projects::APP, 'version' => '1.1.0',
                'buy_status' => 'paid', 'enable_status' => 'enabled', 'shelf_status' => 'on', 'expire_time' => $now + 3600,
            ]);
            $info = ['tenant' => $tenant, 'tokens' => []];
            foreach ([3, 4] as $terminal) {
                $user = (int)Db::name('user')->insertGetId([
                    'tenant_id' => $tenant, 'sn' => random_int(1500000000, 2000000000),
                    'account' => $marker . $terminal, 'nickname' => '测试用户', 'channel' => $terminal,
                ]);
                $token = bin2hex(random_bytes(16));
                Db::name('user_session')->insert([
                    'tenant_id' => $tenant, 'user_id' => $user, 'terminal' => $terminal,
                    'token' => $token, 'expire_time' => $now + 3600,
                ]);
                $info['tokens'][] = $token;
            }
            return $info;
        });
        echo json_encode($fixture, JSON_THROW_ON_ERROR);
        break;
    case 'work':
        $tenant = (int)Db::name('tenant')->where('sn', $marker)->value('id');
        $job = (int)($argv[3] ?? 0);
        if (!$tenant || !Db::name(Projects::JOB)->where(['id' => $job, 'tenant_id' => $tenant])->count()
            || !ProjectWorker::tick($job)) {
            throw new RuntimeException('Fixture job did not run');
        }
        echo 'worked';
        break;
    case 'cleanup':
        $tenant = (int)Db::name('tenant')->where('sn', $marker)->value('id');
        if (!$tenant) {
            break;
        }
        $local = Db::name('tenant_file')->where(['tenant_id' => $tenant, 'storage_engine' => 'local'])->column('uri');
        foreach ($local as $uri) {
            if (preg_match('#\Auploads/images/[0-9a-z/_-]+\.(?:jpg|jpeg|png|webp)\z#i', $uri) === 1 && is_file(public_path() . $uri)) {
                unlink(public_path() . $uri);
            }
        }
        foreach (Db::name('user_session')->where('tenant_id', $tenant)->column('token') as $token) {
            (new UserTokenCache())->deleteUserInfo($token);
        }
        foreach ([Projects::JOB, Projects::SECTION, Projects::PROJECT, 'user_session', 'tenant_file', 'user', 'tenant_app'] as $table) {
            Db::name($table)->where('tenant_id', $tenant)->delete();
        }
        Db::name('tenant')->where(['id' => $tenant, 'sn' => $marker])->delete();
        $directory = dirname(ProjectWorker::directory(['tenant_id' => $tenant, 'user_id' => 0, 'project_id' => 0]), 2);
        if (is_dir($directory)) {
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($files as $entry) {
                $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
            }
            rmdir($directory);
        }
        break;
    default:
        throw new RuntimeException('Unknown fixture command');
}
