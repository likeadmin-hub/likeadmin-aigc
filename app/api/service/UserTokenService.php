<?php
// +----------------------------------------------------------------------
// | likeadmin快速开发前后端分离管理后台（PHP版）
// +----------------------------------------------------------------------
// | 欢迎阅读学习系统程序代码，建议反馈是我们前进的动力
// | 开源版本可自由商用，可去除界面版权logo
// | gitee下载：https://gitee.com/likeshop_gitee/likeadmin
// | github下载：https://github.com/likeshop-github/likeadmin
// | 访问官网：https://www.likeadmin.cn
// | likeadmin团队 版权所有 拥有最终解释权
// +----------------------------------------------------------------------
// | author: likeadminTeam
// +----------------------------------------------------------------------


namespace app\api\service;

use app\common\cache\UserTokenCache;
use app\common\enum\user\UserTerminalEnum;
use app\common\model\user\User;
use app\common\model\user\UserSession;
use think\facade\Config;
use think\facade\Db;

class UserTokenService
{
    private const PC_IDLE_SECONDS = 7 * 86400;
    private const PC_MAX_SECONDS = 30 * 86400;

    public static function setToken($user, $terminal)
    {
        $pc = (int)$terminal === UserTerminalEnum::PC;
        $token = create_token($user->id);
        $cache = new UserTokenCache();
        $previous = Db::transaction(function () use ($user, $terminal, $pc, $token) {
            $owner = ['tenant_id' => $user->tenant_id, 'id' => $user->id];
            // Serialize first logins as well as replacements for the same account.
            User::where($owner)->lock(true)->findOrFail();
            $now = time();
            $key = ['tenant_id' => $user->tenant_id, 'user_id' => $user->id, 'terminal' => $terminal];
            $session = UserSession::where($key)->lock(true)->find();
            $values = [
                'token' => $token,
                'expire_time' => $now + ($pc ? self::PC_IDLE_SECONDS : Config::get('project.user_token.expire_duration')),
                'update_time' => $now,
            ];
            if ($session) {
                UserSession::where($key)->update($values);
            } else {
                UserSession::create($key + $values);
            }
            return $session;
        });

        if ($previous) {
            if ($pc && (int)$previous->expire_time > time()) {
                $cache->markReplaced($previous->token, (int)$previous->expire_time);
            }
            $cache->deleteUserInfo($previous->token);
        }
        return $cache->setUserInfo($token);
    }

    public static function touchPcSession(string $token): bool
    {
        $now = time();
        $query = UserSession::where('token', $token)->where('terminal', UserTerminalEnum::PC)->where('expire_time', '>', $now);
        $session = (clone $query)->find();
        if (!$session) {
            return false;
        }
        // For PC rows update_time records issuance. Older sessions last wrote it at login or renewal.
        $issuedAt = (int)$session->getData('update_time');
        if ($issuedAt <= 0) {
            $issuedAt = min($now, (int)$session->expire_time - (int)Config::get('project.user_token.expire_duration'));
        }
        $deadline = min($now + self::PC_IDLE_SECONDS, $issuedAt + self::PC_MAX_SECONDS);
        if ($deadline <= $now) {
            return false;
        }
        if ($deadline > (int)$session->expire_time) {
            // An old or delayed request cannot revive a logged-out token or shorten a newer renewal.
            $query->where('expire_time', '<', $deadline)->update(['expire_time' => $deadline, 'update_time' => $issuedAt]);
        }
        return true;
    }

    public static function overtimeToken($token)
    {
        $time = time();
        UserSession::where('token', $token)->where('terminal', '<>', UserTerminalEnum::PC)
            ->where('expire_time', '>', $time)->update([
                'expire_time' => $time + Config::get('project.user_token.expire_duration'),
                'update_time' => $time,
            ]);
        return (new UserTokenCache())->setUserInfo($token);
    }

    public static function expireToken($token)
    {
        UserSession::where('token', $token)->update(['expire_time' => time()]);
        return (new UserTokenCache())->deleteUserInfo($token);
    }

    public static function expireAllUserTokens(int $tenantId, int $userId): void
    {
        if ($userId <= 0) {
            return;
        }
        $where = ['user_id' => $userId];
        if ($tenantId > 0) {
            $where['tenant_id'] = $tenantId;
        }
        $tokens = UserSession::where($where)->column('token');
        UserSession::where($where)->update([
            'expire_time' => time(),
            'update_time' => time(),
        ]);
        $cache = new UserTokenCache();
        foreach ($tokens as $token) {
            $token = trim((string)$token);
            if ($token !== '') {
                $cache->deleteUserInfo($token);
            }
        }
    }
}
