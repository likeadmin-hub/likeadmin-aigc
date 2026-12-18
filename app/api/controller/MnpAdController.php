<?php

namespace app\api\controller;

use app\common\service\wechat\MnpAdConfigService;
use app\common\service\wechat\MnpAdRewardService;

/**
 * 小程序端流量主配置与激励视频领算力接口
 */
class MnpAdController extends BaseApiController
{
    public array $notNeedLogin = ['config', 'rewardStatus'];

    public function config()
    {
        $tenantId = (int)($this->request->tenantId ?? 0);
        return $this->data(MnpAdConfigService::publicConfigForMiniapp($tenantId, $this->userId));
    }

    public function rewardStatus()
    {
        $tenantId = (int)($this->request->tenantId ?? 0);
        $overrideRaw = $this->request->param('reward_points', null);
        $override = ($overrideRaw !== null && $overrideRaw !== '' && is_numeric($overrideRaw)) ? (float)$overrideRaw : null;
        return $this->data(MnpAdRewardService::status($tenantId, $this->userId, $override));
    }

    public function rewardPrepare()
    {
        try {
            $tenantId = (int)($this->request->tenantId ?? 0);
            $adUnitId = trim((string)$this->request->post('ad_unit_id', ''));
            $slotKey = trim((string)$this->request->post('slot_key', ''));
            $overrideRaw = $this->request->post('reward_points', null);
            $override = ($overrideRaw !== null && $overrideRaw !== '' && is_numeric($overrideRaw)) ? (float)$overrideRaw : null;
            $res = MnpAdRewardService::prepare($tenantId, $this->userId, $adUnitId, $slotKey, $override, (string)$this->request->ip());
            return $this->data($res);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function rewardClaim()
    {
        try {
            $tenantId = (int)($this->request->tenantId ?? 0);
            $ticket = trim((string)$this->request->post('ticket', ''));
            $res = MnpAdRewardService::claim($tenantId, $this->userId, $ticket, (string)$this->request->ip());
            return $this->success('奖励已发放', $res);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }
}
