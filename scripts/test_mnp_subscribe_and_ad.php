<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

$app = new \think\App();
$app->initialize();

use app\common\enum\user\AccountLogEnum;
use app\common\service\wechat\MnpAdConfigService;
use app\common\service\wechat\MnpAdRewardService;
use app\common\service\wechat\MnpSchemaService;
use app\common\service\wechat\MnpSubscribeFormatter;
use app\common\service\wechat\MnpSubscribeService;
use app\common\service\wechat\MnpSubscribeTokenService;
use app\common\service\wechat\MnpSubscribeWechatClient;
use think\facade\Cache;
use think\facade\Db;

function assertEq($actual, $expected, string $label): void
{
    if ($actual !== $expected) {
        fwrite(STDERR, "FAIL [{$label}]: expected " . json_encode($expected, JSON_UNESCAPED_UNICODE) . ', got ' . json_encode($actual, JSON_UNESCAPED_UNICODE) . PHP_EOL);
        exit(1);
    }
    echo "PASS [{$label}]" . PHP_EOL;
}

function assertTrue($cond, string $label): void
{
    if (!$cond) {
        fwrite(STDERR, "FAIL [{$label}]: condition is false" . PHP_EOL);
        exit(1);
    }
    echo "PASS [{$label}]" . PHP_EOL;
}

// 1. Ensure schema tables exist
MnpSchemaService::ensureTables();
$prefix = (string)config('database.connections.mysql.prefix', 'la_');
foreach (['tenant_mnp_subscribe_template', 'tenant_mnp_subscribe_quota', 'tenant_mnp_subscribe_log', 'tenant_mnp_ad_reward_log'] as $tbl) {
    $exists = Db::query("SHOW TABLES LIKE '" . $prefix . $tbl . "'");
    assertTrue(!empty($exists), "table {$prefix}{$tbl} exists");
}

// 2. Test MnpSubscribeFormatter
$content = "订单编号:{{character_string1.DATA}}\n商品名称:{{thing2.DATA}}\n支付金额:{{amount3.DATA}}\n支付时间:{{time4.DATA}}\n状态:{{phrase5.DATA}}";
$fields = MnpSubscribeFormatter::parseTemplateFields($content);
assertEq(count($fields), 5, 'parseTemplateFields count');
assertEq($fields[0]['key'], 'character_string1', 'parse key 0');
assertEq($fields[0]['rule'], 'character_string', 'parse rule 0');

$mapping = MnpSubscribeFormatter::autoBuildMapping('pay_success', $content);
assertEq(count($mapping), 5, 'autoBuildMapping count');

$payload = MnpSubscribeFormatter::buildPayloadData($mapping, [
    'order_sn' => 'ORD-2026-ABCDEF1234567890123456789012345',
    'goods_name' => '这是一个超过二十个字的超级豪华算力充值大礼包测试套餐名称啊',
    'pay_amount' => '¥99.90元',
    'pay_time' => '2026-12-18 15:30:00',
    'remark' => '已支付成功状态超长测试',
]);
assertTrue(mb_strlen($payload['thing2']['value'], 'UTF-8') <= 20, 'thing max 20 chars');
assertTrue(mb_strlen($payload['phrase5']['value'], 'UTF-8') <= 5, 'phrase max 5 Chinese chars');
assertEq($payload['amount3']['value'], '¥99.90', 'amount formatted as ¥99.90');
assertTrue(strlen($payload['character_string1']['value']) <= 32, 'character_string max 32 bytes');

// 3. Test MnpSubscribeService with mocked WeChat transport on isolated tenant_id = 999901
$testTenantId = 999901;
$testUserId = 999901;
$testAppId = 'wx_test_999901';

