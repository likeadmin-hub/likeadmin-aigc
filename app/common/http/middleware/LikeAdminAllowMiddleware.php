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

use app\common\model\tenant\Tenant;
use app\common\service\JsonService;
use app\common\service\tenant\TenantContractService;
use app\common\service\tenant\TenantDomainAliasService;
use app\common\service\tenant\TenantUrlService;
use app\common\service\tenant\PublicTenantEntry;
use Closure;

/**
 * 自定义跨域中间件
 * Class LikeAdminAllowMiddleware
 * @package app\common\http\middleware
 */
class LikeAdminAllowMiddleware
{
    /**
     * 允许的请求头常量
     */
    private const ALLOWED_HEADERS = [
        'Authorization', 'Sec-Fetch-Mode', 'DNT', 'X-Mx-ReqToken', 'Keep-Alive', 'User-Agent',
        'If-Match', 'If-None-Match', 'If-Unmodified-Since', 'X-Requested-With', 'If-Modified-Since',
        'Cache-Control', 'Content-Type', 'Accept-Language', 'Origin', 'Accept-Encoding', 'Access-Token',
        'token', 'version', 'terminal', 'Terminal', 'tenant-id', 'Tenant-Id', 'X-Generation-Request-Key',
    ];

    /**
     * @notes 跨域处理
     * @param $request
     * @param Closure $next
     * @param array|null $header
     * @return mixed|\think\Response|\think\response\Json|\think\response\View
     * @author JXDN
     * @date 2024/09/11 14:11
     */
    public function handle($request, Closure $next, ?array $header = [])
    {
        // 设置跨域头
        $this->setCorsHeaders();

        // 如果是OPTIONS请求，直接返回响应
        if (strtoupper($request->method()) === 'OPTIONS') {
            return response();
        }

        // 安装检测
        $install = file_exists(root_path() . '/config/install.lock');
        if (!$install) {
            return JsonService::fail('程序未安装', [], -2);
        }

        // 获取租户信息
        $tenantModel = new Tenant();
        $domain = TenantUrlService::normalizeHost($request->domain());
        $pathSegments = explode('/', trim($request->pathinfo(), '/'));
        $baseUrlSegments = explode('/', trim((string)$request->baseUrl(), '/'));
        $firstSegment = $pathSegments[0] ?? '';
        $firstOriginalSegment = $baseUrlSegments[0] ?? '';
        // WeChat open-platform callbacks and the authorization relay are
        // platform-owned public endpoints. They must not enter tenant-domain
        // resolution, otherwise the configured platform host is rendered as a
        // tenant-domain 404 before the relay route can run.
        $normalizedPath = trim($request->pathinfo(), '/');
        // Bundled PPT assets are public, immutable and independent of tenant storage.
        if ($request->isGet() && $normalizedPath === 'api/app.aigc_ppt.template_catalog/asset') return $next($request);
        // OEM money callbacks remain receivable when the seller closes new applications.
        // These endpoints verify the original merchant signature before recording money.
        if (preg_match('#^api/brand\.payment/(notifyWechat|notifyAli)$#iD',$normalizedPath)
            || ($request->isPost() && preg_match('#^api/brand/payment/notify/wechat/[1-9][0-9]*$#D',$normalizedPath))) {
            return $next($request);
        }
        // Proof has no user data or mutations; it matches the requested host and a random challenge.
        if ($normalizedPath === 'api/brand.domain/probe') return $next($request);
        if (preg_match('#^wechat/virtual-pay/[0-9]+/[A-Za-z0-9_-]+/callback$#', $normalizedPath)) return $next($request);
        if ($normalizedPath === 'wechat/open-platform/callback'
            || $normalizedPath === 'wechat/open-platform/authorize'
            || $normalizedPath === 'wechat/official-oauth/authorize'
            || $normalizedPath === 'wechat/official-oauth/callback'
            || preg_match('#^wechat/open-platform/[A-Za-z0-9_-]+/callback$#', $normalizedPath)) {
            return $next($request);
        }
        // Platform pages and APIs reject hosts already bound to tenants. Tenant
        // subdomains and aliases must never inherit platform administration.
        // Forwarded-Host is client-controlled unless a proxy sanitizes it;
        // platform access uses the Host actually delivered to this vhost.
        $platformHost = TenantUrlService::normalizeHost((string)$request->server('HTTP_HOST', $request->host()));
        $isPlatformApi = strtolower($firstSegment) === 'platformapi'
            || strtolower($firstOriginalSegment) === 'platformapi';
        $isPlatformPage = strtolower($firstSegment) === 'platform'
            || strtolower($firstOriginalSegment) === 'platform';
        if ($isPlatformApi || $isPlatformPage) {
            if (!$this->isAllowedPlatformHost($platformHost)) {
                return $isPlatformApi
                    ? JsonService::fail('当前域名不允许访问平台后台')->code(403)
                    : view(app()->getRootPath() . 'public/error/platform/404.html', [], 404);
            }
            $this->resolveTenantFromPayload($tenantModel, $request);
            return $next($request);
        }

        // Explicit tenant links on the platform host still open the tenant PC.
        if ($normalizedPath === '' && in_array(strtoupper($request->method()), ['GET', 'HEAD'], true)
            && !$this->extractExplicitTenantId($request) && !PublicTenantEntry::hasContext($request)
            && $this->isAllowedPlatformHost($platformHost)) {
            return redirect('/platform/');
        }

        $isApi = str_contains($firstSegment, 'api') || str_contains($firstOriginalSegment, 'api');
        return $this->handleTenantAccess($tenantModel, $domain, $request, $next, !$isApi);
    }

