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
declare (strict_types=1);

namespace app\api\http\middleware;


use app\common\cache\UserTokenCache;
use app\common\enum\user\UserTerminalEnum;
use app\common\service\JsonService;
use app\api\service\UserTokenService;
use think\facade\Config;
use Throwable;

class LoginMiddleware
{
    /**
     * @notes 登录验证
     * @param $request
     * @param \Closure $next
     * @return mixed|\think\response\Json
     * @author 令狐冲
     * @date 2021/7/1 17:33
     */
    public function handle($request, \Closure $next)
    {
        $token = $request->header('token');
        if (empty($token)) {
            $authorization = (string)$request->header('authorization', '');
            if (stripos($authorization, 'Bearer ') === 0) {
                $token = trim(substr($authorization, 7));
            }
        }
        if (empty($token)) {
            $token = (string)($request->cookie('token') ?? '');
        }
        //判断接口是否免登录
        $isNotNeedLogin = $request->controllerObject->isNotNeedLogin();

        //不直接判断$isNotNeedLogin结果，使不需要登录的接口通过，为了兼容某些接口可以登录或不登录访问
        if (empty($token) && !$isNotNeedLogin) {
            //没有token并且该地址需要登录才能访问, 指定show为0，前端不弹出此报错
            return JsonService::fail('请求参数缺token', [], 0, 0);
        }

        $userInfo = false;
        if (!empty($token)) {
            $cache = new UserTokenCache();
            try {
                $tenant = (int)($request->tenantId ?? 0);
                $userInfo = $cache->getUserInfo($token, $tenant);
                if ($userInfo) {
                    if ($tenant > 0 && (int)$userInfo['tenant_id'] !== $tenant) {
                        if (!$isNotNeedLogin) {
                            return JsonService::fail('当前登录账号不属于该租户，请切换至所属站点后继续', [], 0, 0);
                        }
                        $userInfo = false;
                    } elseif ((int)$userInfo['terminal'] !== UserTerminalEnum::PC &&
                        time() > $userInfo['expire_time'] - Config::get('project.user_token.be_expire_duration')) {
                        $userInfo = UserTokenService::overtimeToken($token);
                    }
                }
                if (!$userInfo && !$isNotNeedLogin) {
                    if ($cache->wasReplaced($token)) {
                        return JsonService::fail('账号已在其他浏览器登录，请重新登录', ['session_reason' => 'replaced'], -1, 0);
                    }
                    return JsonService::fail('登录超时，请重新登录', [], -1, 0);
                }
            } catch (Throwable $e) {
                if (!$isNotNeedLogin) {
                    return JsonService::fail('暂时无法验证登录状态，请稍后重试', [], 0, 0)->code(503);
                }
                $userInfo = false;
            }
        }

        //给request赋值，用于控制器
        $request->userInfo = $userInfo;
        $request->userId = $userInfo['user_id'] ?? 0;

        return $next($request);
    }

}
