<?php
// Local integration check. Announcement settings and image fixtures are rolled back together.
require dirname(__DIR__, 2) . '/vendor/autoload.php';
$app = new \think\App(dirname(__DIR__, 2));
$app->initialize();

use app\common\model\TenantConfig;
use app\common\service\home\WorkspaceAnnouncementService as Announcements;
use app\common\service\home\LatestNewsService;
use think\facade\Db;

function check($value, string $message): void {
    if (!$value) throw new LogicException($message);
    echo "PASS $message\n";
}
function rejects(callable $action): bool {
    try { $action(); } catch (RuntimeException $e) { return true; }
    return false;
}
Db::startTrans();
try {
    $tenant = (int)Db::name('tenant')->order('id')->value('id');
    check($tenant > 0, 'local tenant available');
    $other = $tenant + 1000000;
    TenantConfig::where(['tenant_id'=>$tenant, 'type'=>'workspace_announcement'])->delete();
    $read = fn(bool $public = true) => (array)Announcements::lists($tenant, $public)['pages'];
    $news = LatestNewsService::lists($tenant);
    check($read() === [] && count($read(false)) === 4, 'four disabled editor defaults on existing installs');
    $fixture = ['tenant_id'=>$tenant, 'type'=>10, 'source'=>0, 'name'=>'announcement-fixture.png', 'uri'=>'uploads/announcement-fixture.png', 'storage_engine'=>'local'];
    $image = Db::name('tenant_file')->insertGetId($fixture);
    $foreignImage = Db::name('tenant_file')->insertGetId(array_replace($fixture, ['tenant_id'=>$other]));
    $video = Db::name('tenant_file')->insertGetId(array_replace($fixture, ['type'=>20]));
    $item = ['enabled'=>1, 'title'=>'新公告', 'button_text'=>'了解详情', 'link'=>'/ai/tools', 'background_color'=>'#Aa1122', 'text_color'=>'#ffffff', 'background_id'=>$image];
    foreach (['create','tools','canvas','drama'] as $page) Announcements::save($tenant, $page, $item);
    $pages = $read();
    check(count($pages) === 4 && str_contains($pages['create']['background_url'], 'announcement-fixture.png') && $pages['create']['background_color'] === '#aa1122', 'all pages, image and colors round-trip');
    $gradient = ['background_mode'=>'gradient', 'gradient_start'=>'#FF5500', 'gradient_end'=>'#221177', 'gradient_angle'=>135];
    Announcements::save($tenant, 'drama', array_replace($item, $gradient));
    $pages = $read();
    check($pages['drama']['background_mode'] === 'gradient' && $pages['drama']['gradient_angle'] === 135
        && $pages['drama']['gradient_start'] === '#ff5500' && $pages['drama']['gradient_end'] === '#221177'
        && $pages['drama']['background_url'] !== '' && $pages['tools']['background_mode'] === 'solid', 'gradient, image and page isolation');
    $revision = $pages['create']['revision'];
    $legacy = $pages['create'];
    unset($legacy['countdown_end_at'], $legacy['revision'], $legacy['background_url']);
    check(substr(hash('sha256', json_encode($legacy)), 0, 24) === $revision, 'legacy untimed dismissal retained');
    $deadline = time() + 86400;
    Announcements::save($tenant, 'create', $item + ['countdown_end_at'=>$deadline]);
    check($read()['create']['countdown_end_at'] === $deadline && $read()['create']['revision'] !== $revision, 'scheduled deadline round-trips and renews the notice');
    Announcements::save($tenant, 'create', $item + ['countdown_end_at'=>time() - 1]);
    check(!isset($read()['create']) && $read(false)['create']['enabled'] && $read()['tools'] === $pages['tools'], 'expired notice stays editable and expires only on its own page');
    Announcements::save($tenant, 'create', $item);
    check($read()['create']['revision'] === $revision, 'unchanged saves preserve dismissal');
    Announcements::save($tenant, 'create', array_replace($item, ['title'=>'更新公告', 'background_id'=>0, 'link'=>'https://example.com/news']));
    check($read()['create']['revision'] !== $revision && $read()['create']['background_url'] === '' && $read()['drama'] === $pages['drama'], 'updates renew only the affected banner');
    Announcements::save($tenant, 'canvas', array_replace($item, ['enabled'=>0]));
    check(!isset($read()['canvas']) && $read(false)['canvas']['title'] === '新公告', 'disabled banner private but editable');
    check((array)Announcements::lists($other,true)['pages'] === [] && (array)Announcements::lists(0,true)['pages'] === [], 'tenant isolation and missing tenant');
    foreach ([['background_id'=>$foreignImage], ['background_id'=>$video], ['link'=>'javascript:bad'], ['link'=>'/\\example.com'], ['link'=>'//example.com'], ['text_color'=>'url(bad)'], ['gradient_end'=>'invalid'], ['gradient_angle'=>361], ['countdown_end_at'=>-1], ['countdown_end_at'=>1700000000000], ['countdown_end_at'=>'invalid'], ['background_mode'=>'other'], ['title'=>''], ['button_text'=>'']] as $invalid) {
        check(rejects(fn() => Announcements::save($tenant,'tools',array_replace($item,$invalid))), 'invalid setting rejected: ' . array_key_first($invalid));
    }
    check(rejects(fn() => Announcements::save($tenant, 'other', $item)), 'unrecognized page rejected');
    check($read()['tools'] === $pages['tools'] && LatestNewsService::lists($tenant) === $news, 'failed saves preserve valid settings and legacy news');
} finally {
    Db::rollback();
}
