<?php
declare(strict_types=1);

use app\common\service\app\aigc_llm\agent\{AgentSessionHistory as History, AgentStore, AgentWorkspaceScope, CreativeProjects};
use app\common\service\app\aigc_llm\AigcLlmService;
use think\facade\Db;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
(new think\App())->initialize();
set_exception_handler(static function (Throwable $error) {
    fwrite(STDERR, basename($error->getFile()).':'.$error->getLine().' '.$error->getMessage().PHP_EOL);
    exit(1);
});
function checkSessions(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
}
$db = config('database.connections.mysql');
checkSessions(PHP_SAPI === 'cli' && $db['hostname'] === '127.0.0.1' && in_array($db['database'], ['x_cn','z_cn'], true), 'local rollback only');
request()->tenantId = 1;
$user = random_int(900000000, 999999999);
request()->userId = $user;
Db::startTrans();
try {
    $base = ['tenant_id'=>1, 'user_id'=>$user, 'create_time'=>time(), 'update_time'=>time(), 'delete_time'=>0];
    $add = static fn(array $data) => (int)Db::name('aigc_llm_session')->insertGetId($data + $base + ['title'=>'阅读记录','last_message_at'=>500]);
    $ids = [];
    for ($i=0; $i<63; $i++) {
        $ids[] = $add(['title'=>'阅读记录 '.$i, 'last_message_at'=>$i===0 ? 0 : 100]);
    }
    $ids[] = $add(['last_message_at'=>10]);
    $foreign = $add(['user_id'=>$user+1]);
    $add(['tenant_id'=>2]);
    $add(['delete_time'=>time()]);
    $canvas = $add(['workspace_key'=>'canvas:1:main']);
    foreach (['旧内容', '查找 %_ 海报', '已删除'] as $i=>$body) {
        Db::name('aigc_llm_message')->insert(['session_id'=>$ids[0], 'role'=>'user', 'seq'=>$i+1,
            'content'=>$body, 'delete_time'=>$i===2 ? time() : 0, 'token_usage_json'=>'{}'] + $base);
    }
    $expected = array_reverse(array_slice($ids, 1, 62));
    array_push($expected, $ids[63], $ids[0]);
    $page = History::page(1, $user, []);
    $seen = [];
    $add(['last_message_at'=>800]);
    foreach ([20,20,20,4] as $size) {
        checkSessions(count($page['items']) === $size, 'page length');
        foreach ($page['items'] as $row) $seen[] = (int)$row['id'];
        if ($size===20) $page = History::page(1, $user, ['cursor'=>$page['next_cursor']]);
    }
    checkSessions($seen === $expected && $page['next_cursor'] === null, 'stable order / full history / no scope leaks');
    checkSessions(History::page(1, $user, ['session_id'=>$foreign])['items'] === [], 'owner boundary');
    checkSessions((int)History::page(1, $user, ['session_id'=>$ids[0]])['items'][0]['id'] === $ids[0], 'deep link');
    $matches = History::page(1, $user, ['search'=>'%_']);
    checkSessions(count($matches['items'])===1 && $matches['items'][0]['last_message']==='查找 %_ 海报', 'literal snippet search');
    checkSessions(count(History::page(1, $user, ['search'=>'阅读记录 51'])['items'])===1, 'title search');
    $matches = History::page(1, $user, ['search'=>'阅读记录']);
    $moreMatches = History::page(1, $user, ['search'=>'阅读记录', 'cursor'=>$matches['next_cursor']]);
    checkSessions(count($moreMatches['items'])===20 && (int)$moreMatches['items'][0]['id']===$expected[19], 'search cursor');

    // Pin a conversation beyond the first three pages, and cover a page boundary inside the pinned group.
    foreach (array_slice($ids,0,22) as $id) History::setPinned(1,$user,$id,1);
    $pinned = History::page(1,$user,[]);
    $next = History::page(1,$user,['cursor'=>$pinned['next_cursor']]);
    checkSessions(count(array_filter(array_column($pinned['items'],'is_pinned')))===20 &&
        count(array_filter(array_column($next['items'],'is_pinned')))===2 && (int)$next['items'][1]['id']===$ids[0], 'pinned sessions precede recent activity across pages');
    foreach ([[2,$user,$ids[0]], [1,$user+1,$ids[0]], [1,$user,$canvas]] as [$tenant,$account,$id]) {
        try {History::setPinned($tenant,$account,$id,0); throw new RuntimeException('accepted foreign pin');}
        catch (InvalidArgumentException) {}
    }
    foreach (array_slice($ids,0,22) as $id) History::setPinned(1,$user,$id,0);
    checkSessions((int)History::page(1,$user,['session_id'=>$ids[0]])['items'][0]['is_pinned']===0,'unpin persisted');

    $scoped = AgentWorkspaceScope::within(['app'=>'aigc_canvas','project_id'=>1,'page_id'=>'main'], static fn()=>History::page(1, $user, []));
    checkSessions(count($scoped['items'])===1 && (int)$scoped['items'][0]['id']===$canvas, 'canvas isolation');
    checkSessions(count(AigcLlmService::sessionLists(1, $user))===50, 'legacy array');
    Db::name('aigc_llm_session')->whereIn('id',array_slice($expected,0,20))->update(['title'=>'整页边界']);
    $exact = History::page(1, $user, ['search'=>'整页边界']);
    checkSessions(count($exact['items'])===20 && $exact['next_cursor']===null, 'full final page without an extra request');
    foreach (['x', '0_0', '100_1foo', []] as $bad) {
        try { History::page(1, $user, ['cursor'=>$bad]); throw new RuntimeException('accepted invalid cursor'); }
        catch (InvalidArgumentException) {}
    }
    echo "PASS recent sessions 20+20+20+4, cursor, scopes, search and legacy response\n";
    \think\facade\Config::set(['pilot'=>'1', 'decision_version'=>18], 'agent_engine');
    $project = CreativeProjects::manage(1, $user, ['action'=>'create', 'name'=>'同名项目'])['project']['id'];
    $other = CreativeProjects::manage(1, $user, ['action'=>'create', 'name'=>'同名项目'])['project']['id'];
    $turn = static function(int $sid, ?string $pid, int $owner) {
        AgentStore::table('run')->insert([
            'tenant_id'=>1, 'user_id'=>$owner, 'session_id'=>$sid, 'message_id'=>1, 'request_id'=>bin2hex(random_bytes(12)),
            'payload_hash'=>'', 'content'=>'', 'preferences'=>AgentStore::encode($pid ? ['_creative_project'=>['id'=>$pid]] : []),
            'attachments'=>'[]', 'reply'=>'', 'status'=>'failed', 'create_time'=>time(), 'update_time'=>time()
        ]);
    };
    $wanted = array_slice($expected, 23, 24);
    foreach ($wanted as $sid) $turn($sid, $project, $user);
    $turn($wanted[0], $project, $user);
    $turn($wanted[1], null, $user);
    $turn($expected[0], $other, $user);
    $turn($expected[1], $project, $user+1);
    $turn($canvas, $project, $user);
    $turn($add(['delete_time'=>time()]), $project, $user);
    $params = ['view'=>'project', 'creative_project_id'=>$project];
    $first = History::page(1, $user, $params);
    $last = History::page(1, $user, $params + ['cursor'=>$first['next_cursor']]);
    checkSessions(count($first['items'])===20 && $last['next_cursor']===null &&
        array_map('intval', array_column(array_merge($first['items'], $last['items']), 'id'))===$wanted,
        'all and only project sessions, once each, even beyond the recent page');
    foreach ([[1,$user+1,$project], [2,$user,$project], [1,$user,'invalid'], [1,$user,null]] as [$t,$u,$p]) {
        try { History::page($t, $u, ['view'=>'project','creative_project_id'=>$p]); throw new RuntimeException('accepted inaccessible project'); }
        catch (InvalidArgumentException) {}
    }
    echo "PASS project membership, pagination, repeated and failed turns, deletion, tenant/user/workspace isolation\n";
} finally {
    Db::rollback();
}
