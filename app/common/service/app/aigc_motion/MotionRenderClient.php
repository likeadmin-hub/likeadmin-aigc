<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_motion;

use think\facade\Config;

/**
 * Lightweight HTTP client for the isolated aigc_motion Docker render worker.
 */
final class MotionRenderClient
{
    /**
     * Resolve active render worker endpoint and optional auth token.
     *
     * @return array{base_url:string,token:string}
     */
    public static function resolveWorkerEndpoint(): array
    {
        $defaultUrl = is_file('/.dockerenv') ? 'http://host.docker.internal:4190' : 'http://127.0.0.1:4190';
        $platformCfg = MotionConfigService::getPlatformConfig();
        $configured = trim((string)($platformCfg['worker_url'] ?? ''));
        $baseUrl = rtrim($configured !== '' ? $configured : (string)Config::get('aigc_motion.worker_url', $defaultUrl), '/');
        if ($baseUrl === 'http://127.0.0.1:4190' && is_file('/.dockerenv')) {
            $baseUrl = 'http://host.docker.internal:4190';
        }
        $token = trim((string)($platformCfg['worker_token'] ?? Config::get('aigc_motion.worker_token', '')));
        return ['base_url' => $baseUrl, 'token' => $token];
    }

    /**
     * Submit an allowlisted task to the isolated Worker (`POST /task`).
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public static function call(string $action, array $body): array
    {
        $endpoint = self::resolveWorkerEndpoint();
        $baseUrl = $endpoint['base_url'];
        $token = $endpoint['token'];
        $timeout = max(10, min(600, (int)Config::get('aigc_motion.timeout_seconds', 300)));

        $payload = json_encode(array_merge(['action' => $action], $body), JSON_UNESCAPED_UNICODE);
        if (!is_string($payload)) {
            throw new \RuntimeException('渲染请求序列化失败。');
        }

        $headers = ['Content-Type: application/json'];
        if ($token !== '') {
            $headers[] = 'X-Worker-Token: ' . $token;
        }

        $ch = curl_init($baseUrl . '/task');
        if ($ch === false) {
            throw new \RuntimeException('无法初始化渲染 Worker 连接。');
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => $timeout,
        ]);

        $raw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);
        curl_close($ch);

        if ($raw === false || $raw === '') {
            throw new \RuntimeException('渲染 Worker 暂不可用：' . ($curlErr !== '' ? $curlErr : '无响应'));
        }

        $decoded = json_decode((string)$raw, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException("渲染 Worker 返回非法响应 (HTTP {$httpCode})。");
        }
        if ($httpCode >= 400 || empty($decoded['ok'])) {
            $msg = (string)($decoded['error'] ?? "Worker error HTTP {$httpCode}");
            throw new \RuntimeException($msg);
        }

        return is_array($decoded['data'] ?? null) ? $decoded['data'] : [];
    }
}
