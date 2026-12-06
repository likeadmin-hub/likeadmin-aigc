<?php

use app\api\http\middleware\LoginMiddleware;
use app\api\service\UserTokenService;
use app\common\cache\UserTokenCache;
use app\common\enum\user\UserTerminalEnum;
use app\common\model\user\User;
use PHPUnit\Framework\TestCase;
use think\facade\Config;
use think\facade\Db;

final class PcUserSessionTest extends TestCase
{
    private $user;

    protected function setUp(): void
    {
        (new \think\App())->initialize();
        $name = uniqid('session_test_');
        Config::set(['default' => $name, 'connections' => [$name => [
            'type' => 'sqlite', 'database' => ':memory:', 'prefix' => 'la_', 'fields_cache' => false,
        ]]], 'database');
        Config::set(['default' => $name, 'stores' => [$name => [
            'type' => 'File', 'path' => sys_get_temp_dir() . '/pc-login-session-tests/' . $name,
        ]]], 'cache');
        Db::execute('CREATE TABLE la_user (id INTEGER PRIMARY KEY, tenant_id INTEGER, delete_time INTEGER, nickname TEXT, sn TEXT, mobile TEXT, avatar TEXT)');
        Db::execute('CREATE TABLE la_user_session (id INTEGER PRIMARY KEY, tenant_id INTEGER, user_id INTEGER, terminal INTEGER, token TEXT UNIQUE, expire_time INTEGER, update_time INTEGER, UNIQUE(user_id,terminal))');
        Db::name('user')->insert(['id' => 11, 'tenant_id' => 2, 'nickname' => 'fixture', 'sn' => '11', 'mobile' => '', 'avatar' => '']);
        $this->user = User::where('id', 11)->findOrFail();
    }

    private function access($token)
    {
        $request = new class($token) {
            public $controllerObject;
            public $userInfo;
            public $userId;
            public $tenantId = 2;
            private $token;
            public function __construct($token) { $this->controllerObject = $this; $this->token = $token; }
            public function header($name) { return $name === 'token' ? $this->token : ''; }
            public function isNotNeedLogin() { return false; }
        };
        return (new LoginMiddleware())->handle($request, static fn($request) => $request->userId);
    }

    public function testActivityRenewsButPollingAndExpiredSessionsDoNot(): void
    {
        $now = time();
        $token = UserTokenService::setToken($this->user, UserTerminalEnum::PC)['token'];
        $row = Db::name('user_session')->where('token', $token)->find();
        self::assertEqualsWithDelta($now + 7 * 86400, $row['expire_time'], 2);
        $query = static fn() => Db::name('user_session')->where('token', $token);
        $query()->update(['expire_time' => $now + 45, 'update_time' => $now - 29 * 86400]);
        self::assertEquals(11, $this->access($token));
        self::assertEquals($now + 45, $query()->value('expire_time'));
        self::assertTrue(UserTokenService::touchPcSession($token));
        self::assertEquals($now + 86400, $query()->value('expire_time'));
        self::assertEquals($now - 29 * 86400, $query()->value('update_time'));
        self::assertTrue(UserTokenService::touchPcSession($token));
        self::assertEquals($now + 86400, $query()->value('expire_time'));
        $query()->update(['expire_time' => $now - 1]);
        self::assertFalse(UserTokenService::touchPcSession($token));
        self::assertSame(-1, $this->access($token)->getData()['code']);
    }

    public function testReplacementSurvivesLateLogoutAndMobileStillRenews(): void
    {
        $old = UserTokenService::setToken($this->user, UserTerminalEnum::PC)['token'];
        $current = UserTokenService::setToken($this->user, UserTerminalEnum::PC)['token'];
        $response = $this->access($old)->getData();
        self::assertSame(-1, $response['code']);
        self::assertSame('replaced', $response['data']['session_reason']);
        self::assertFalse(UserTokenService::touchPcSession($old));
        UserTokenService::expireToken($old);
        self::assertEquals(11, $this->access($current));
        $mobile = UserTokenService::setToken($this->user, UserTerminalEnum::H5)['token'];
        self::assertFalse(UserTokenService::touchPcSession($mobile));
        Db::name('user_session')->where('token', $mobile)->update(['expire_time' => time() + 30]);
        (new UserTokenCache())->deleteUserInfo($mobile);
        self::assertEquals(11, $this->access($mobile));
        self::assertEqualsWithDelta(time() + Config::get('project.user_token.expire_duration'), Db::name('user_session')->where('token', $mobile)->value('expire_time'), 2);
        self::assertEquals(11, $this->access($current));
    }

    public function testUnreachableSessionTableIsRetryable(): void
    {
        $token = UserTokenService::setToken($this->user, UserTerminalEnum::PC)['token'];
        Db::execute('ALTER TABLE la_user_session RENAME TO offline_sessions');
        $response = $this->access($token);
        self::assertSame(503, $response->getCode());
        self::assertSame(0, $response->getData()['code']);
        Db::execute('ALTER TABLE offline_sessions RENAME TO la_user_session');
        self::assertEquals(11, $this->access($token));
    }
}
