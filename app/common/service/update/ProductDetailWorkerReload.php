<?php
declare(strict_types=1);

namespace app\common\service\update;

final class ProductDetailWorkerReload
{
    private const REQUEST = '/runtime/product-detail-worker-reload.json';
    private const TERMINATE = 15;

    public static function request(string $site, string $version): void
    {
        $file = $site . self::REQUEST;
        $temporary = tempnam(dirname($file), '.aplus-reload-');
        if ($temporary === false) {
            throw new \RuntimeException('无法记录 A+ 守护进程重载请求');
        }
        try {
            $payload = json_encode(['version' => $version], JSON_THROW_ON_ERROR);
            if (file_put_contents($temporary, $payload) !== strlen($payload) || !rename($temporary, $file)) {
                throw new \RuntimeException('无法保存 A+ 守护进程重载请求');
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
        $request = $site . self::REQUEST;
        if (PHP_OS_FAMILY !== 'Linux' || !function_exists('posix_kill') || !function_exists('pcntl_async_signals')
            || !is_file($request) || is_link($request)) {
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
            $pending = @fopen($request, 'r');
            if (!$pending) {
                return;
            }
            try {
                clearstatcache(true, $request);
                if (!flock($pending, LOCK_EX | LOCK_NB) || @fileinode($request) !== fstat($pending)['ino']) {
                    return;
                }
                $version = json_decode((string)stream_get_contents($pending, 512), true)['version'] ?? '';
                $published = json_decode((string)@file_get_contents($site . '/upgrade/version.json'), true)['version'] ?? null;
                if (!is_string($version) || !preg_match('/^\d+\.\d+\.\d+$/D', $version) || $version !== $published) {
                    return;
                }
                if (self::signalWorkers($site)) {
                    unlink($request);
                }
            } finally {
                fclose($pending);
            }
        } finally {
            fclose($intent);
        }
    }

    private static function signalWorkers(string $site): bool
    {
        $found = false;
        $signalled = true;
        foreach (glob('/proc/[0-9]*/cmdline') ?: [] as $file) {
            $args = explode("\0", rtrim((string)@file_get_contents($file), "\0"));
            if (!preg_match('/^php(?:\d+(?:\.\d+)*)?$/D', basename($args[0]))) {
                continue;
            }
            $command = array_search('product-detail:worker', $args, true);
            if ($command === false || $command < 2 || in_array('--once', $args, true)) {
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
            if (!in_array($site . '/scripts/start-ai-task-worker.sh', $launcher, true)
                && !in_array($site . '/scripts/start-product-detail-worker.sh', $launcher, true)) {
                continue;
            }
            $found = true;
            // If an unprivileged periodic runner cannot signal the old worker,
            // leave the request for the site's existing privileged runner.
            if (self::identity($process) === $identity && @file_get_contents($file) === implode("\0", $args) . "\0"
                && !@posix_kill((int)basename($process), self::TERMINATE) && is_dir($process)) {
                $signalled = false;
            }
        }
        return $found && $signalled;
    }

    private static function identity(string $process): ?array
    {
        $status = (string)@file_get_contents($process . '/stat');
        $endOfName = strrpos($status, ') ');
        $fields = $endOfName === false ? [] : explode(' ', substr($status, $endOfName + 2));
        return isset($fields[19]) ? [$fields[1], $fields[19]] : null;
    }
}
