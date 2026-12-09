<?php
declare(strict_types=1);
namespace app\api\controller;

use app\common\service\storage\BuiltinMediaCatalog;
use app\common\service\storage\TenantBuiltinMedia;
use think\Response;

final class BuiltinMediaController extends BaseApiController
{
    public array $notNeedLogin = ['file'];

    public function file(): Response
    {
        $tenant = (int)($this->request->tenantId ?? 0);
        $asset = BuiltinMediaCatalog::entries()[(string)$this->request->get('asset/s', '')] ?? null;
        $key = (string)$this->request->get('key/s', '');
        if (!$asset && $key !== '') $asset = BuiltinMediaCatalog::identify(BuiltinMediaCatalog::ORIGIN.'/'.$key);
        $headers = ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'];
        if (!$asset || !$tenant || ($this->request->has('tenant_id', 'get') && (int)$this->request->get('tenant_id') !== $tenant)) {
            return response('', 404, $headers);
        }
        $receipt = TenantBuiltinMedia::receipt($tenant, $asset);
        if ($receipt) return redirect(TenantBuiltinMedia::url($receipt, $tenant), 302)->header($headers);
        $preview = $this->request->header('sec-fetch-dest') === 'image'
            || str_contains((string)$this->request->header('accept'), 'image/');
        if ($preview && preg_match('/\.(png|jpe?g|webp|svg|gif|avif)$/i', $asset['key'])) {
            return response('<svg xmlns="http://www.w3.org/2000/svg" width="160" height="100" viewBox="0 0 160 100"><rect width="160" height="100" rx="6" fill="#eeeff1"/><path d="m60 65 15-18 10 11 7-7 11 14z" fill="#b5b9c0"/><circle cx="93" cy="37" r="5" fill="#b5b9c0"/></svg>', 200, $headers + ['Content-Type' => 'image/svg+xml']);
        }
        return response('', 409, $headers + ['Retry-After' => '60']);
    }
}
