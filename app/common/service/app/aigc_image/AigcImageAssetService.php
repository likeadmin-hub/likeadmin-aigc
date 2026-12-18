<?php

namespace app\common\service\app\aigc_image;

use app\common\enum\FileEnum;
use app\common\model\file\TenantFile;
use app\common\service\storage\Driver as StorageDriver;
use app\common\service\storage\StorageConfigService;
use Exception;

class AigcImageAssetService
{
    public static function persistGeneratedImage(string $url, int $tenantId, int $userId = 0, bool $safeDownload = false, int $maximumPixels = 0, ?array $storageConfig = null, int $resultAssetId = 0): array
    {
        $safeDownload=$safeDownload||$maximumPixels>0;
        if (str_starts_with($url, 'data:image/')) {
            return self::persistDataUri($url, $tenantId, $userId, $safeDownload,$maximumPixels,$storageConfig,$resultAssetId);
        }
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return self::persistRemoteUrl($url, $tenantId, $userId, $safeDownload,$maximumPixels,$storageConfig,$resultAssetId);
        }
        return ['uri' => $url, 'width' => 0, 'height' => 0, 'stored' => false];
    }

    /** SVG is an explicit output format and must pass the static-image sanitizer before storage. */
    public static function persistGeneratedSvg(string $url, int $tenantId, int $userId = 0, ?array $storageConfig = null): array
    {
        if (str_starts_with($url, 'data:')) {
            if (strlen($url) > 6990600 || !preg_match('~^data:image/svg\+xml;base64,([a-zA-Z0-9+/=]+)$~D', $url, $parts)) {
                throw new Exception('生成 SVG 格式或大小无效');
            }
            $bytes = base64_decode($parts[1], true);
            if ($bytes === false) throw new Exception('生成 SVG 解码失败');
        } else {
            $bytes = \app\common\service\open_platform\OpenSafeHttp::get($url, 5 * 1024 * 1024)['body'];
        }
        $clean = \app\common\service\storage\SvgSanitizer::sanitize($bytes);
        return self::persistBinary($clean, $tenantId, $userId, 'svg', storageConfig: $storageConfig, verifiedSvg: true);
    }

    /** Byte measurement only: never uploads, rewrites a URL or creates a file row. */
    public static function measureGeneratedImage(string $url, int $maximumPixels): array
    {
        if($maximumPixels<1)throw new Exception('缺少冻结像素上限');
        if(str_starts_with($url,'data:image/')){
            if(strlen($url)>27962112||!preg_match('/^data:image\/[a-zA-Z0-9.+-]+;base64,(.+)$/D',$url,$m))throw new Exception('生成图片格式或大小无效');
            $content=base64_decode($m[1],true);if($content===false)throw new Exception('生成图片解析失败');
        }else $content=\app\common\service\open_platform\OpenSafeHttp::get($url,20971520)['body'];
        $info=self::verifiedImageInfo($content,$maximumPixels);
        return ['width'=>(int)$info[0],'height'=>(int)$info[1]];
    }

    private static function persistRemoteUrl(string $url, int $tenantId, int $userId, bool $safeDownload, int $maximumPixels = 0, ?array $storageConfig = null, int $resultAssetId = 0): array
    {
        $context = stream_context_create([
            'http' => [
                'timeout' => 25,
                'follow_location' => 1,
                'ignore_errors' => true,
                'header' => "User-Agent: LikeAdminAigcImage/1.0\r\n",
            ],
        ]);
        $openDownload=$safeDownload||\app\common\service\open_platform\OpenCallContext::active()?\app\common\service\open_platform\OpenSafeHttp::get($url,20971520):null;
        $content = $openDownload!==null?$openDownload['body']:@file_get_contents($url, false, $context);
        if ($content === false || $content === '') {
            throw new Exception('生成图片下载失败');
        }
        return self::persistBinary($content, $tenantId, $userId, self::extensionFromUrl($url, $content), $safeDownload,$maximumPixels,$storageConfig,$resultAssetId);
    }

    private static function persistDataUri(string $dataUri, int $tenantId, int $userId, bool $verifyOutput = false, int $maximumPixels = 0, ?array $storageConfig = null, int $resultAssetId = 0): array
    {
        if (!preg_match('/^data:image\/([a-zA-Z0-9.+-]+);base64,(.+)$/', $dataUri, $matches)) {
            throw new Exception('生成图片格式错误');
        }
        $content = base64_decode($matches[2], true);
        if ($content === false || $content === '') {
            throw new Exception('生成图片解析失败');
        }
        $ext = strtolower($matches[1]);
        return self::persistBinary($content, $tenantId, $userId, $ext === 'jpeg' ? 'jpg' : $ext, $verifyOutput,$maximumPixels,$storageConfig,$resultAssetId);
    }

    private static function persistBinary(string $content, int $tenantId, int $userId, string $ext, bool $verifyOutput = false, int $maximumPixels = 0, ?array $storageConfig = null, int $resultAssetId = 0, bool $verifiedSvg = false): array
    {
        $verifiedSize=$verifyOutput?self::verifiedImageInfo($content,$maximumPixels):null;
        if($verifiedSize!==null)$ext=['image/png'=>'png','image/jpeg'=>'jpg','image/webp'=>'webp','image/gif'=>'gif'][$verifiedSize['mime']];
        $ext = $verifiedSvg ? 'svg' : (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true) ? $ext : 'png');
        $tmp = tempnam(sys_get_temp_dir(), 'aigc_image_');
        if ($tmp === false) {
            throw new Exception('生成图片临时文件创建失败');
        }
        $tmpPath = $tmp . '.' . $ext;
        @rename($tmp, $tmpPath);
        file_put_contents($tmpPath, $content);
        $size = $verifiedSize ?? (@getimagesize($tmpPath) ?: []);
        try {
            $stored = $resultAssetId > 0
                ? \app\common\service\ai\AiTaskManagedFileService::persist($tmpPath, $resultAssetId, $tenantId, $userId, $storageConfig ?? \app\common\service\ai\AiTaskResultStorageService::resolveStorageConfig($tenantId), ['width' => (int)($size[0] ?? 0), 'height' => (int)($size[1] ?? 0)])
                : self::uploadLocalFile($tmpPath, $tenantId, $userId,$storageConfig);
        } finally {
            @unlink($tmpPath);
        }
        if ($resultAssetId > 0) return $stored;
        return array_intersect_key($stored, array_flip(['checksum', 'file_size', 'file_id'])) + [
            'uri' => $stored['uri'],
            'width' => (int)($size[0] ?? 0),
            'height' => (int)($size[1] ?? 0),
            'stored' => true,
            'storage_scope' => $stored['storage_scope'],
            'storage_engine' => $stored['storage_engine'],
            'storage_domain' => $stored['storage_domain'],
        ];
    }

    private static function verifiedImageInfo(string $content, int $maximumPixels = 0): array
    {
        $info=strlen($content)<=20971520?@getimagesizefromstring($content):false;
        if(!$info||($info[0]??0)<1||($info[1]??0)<1||!in_array($info['mime']??'', ['image/png','image/jpeg','image/webp','image/gif'],true))
            throw new Exception('生成图片不是可核验的图片内容');
        if($maximumPixels>0&&$info[0]*$info[1]>$maximumPixels)throw new Exception('实际图片像素超过冻结合同上限，请核查');
        return $info;
    }

    private static function uploadLocalFile(string $filePath, int $tenantId, int $userId, ?array $storageConfig = null): array
    {
        $config = $storageConfig ?? \app\common\service\ai\AiTaskResultStorageService::resolveStorageConfig($tenantId);
        $saveDir = 'uploads/aigc_image/' . date('Ymd');
        $driver = new StorageDriver($config);
        $driver->setUploadFileByReal($filePath);
        if (!$driver->upload($saveDir)) {
            throw new Exception($driver->getError() ?: '生成图片保存失败');
        }
        $uri = $saveDir . '/' . str_replace('\\', '/', $driver->getFileName());
        $scope = (string)($config['scope'] ?? 'tenant');
        $engine = (string)($config['default'] ?? 'local');
        $domain = (string)StorageConfigService::getStorageDomain($config);
        TenantFile::create([
            'tenant_id' => $tenantId,
            'cid' => 0,
            'type' => FileEnum::IMAGE_TYPE,
            'name' => basename($uri),
            'uri' => $uri,
            'storage_scope' => $scope,
            'storage_engine' => $engine,
            'storage_domain' => $domain,
            'source' => FileEnum::SOURCE_USER,
            'source_id' => $userId,
            'create_time' => time(),
        ]);
        return [
            'uri' => $uri,
            'storage_scope' => $scope,
            'storage_engine' => $engine,
            'storage_domain' => $domain,
        ];
    }

    private static function extensionFromUrl(string $url, string $content): string
    {
        $pathExt = strtolower(pathinfo((string)parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION));
        if ($pathExt !== '') {
            return $pathExt;
        }
        $info = @getimagesizefromstring($content);
        $mime = strtolower((string)($info['mime'] ?? ''));
        return match ($mime) {
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            default => 'png',
        };
    }
}
