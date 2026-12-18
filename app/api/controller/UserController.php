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
namespace app\api\controller;


use app\api\logic\UserLogic;
use app\api\service\UserTokenService;
use app\common\enum\user\UserTerminalEnum;
use app\api\validate\PasswordValidate;
use app\api\validate\SetUserInfoValidate;
use app\api\validate\UserValidate;

/**
 * 用户控制器
 * Class TenantController
 * @package app\api\controller
 */
class UserController extends BaseApiController
{
    public array $notNeedLogin = ['resetPassword'];


    public function activity()
    {
        if (!$this->request->isPost() || !$this->request->header('token') || (int)$this->userInfo['terminal'] !== UserTerminalEnum::PC) {
            return $this->fail('请求参数错误', [], 0, 0);
        }
        if (!UserTokenService::touchPcSession($this->userInfo['token'])) {
            return $this->fail('登录超时，请重新登录', [], -1, 0);
        }
        return $this->data([]);
    }

    /**
     * @notes 获取个人中心
     * @return \think\response\Json
     * @throws \think\db\exception\DataNotFoundException
     * @throws \think\db\exception\DbException
     * @throws \think\db\exception\ModelNotFoundException
     * @author 段誉
     * @date 2022/9/16 18:19
     */
    public function center()
    {
        $data = UserLogic::center($this->userInfo);
        return $this->success('', $data);
    }


    /**
     * @notes 获取个人信息
     * @return \think\response\Json
     * @author 段誉
     * @date 2022/9/20 19:46
     */
    public function info()
    {
        $result = UserLogic::info($this->userId, (int)($this->userInfo['tenant_id'] ?? 0));
        return $this->data($result);
    }


    /**
     * @notes 重置密码
     * @return \think\response\Json
     * @author 段誉
     * @date 2022/9/16 18:06
     */
    public function resetPassword()
    {
        $params = (new PasswordValidate())->post()->goCheck('resetPassword');
        $result = UserLogic::resetPassword($params);
        if (true === $result) {
            return $this->success('操作成功', [], 1, 1);
        }
        return $this->fail(UserLogic::getError());
    }


    /**
     * @notes 修改密码
     * @return \think\response\Json
     * @author 段誉
     * @date 2022/9/20 19:16
     */
    public function changePassword()
    {
        $params = (new PasswordValidate())->post()->goCheck('changePassword');
        $result = UserLogic::changePassword($params, $this->userId);
        if (true === $result) {
            return $this->success('操作成功', [], 1, 1);
        }
        return $this->fail(UserLogic::getError());
    }


    /**
     * @notes 获取小程序手机号
     * @return \think\response\Json
     * @author 段誉
     * @date 2022/9/21 16:46
     */
    public function getMobileByMnp()
    {
        $params = (new UserValidate())->post()->goCheck('getMobileByMnp');
        $params['user_id'] = $this->userId;
        $params['terminal'] = $this->getUserTerminal();
        $result = UserLogic::getMobileByMnp($params);
        if ($result === false) {
            return $this->fail(UserLogic::getError());
        }
        return $this->success($result['merged'] ?? false ? '账号已统一' : '绑定成功', $result, 1, 1);
    }


    /**
     * @notes 编辑用户信息
     * @return \think\response\Json
     * @author 段誉
     * @date 2022/9/21 17:01
     */
    public function setInfo()
    {
        $params = (new SetUserInfoValidate())->post()->goCheck(null, ['id' => $this->userId]);
        $result = UserLogic::setInfo($this->userId, $params);
        if (false === $result) {
            return $this->fail(UserLogic::getError());
        }
        return $this->success('操作成功', [], 1, 1);
    }


    /**
     * @notes 绑定/变更 手机号
     * @return \think\response\Json
     * @author 段誉
     * @date 2022/9/21 17:29
     */
    public function bindMobile()
    {
        $params = (new UserValidate())->post()->goCheck('bindMobile');
        $params['user_id'] = $this->userId;
        $params['terminal'] = $this->getUserTerminal();
        $result = UserLogic::bindMobile($params);
        if ($result) {
            return $this->success($result['merged'] ?? false ? '账号已统一' : '绑定成功', $result, 1, 1);
        }
        return $this->fail(UserLogic::getError());
    }

    /**
     * @notes 解绑当前终端微信
     */
    public function unbindWechat()
    {
        $params = (new UserValidate())->post()->goCheck('unbindWechat');
        if ((int)($params['terminal'] ?? 0) === 4) {
            try {
                (new \app\api\service\PcWechatService())->unbind($this->userInfo);
                return $this->success('解绑成功');
            } catch (\Throwable $e) {
                return $this->fail($e instanceof \RuntimeException && !str_contains($e->getMessage(), 'SQLSTATE') ? $e->getMessage() : '解绑失败，请联系管理员');
            }
        }
        $params['user_id'] = $this->userId;
        $result = UserLogic::unbindWechat($params);
        if ($result) {
            return $this->success('解绑成功', [], 1, 1);
        }
        return $this->fail(UserLogic::getError());
    }

    /**
     * @notes 注销当前账号（软删除）
     */
    public function cancel()
    {
        if (!$this->request->isPost()) {
            return $this->fail('请求方式错误');
        }
        if ((int)$this->request->post('confirm', 0) !== 1) {
            return $this->fail('请先阅读并同意账号注销须知');
        }
        $result = UserLogic::cancelAccount($this->userId, (int)($this->userInfo['tenant_id'] ?? 0));
        if ($result) {
            return $this->success('账号已注销', [], 1, 1);
        }
        return $this->fail(UserLogic::getError());
    }

    public function wechatPcBindAuthorize() { return $this->pcWechatBindAction(false); }
    public function wechatPcBind() { return $this->pcWechatBindAction(true); }

    private function pcWechatBindAction(bool $complete)
    {
        if (!$this->request->isPost()) return $this->fail('请从本站重新发起微信授权');
        try {
            $service = new \app\api\service\PcWechatService();
            $params = $this->request->post();
            return $this->data($complete ? $service->complete('bind', $params, $this->userInfo) : $service->authorize('bind', $params, $this->userInfo));
        } catch (\Throwable $e) {
            return $this->fail($e instanceof \RuntimeException && !str_contains($e->getMessage(), 'SQLSTATE') ? $e->getMessage() : '微信绑定暂不可用，请联系管理员');
        }
    }

}
