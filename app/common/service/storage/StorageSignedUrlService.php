<?php
declare(strict_types=1);

namespace app\common\service\storage;

use OSS\OssClient;
use Qcloud\Cos\Client as QcloudClient;
use Qiniu\Auth as QiniuAuth;
use RuntimeException;

/**
 * Resolves short-lived read URLs for storage engines explicitly configured as
 * private.  The URL is generated from server-side storage metadata only; a
 * browser never supplies a bucket, object key, credential, or expiry.
 *
 * Public storage remains on FileService's existing direct-URL path.  A
 * configured private engine fails closed instead of accidentally exposing an
 * unsigned object URL.
 */
final class StorageSignedUrlService
{
    private const TTL_SECONDS = 300;

    public static function resolve(string $uri, string $scope, string $engine, string $domain, ?int $tenantId = null): ?string
    {
        $engine = strtolower(trim($engine));
        if ($uri === '' || !in_array($engine, ['qiniu', 'aliyun', 'qcloud'], true)) {
            return null;
        }
        if ($scope === 'platform') {
            if ($tenantId > 0) {
                $asset = BuiltinMediaCatalog::fromReceipt(['uri'=>$uri, 'storage_scope'=>$scope, 'storage_engine'=>$engine, 'storage_domain'=>$domain]);
                if ($asset) {
                    $receipt = TenantBuiltinMedia::receipt($tenantId, $asset);
                    if (!$receipt) throw new RuntimeException('内置素材尚未同步到租户对象存储');
                    return TenantBuiltinMedia::url($receipt, $tenantId);
                }
            }
            $shared = \app\common\service\app\SharedInspirationMedia::url($uri, $engine, $domain);
            if ($shared !== null) return $shared;
        }
        $config = StorageConfigService::getStoredFileConfig($tenantId, $scope, $engine);
        $storage = (array)($config['engine'][$engine] ?? []);
        if (!self::privateAccess($storage)) {
            return null;
        }
        $key = ltrim($uri, '/');
        if ($key === '' || str_contains($key, "\0") || str_contains($key, '../')) {
            throw new RuntimeException('PRIVATE_MEDIA_URL_INVALID');
        }
        try {
            if (preg_match('#^https?://#i', $key)) {
                $key = self::keyFromStoredUrl($engine, $storage, $key);
                $domain = (string)($storage['domain'] ?? '');
            }
            return match ($engine) {
                'qiniu' => self::qiniu($storage, $key, $domain),
                'aliyun' => self::aliyun($storage, $key),
                'qcloud' => self::qcloud($storage, $key),
            };
        } catch (\Throwable $error) {
            // Never return an unsigned fallback for a private object.  Keep
            // detailed storage/credential diagnostics on the server only.
            throw new RuntimeException('PRIVATE_MEDIA_URL_UNAVAILABLE');
        }
    }

    private static function privateAccess(array $storage): bool
    {
        return (bool)($storage['private_access'] ?? $storage['private'] ?? false);
    }

    private static function qiniu(array $storage, string $key, string $domain): string
    {
        $base = self::url($domain ?: (string)($storage['domain'] ?? ''), $key);
        return (new QiniuAuth((string)$storage['access_key'], (string)$storage['secret_key']))
            ->privateDownloadUrl($base, self::TTL_SECONDS);
    }

    private static function aliyun(array $storage, string $key): string
    {
        $client = new OssClient((string)$storage['access_key'], (string)$storage['secret_key'], (string)$storage['domain'], true);
        return $client->signUrl((string)$storage['bucket'], $key, self::TTL_SECONDS, OssClient::OSS_HTTP_GET);
    }

    private static function qcloud(array $storage, string $key): string
    {
        $client = new QcloudClient([
            'region' => (string)$storage['region'],
            'scheme' => 'https',
            'credentials' => ['secretId' => (string)$storage['access_key'], 'secretKey' => (string)$storage['secret_key']],
        ]);
        return $client->getObjectUrl((string)$storage['bucket'], $key, '+' . self::TTL_SECONDS . ' seconds');
    }

    private static function keyFromStoredUrl(string $engine, array $storage, string $url): string
    {
        $source = parse_url($url);
        $path = $source['path'] ?? '';
        if (empty($source['host']) || isset($source['user']) || isset($source['pass']) || isset($source['fragment'])
            || !self::hasOnlySigningParameters($engine, $url)) {
            throw new RuntimeException('PRIVATE_MEDIA_URL_INVALID');
        }
        $domains = [(string)($storage['domain'] ?? '')];
        if ($engine === 'qcloud') {
            $domains[] = 'https://' . $storage['bucket'] . '.cos.' . $storage['region'] . '.myqcloud.com';
        }
        foreach ($domains as $base) {
            $origin = parse_url($base);
            if (strcasecmp($source['host'], $origin['host'] ?? '') !== 0 || ($source['port'] ?? null) !== ($origin['port'] ?? null)) {
                continue;
            }
            $prefix = rtrim($origin['path'] ?? '', '/') . '/';
            if (!str_starts_with($path, $prefix)) continue;

            $key = rawurldecode(substr($path, strlen($prefix)));
            if ($key !== '' && !str_starts_with($key, '/') && !preg_match('~[\x00-\x1f\x7f\\\\]|(?:^|/)\.{1,2}(?:/|$)~', $key)) {
                return $key;
            }
        }
        throw new RuntimeException('PRIVATE_MEDIA_URL_INVALID');
    }

    private static function hasOnlySigningParameters(string $engine, string $url): bool
    {
        if ($engine === 'qcloud') return ManagedStorageReader::hasOnlyCosSigningParameters($url);

        $allowed = $engine === 'qiniu' ? ['e', 'token'] : [
            'Expires', 'OSSAccessKeyId', 'Signature', 'security-token', 'x-oss-credential', 'x-oss-date',
            'x-oss-expires', 'x-oss-signature-version', 'x-oss-signature', 'x-oss-security-token', 'x-oss-additional-headers',
        ];
        foreach (explode('&', (string)parse_url($url, PHP_URL_QUERY)) as $parameter) {
            if ($parameter === '') continue;
            $name = rawurldecode(explode('=', $parameter, 2)[0]);
            if (!in_array($name, $allowed, true)) return false;
        }
        return true;
    }

    private static function url(string $domain, string $key): string
    {
        $domain = rtrim(trim($domain), '/');
        if (!preg_match('#^https?://#i', $domain)) {
            throw new RuntimeException('PRIVATE_MEDIA_URL_UNAVAILABLE');
        }
        return $domain . '/' . $key;
    }
}
