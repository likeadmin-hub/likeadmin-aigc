<?php
declare(strict_types=1);
namespace app\common\service\storage;

use app\common\service\FileService;
use app\common\service\open_platform\OpenCallContext;
use app\common\service\open_platform\OpenSafeHttp;
use RuntimeException;

/** Reads an already-authorized database receipt from its exact storage configuration. No browser URLs. */
final class ManagedStorageReader
{
    /** Read an already-authorized cloud receipt. Keep guarded URL reads for legacy receipts and other providers. */
    public static function readCloud(array $receipt, int $tenant, int $maxBytes, int $timeout, ?string $url = null): string
    {
        if ($tenant > 0 && ($asset = BuiltinMediaCatalog::fromReceipt($receipt))) {
            $receipt = TenantBuiltinMedia::receipt($tenant, $asset) ?? throw new RuntimeException('内置素材尚未同步到租户存储');
            return self::read($receipt, $tenant, $maxBytes, $timeout);
        }
        if (($receipt['storage_engine'] ?? '') === 'qcloud') {
            $deadline = microtime(true) + $timeout;
            try {
                return self::read($receipt, $tenant, $maxBytes, $timeout);
            } catch (\Exception $error) {
                OpenCallContext::rethrowLostAuthority($error);
                $timeout = (int)ceil($deadline - microtime(true));
                if ($timeout < 1) throw $error;
                // Legacy public objects can still be read without bucket read credentials.
            }
        }
        $url ??= FileService::getFileUrlByStorage(
            (string)($receipt['uri'] ?? ''), (string)($receipt['storage_scope'] ?? ''),
            (string)($receipt['storage_engine'] ?? ''), (string)($receipt['storage_domain'] ?? ''), $tenant
        );
        return OpenSafeHttp::get($url, $maxBytes, $timeout)['body'];
    }

    /** Presentation transformations can change the bytes and must stay on the URL path. */
    public static function hasOnlyCosSigningParameters(string $url): bool
    {
        $allowed = ['sign', 'q-sign-algorithm', 'q-ak', 'q-sign-time', 'q-key-time', 'q-header-list', 'q-url-param-list',
            'q-signature', 'x-cos-security-token'];
        $query = (string)parse_url($url, PHP_URL_QUERY);
        if ($query === '') return true;
        foreach (explode('&', $query) as $parameter) {
            if ($parameter === '') continue;
            $name = rawurldecode(explode('=', $parameter, 2)[0]);
            if (!in_array($name, $allowed, true)) return false;
        }
        return true;
    }

    public static function read(array $receipt,int $tenant,int $maxBytes,int $timeout=30): string
    {
        if ($tenant > 0 && ($asset = BuiltinMediaCatalog::fromReceipt($receipt))) {
            $receipt = TenantBuiltinMedia::receipt($tenant, $asset) ?? throw new RuntimeException('内置素材尚未同步到租户存储');
        }
        $scope=(string)($receipt['storage_scope']??'');$engine=(string)($receipt['storage_engine']??'');$key=(string)($receipt['uri']??'');
        if(!in_array($scope,['tenant','platform'],true)||!in_array($engine,['aliyun','qcloud','qiniu'],true)
            ||!self::validKey($key)
            ||$maxBytes<=0||$maxBytes>268435456)throw new RuntimeException('托管素材身份无效');
        if($scope==='platform'&&($public=\app\common\service\app\SharedInspirationMedia::url($key,$engine,(string)($receipt['storage_domain']??'')))){
            $bytes=self::readShared($public,$key,$engine,$tenant,$maxBytes,$timeout);
            if(!is_string($bytes)||$bytes===''||strlen($bytes)>$maxBytes)throw new RuntimeException('共享素材读取失败或超出限制');
            return $bytes;
        }
        $storage = self::configuration($receipt, $tenant);
        if($engine==='aliyun'){
            // A configured bucket/key is an owned storage operation, like upload; it is never a URL proxy.
            $client=new \OSS\OssClient((string)$storage['access_key'],(string)$storage['secret_key'],(string)$storage['domain'],true);
            StorageOperationTimeout::oss($client,['operation_timeout'=>$timeout]);
            $meta=$client->getObjectMeta((string)$storage['bucket'],$key);
            $length=$meta['content-length']??$meta['Content-Length']??null;
            if(!is_numeric($length)||(int)$length<=0)throw new RuntimeException('素材大小超出读取限制');
            if((int)$length>$maxBytes)throw new StorageReadLimitExceeded();
            $bytes=$client->getObject((string)$storage['bucket'],$key,[\OSS\OssClient::OSS_RANGE=>'0-'.$maxBytes]);
        }elseif($engine==='qcloud'){
            $bytes=self::readCos($storage,$key,$maxBytes,$timeout);
        }else{
            $signed=StorageSignedUrlService::resolve($key,$scope,$engine,(string)$receipt['storage_domain'],$tenant);
            $bytes=OpenSafeHttp::get($signed?:FileService::format((string)$receipt['storage_domain'],$key),$maxBytes,$timeout)['body'];
        }
        if(!is_string($bytes)||$bytes==='')throw new RuntimeException('素材读取失败或超出限制');
        if(strlen($bytes)>$maxBytes)throw new StorageReadLimitExceeded();
        return $bytes;
    }

