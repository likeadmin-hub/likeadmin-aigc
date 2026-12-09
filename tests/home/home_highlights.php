<?php
// Local integration check. All tenant changes run inside a rolled-back transaction.
require dirname(__DIR__, 2) . '/vendor/autoload.php';
(new \think\App(dirname(__DIR__, 2)))->initialize();

use app\common\model\TenantConfig;
use app\common\service\home\HomeHighlightsService;
use app\common\service\home\LatestNewsService;
use think\facade\Db;

function check($condition, $message) {
    if (!$condition) { throw new RuntimeException($message); }
    echo "PASS $message\n";
}

Db::startTrans();
try {
    $tenant = (int)Db::name('tenant')->order('id')->value('id');
    check($tenant > 0, 'test tenant exists');
    TenantConfig::where(['tenant_id' => $tenant, 'type' => 'system_default'])
        ->whereIn('name', ['home_banners', 'home_tools', 'latest_news'])->delete();
    $canvas = LatestNewsService::lists($tenant);
    $banners = LatestNewsService::lists($tenant, true, true);
    $stockPrefix = 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/';
    check(count($banners) === 2 && str_starts_with($banners[0]['media_url'], $stockPrefix) && str_starts_with($banners[1]['media_url'], $stockPrefix), 'own banner defaults');
    $customMedia = 'https://media.tenant.example/home/banner.webp';
    LatestNewsService::save($tenant, [array_replace($banners[0], ['media_url' => $customMedia])], true);
    check(LatestNewsService::lists($tenant, true, true)[0]['media_url'] === $customMedia, 'tenant banner overrides stock artwork');
    LatestNewsService::save($tenant, [array_replace($banners[0], ['enabled' => 0]), $banners[1]], true);
    check(count(LatestNewsService::lists($tenant, true, true)) === 1, 'disabled banner hidden');
    check(count(LatestNewsService::lists($tenant, false, true)) === 2, 'disabled banner remains editable');
    LatestNewsService::save($tenant, [], true);
    check(LatestNewsService::lists($tenant, true, true) === [], 'empty banners persist');
    check(LatestNewsService::lists($tenant) === $canvas, 'canvas configuration isolated');
    $catalogue = HomeHighlightsService::tools($tenant);
    $defaults = HomeHighlightsService::tools($tenant, true);
    check(count($defaults) === min(12, count($catalogue['options'])) && count($defaults) >= 2, 'defaults use available PC entries');
    $first = array_replace($defaults[1], ['title' => '测试标题', 'path' => '/forged']);
    HomeHighlightsService::saveTools($tenant, [$first, array_replace($defaults[0], ['enabled' => 0])]);
    $visible = HomeHighlightsService::tools($tenant, true);
    check(count($visible) === 1 && $visible[0]['title'] === '测试标题' && $visible[0]['path'] === $defaults[1]['path'], 'tenant copy, order, visibility and registry-owned route');
    try {
        HomeHighlightsService::saveTools($tenant, [$first, $first]);
        throw new LogicException('duplicate accepted');
    } catch (RuntimeException $e) { check(count(HomeHighlightsService::tools($tenant)['items']) === 2, 'invalid save preserves configuration'); }
    HomeHighlightsService::saveTools($tenant, []);
    check(HomeHighlightsService::tools($tenant, true) === [], 'empty tool selection persists');
    check(HomeHighlightsService::tools(0, true) === [], 'no tenant has no shortcuts');
} finally { Db::rollback(); }
