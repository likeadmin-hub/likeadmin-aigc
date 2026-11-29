<?php

namespace app\api\controller;

use app\common\service\app\AppFrontendManifestService;
use app\common\service\app\TenantToolCatalogue;

class AppController extends BaseApiController
{
    public array $notNeedLogin = ['frontend'];

    public function frontend()
    {
        $terminal = (string)$this->request->get('terminal', 'uniapp');
        $tenantId = (int)($this->request->tenantId ?? 0);
        $entries = AppFrontendManifestService::tenantEntries($tenantId, $terminal, $this->userId);
        if ($terminal === 'pc' && (string)$this->request->get('include_tool_catalogue', '') === '1') {
            return $this->success('获取成功', [
                'entries' => $entries,
                'tool_catalogue' => TenantToolCatalogue::forAvailableApps($tenantId, array_column($entries, 'app_code')),
            ]);
        }
        return $this->success('获取成功', $entries);
    }
}
