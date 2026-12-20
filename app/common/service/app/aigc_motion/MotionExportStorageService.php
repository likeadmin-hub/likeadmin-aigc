<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_motion;

use app\common\enum\FileEnum;
use app\common\model\file\TenantFile;
use app\common\service\ai\AiTaskResultStorageService;
use app\common\service\FileService;
use app\common\service\storage\Driver as StorageDriver;
use app\common\service\storage\StorageConfigService;
use think\facade\Log;

/**
 * Persists rendered Motion MP4 outputs into the tenant's configured storage engine
 * (OSS / COS / Qiniu / Local) following the platform/tenant storage & transfer policy.
 */
final class MotionExportStorageService
{
    /**
     * Transfer a rendered MP4 from local worker output or remote worker HTTP endpoint
     * into tenant-managed storage and record a TenantFile entry.
     *
     * @return array{url:string,uri:string,storage_scope:string,storage_engine:string,storage_domain:string,file_size:int}
     */
    public static function persistRenderedVideo(
        int $tenantId,
        int $userId,
        int $clipId,
        string $rawOutput,
        string $resolution = '1080p'
    ): array {
        $cleanRel = ltrim(trim($rawOutput), '/');
        if ($cleanRel === '') {
            throw new \RuntimeException('渲染任务未返回成片路径。');
        }
        if (str_contains($cleanRel, '..')) {
            throw new \RuntimeException('渲染成片路径非法。');
        }

        $tempToUnlink = null;
        $localExportRoot = rtrim(public_path(), '/\\') . '/uploads/motion_exports';
        $localCandidate = $localExportRoot . '/' . preg_replace('#^uploads/motion_exports/#', '', $cleanRel);

        if (is_file($localCandidate) && filesize($localCandidate) > 0) {
            $sourceFile = $localCandidate;
        } else {
            $sourceFile = self::downloadFromWorker($cleanRel);
            $tempToUnlink = $sourceFile;
        }

        try {
            $size = (int)@filesize($sourceFile);
            if ($size <= 1024) {
                throw new \RuntimeException('渲染成片文件为空或损坏。');
            }
            self::assertValidMp4Header($sourceFile);

            $config = AiTaskResultStorageService::resolveStorageConfig($tenantId);
            $storageScope = (string)($config['scope'] ?? 'tenant');
            $storageEngine = (string)($config['default'] ?? 'local');
            $storageDomain = StorageConfigService::getStorageDomain($config);

            $saveDir = 'uploads/aigc_motion/' . date('Ymd');
            $driver = new StorageDriver($config);
            $driver->setUploadFileByReal($sourceFile);
            if (!$driver->upload($saveDir)) {
                throw new \RuntimeException($driver->getError() ?: '成片转存至租户存储失败。');
            }

            $uri = $saveDir . '/' . str_replace('\\', '/', $driver->getFileName());
            $displayName = sprintf('motion_c%d_%s_%s.mp4', $clipId, strtolower($resolution), date('His'));

            TenantFile::create([
                'tenant_id' => $tenantId,
                'cid' => 0,
                'type' => FileEnum::VIDEO_TYPE,
                'name' => $displayName,
                'uri' => $uri,
                'storage_scope' => $storageScope,
                'storage_engine' => $storageEngine,
                'storage_domain' => $storageDomain,
                'source' => FileEnum::SOURCE_USER,
                'source_id' => $userId,
                'create_time' => time(),
            ]);

            $url = self::resolvePlayableUrl($uri, $storageEngine, $storageDomain);

            // Clean up transient local worker export once uploaded to remote cloud storage
            if ($storageEngine !== 'local' && is_file($localCandidate)) {
                @unlink($localCandidate);
            }

            return [
                'url' => $url,
                'uri' => $uri,
                'storage_scope' => $storageScope,
                'storage_engine' => $storageEngine,
                'storage_domain' => $storageDomain,
                'file_size' => $size,
            ];
        } finally {
            if ($tempToUnlink !== null && is_file($tempToUnlink)) {
                @unlink($tempToUnlink);
            }
        }
    }

    private static function downloadFromWorker(string $cleanRel): string
    {
        $endpoint = MotionRenderClient::resolveWorkerEndpoint();
        if (str_starts_with($cleanRel, 'http://') || str_starts_with($cleanRel, 'https://')) {
            $url = $cleanRel;
        } else {
            $base = rtrim($endpoint['base_url'], '/');
            $rel = preg_replace('#^uploads/motion_exports/#', '', $cleanRel);
            $url = $base . '/work/' . ltrim((string)$rel, '/');
        }

        $tmp = tempnam(sys_get_temp_dir(), 'motion_mp4_');
        if ($tmp === false) {
            throw new \RuntimeException('无法创建成片转存临时文件。');
        }
        $tmpPath = $tmp . '.mp4';
        @rename($tmp, $tmpPath);

        $fp = @fopen($tmpPath, 'wb');
        if (!$fp) {
            @unlink($tmpPath);
            throw new \RuntimeException('无法写入成片转存临时文件。');
        }

        $ch = curl_init($url);
        $headers = [];
        $token = $endpoint['token'];
        if ($token !== '') {
            $headers[] = 'X-Worker-Token: ' . $token;
        }
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 240,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        $ok = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        fclose($fp);

        if (!$ok || $httpCode < 200 || $httpCode >= 300) {
            @unlink($tmpPath);
            Log::warning('MotionExportStorageService download failed', [
                'url' => $url,
                'http_code' => $httpCode,
                'error' => $err,
            ]);
            throw new \RuntimeException("拉取渲染成片失败 (HTTP {$httpCode})，请检查渲染节点连通性。");
        }

        return $tmpPath;
    }

    private static function assertValidMp4Header(string $filePath): void
    {
        $fp = @fopen($filePath, 'rb');
        if (!$fp) {
            throw new \RuntimeException('无法读取渲染成片文件。');
        }
        $head = (string)fread($fp, 32);
        fclose($fp);
        if (!str_contains($head, 'ftyp')) {
            throw new \RuntimeException('渲染输出不是有效的 MP4 视频文件。');
        }
    }

    private static function resolvePlayableUrl(string $uri, string $storageEngine, string $storageDomain): string
    {
        $cleanUri = ltrim($uri, '/');
        if ($storageEngine !== 'local' && $storageDomain !== '') {
            return rtrim($storageDomain, '/') . '/' . $cleanUri;
        }
        $resolved = trim((string)FileService::getFileUrl($cleanUri));
        if ($resolved !== '' && (str_starts_with($resolved, 'http://') || str_starts_with($resolved, 'https://'))) {
            return $resolved;
        }
        return '/' . $cleanUri;
    }
}
