<?php
declare(strict_types=1);

use app\common\service\app\aigc_product_detail\{DetailError, ProjectAssets};
use app\common\service\ai\StudioMediaInputService;
use app\common\service\open_platform\{OpenException, OpenSafeHttp};
use app\common\service\storage\ManagedStorageReader;

$base = dirname(__DIR__, 2) . '/app/common/service/';
require $base . 'open_platform/OpenException.php';
require $base . 'app/aigc_product_detail/DetailError.php';
require $base . 'app/aigc_product_detail/ProjectAssets.php';

final class AssetHttpFixture
{
    public static array $responses;
    public static int $calls = 0;

    public static function get(string $url, int $size, int $timeout): array
    {
        self::$calls++;
        $reply = array_shift(self::$responses);
        if ($reply instanceof OpenException) {
            throw $reply;
        }
        return ['status' => 200, 'body' => $reply];
    }
}
class_alias(AssetHttpFixture::class, OpenSafeHttp::class);

$download = new ReflectionMethod(ProjectAssets::class, 'download');
$transient = new OpenException('asset_fetch_failed', '素材连接失败', 502);
AssetHttpFixture::$responses = [$transient, 'original image bytes'];
if ($download->invoke(null, 'https://example.invalid/art.png', microtime(true) + 8) !== 'original image bytes'
    || AssetHttpFixture::$calls !== 2) {
    throw new RuntimeException('A transient asset connection should recover in the same task');
}

foreach ([new OpenException('invalid_url', '目标地址包含内部网络'), $transient] as $index => $failure) {
    AssetHttpFixture::$calls = 0;
    AssetHttpFixture::$responses = [$failure, $failure, $failure];
    try {
        $download->invoke(null, 'https://example.invalid/art.png', microtime(true) + 8);
        throw new RuntimeException('Unexpected asset success');
    } catch (DetailError $error) {
        if ($error->errorCode !== 'ASSET_TRANSFER_FAILED' || AssetHttpFixture::$calls !== ($index === 0 ? 1 : 3)) {
            throw new RuntimeException('Unsafe URLs must never be retried and transient failures must stop at three attempts');
        }
    }
}
echo "PASS bounded asset retries and immediate unsafe URL rejection\n";

final class AssetOwnershipFixture
{
    public static function visionInputs(array $receipts): array
    {
        if ($receipts[0]['user_id'] !== 10) throw new RuntimeException('Ownership mismatch');
        return ['https://example.invalid/art.png'];
    }
}

final class AssetCosFixture
{
    public static array $reads = [];
    public static bool $available = true;

    public static function read(array $receipt, int $tenant, int $maxBytes, int $timeout): string
    {
        self::$reads[] = [$receipt, $tenant, $maxBytes, $timeout];
        if (!self::$available) throw new RuntimeException('Bucket credential has no read permission');
        return 'original image bytes';
    }
}
class_alias(AssetOwnershipFixture::class, StudioMediaInputService::class);
class_alias(AssetCosFixture::class, ManagedStorageReader::class);

$receipt = ['uri' => 'uploads/images/art.png', 'file_id' => 9, 'tenant_id' => 8, 'user_id' => 10,
    'storage_scope' => 'tenant', 'storage_engine' => 'qcloud', 'storage_domain' => 'https://example.invalid',
    'sha256' => hash('sha256', 'original image bytes')];
AssetHttpFixture::$calls = 0;
AssetHttpFixture::$responses = [new OpenException('invalid_url', '目标地址包含内部网络')];
if (ProjectAssets::verifiedBytes($receipt) !== 'original image bytes' || AssetHttpFixture::$calls !== 0
    || AssetCosFixture::$reads !== [[$receipt, 8, 10 * 1024 * 1024, 12]]) {
    throw new RuntimeException('Owned COS media should use the bounded bucket read before requesting the preview URL');
}

try {
    ProjectAssets::verifiedBytes(array_replace($receipt, ['user_id' => 11]));
    throw new LogicException('Unexpected unauthorized read');
} catch (RuntimeException $error) {
    if ($error->getMessage() !== 'Ownership mismatch' || count(AssetCosFixture::$reads) !== 1) throw $error;
}

AssetCosFixture::$available = false;
AssetHttpFixture::$responses = ['original image bytes'];
if (ProjectAssets::verifiedBytes($receipt) !== 'original image bytes' || AssetHttpFixture::$calls !== 1
    || count(AssetCosFixture::$reads) !== 2) {
    throw new RuntimeException('A legacy public COS URL should remain usable when the bucket read fails');
}
echo "PASS owned COS media, ownership guard and guarded URL fallback\n";
