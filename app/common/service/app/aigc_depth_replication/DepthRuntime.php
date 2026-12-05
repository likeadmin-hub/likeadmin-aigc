<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_depth_replication;

final class DepthRuntime
{
    private const HEARTBEAT_INTERVAL = 15;
    private const MAX_AGE = 120;
    private static string $session = '';
    private static int $lastHeartbeat = 0;

    public static function python(): string
    {
        $home = getenv('DEPTH_MODEL_HOME') ?: '/opt/likeadmin-depth';
        $python = getenv('DEPTH_PYTHON') ?: $home . '/venv/bin/python';
        if (!is_executable($python) || !is_readable($home . '/small.pth')
            || !is_file($home . '/model/video_depth_anything/video_depth.py')) {
            throw new \InvalidArgumentException('深度模型服务正在准备或暂不可用，请稍后重试');
        }
        return $python;
    }

    public static function requireReady(): void
    {
        $record = self::readHeartbeat();
        $checked = $record['checked_at'] ?? 0;
        $now = time();
        if (!is_int($checked) || $checked > $now || $checked < $now - self::MAX_AGE) {
            throw new \InvalidArgumentException('深度模型服务正在准备或暂不可用，请稍后重试');
        }
    }

    public static function startHeartbeat(): bool
    {
        if (self::$session === '') {
            self::$session = bin2hex(random_bytes(16));
        }
        return self::heartbeat();
    }

    public static function heartbeat(): bool
    {
        if (self::$session === '') {
            return false;
        }
        $now = time();
        if ($now - self::$lastHeartbeat < self::HEARTBEAT_INTERVAL) {
            return true;
        }
        $file = self::statusFile();
        $temporary = @tempnam(dirname($file), '.depth-ready-');
        if ($temporary === false) {
            return false;
        }
        try {
            $payload = json_encode(['checked_at' => $now, 'session' => self::$session], JSON_THROW_ON_ERROR);
            if (dirname($temporary) !== dirname($file) || file_put_contents($temporary, $payload) !== strlen($payload)
                || !chmod($temporary, 0640) || !rename($temporary, $file)) {
                return false;
            }
            self::$lastHeartbeat = $now;
            return true;
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    public static function stopHeartbeat(): void
    {
        if (self::$session !== '' && (self::readHeartbeat()['session'] ?? '') === self::$session) {
            @unlink(self::statusFile());
        }
        self::$session = '';
        self::$lastHeartbeat = 0;
    }

    private static function readHeartbeat(): array
    {
        $file = self::statusFile();
        $record = is_link($file) ? null : json_decode((string)@file_get_contents($file, false, null, 0, 512), true);
        return is_array($record) ? $record : [];
    }

    private static function statusFile(): string
    {
        return dirname(DepthJobs::folder(0)) . '/worker-ready.json';
    }
}
