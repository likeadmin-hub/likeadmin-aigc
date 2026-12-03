<?php
declare(strict_types=1);

use app\common\service\app\aigc_depth_replication\DepthRuntime;

require dirname(__DIR__, 2) . '/app/common/service/app/aigc_depth_replication/DepthJobs.php';
require dirname(__DIR__, 2) . '/app/common/service/app/aigc_depth_replication/DepthRuntime.php';

function root_path(): string
{
    return $GLOBALS['depthFixture'] . '/';
}

function requireUnavailable(): void
{
    try {
        DepthRuntime::requireReady();
    } catch (InvalidArgumentException $failure) {
        if (str_contains($failure->getMessage(), '深度模型服务')) {
            return;
        }
        throw $failure;
    }
    throw new RuntimeException('Depth jobs were enabled without a current worker heartbeat');
}

$GLOBALS['depthFixture'] = sys_get_temp_dir() . '/depth-ready-' . bin2hex(random_bytes(6));
$directory = root_path() . 'runtime/depth_replication';
mkdir($directory, 0700, true);
$file = $directory . '/worker-ready.json';

try {
    requireUnavailable();
    file_put_contents($file, 'true');
    requireUnavailable();
    file_put_contents($file, json_encode(['checked_at' => time() - 600]));
    requireUnavailable();
    if (!DepthRuntime::startHeartbeat()) {
        throw new RuntimeException('Could not save the worker heartbeat');
    }
    DepthRuntime::requireReady();
    DepthRuntime::stopHeartbeat();
    requireUnavailable();
    echo "PASS depth service requires a fresh worker heartbeat and marks itself unavailable on shutdown\n";
} finally {
    if (is_file($file)) unlink($file);
    rmdir($directory);
    rmdir(dirname($directory));
    rmdir(root_path());
}
