<?php

namespace app\api\controller;

use app\common\service\wechat\MnpSubscribeService;

/**
 * 小程序端订阅消息授权上报与配额查询
 */
class MnpSubscribeController extends BaseApiController
{
    public array $notNeedLogin = ['config'];

    public function config()
    {
        $tenantId = (int)($this->request->tenantId ?? 0);
        return $this->data(MnpSubscribeService::publicConfigForMiniapp($tenantId));
    }

    public function report()
    {
        $tenantId = (int)($this->request->tenantId ?? 0);
        $results = (array)$this->request->post('results', []);
        return $this->data(MnpSubscribeService::reportSubscribe($tenantId, $this->userId, $results));
    }

    public function quota()
    {
        $tenantId = (int)($this->request->tenantId ?? 0);
        return $this->data([
            'quotas' => MnpSubscribeService::userQuotaSummary($tenantId, $this->userId),
        ]);
    }
}
