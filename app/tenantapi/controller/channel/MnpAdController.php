<?php

namespace app\tenantapi\controller\channel;

use app\common\service\PointUnitService;
use app\common\service\wechat\MnpAdConfigService;
use app\common\service\wechat\MnpAdRewardService;
use app\tenantapi\controller\BaseAdminController;

/**
 * 租户微信小程序流量主配置与激励日志管理
 */
class MnpAdController extends BaseAdminController
{
    public function config()
    {
        try {
            return $this->data([
                'config' => MnpAdConfigService::getConfig($this->tenantId),
                'ad_types' => MnpAdConfigService::AD_TYPES,
                'point_unit' => PointUnitService::unit(),
            ]);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function saveConfig()
    {
        try {
            $saved = MnpAdConfigService::saveConfig($this->tenantId, (array)$this->request->post());
            return $this->success('流量主配置已保存', ['config' => $saved], 1, 1);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function rewardLogs()
    {
        try {
            return $this->data(MnpAdRewardService::logs($this->tenantId, (array)$this->request->param()));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }
}
