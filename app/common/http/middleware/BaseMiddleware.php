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

namespace app\common\http\middleware;

/**
 * 基础中间件
 * Class LikeShopMiddleware
 * @package app\common\http\middleware
 */
class BaseMiddleware
{
    public function handle($request, \Closure $next)
    {
        $tenant = (int)($request->tenantId ?? 0);
        if ($tenant && $request->isPost() && str_contains((string)$request->baseUrl(), '/tenantapi/')) {
            $post = $request->post(false);
            $canonical = \app\common\service\storage\BuiltinMediaCatalog::restoreSettings($post, $tenant);
            if ($canonical !== $post) $request->replaceTenantSettingsPost($canonical);
        }
        $response = $next($request);
        $tenant = (int)($request->tenantId ?? 0);
        if ($tenant > 0 && $response instanceof \think\response\Json
            && preg_match('~/(?:api|tenantapi)/~i', (string)$request->baseUrl())) {
            $data = $response->getData();
            if (is_array($data)) {
                $presented = \app\common\service\storage\BuiltinMediaCatalog::present($data, $tenant);
                if ($presented !== $data) $response->data($presented)->header(['Cache-Control' => 'private, no-store']);
            }
        }
        return $response;
    }
}