$cleanup = static function () use ($testTenantId, $testUserId): void {
    Db::name('tenant_mnp_subscribe_template')->where('tenant_id', $testTenantId)->delete();
    Db::name('tenant_mnp_subscribe_quota')->where('tenant_id', $testTenantId)->delete();
    Db::name('tenant_mnp_subscribe_log')->where('tenant_id', $testTenantId)->delete();
    Db::name('tenant_mnp_ad_reward_log')->where('tenant_id', $testTenantId)->delete();
    Db::name('tenant_config')->where('tenant_id', $testTenantId)->whereIn('type', ['mnp_setting', 'mnp_subscribe', 'mnp_ad'])->delete();
    Db::name('user')->where('id', $testUserId)->delete();
    Db::name('user_auth')->where('user_id', $testUserId)->delete();
    Db::name('user_account_log')->where('user_id', $testUserId)->delete();
};
$cleanup();

$now = time();
MnpSubscribeTokenService::setTenantConfigValue($testTenantId, 'mnp_setting', 'app_id', $testAppId);
MnpSubscribeTokenService::setTenantConfigValue($testTenantId, 'mnp_setting', 'app_secret', 'secret_test_999901');
MnpSubscribeService::saveSettings($testTenantId, [
    'enabled' => 1,
    'miniprogram_state' => 'formal',
    'reject_cooldown_hours' => 12,
]);

Db::name('user')->insert([
    'id' => $testUserId,
    'tenant_id' => $testTenantId,
    'sn' => '999901',
    'nickname' => 'MnpTestUser',
    'account' => 'mnp_test_999901',
    'user_money' => 100.00,
    'create_time' => $now,
    'update_time' => $now,
]);
Db::name('user_auth')->insert([
    'tenant_id' => $testTenantId,
    'user_id' => $testUserId,
    'openid' => 'oTestOpenId999901',
    'terminal' => 1,
    'create_time' => $now,
    'update_time' => $now,
]);

$createdAdded = false;
MnpSubscribeWechatClient::setTransportHook(function (string $path, string $method, array $payload, string $url) use (&$createdAdded) {
    if (str_contains($path, 'gettemplate')) {
        $list = [
            [
                'priTmplId' => 'PRI_TMPL_PAY_REUSED',
                'title' => '支付成功通知',
                'content' => "订单编号:{{character_string1.DATA}}\n商品名称:{{thing2.DATA}}\n支付金额:{{amount3.DATA}}\n支付时间:{{time4.DATA}}",
                'example' => '',
                'type' => 2,
            ],
        ];
        if ($createdAdded) {
            $list[] = [
                'priTmplId' => 'PRI_TMPL_AI_CREATED',
                'title' => '任务完成通知',
                'content' => "任务名称:{{thing1.DATA}}\n任务状态:{{phrase2.DATA}}\n完成时间:{{time3.DATA}}",
                'example' => '',
                'type' => 2,
            ];
        }
        return ['errcode' => 0, 'data' => $list];
    }
    if (str_contains($path, 'getcategory')) {
        return ['errcode' => 0, 'data' => [['id' => 307, 'name' => '工具']]];
    }
    if (str_contains($path, 'getpubtemplatetitles')) {
        return [
            'errcode' => 0,
            'count' => 1,
            'data' => [
                ['tid' => 4567, 'title' => '任务完成通知', 'type' => 2, 'categoryId' => 307],
            ],
        ];
    }
    if (str_contains($path, 'getpubtemplatekeywords')) {
        return [
            'errcode' => 0,
            'data' => [
                ['kid' => 1, 'name' => '任务名称', 'rule' => 'thing'],
                ['kid' => 2, 'name' => '任务状态', 'rule' => 'phrase'],
                ['kid' => 3, 'name' => '完成时间', 'rule' => 'time'],
            ],
        ];
    }
    if (str_contains($path, 'addtemplate')) {
        $createdAdded = true;
        return ['errcode' => 0, 'priTmplId' => 'PRI_TMPL_AI_CREATED'];
    }
    if (str_contains($path, 'subscribe/send')) {
        return ['errcode' => 0, 'errmsg' => 'ok'];
    }
    return ['errcode' => 0];
});

