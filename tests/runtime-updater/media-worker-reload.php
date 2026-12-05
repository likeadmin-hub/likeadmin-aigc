<?php
declare(strict_types=1);

use app\common\service\update\MediaWorkerReload as Reload;

require dirname(__DIR__, 2) . '/app/common/service/update/MediaWorkerReload.php';

function requireState(bool $condition, string $error): void
{
    if (!$condition) {
        throw new RuntimeException($error);
    }
}

function waitForFile(string $path): void
{
    $deadline = microtime(true) + 5;
    do {
        if (file_exists($path)) {
            return;
        }
        usleep(20000);
    } while (microtime(true) < $deadline);
    throw new RuntimeException('Timed out waiting for ' . basename($path));
}

$fixture = sys_get_temp_dir() . '/media-reload-' . bin2hex(random_bytes(6));
$launchers = [];
$driver = <<<'PHP'
<?php
pcntl_async_signals(true);
$path = __DIR__ . '/runtime/' . $argv[1];
pcntl_signal(SIGTERM, static function () use ($path): void {
    file_put_contents($path . '.received', 'TERM');
    while (!file_exists($path . '.finish')) usleep(20000);
    exit(0);
});
touch($path . '.ready');
while (true) usleep(20000);
PHP;

try {
    foreach (['main', 'other'] as $name) {
        $site = $fixture . '/' . $name;
        mkdir($site . '/runtime', 0700, true);
        mkdir($site . '/runtime/depth_replication', 0700);
        mkdir($site . '/scripts', 0700);
        mkdir($site . '/upgrade', 0700);
        touch($site . '/runtime/site-update-intent.lock');
        file_put_contents($site . '/think', $driver);
        $launcher = $site . '/scripts/start-ai-task-worker.sh';
        file_put_contents($launcher, <<<'SH'
#!/bin/sh
"$1" "$2/think" product-detail:worker &
worker=$!
"$1" "$2/think" depth-replication:worker &
depth=$!
"$1" "$2/think" ai:task-worker &
other=$!
trap 'kill "$worker" "$depth" "$other" 2>/dev/null || true; wait; exit 0' TERM
wait
SH);
        $launchers[$name] = proc_open(['/bin/sh', $launcher, PHP_BINARY, $site], [], $pipes);
        requireState(is_resource($launchers[$name]), 'Failed to start test supervisor child');
        waitForFile($site . '/runtime/product-detail:worker.ready');
        waitForFile($site . '/runtime/depth-replication:worker.ready');
        waitForFile($site . '/runtime/ai:task-worker.ready');
    }

    $site = $fixture . '/main';
    $received = $site . '/runtime/product-detail:worker.received';
    $request = $site . '/runtime/product-detail-worker-reload.json';
    file_put_contents($site . '/upgrade/version.json', '{"version":"1.0.456"}');
    Reload::request($site, 'aigc_product_detail', '1.0.457');
    Reload::processPending($site);
    requireState(is_file($request) && !is_file($received), 'An uncommitted version triggered a signal');

    $lock = fopen($site . '/runtime/site-update-intent.lock', 'r+');
    requireState(flock($lock, LOCK_EX), 'Failed to take writer lease');
    file_put_contents($site . '/upgrade/version.json', '{"version":"1.0.457"}');
    Reload::processPending($site);
    requireState(is_file($request) && !is_file($received), 'The site was signalled under an update lease');
    fclose($lock);

    $depthRequest = $site . '/runtime/depth-replication-worker-reload.json';
    $depthReceived = $site . '/runtime/depth-replication:worker.received';
    Reload::request($site, 'aigc_depth_replication', '1.0.457');
    $queue = fopen($site . '/runtime/depth_replication/worker.lock', 'c');
    requireState(flock($queue, LOCK_EX), 'Failed to take depth job lease');
    Reload::processPending($site);
    requireState(is_file($depthRequest) && !is_file($depthReceived), 'A busy legacy depth worker was signalled');
    requireState(is_file($request) && !is_file($received), 'The legacy group could restart while processing depth');
    fclose($queue);

    Reload::processPending($site);
    waitForFile($received);
    waitForFile($depthReceived);
    requireState(!is_file($request), 'The successful reload request was not consumed');
    requireState(!is_file($depthRequest), 'The successful depth reload request was not consumed');
    requireState(!is_file($site . '/runtime/ai:task-worker.received'), 'A sibling worker was signalled');
    requireState(!is_file($fixture . '/other/runtime/product-detail:worker.received'), 'Another site was signalled');
    requireState(!is_file($fixture . '/other/runtime/depth-replication:worker.received'), 'Another site depth worker was signalled');
    touch($site . '/runtime/product-detail:worker.finish');
    touch($site . '/runtime/depth-replication:worker.finish');
    echo "PASS media reload waits for the committed version and for legacy depth jobs, and only signals the affected site\n";
} finally {
    foreach ($launchers as $name => $process) {
        foreach (['product-detail:worker', 'depth-replication:worker', 'ai:task-worker'] as $command) {
            touch($fixture . '/' . $name . '/runtime/' . $command . '.finish');
        }
        if (is_resource($process)) {
            proc_terminate($process);
            proc_close($process);
        }
    }
    if (is_dir($fixture)) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($fixture);
    }
}
