<?php

namespace app\common\service\app\smart_clip;

use app\common\model\power\PowerMarketProduct;
use app\common\service\power\MarketCatalogSkuReader;
use app\common\service\power\MarketUsageSettlementService;
use app\common\service\power\PowerMarketService;
use RuntimeException;

final class SmartClipMarketPricing
{
    public static function options(int $tenantId): array
    {
        $options = [];
        foreach (self::offers($tenantId, array_column(SmartClipService::clipTypeOptions(), 'value')) as $mode => $offers) {
            $options[$mode] = array_keys($offers);
        }
        return $options;
    }

    public static function quote(int $tenantId, string $mode, array $params): array
    {
        $channel = SmartClipChannelService::resolveMarketChannel($tenantId, (string)($params['channel'] ?? ''));
        $offers = self::offers($tenantId, [$mode])[$mode] ?? [];
        $resolution = strtolower(trim((string)($params['resolution'] ?? '')));
        if ($resolution === '') {
            $resolution = isset($offers['720p']) ? '720p' : (string)array_key_first($offers);
        }
        $offer = $offers[$resolution] ?? null;
        if (!$offer) {
            throw new RuntimeException('当前剪辑模式或清晰度暂无可用的算力市场规格');
        }

        $sku = $offer['sku'];
        $duration = SmartClipService::estimateInputDuration(array_replace($params, ['api' => $mode]));
        $spec = [
            'quality' => $resolution,
            'quality_label' => $resolution,
            'ratio' => 'duration',
            'unit_seconds' => (int)MarketUsageSettlementService::unitSize($sku),
            'platform_unit_cost' => $sku['sale_points'],
            'tenant_unit_price' => $offer['tenant_price'],
        ];
        $quote = $spec + [
            'resolution' => $resolution,
            'channel' => $channel['code'],
            'channel_name' => $channel['name'],
            'width' => 0,
            'height' => 0,
            'duration' => $duration,
            'quantity' => $duration,
            'billing_mode' => 'usage',
            'usage_unit' => $sku['usage_unit'],
            'usage_unit_size' => $sku['usage_unit_size'],
            'pricing_source' => 'power_market',
            'market_product_id' => (int)$sku['product_id'],
            'market_sku_id' => (int)$sku['id'],
            'sku_key' => $sku['sku_key'],
            'tenant_cost_points' => round(MarketUsageSettlementService::price($spec['platform_unit_cost'], $duration, $sku), 2),
            'user_charge_points' => round(MarketUsageSettlementService::price($spec['tenant_unit_price'], $duration, $sku), 2),
        ];
        $spec['provider_params_json'] = ['extra_payload' => ['resolution' => $resolution]];
        return ['channel' => $channel, 'spec' => $spec, 'quote' => $quote];
    }

    private static function offers(int $tenantId, array $modes): array
    {
        $products = PowerMarketProduct::where([
            'source_code' => PowerMarketService::SOURCE_LIKEADMIN_API,
            'resource_type' => 'app_api',
            'upstream_app_code' => SmartClipService::APP_CODE,
            'status' => 1,
        ])->whereIn('upstream_api_code', $modes)->field('id,upstream_api_code')->select()->toArray();
        $byProduct = MarketCatalogSkuReader::forProducts($tenantId, array_column($products, 'id'), ['sort' => 'desc', 'id' => 'asc']);
        $offers = [];
        foreach ($products as $product) {
            $mode = $product['upstream_api_code'];
            $offers[$mode] ??= [];
            foreach ($byProduct[(int)$product['id']]['available'] ?? [] as $offer) {
                $sku = $offer['sku'];
                $resolution = strtolower(trim((string)($sku['locked_params']['resolution'] ?? '')));
                if ($resolution === '' || $sku['billing_mode'] !== 'usage' || $sku['usage_unit'] !== 'input_second'
                    || (float)$sku['usage_unit_size'] < 1 || isset($offers[$mode][$resolution])) {
                    continue;
                }
                $offers[$mode][$resolution] = $offer;
            }
        }
        return $offers;
    }
}