// Mock stable_token HTTP hook so test never hits live WeChat endpoint
MnpSubscribeTokenService::setHttpPostHook(static fn(string $url, array $body) => [
    'access_token' => 'MOCK_ACCESS_TOKEN_999',
    'expires_in' => 7200,
]);

$setupRes = MnpSubscribeService::autoSetup($testTenantId, ['pay_success', 'ai_task_success']);
$outcomes = array_column($setupRes['results'], 'outcome', 'scene_key');
assertEq($outcomes['pay_success'] ?? '', 'reused', 'pay_success reused from my templates');
assertEq($outcomes['ai_task_success'] ?? '', 'created', 'ai_task_success created from public library');

// Verify public config for miniapp exposes grouped tmplIds
$pubCfg = MnpSubscribeService::publicConfigForMiniapp($testTenantId);
assertEq($pubCfg['enabled'], 1, 'subscribe public config enabled');
$payIds = array_column($pubCfg['groups']['payment'] ?? [], 'tmpl_id');
$aiIds = array_column($pubCfg['groups']['ai_task'] ?? [], 'tmpl_id');
assertTrue(in_array('PRI_TMPL_PAY_REUSED', $payIds, true), 'payment group exposes PRI_TMPL_PAY_REUSED');
assertTrue(in_array('PRI_TMPL_AI_CREATED', $aiIds, true), 'ai_task group exposes PRI_TMPL_AI_CREATED');

// Report user accept -> quota becomes 1
MnpSubscribeService::reportSubscribe($testTenantId, $testUserId, ['PRI_TMPL_PAY_REUSED' => 'accept']);
$quota = Db::name('tenant_mnp_subscribe_quota')->where(['tenant_id' => $testTenantId, 'user_id' => $testUserId, 'tmpl_id' => 'PRI_TMPL_PAY_REUSED'])->find();
assertEq((int)$quota['remain_count'], 1, 'quota incremented to 1');

// Enqueue & idempotency check
$logId1 = MnpSubscribeService::enqueue($testTenantId, $testUserId, 'pay_success', 'recharge', 'order_999', [
    'order_sn' => 'ORD999',
    'title' => '算力套餐',
    'amount' => '29.90',
    'time' => '2026-12-18 16:00:00',
], '/pages/index/index', false);
$logId2 = MnpSubscribeService::enqueue($testTenantId, $testUserId, 'pay_success', 'recharge', 'order_999', [
    'order_sn' => 'ORD999',
], null, false);
assertTrue((int)$logId1 > 0, 'enqueue returned valid logId');
assertEq($logId2, $logId1, 'duplicate biz_id returned existing logId idempotently');
assertEq((int)Db::name('tenant_mnp_subscribe_log')->where('tenant_id', $testTenantId)->count(), 1, 'only 1 subscribe log row created');

// Dispatch pending -> sends message and decrements quota to 0
$delivered = MnpSubscribeService::dispatchPending(10);
assertTrue(($delivered['sent'] ?? 0) >= 1, 'dispatchPending delivered message');
$logRow = Db::name('tenant_mnp_subscribe_log')->where('id', (int)$logId1)->find();
assertEq((int)$logRow['status'], MnpSubscribeService::STATUS_SENT, 'log marked sent');
$quotaAfter = Db::name('tenant_mnp_subscribe_quota')->where(['tenant_id' => $testTenantId, 'user_id' => $testUserId, 'tmpl_id' => 'PRI_TMPL_PAY_REUSED'])->find();
assertEq((int)$quotaAfter['remain_count'], 0, 'quota decremented to 0 after send');

// Second enqueue with 0 quota is skipped cleanly
$logId3 = MnpSubscribeService::enqueue($testTenantId, $testUserId, 'pay_success', 'recharge', 'order_1000', ['order_sn' => 'ORD1000']);
assertEq($logId3, null, 'enqueue skipped when quota is 0');

MnpSubscribeWechatClient::setTransportHook(null);
MnpSubscribeTokenService::setHttpPostHook(null);