    private function isAllowedPlatformHost(string $domain): bool
    {
        $domain = TenantUrlService::normalizeHost($domain);
        if ($domain === '') return false;

        // Tenant ownership wins even when HTTP_HOST is missing, stale, or
        // accidentally contains a tenant alias. Disabled bindings stay isolated.
        if (!TenantDomainAliasService::findTenantByDomain($domain, true)->isEmpty()) return false;
        $tenantSn = TenantUrlService::tenantSnFromHost($domain);
        if ($tenantSn !== '' && !Tenant::where('sn', $tenantSn)->findOrEmpty()->isEmpty()) return false;

        // The vhost already routed this request here. Unbound hosts are platform
        // entries and still pass through the normal platform login/permission checks.
        return true;
    }

    /**
     * 设置跨域头信息
     */
    private function setCorsHeaders()
    {
        $headers = [
            'Access-Control-Allow-Origin'      => '*',
            'Access-Control-Allow-Headers'     => implode(', ', self::ALLOWED_HEADERS),
            'Access-Control-Allow-Methods'     => 'GET, POST, PATCH, PUT, DELETE, post',
            'Access-Control-Max-Age'           => '1728000',
            'Access-Control-Allow-Credentials' => 'true',
        ];

        foreach ($headers as $key => $value) {
            header("$key: $value");
        }
    }

