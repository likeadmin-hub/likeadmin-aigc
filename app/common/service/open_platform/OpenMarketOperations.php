<?php
namespace app\common\service\open_platform;

use app\common\service\power\TenantPowerMarketService;
use think\facade\Db;

/** Executable definitions for enabled market products with supported protocol and SKU rules. */
final class OpenMarketOperations
{
    public static function selectedIds(array $local, array $global): array
    {
        return array_values(array_intersect($local['models'], $global['models']));
    }

    public static function rows(array $compiled, array $published): array
    {
        $rows = [];
        $skus = array_column($compiled['skus'], null, 'sku_id');
        foreach ($compiled['drafts'] as $draft) {
            foreach ($published as $row) {
                if ($row['method'] === $draft['method'] && $row['path'] === $draft['path']
                    && ($row['code'] === $draft['code'] || OpenContracts::selectorsOverlap($draft['config'], OpenStore::json($row['config'])))) {
                    continue 2;
                }
            }
            $sku = $skus[$draft['config']['billing'][0]['sku_id']];
            $draft['config'] = OpenContracts::encodeConfig($draft['config']);
            $rows[] = $draft + ['id'=>0, 'version'=>0, 'sku_title'=>$sku['title'] ?: $sku['sku_key']];
        }
        return $rows;
    }

    public static function forTenant(int $tenantId, array $published, ?array $productIds = null): array
    {
        $local = OpenStore::settings($tenantId);
        $global = OpenStore::settings(0);
        if (!$local['enabled'] || !$global['enabled']) return [];
        $ids = self::selectedIds($local, $global);
        if ($productIds !== null) $ids = array_values(array_intersect($ids, $productIds));
        if (!$ids) return [];
        $products = TenantPowerMarketService::documentationProducts($tenantId, $ids);
        if (OpenPolicy::MODEL_API_ONLY) {
            $products = array_values(array_filter($products, static fn($product) => ($product['resource_type'] ?? '') === 'model'));
        }
        if (!$products) return [];
        $models = array_unique(array_column(array_filter($products, static fn($product) => $product['resource_type'] === 'model'), 'upstream_model_code'));
        $modelCounts = $models ? Db::name('power_market_product')->where(['status'=>1, 'resource_type'=>'model'])
            ->whereIn('upstream_model_code', $models)->group('upstream_model_code')
            ->column('COUNT(*)', 'upstream_model_code') : [];
        $rows = [];
        foreach ($products as $product) {
            $compiled = OpenMarketContractCompiler::compileProduct($product, [], [], ($modelCounts[$product['upstream_model_code']] ?? 0) > 1);
            foreach (self::rows($compiled, $published) as $row) $rows[] = $row;
        }
        return $rows;
    }

    public static function forRequest(int $tenantId, string $method, string $path, array $params, array $published): array
    {
        if (!in_array($method, ['POST', 'PUT', 'DELETE'], true)) return [];
        if (OpenPolicy::MODEL_API_ONLY && OpenPolicy::isToolOrAppPath($path)) return [];
        $query = Db::name('power_market_product')->where('status', 1);
        if (!OpenPolicy::MODEL_API_ONLY && preg_match('#^/api/v1/apps/([a-z0-9_]+)/([a-z0-9_]+)$#D', $path, $match)) {
            $query->where(['resource_type'=>'app_api', 'upstream_app_code'=>$match[1], 'upstream_api_code'=>$match[2]]);
        } elseif (is_string($params['model'] ?? null) && $params['model'] !== '') {
            $query->where(['resource_type'=>'model', 'upstream_model_code'=>$params['model']]);
        } else {
            return [];
        }
        return self::forTenant($tenantId, $published, $query->column('id'));
    }
}