// 4. Test MnpAdConfigService + MnpAdRewardService (anti-fraud + balance grant)
MnpAdConfigService::saveConfig($testTenantId, [
    'enabled' => 1,
    'vip_ad_free' => 1,
    'vip_keep_rewarded' => 1,
    'rewarded_video' => [
        'enabled' => 1,
        'unit_id' => 'adunit-reward-test',
        'grant_points_enabled' => 1,
        'allow_widget_override' => 1,
        'reward_points' => 15,
        'daily_limit' => 2,
        'cooldown_seconds' => 0,
        'min_watch_seconds' => 2,
    ],
    'slots' => [
        ['key' => 'home_banner', 'name' => '首页横幅', 'ad_type' => 'banner', 'unit_id' => 'adunit-banner-1', 'enabled' => 1],
    ],
]);
$adPub = MnpAdConfigService::publicConfigForMiniapp($testTenantId);
assertEq($adPub['enabled'], 1, 'ad config enabled');
assertEq($adPub['vip_ad_free'], 1, 'ad vip_ad_free enabled');
assertEq($adPub['slots_map']['home_banner']['unit_id'] ?? '', 'adunit-banner-1', 'ad public slots_map resolved');

$ticket1 = MnpAdRewardService::prepare($testTenantId, $testUserId, 'adunit-reward-test', '');
assertTrue(!empty($ticket1['ticket']), 'reward prepare issued ticket');
assertEq((float)$ticket1['reward_points'], 15.0, 'reward points match config');

// Too fast claim (< min_watch_seconds = 2) must be rejected
$tooFastRejected = false;
try {
    MnpAdRewardService::claim($testTenantId, $testUserId, $ticket1['ticket']);
} catch (\Throwable $e) {
    $tooFastRejected = true;
}
assertTrue($tooFastRejected, 'too-fast claim rejected by min_watch_seconds');

// Simulate watch duration >= 2s
Db::name('tenant_mnp_ad_reward_log')->where('ticket', $ticket1['ticket'])->update(['prepare_time' => time() - 5]);
$claim1 = MnpAdRewardService::claim($testTenantId, $testUserId, $ticket1['ticket']);
assertEq((float)$claim1['reward_points'], 15.0, 'reward claim granted 15 points');
assertEq((int)$claim1['remain_times'], 1, 'remaining times decremented to 1');

$userAfter = Db::name('user')->where('id', $testUserId)->find();
assertEq((float)$userAfter['user_money'], 115.0, 'user balance incremented from 100 to 115');

$acctLog = Db::name('user_account_log')->where(['user_id' => $testUserId, 'change_type' => AccountLogEnum::UM_INC_REWARD_AD])->find();
assertTrue(!empty($acctLog), 'user_account_log recorded with UM_INC_REWARD_AD (206)');

// Duplicate ticket claim must fail
$dupFailed = false;
try {
    MnpAdRewardService::claim($testTenantId, $testUserId, $ticket1['ticket']);
} catch (\Throwable $e) {
    $dupFailed = true;
}
assertTrue($dupFailed, 'duplicate ticket claim rejected');

// Second reward with widget override reaches daily_limit = 2; third prepare must fail
$ticket2 = MnpAdRewardService::prepare($testTenantId, $testUserId, 'adunit-reward-test', '', 20.0);
assertEq((float)$ticket2['reward_points'], 20.0, 'widget override reward points respected');
Db::name('tenant_mnp_ad_reward_log')->where('ticket', $ticket2['ticket'])->update(['prepare_time' => time() - 5]);
$claim2 = MnpAdRewardService::claim($testTenantId, $testUserId, $ticket2['ticket']);
assertEq((int)$claim2['remain_times'], 0, 'remaining times now 0');

$limitRejected = false;
try {
    MnpAdRewardService::prepare($testTenantId, $testUserId, 'adunit-reward-test', '');
} catch (\Throwable $e) {
    $limitRejected = true;
}
assertTrue($limitRejected, 'daily limit exceeded rejected');

$cleanup();

echo PHP_EOL . "ALL_MNP_TESTS_PASSED" . PHP_EOL;