    /**
     * @notes 处理租户访问逻辑
     * @param Tenant $tenantModel
     * @param string $domain
     * @param $request
     * @param Closure $next
     * @param bool $isPage
     * @return mixed|\think\Response|\think\response\Json|\think\response\View
     * @author JXDN
     * @date 2024/09/11 14:06
     */
    private function handleTenantAccess(Tenant $tenantModel, string $domain, $request, Closure $next, bool $isPage = false)
    {
        // 通过别名访问租户
        $tenant = TenantDomainAliasService::findTenantByDomain($domain);
        if (!$tenant->isEmpty() && $tenant->domain_alias_enable === 0) {
            if (!TenantContractService::enforceTenantActive($tenant)) {
                return $this->tenantDisabledResponse($isPage);
            }
            if (!$this->assertExplicitTenantMatch($request, (int)$tenant->id, $isPage)) {
                return $this->tenantMismatchResponse($isPage);
            }
            $request->tenantId = $tenant->id;
            $request->tenantSn = $tenant->sn;
            $request->tenantResolveMode = 'domain_alias';
            return PublicTenantEntry::respond($request, $next);
        } elseif (!$tenant->isEmpty()) {
            return $this->tenantDisabledResponse($isPage);
        }

        // 通过子域名访问租户
        $tenantSn = TenantUrlService::tenantSnFromHost($domain);
        $tenant = $tenantModel->where(['sn' => $tenantSn])->findOrEmpty();
        if (!$tenant->isEmpty()) {
            if (TenantContractService::enforceTenantActive($tenant)) {
                if (!$this->assertExplicitTenantMatch($request, (int)$tenant->id, $isPage)) {
                    return $this->tenantMismatchResponse($isPage);
                }
                $request->tenantId = $tenant->id;
                $request->tenantSn = $tenant->sn;
                $request->tenantResolveMode = 'subdomain';
                return PublicTenantEntry::respond($request, $next);
            } else {
                return $this->tenantDisabledResponse($isPage);
            }
        }

        // 通过 /t/{tenant_id}/... 或请求参数/请求头访问租户
        $tenantId = $this->extractExplicitTenantId($request) ?: PublicTenantEntry::tenantId($request);
        if ($tenantId) {
            $tenant = $tenantModel->where(['id' => $tenantId])->findOrEmpty();
            if (!$tenant->isEmpty() && TenantContractService::enforceTenantActive($tenant)) {
                $request->tenantId = $tenant->id;
                $request->tenantSn = $tenant->sn;
                $request->tenantResolveMode = $this->extractTenantIdFromPath($request) ? 'path_id' : 'param_id';
                if ($isPage && ($entry = $this->tenantPathFrontendEntry($request))) {
                    return PublicTenantEntry::respond($request, static fn () =>
                        response(app()->getRootPath() . 'public/' . $entry . '/index.html', 200, [], 'file'));
                }
                return PublicTenantEntry::respond($request, $next);
            } elseif (!$tenant->isEmpty()) {
                return $this->tenantDisabledResponse($isPage);
            }
        }

        // 租户不存在或域名错误
        return $isPage ? view(app()->getRootPath() . 'public/error/tenant/404.html') : JsonService::fail('接口域名错误或租户不存在', [], 4, 0);
    }

    private function resolveTenantFromPayload(Tenant $tenantModel, $request): void
    {
        $tenantId = $this->extractExplicitTenantId($request);
        if (!$tenantId) {
            return;
        }
        $tenant = $tenantModel->where(['id' => $tenantId])->findOrEmpty();
        if ($tenant->isEmpty() || !TenantContractService::enforceTenantActive($tenant)) {
            return;
        }
        $request->tenantId = $tenant->id;
        $request->tenantSn = $tenant->sn;
        $request->tenantResolveMode = $this->extractTenantIdFromPath($request) ? 'path_id' : 'param_id';
    }

    private function extractExplicitTenantId($request): int
    {
        return $this->extractTenantIdFromPath($request)
            ?: (int)($request->param('tenant_id') ?: $request->param('tenantId') ?: $request->header('tenant-id') ?: $request->header('Tenant-Id'));
    }

    private function extractTenantIdFromPath($request): int
    {
        $segments = explode('/', trim($request->pathinfo(), '/'));
        if (($segments[0] ?? '') === 't' && isset($segments[1]) && ctype_digit((string)$segments[1])) {
            return (int)$segments[1];
        }
        return 0;
    }

    private function tenantPathFrontendEntry($request): string
    {
        $segments = explode('/', trim($request->pathinfo(), '/'));
        if (($segments[0] ?? '') === 't' && isset($segments[1]) && ctype_digit((string)$segments[1])) {
            $entry = (string)($segments[2] ?? '');
            return in_array($entry, ['admin', 'pc', 'mobile'], true) ? $entry : '';
        }
        return '';
    }

    private function assertExplicitTenantMatch($request, int $tenantId, bool $isPage): bool
    {
        $explicitTenantId = $this->extractExplicitTenantId($request);
        return !$explicitTenantId || $explicitTenantId === $tenantId;
    }

    private function tenantMismatchResponse(bool $isPage)
    {
        return $isPage ? view(app()->getRootPath() . 'public/error/tenant/404.html') : JsonService::fail('租户访问标识不匹配', [], 4, 0);
    }

    /**
     * @notes 返回租户停用的响应
     * @param bool $isPage
     * @return \think\response\Json|\think\response\View
     * @author JXDN
     * @date 2024/09/11 14:06
     */
    private function tenantDisabledResponse(bool $isPage)
    {
        return $isPage ? view(app()->getRootPath() . 'public/error/tenant/403.html') : JsonService::fail('该租户已停用', [], 3, 0);
    }
}
