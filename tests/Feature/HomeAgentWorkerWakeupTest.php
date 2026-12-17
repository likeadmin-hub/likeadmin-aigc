<?php
declare(strict_types=1);

// No worker, database or running application's runtime directory is required.
require dirname(__DIR__,2).'/vendor/autoload.php';
require_once dirname(__DIR__,2).'/vendor/topthink/framework/src/helper.php';

use app\common\service\app\aigc_llm\agent\{AgentWorkerHealth as Health,AgentWorkerWakeup as Wakeup};

function check(bool $condition,string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$app=new think\App();
$base=sys_get_temp_dir().'/agent-wake-'.bin2hex(random_bytes(8)).'/';
$directory=$base.'home-agent-workers';
try {
    $app->setRuntimePath($base);
    $worker=new Health();
    check(Health::directory()===$directory,'Worker ignored the configured runtime');
    $before=Wakeup::marker();
    // MultiApp::setApp appends the active application's name to runtime_path().
    $app->http->name('api');
    $app->setRuntimePath($base.'api/');
    check(Health::directory()===$directory && count(Health::processes())===1,'API missed CLI heartbeat');
    Wakeup::notify();
    check(!is_dir($base.'api'),'Notification created its own private worker directory');
    $app->http->name('');
    $app->setRuntimePath($base);
    check($before!==Wakeup::marker() && strlen(Wakeup::marker())===16,'API notification did not reach CLI');
    $before=Wakeup::marker();
    Wakeup::notify($base.'missing');
    check(Wakeup::marker()===$before && !is_dir($base.'missing'),'Missing explicit directory fell through to default');
    $app->http->name('api');
    check(Health::directory()===$directory,'A non-suffixed custom runtime was stripped');
    echo "Home Agent API and CLI worker notification passed\n";
} finally {
    if (isset($worker)) $worker->close();
    if (is_file($directory.'/wakeup')) unlink($directory.'/wakeup');
    if (is_dir($directory)) rmdir($directory);
    if (is_dir($base)) rmdir($base);
}
