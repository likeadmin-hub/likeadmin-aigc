<?php
declare(strict_types=1);

use app\common\command\SyncBuiltinMedia;
use app\common\service\storage\BuiltinMediaCatalog;
use app\common\service\storage\BuiltinMediaSource;
use app\common\service\storage\BuiltinSourceMissing;
use app\common\service\storage\ManagedStorageReader;
use app\common\service\storage\StorageReadLimitExceeded;
use think\console\Input;
use think\console\Output;

require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = new think\App(dirname(__DIR__, 2));
$app->initialize();

function verifyBuiltin(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

try {
    // Existing 1.0.463 jobs can still call the command during upgrade.
    verifyBuiltin((new SyncBuiltinMedia())->run(new Input([]), new Output('console')) === 0, 'Legacy command did work');
    $key = app\common\service\distribution\BuiltinPosterService::OBJECT_KEYS['atelier'];
    $receipt = ['uri'=>$key,'storage_scope'=>'platform','storage_engine'=>'qcloud','storage_domain'=>BuiltinMediaCatalog::ORIGIN];
    $bytes = ManagedStorageReader::read($receipt, 11, 8 * 1024 * 1024, 1);
    $asset = BuiltinMediaCatalog::identify(BuiltinMediaCatalog::ORIGIN.'/'.$key);
    verifyBuiltin($bytes === ManagedStorageReader::readCloud($receipt, 22, 8 * 1024 * 1024, 1), 'Shared factory file varies by tenant');
    verifyBuiltin($bytes === BuiltinMediaSource::read($asset, 8 * 1024 * 1024), 'Factory receipt did not read the local file');
    verifyBuiltin(BuiltinMediaCatalog::fromReceipt(array_replace($receipt, ['storage_scope'=>'tenant'])) === null, 'Tenant receipt became public');
    try {
        BuiltinMediaSource::read($asset, 16);
        throw new RuntimeException('Local file size limit ignored');
    } catch (StorageReadLimitExceeded) {
        // Expected.
    }
    $missing = BuiltinMediaCatalog::identify(BuiltinMediaCatalog::ORIGIN.'/uploads/builtin/retired-fixture/no-file.png');
    try {
        BuiltinMediaSource::read($missing, 1024);
        throw new RuntimeException('Missing local media was treated as installed');
    } catch (BuiltinSourceMissing) {
        // Expected.
    }
    echo "PASS legacy command is a no-op and factory reads use the local filesystem with bounded size\n";
} catch (Throwable $error) {
    fwrite(STDERR, (string)$error.PHP_EOL);
    exit(1);
}
