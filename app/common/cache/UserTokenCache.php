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


namespace app\common\cache;

use app\common\enum\user\UserTerminalEnum;
use app\common\model\user\User;
use app\common\model\user\UserSession;

class UserTokenCache extends BaseCache
{

    private $prefix = 'token_user_';


    /**
     * @notes 通过token获取缓存用户信息
     * @param $token
     * @return array|false|mixed
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     * @author 段誉
     * @date 2022/9/16 10:11
     */
    public function getUserInfo($token, int $requestTenantId = 0)
    {
        //直接从缓存获取
        $userInfo = $this->get($this->prefix . $token);
        if ($userInfo) {
            if ($requestTenantId && (int)$userInfo['tenant_id'] !== $requestTenantId) {
                // Tell the middleware about the mismatch before any tenant-scoped lookup.
                return ['tenant_id' => $userInfo['tenant_id']];
            }
            if ((int)$userInfo['terminal'] === UserTerminalEnum::PC) {
                // A concurrent login or logout may have retired this cached identity.
                $expiry = (int)UserSession::where('token', $token)->value('expire_time');
                if ($expiry <= time()) {
                    return false;
                }
                $userInfo['expire_time'] = $expiry;
            }
            return $userInfo;
        }

        //从数据获取信息被设置缓存(可能后台清除缓存）
        $userInfo = $this->setUserInfo($token);
        if ($userInfo) {
            return $userInfo;
        }

        return false;
    }


    /**
     * @notes 通过有效token设置用户信息缓存
     * @param $token
     * @return array|false|mixed
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     * @author 段誉
     * @date 2022/9/16 10:11
     */
    public function setUserInfo($token)
    {
        $userSession = UserSession::where([])
            ->where([['token', '=', $token], ['expire_time', '>', time()]])
            ->find();
        if (empty($userSession)) {
            return [];
        }

        $user = User::where('tenant_id', '=', $userSession->tenant_id)
            ->where('id', '=', $userSession->user_id)
            ->find();
        if (empty($user)) {
            return [];
        }

        $userInfo = [
            'user_id' => $user->id,
            'tenant_id' => $user->tenant_id,
            'nickname' => $user->nickname,
            'token' => $token,
            'sn' => $user->sn,
            'mobile' => $user->mobile,
            'avatar' => $user->avatar,
            'terminal' => $userSession->terminal,
            'expire_time' => $userSession->expire_time,
        ];

        $ttl = new \DateTime(Date('Y-m-d H:i:s', $userSession->expire_time));
        $this->set($this->prefix . $token, $userInfo, $ttl);
        return $userInfo;
    }


    public function markReplaced(string $token, int $expiresAt): void
    {
        $this->set('pc_session_replaced_' . hash('sha256', $token), true, max(1, $expiresAt - time()));
    }

    public function wasReplaced(string $token): bool
    {
        return (bool)$this->get('pc_session_replaced_' . hash('sha256', $token));
    }

    /**
     * @notes 删除缓存
     * @param $token
     * @return bool
     * @author 段誉
     * @date 2022/9/16 10:13
     */
    public function deleteUserInfo($token)
    {
        return $this->delete($this->prefix . $token);
    }
}
