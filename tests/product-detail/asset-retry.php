<?php
declare(strict_types=1);

use app\common\service\app\aigc_product_detail\{DetailError, ProjectAssets};
use app\common\service\open_platform\{OpenException, OpenSafeHttp};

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
