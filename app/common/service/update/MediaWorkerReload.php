<?php
declare(strict_types=1);

namespace app\common\service\update;

final class MediaWorkerReload
{
    private const WORKERS = [
        'aigc_depth_replication' => 'depth-replication',
        'aigc_product_detail' => 'product-detail',
    ];
    private const TERMINATE = 15;

    public static function appCodes(): array
    {
        return array_keys(self::WORKERS);
    }

    private static function requestFile(string $site, string $worker): string
    {
        return $site . '/runtime/' . $worker . '-worker-reload.json';
    }

    public static function request(string $site, string $app, string $version): void
    {
        $file = self::requestFile($site, self::WORKERS[$app]);
        $temporary = tempnam(dirname($file), '.media-reload-');
        if ($temporary === false) {
            throw new \RuntimeException('无法记录工作进程重载请求');
        }
        try {
            $payload = json_encode(['version' => $version], JSON_THROW_ON_ERROR);
            if (file_put_contents($temporary, $payload) !== strlen($payload) || !rename($temporary, $file)) {
                throw new \RuntimeException('无法保存工作进程重载请求');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    // The existing periodic CLI entry runs under the supervisor's existing identity.
    // A web upgrade does not need access to the supervisor socket or to sudo.
    public static function processPending(string $site): void
    {
        if (PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_kill') || !function_exists('pcntl_async_signals')) {
            return;
        }
        $intent = @fopen($site . '/runtime/site-update-intent.lock', 'r');
        if (!$intent) {
            return;
        }
        try {
            if (!flock($intent, LOCK_SH | LOCK_NB) || is_file($site . '/runtime/direct-update-active.json')) {
                return;
            }
            foreach (self::WORKERS as $worker) {
                self::processRequest($site, $worker);
                // Signalling a sibling under the old unified launcher can restart the whole group.
                if ($worker === 'depth-replication' && is_file(self::requestFile($site, $worker))) {
                    foreach (self::workers($site, $worker) as $process) {
                        if ($process['legacy']) {
                            return;
                        }
                    }
                }
            }
        } finally {
            fclose($intent);
        }
    }

    private static function processRequest(string $site, string $worker): void
    {
        $request = self::requestFile($site, $worker);
        if (!is_file($request) || is_link($request) || !($pending = @fopen($request, 'r'))) {
            return;
        }
        try {
            clearstatcache(true, $request);
            if (!flock($pending, LOCK_EX | LOCK_NB) || @fileinode($request) !== (fstat($pending)['ino'] ?? null)) {
                return;
            }
            $version = json_decode((string)stream_get_contents($pending, 512), true)['version'] ?? '';
            $published = json_decode((string)@file_get_contents($site . '/upgrade/version.json'), true)['version'] ?? null;
            if (!is_string($version) || !preg_match('/^\d+\.\d+\.\d+$/D', $version) || $version !== $published) {
                return;
            }
            if (self::signalWorkers($site, $worker)) {
                unlink($request);
            }
        } finally {
            fclose($pending);
        }
    }

    private static function signalWorkers(string $site, string $worker): bool
    {
        $found = false;
        $signalled = true;
        $queueLock = null;
        try {
            foreach (self::workers($site, $worker) as ['process' => $process, 'file' => $file, 'args' => $args,
                'identity' => $identity, 'legacy' => $legacy]) {
                $found = true;
                if ($legacy && $worker === 'depth-replication' && $queueLock === null) {
                    // Older depth workers have no TERM handler. Signal only between jobs.
                    $path = $site . '/runtime/depth_replication/worker.lock';
                    $queueLock = is_link(dirname($path)) || is_link($path) ? false : @fopen($path, 'r');
                    if (!$queueLock || !flock($queueLock, LOCK_EX | LOCK_NB)) {
                        return false;
                    }
                }
                // A periodic runner without permission can leave the request for the site supervisor.
                if (self::identity($process) === $identity && @file_get_contents($file) === implode("\0", $args) . "\0"
                    && !@posix_kill((int)basename($process), self::TERMINATE) && is_dir($process)) {
                    $signalled = false;
                }
            }
            return $found && $signalled;
        } finally {
            if (is_resource($queueLock)) {
                fclose($queueLock);
            }
        }
    }

    private static function workers(string $site, string $worker): iterable
    {
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
            $args = explode("\0", rtrim((string)@file_get_contents($file), "\0"));
            if (!preg_match('/^php(?:\d+(?:\.\d+)*)?$/D', basename($args[0]))) {
                continue;
            }
            $command = array_search($worker . ':worker', $args, true);
            if ($command === false || $command < 2 || isset($args[$command + 1])) {
                continue;
            }
            $process = dirname($file);
            if (@readlink($process . '/exe') !== realpath(PHP_BINARY)) {
                continue;
            }
            $entry = $args[$command - 1];
            if (!str_starts_with($entry, '/')) {
                $cwd = @readlink($process . '/cwd');
                $entry = $cwd ? $cwd . '/' . $entry : '';
            }
            if (realpath($entry) !== $site . '/think') {
                continue;
            }
            $identity = self::identity($process);
            if ($identity === null) {
                continue;
            }
            $parent = '/proc/' . $identity[0] . '/cmdline';
            $launcher = explode("\0", (string)@file_get_contents($parent));
            $legacy = in_array($site . '/scripts/start-ai-task-worker.sh', $launcher, true);
            if (!$legacy && !in_array($site . '/scripts/start-' . $worker . '-worker.sh', $launcher, true)) {
                continue;
            }
            yield compact('process', 'file', 'args', 'identity', 'legacy');
        }
    }

    private static function identity(string $process): ?array
    {
        $status = (string)@file_get_contents($process . '/stat');
        $endOfName = strrpos($status, ') ');
        $fields = $endOfName === false ? [] : explode(' ', substr($status, $endOfName + 2));
        return isset($fields[19]) ? [$fields[1], $fields[19]] : null;
    }
}
