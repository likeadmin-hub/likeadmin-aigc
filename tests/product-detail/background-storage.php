<?php
declare(strict_types=1);

use app\common\service\app\aigc_product_detail\{DetailError, DetailMarket};
use app\common\service\open_platform\OpenException;
use app\common\service\storage\ManagedStorageReader;

const COS_DOMAIN = 'https://aigc-fixture-1234567890.cos.ap-guangzhou.myqcloud.com';
const COS_KEY = 'uploads/ai_result/42/13/panel.png';
const PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+X2i0AAAAASUVORK5CYII=';
const MAX_BYTES = 20 * 1024 * 1024;

final class BackgroundStorageConfigFixture
{
    public static bool $platformUsesDifferentBucket = false;

    public static function getStoredFileConfig(int $tenant, string $scope, string $engine): array
    {
        if ($tenant !== 42 || !in_array($scope, ['tenant', 'platform'], true) || $engine !== 'qcloud') {
            throw new LogicException('The result must be read with its original tenant and storage metadata');
        }
        $different = $scope === 'platform' && self::$platformUsesDifferentBucket;
        return ['scope' => $scope, 'default' => $engine, 'engine' => [$engine => [
            'domain' => $different ? 'https://other-fixture-1234567890.cos.ap-guangzhou.myqcloud.com' : COS_DOMAIN,
            'bucket' => $different ? 'other-fixture-1234567890' : 'aigc-fixture-1234567890',
            'region' => 'ap-guangzhou',
            'access_key' => 'fixture-id',
            'secret_key' => 'fixture-key',
        ]]];
    }

    public static function getEffectiveConfig(int $tenant): array
    {
        return self::getStoredFileConfig($tenant, 'tenant', 'qcloud');
    }
}

final class BackgroundSharedMediaFixture
{
    public static ?string $domain = null;

    public static function url(string $uri, string $engine, string $domain): ?string
    {
        return $uri === COS_KEY && $engine === 'qcloud' && $domain === self::$domain ? $domain . '/' . $uri : null;
    }
}

final class BackgroundCosFixture
{
    public static int $reads = 0;
    public static bool $invalidImage = false;

    public function __construct(array $config)
    {
        if ($config['region'] !== 'ap-guangzhou' || $config['timeout'] !== 15) {
            throw new LogicException('Unexpected storage client configuration');
        }
    }

    public function getObject(array $request): array
    {
        if ($request['Bucket'] !== 'aigc-fixture-1234567890' || $request['Key'] !== COS_KEY
            || $request['Range'] !== 'bytes=0-' . MAX_BYTES || $request['@http']['allow_redirects'] !== false) {
            throw new LogicException('Unexpected bucket, object, or download bounds');
        }
        self::$reads++;
        return ['Body' => self::$invalidImage ? 'invalid image' : base64_decode(PNG)];
    }
}

final class BackgroundFileFixture
{
    public static function getFileUrlByStorage(string $uri, string $scope, string $engine, string $domain, int $tenant): string
    {
        return str_starts_with($uri, 'https://') ? $uri : rtrim($domain, '/') . '/' . $uri;
    }
}

final class BackgroundHttpFixture
{
    public static array $urls = [];

    public static function get(string $url, int $maxBytes, int $timeout): array
    {
        if ($maxBytes !== MAX_BYTES || $timeout !== 15) {
            throw new LogicException('Unexpected public download bounds');
        }
        self::$urls[] = $url;
        if (str_starts_with($url, COS_DOMAIN)) {
            throw new OpenException('invalid_url', '目标地址包含内部网络');
        }
        return ['status' => 200, 'body' => base64_decode(PNG)];
    }
}

class_alias(BackgroundStorageConfigFixture::class, 'app\common\service\storage\StorageConfigService');
class_alias(BackgroundSharedMediaFixture::class, 'app\common\service\app\SharedInspirationMedia');
class_alias(BackgroundCosFixture::class, 'Qcloud\Cos\Client');
class_alias(BackgroundFileFixture::class, 'app\common\service\FileService');
class_alias(BackgroundHttpFixture::class, 'app\common\service\open_platform\OpenSafeHttp');

$base = dirname(__DIR__, 2) . '/app/common/service/';
require $base . 'open_platform/OpenException.php';
require $base . 'storage/StorageOperationTimeout.php';
require $base . 'storage/ManagedStorageReader.php';
require $base . 'app/aigc_product_detail/DetailError.php';
require $base . 'app/aigc_product_detail/DetailMarket.php';

$asset = ['image_uri' => COS_KEY, 'storage_engine' => 'qcloud', 'storage_scope' => 'tenant', 'storage_domain' => COS_DOMAIN];
$platformAsset = array_replace($asset, ['storage_scope' => 'platform']);
if (DetailMarket::backgroundBytes($asset, 42) !== base64_decode(PNG)
    || DetailMarket::backgroundBytes($platformAsset, 42) !== base64_decode(PNG)
    || BackgroundCosFixture::$reads !== 2 || BackgroundHttpFixture::$urls !== []) {
    throw new RuntimeException('A managed COS image must be read by bucket and key even when its public URL is blocked');
}

$legacy = array_replace($asset, ['image_uri' => 'https://legacy.example.test/panel.png']);
$oss = array_replace($asset, ['storage_engine' => 'aliyun', 'storage_domain' => 'https://oss.example.test']);
if (DetailMarket::backgroundBytes($legacy, 42) !== base64_decode(PNG)
    || DetailMarket::backgroundBytes($oss, 42) !== base64_decode(PNG)
    || BackgroundCosFixture::$reads !== 2
    || BackgroundHttpFixture::$urls !== [$legacy['image_uri'], $oss['storage_domain'] . '/' . COS_KEY]) {
    throw new RuntimeException('Legacy URLs and other cloud engines must retain the safe downloader');
}

BackgroundCosFixture::$invalidImage = true;
try {
    DetailMarket::backgroundBytes($asset, 42);
    throw new RuntimeException('Managed storage returned invalid image content');
} catch (DetailError $error) {
    if ($error->errorCode !== 'BACKGROUND_FAILED') {
        throw $error;
    }
}

BackgroundCosFixture::$invalidImage = false;
BackgroundCosFixture::$reads = 0;
BackgroundHttpFixture::$urls = [];
BackgroundSharedMediaFixture::$domain = COS_DOMAIN;
$shared = ['uri' => COS_KEY] + $platformAsset;
foreach ([false, true] as $differentPlatformBucket) {
    BackgroundStorageConfigFixture::$platformUsesDifferentBucket = $differentPlatformBucket;
    if (ManagedStorageReader::readCloud($shared, 42, MAX_BYTES, 15) !== base64_decode(PNG)) {
        throw new RuntimeException('An approved shared image in a configured COS bucket needs an authenticated read');
    }
}
if (BackgroundCosFixture::$reads !== 2 || BackgroundHttpFixture::$urls !== []) {
    throw new RuntimeException('Approved shared COS inputs reached the public DNS guard');
}

BackgroundSharedMediaFixture::$domain = 'https://shared.example.test';
$foreign = array_replace($shared, ['storage_domain' => BackgroundSharedMediaFixture::$domain]);
if (ManagedStorageReader::readCloud($foreign, 42, MAX_BYTES, 15) !== base64_decode(PNG)
    || BackgroundCosFixture::$reads !== 2
    || BackgroundHttpFixture::$urls !== [BackgroundSharedMediaFixture::$domain . '/' . COS_KEY]) {
    throw new RuntimeException('A shared image outside the configured buckets must retain the guarded URL downloader');
}

echo "PASS A+ and shared managed COS reads, safe public downloads and image validation\n";
