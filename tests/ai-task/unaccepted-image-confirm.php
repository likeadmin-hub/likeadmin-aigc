<?php
// Rollback-only check: ambiguous image submit -> admin confirms unaccepted -> reservation released, task failed.
require dirname(__DIR__, 2) . '/vendor/autoload.php';
(new think\App())->initialize();
use think\facade\Db;
use app\common\model\ai\{AiAppTask, AiConsumptionLog};
use app\common\service\ai\AiTaskOperationService as Ops;
function check($ok, $why) { if (!$ok) throw new RuntimeException($why); echo "ok  $why\n"; }
$cfg = config('database.connections.mysql');
check(in_array($cfg['hostname'], ['127.0.0.1', 'localhost'], true) && $cfg['database'] === 'z_cn', 'local z_cn database');
$decision = new ReflectionMethod(Ops::class, 'decision');
Db::startTrans();
try {
    $c = AiConsumptionLog::where(['provider' => 'power_market', 'protocol' => 'image_generate', 'app_code' => 'aigc_image'])
        ->where('app_task_id', '>', 0)->order('id', 'desc')->findOrEmpty();
    check(!$c->isEmpty(), 'found an existing image consumption to use as fixture');
    $task = AiAppTask::findOrEmpty((int)$c['app_task_id']);
    $imageTaskId = (int)Db::name('aigc_image_task')->where('app_task_id', (int)$c['app_task_id'])->value('id');
    check($imageTaskId > 0, 'linked aigc_image_task exists');
    $old = time() - 3600;
    Db::name('ai_consumption_log')->where('id', $c['id'])->update(['run_status' => 'pending_confirmation', 'billing_status' => 'reserved',
        'upstream_task_id' => '', 'upstream_request_id' => '', 'response_summary' => '{}', 'reserved_tenant_cost' => 0, 'reserved_user_price' => 0, 'update_time' => $old]);
    Db::name('aigc_image_task')->where('id', $imageTaskId)->update(['status' => 'pending_confirmation', 'provider' => 'power_market']);
    $target = ['type' => 'app_task', 'tenant_id' => (int)$c['tenant_id'], 'app_task_id' => (int)$c['app_task_id'], 'consumption_id' => (int)$c['id'],
        'business_table' => 'aigc_image_task', 'business_id' => $imageTaskId, 'action_code' => '', 'app_code' => 'aigc_image',
        'status' => (string)$task['status'], 'run_status' => 'pending_confirmation', 'billing_status' => 'reserved', 'upstream_task_id' => ''];
    check($decision->invoke(null, $target, 'fail')['allowed'] === true, 'stale ambiguous submit may be confirmed unaccepted');
    Db::name('ai_consumption_log')->where('id', $c['id'])->update(['update_time' => time()]);
    check($decision->invoke(null, $target, 'fail')['allowed'] === false, 'fresh ambiguous submit (< 30 min) is refused');
    Db::name('ai_consumption_log')->where('id', $c['id'])->update(['update_time' => $old, 'upstream_task_id' => 'task_x']);
    check($decision->invoke(null, $target, 'fail')['allowed'] === false, 'submit with supplier task ID is refused');
    Db::name('ai_consumption_log')->where('id', $c['id'])->update(['upstream_task_id' => '', 'response_summary' => '{"token_meter_receipt":{"id":1}}']);
    check($decision->invoke(null, $target, 'fail')['allowed'] === false, 'submit with supplier receipt is refused');
    Db::name('ai_consumption_log')->where('id', $c['id'])->update(['response_summary' => '{}']);
    check($decision->invoke(null, ['app_code' => 'aigc_video', 'business_table' => 'aigc_video_task'] + $target, 'fail')['allowed'] === false, 'other apps keep the original refusal');
    $fail = new ReflectionMethod(Ops::class, 'failUnacceptedImage');
    $fail->invoke(null, $target);
    $after = AiConsumptionLog::findOrEmpty((int)$c['id']);
    check($after['run_status'] === 'failed' && $after['billing_status'] === 'refunded' && $after['error_code'] === 'admin_confirmed_unaccepted', 'consumption failed and reservation refunded');
    check(Db::name('aigc_image_task')->where('id', $imageTaskId)->value('status') === 'failed', 'user-facing image task now failed (deletable)');
    echo "PASS admin unaccepted-image confirmation\n";
} finally { Db::rollback(); }