    private static function readShared(string $url, string $key, string $engine, int $tenant, int $maxBytes, int $timeout): string
    {
        if ($engine === 'qcloud') {
            $match = static function (array $config) use ($url, $key): ?array {
                $storage = (array)($config['engine']['qcloud'] ?? []);
                if (($config['default'] ?? '') !== 'qcloud' || !self::validCos($storage)) return null;
                $native = 'https://' . $storage['bucket'] . '.cos.' . $storage['region'] . '.myqcloud.com/' . $key;
                $configured = rtrim((string)($storage['domain'] ?? ''), '/') . '/' . $key;
                return $url === $native || $url === $configured ? $storage : null;
            };
            // Shared definitions contain public coordinates, but the publishing site's own bucket
            // may resolve privately. Credentials are used only for the exact configured COS object.
            $storage = $match(StorageConfigService::getStoredFileConfig($tenant, 'platform', 'qcloud'))
                ?? $match(StorageConfigService::getEffectiveConfig($tenant));
            if ($storage !== null) {
                $deadline = microtime(true) + $timeout;
                try {
                    return self::readCos($storage, $key, $maxBytes, $timeout);
                } catch (\Exception $error) {
                    OpenCallContext::rethrowLostAuthority($error);
                    $timeout = (int)ceil($deadline - microtime(true));
                    if ($timeout < 1) throw $error;
                }
            }
        }
        return OpenSafeHttp::get($url, $maxBytes, $timeout)['body'];
    }

    private static function validKey(string $key): bool
    {
        return str_starts_with($key, 'uploads/') && !str_contains($key, '//')
            && !preg_match('~[\x00-\x20\x7f\\\\%?#:]|(?:^|/)\.\.?(/|$)~', $key);
    }

    private static function configuration(array $receipt, int $tenant): array
    {
        $scope = (string)$receipt['storage_scope'];
        $engine = (string)$receipt['storage_engine'];
        $config = StorageConfigService::getStoredFileConfig($tenant, $scope, $engine);
        $storage = (array)($config['engine'][$engine] ?? []);
        if (($config['scope'] ?? '') !== $scope || ($config['default'] ?? '') !== $engine
            || rtrim((string)($storage['domain'] ?? ''), '/') !== rtrim((string)($receipt['storage_domain'] ?? ''), '/')) {
            throw new RuntimeException('素材原存储配置已变化，请重新上传');
        }
        return $storage;
    }

    /** Only the exact native COS URL of an authorized object may skip URL admission DNS checks. */
    public static function isNativeCosUrl(array $receipt, int $tenant, string $url): bool
    {
        if (($receipt['storage_engine'] ?? '') !== 'qcloud' || !in_array($receipt['storage_scope'] ?? '', ['tenant', 'platform'], true)
            || !self::validKey((string)($receipt['uri'] ?? ''))) {
            return false;
        }
        $parts = parse_url($url);
        if (!$parts || ($parts['scheme'] ?? '') !== 'https' || isset($parts['port'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment']) || !self::hasOnlyCosSigningParameters($url)
            || rawurldecode($parts['path'] ?? '') !== '/' . $receipt['uri']) {
            return false;
        }
        try {
            $storage = self::configuration($receipt, $tenant);
        } catch (RuntimeException $error) {
            OpenCallContext::rethrowLostAuthority($error);
            return false;
        }
        return self::validCos($storage) && strtolower($parts['host'] ?? '') === $storage['bucket'] . '.cos.' . $storage['region'] . '.myqcloud.com';
    }

    private static function validCos(array $storage): bool
    {
        return preg_match('/^[a-z0-9][a-z0-9-]{0,61}-[1-9][0-9]{4,19}$/D', (string)($storage['bucket'] ?? '')) === 1
            && preg_match('/^[a-z]{2}(?:-[a-z0-9]+){1,4}$/D', (string)($storage['region'] ?? '')) === 1
            && !empty($storage['access_key']) && !empty($storage['secret_key']);
    }

    private static function readCos(array $storage, string $key, int $maxBytes, int $timeout): string
    {
        $bucket = (string)($storage['bucket'] ?? '');
        $region = (string)($storage['region'] ?? '');
        if (!self::validCos($storage)) {
            throw new RuntimeException('素材原存储配置已变化，请重新上传');
        }
        // Read the owned key from the configured COS bucket, independently of its preview CDN.
        $client = new \Qcloud\Cos\Client(StorageOperationTimeout::cos(['operation_timeout' => $timeout]) + [
            'region' => $region,
            'scheme' => 'https',
            'credentials' => ['secretId' => $storage['access_key'], 'secretKey' => $storage['secret_key']],
        ]);
        $result = $client->getObject([
            'Bucket' => $bucket,
            'Key' => $key,
            'Range' => 'bytes=0-' . $maxBytes,
            '@http' => [
                'allow_redirects' => false,
                'verify' => true,
                'on_headers' => static function ($response) use ($maxBytes): void {
                    $length = $response->getHeaderLine('Content-Length');
                    $range = $response->getHeaderLine('Content-Range');
                    if (($length !== '' && !ctype_digit($length))
                        || ($range !== '' && !preg_match('~^bytes 0-[0-9]+/([0-9]+)$~D', $range, $match))) {
                        throw new RuntimeException('素材大小超出读取限制');
                    }
                    if ((int)$length > $maxBytes || ($range !== '' && (int)$match[1] > $maxBytes)) {
                        throw new StorageReadLimitExceeded();
                    }
                },
                'progress' => static function ($total, $downloaded) use ($maxBytes): void {
                    if ($total > $maxBytes || $downloaded > $maxBytes) throw new StorageReadLimitExceeded();
                },
            ],
        ]);
        return (string)($result['Body'] ?? '');
    }
}
