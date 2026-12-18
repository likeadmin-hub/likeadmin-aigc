<?php

namespace app\tenantapi\controller\power;

use app\common\service\power\MarketHealth;
use app\common\service\power\MarketModelFilter;
use app\common\service\power\TenantModelPolicyService;
use app\common\service\power\TenantPowerMarketService;
use app\tenantapi\controller\BaseAdminController;
use Exception;

class MarketController extends BaseAdminController
{
    public function modelPolicy()
    {
        return $this->success('获取成功', TenantModelPolicyService::settings((int)$this->adminInfo['tenant_id']));
    }

    public function saveModelPolicy()
    {
        try {
            $raw = $this->request->post('third_party_models_enabled', null);
            if (!in_array($raw, [0, 1, '0', '1', true, false], true)) {
                return $this->fail('三方模型开关参数无效');
            }
            $data = TenantModelPolicyService::setThirdPartyEnabled(
                (int)$this->adminInfo['tenant_id'],
                (bool)$raw
            );
            return $this->success('设置成功', $data, 1, 1);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function models()
    {
        return $this->catalogResponse(TenantPowerMarketService::models(
            (int)$this->adminInfo['tenant_id'],
            (string)$this->request->get('keyword', ''),
            $this->request->get('status', ''),
            (int)$this->request->get('page_no', 1),
            (int)$this->request->get('page_size', 15),
            (string)$this->request->get('model_type', ''),
            (int)$this->request->get('agent_only', 0) === 1,
            $this->request->get()
        ));
    }

    public function apps()
    {
        return $this->catalogResponse(TenantPowerMarketService::apps(
            (int)$this->adminInfo['tenant_id'],
            (string)$this->request->get('keyword', ''),
            $this->request->get('status', ''),
            (int)$this->request->get('page_no', 1),
            (int)$this->request->get('page_size', 15),
            (string)$this->request->get('category_code', ''),
            $this->request->get('api_status', ''),
            MarketHealth::direction($this->request->get('success_order', ''))
        ));
    }

    public function detail()
    {
        $data = TenantPowerMarketService::detail(
            (int)$this->adminInfo['tenant_id'],
            (int)$this->request->get('id', 0)
        );
        return $this->catalogResponse($data ? MarketHealth::attachProducts([$data])[0] : []);
    }

    public function appDetail()
    {
        $data = TenantPowerMarketService::appDetail(
            (int)$this->adminInfo['tenant_id'],
            (string)$this->request->get('app_code', '')
        );
        if ($data) {
            $data['apis'] = MarketHealth::sort(
                MarketHealth::attachProducts($data['apis']),
                MarketHealth::direction($this->request->get('success_order', ''))
            );
        }
        return $this->catalogResponse($data);
    }

    private function catalogResponse(array $data)
    {
        return $this->success('获取成功', $this->tenantCatalogFields($data));
    }

    private function tenantCatalogFields(array $row): array
    {
        // Supplier payloads carry the complete upstream declarations and standard price rules.
        unset($row['source_payload'], $row['upstream_price'], $row['configured_sale_points'], $row['price_rule']);
        foreach (['lists', 'apis', 'skus'] as $collection) {
            if (isset($row[$collection])) {
                $row[$collection] = array_map([$this, 'tenantCatalogFields'], $row[$collection]);
            }
        }
        return $row;
    }

    public function pricingRules()
    {
        return $this->success('获取成功', \app\common\service\power\MarketPriceRuleService::settings((int)$this->adminInfo['tenant_id']));
    }

    public function previewPricing()
    {
        try {
            return $this->success('预览成功', \app\common\service\power\MarketPriceRuleService::preview((int)$this->adminInfo['tenant_id'], $this->adminId, $this->request->post()));
        } catch (\Throwable $e) { return $this->fail($e->getMessage()); }
    }

    public function applyPricing()
    {
        try {
            return $this->success('价格已更新', \app\common\service\power\MarketPriceRuleService::apply((int)$this->adminInfo['tenant_id'], $this->adminId, (string)$this->request->post('token', '')), 1, 1);
        } catch (\Throwable $e) { return $this->fail($e->getMessage()); }
    }

    public function savePrices()
    {
        try {
            TenantPowerMarketService::savePrices(
                (int)$this->adminInfo['tenant_id'],
                (int)$this->request->post('product_id', 0),
                (array)$this->request->post('prices', [])
            );
            return $this->success('保存成功', [], 1, 1);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function saveDisplay()
    {
        try {
            $tenantId = (int)$this->adminInfo['tenant_id'];
            $params = $this->request->post();
            $appCode = trim((string)($params['app_code'] ?? ''));
            if ($appCode !== '') {
                TenantPowerMarketService::saveAppDisplay($tenantId, $appCode, $params);
            } else {
                TenantPowerMarketService::saveProductDisplay($tenantId, (int)($params['product_id'] ?? 0), $params);
            }
            return $this->success('保存成功', [], 1, 1);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function batchShelf()
    {
        try {
            $result = TenantPowerMarketService::batchShelf(
                (int)$this->adminInfo['tenant_id'],
                (array)$this->request->post('product_ids', []),
                (int)$this->request->post('sale_status', 0),
                MarketModelFilter::isBulkRequest($this->request->post()),
                (string)$this->request->post('keyword', ''),
                (string)$this->request->post('model_type', ''),
                $this->request->post('status', ''),
                $this->request->post()
            );
            return $this->success('设置成功', $result, 1, 1);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }
}
