<?php

namespace app\common\service\power;

use app\common\model\power\PowerMarketProduct;
use app\common\model\power\PowerMarketSku;
use app\common\model\power\TenantPowerMarketSkuPrice;
use app\common\model\power\TenantPowerMarketProduct;
use app\common\service\app\aigc_llm\agent\AgentComposerSettings;
use app\common\service\FileService;
use Exception;
use think\facade\Db;

class TenantPowerMarketService
{
    public static function models(int $tenantId, string $keyword = '', $status = '', int $pageNo = 1, int $pageSize = 15, string $modelType = '', bool $agentOnly = false, array $filters = []): array
    {
        return MarketCatalogReadScope::run(static fn(): array => self::readModels($tenantId, $keyword, $status, $pageNo, $pageSize, $modelType, $agentOnly, $filters));
    }

    private static function readModels(int $tenantId, string $keyword, $status, int $pageNo, int $pageSize, string $modelType, bool $agentOnly, array $filters): array
    {
        $query = PowerMarketProduct::where(['resource_type' => PowerMarketService::TYPE_MODEL, 'status' => 1]);
        $keyword = trim($keyword);
        $modelType = trim($modelType);
        if (in_array($modelType, ['text', 'image', 'video', 'other'], true)) {
            $query->where('model_type', $modelType);
        }
        MarketModelFilter::applyApiStatus($query, $tenantId, $filters['api_status'] ?? '');
        self::applyModelKeyword($query, $tenantId, $keyword);
        $rows = $query->order(['update_time' => 'desc', 'id' => 'desc'])
            ->select()
            ->toArray();
        $rows = TenantModelPolicyService::filterProducts($tenantId, $rows);
        $rows = MarketModelFilter::products($rows, $filters);
        if ($agentOnly || in_array('text', array_column($rows, 'model_type'), true)) {
            $agentModels = array_column(AgentComposerSettings::textOptions($tenantId)['models'], null, 'market_product_id');
            if ($agentOnly) $rows = array_values(array_filter($rows, static fn($row) => isset($agentModels[(int)$row['id']])));
            foreach ($rows as &$row) {
                if ($row['model_type'] !== 'text') continue;
                $agentModel = $agentModels[(int)$row['id']] ?? null;
                $row['agent_text_available'] = $agentModel !== null;
                if ($agentModel !== null) {
                    $row['agent_text_price'] = [
                        'input' => $agentModel['tenant_input_unit_price'],
                        'output' => $agentModel['tenant_output_unit_price'],
                    ];
                }
            }
            unset($row);
        }
        self::attachProductStats($tenantId, $rows);
        self::applyProductDisplays($tenantId, $rows);
        $rows = array_values(array_filter($rows, static fn (array $row): bool => (int)($row['platform_status'] ?? 0) === 1));
        if ($status !== '' && $status !== null) {
            $rows = array_values(array_filter($rows, static fn (array $row): bool => (int)$row['status'] === (int)$status));
        }
        $rows = MarketModelSource::officialFirst($rows);
        $order = MarketHealth::direction($filters['success_order'] ?? '');
        if ($order === '') {
            $page = self::paginate($rows, $pageNo, $pageSize);
            $page['lists'] = MarketHealth::attachProducts($page['lists']);
            return $page;
        }
        return self::paginate(MarketHealth::sort(MarketHealth::attachProducts($rows), $order), $pageNo, $pageSize);
    }

    private static function applyModelKeyword($query, int $tenantId, string $keyword): void
    {
        if ($keyword === '') return;
        $pattern = '%'.$keyword.'%';
        $aliases = TenantPowerMarketProduct::where('tenant_id', $tenantId)->whereLike('name', $pattern)->column('product_id');
        $query->where(static function ($match) use ($pattern, $aliases) {
            $match->whereLike('name|product_code|upstream_model_code|upstream_channel_code', $pattern);
            if ($aliases !== []) $match->whereOr('id', 'in', $aliases);
        });
    }

    public static function apps(int $tenantId, string $keyword = '', $status = '', int $pageNo = 1, int $pageSize = 15, string $categoryCode = '', $apiStatus = '', string $successOrder = ''): array
    {
        return MarketCatalogReadScope::run(static fn(): array => self::readApps($tenantId, $keyword, $status, $pageNo, $pageSize, $categoryCode, $apiStatus, $successOrder));
    }

    private static function readApps(int $tenantId, string $keyword, $status, int $pageNo, int $pageSize, string $categoryCode, $apiStatus, string $successOrder): array
    {
        $query = PowerMarketProduct::where([
            'resource_type' => PowerMarketService::TYPE_APP_API,
            'status' => 1,
        ]);
        MarketModelFilter::applyApiStatus($query, $tenantId, $apiStatus);
        $products = $query->order(['update_time' => 'desc', 'id' => 'desc'])->select()->toArray();
        self::attachProductStats($tenantId, $products);
        self::applyProductDisplays($tenantId, $products);
        $products = array_filter($products, static fn (array $product): bool => (int)($product['platform_status'] ?? 0) === 1);

        $groups = [];
        foreach ($products as $product) {
            $appCode = trim((string)($product['upstream_app_code'] ?? ''));
            if ($appCode === '') {
                continue;
            }
            $payload = self::arrayValue($product['source_payload'] ?? []);
            $resource = (array)($payload['resource'] ?? []);
            $metadata = (array)($payload['market_metadata'] ?? []);
            if (!isset($groups[$appCode])) {
                $category = PowerMarketService::appCategory($product);
                $groups[$appCode] = [
                    'app_code' => $appCode,
                    'name' => !empty($product['display_name_overridden']) ? (string)$product['name'] : trim((string)($resource['app_name'] ?? $metadata['app_name'] ?? $appCode)),
                    'display_icon' => (string)($product['display_icon'] ?? ''),
                    'description' => !empty($product['display_description_overridden']) ? (string)$product['description'] : trim((string)($metadata['app_description'] ?? $resource['description'] ?? '')),
                    'category_id' => (int)($category['category_id'] ?? 0),
                    'category_code' => (string)($category['category_code'] ?? ''),
                    'category_name' => (string)($category['category_name'] ?? ''),
                    'category' => (array)($category['category'] ?? []),
                    'api_count' => 0,
                    'sku_count' => 0,
                    'min_price' => null,
                    'status' => 0,
                    'status_text' => '下架',
                    'update_time' => 0,
                ];
            }
            $group = &$groups[$appCode];
            if (!empty($product['has_token_rates'])) $group['has_token_rates'] = true;
            $group['api_count']++;
            $group['sku_count'] += (int)($product['sku_count'] ?? 0);
            if ((int)($product['sku_count'] ?? 0) > 0) {
                $price = (float)($product['min_price'] ?? 0);
                $group['min_price'] = $group['min_price'] === null ? $price : min($group['min_price'], $price);
            }
            $group['status'] = max((int)$group['status'], (int)($product['status'] ?? 0));
            $group['status_text'] = (int)$group['status'] === 1 ? '上架' : '下架';
            $group['update_time'] = max((int)$group['update_time'], (int)($product['update_time'] ?? 0));
            unset($group);
        }

        $groups = array_values($groups);
        foreach ($groups as &$group) {
            $group['min_price'] = (float)($group['min_price'] ?? 0);
            if ($group['description'] === '') {
                $group['description'] = '包含 ' . $group['api_count'] . ' 个可计费 API';
            }
        }
        unset($group);
        $keyword = mb_strtolower(trim($keyword));
        if ($keyword !== '') {
            $groups = array_values(array_filter($groups, static function (array $group) use ($keyword): bool {
                return str_contains(mb_strtolower($group['name'] . ' ' . $group['app_code'] . ' ' . $group['description']), $keyword);
            }));
        }
        if ($status !== '' && $status !== null) {
            $groups = array_values(array_filter($groups, static fn (array $group): bool => (int)$group['status'] === (int)$status));
        }
        $categoryCode = strtolower(trim($categoryCode));
        if ($categoryCode !== '') {
            $groups = array_values(array_filter($groups, static fn (array $group): bool => (string)($group['category_code'] ?? '') === $categoryCode));
        }
        usort($groups, static fn (array $left, array $right): int => [$right['status'], $right['update_time'], $left['app_code']] <=> [$left['status'], $left['update_time'], $right['app_code']]);
        $groups = MarketHealth::sort(MarketHealth::attachGroups($groups, $products), $successOrder);
        return self::paginate($groups, $pageNo, $pageSize);
    }

    public static function detail(int $tenantId, int $productId): array
    {
        return MarketCatalogReadScope::run(static fn(): array => self::readDetail($tenantId, $productId));
    }

    private static function readDetail(int $tenantId, int $productId): array
    {
        $product = PowerMarketProduct::where(['id' => $productId, 'status' => 1])->findOrEmpty();
        if ($product->isEmpty() || !TenantModelPolicyService::isAllowedForTenant($tenantId, $product->toArray())) {
            return [];
        }
        $data = PowerMarketService::detail($productId);
        $data['skus'] = array_values(array_filter((array)($data['skus'] ?? []), static fn (array $sku): bool => self::isPlatformAvailableSku($sku)));
        if ($data['skus'] === []) {
            return [];
        }
        $data['skus'] = self::applyTenantPrices($tenantId, $data['skus']);
        self::applyProductDisplays($tenantId, $data);
        return $data;
    }

    /** Internal catalogue projection using the same retail and shelf rules as the market. */
    public static function catalogueProducts(int $tenantId): array
    {
        return MarketCatalogReadScope::run(static fn(): array => self::readCatalogueProducts($tenantId));
    }

    private static function readCatalogueProducts(int $tenantId): array
    {
        $products = PowerMarketProduct::where('status', 1)->order('id', 'asc')->select()->toArray();
        $products = TenantModelPolicyService::filterProducts($tenantId, $products);
        if (!$products) return [];
        $skus = PowerMarketSku::whereIn('product_id', array_column($products, 'id'))->select()->toArray();
        $skus = self::applyTenantPrices($tenantId, array_values(array_filter($skus, [self::class, 'isPlatformAvailableSku'])));
        $byProduct = [];
        foreach ($skus as $sku) if ((int)$sku['sale_status'] === 1) $byProduct[(int)$sku['product_id']][] = $sku;
        self::applyProductDisplays($tenantId, $products);
        $result = [];
        foreach ($products as $product) if (isset($byProduct[(int)$product['id']])) {
            $product['skus'] = $byProduct[(int)$product['id']];
            $result[] = $product;
        }
        return MarketModelSource::officialFirst($result);
    }

    /** Documentation discovery is independent of whether a SKU is currently for sale. */
    public static function documentationProducts(int $tenantId, ?array $ids = null): array
    {
        return MarketCatalogReadScope::run(static fn(): array => self::readDocumentationProducts($tenantId, $ids));
    }

    private static function readDocumentationProducts(int $tenantId, ?array $ids): array
    {
        $query = PowerMarketProduct::where('status', 1);
        if ($ids !== null) $query->whereIn('id', $ids);
        $products = $query->order('id', 'asc')->select()->toArray();
        $products = TenantModelPolicyService::filterProducts($tenantId, $products);
        if (!$products) return [];
        $skus = PowerMarketSku::whereIn('product_id', array_column($products, 'id'))->where('status', 1)->select()->toArray();
        $skus = self::applyTenantPrices($tenantId, $skus);
        $byProduct = [];
        foreach ($skus as $sku) $byProduct[(int)$sku['product_id']][] = $sku;
        self::applyProductDisplays($tenantId, $products);
        foreach ($products as &$product) $product['skus'] = $byProduct[(int)$product['id']] ?? [];
        unset($product);
        return $products;
    }

    public static function saveProductDisplay(int $tenantId, int $productId, array $params): void
    {
        $product = PowerMarketProduct::where(['id' => $productId, 'resource_type' => PowerMarketService::TYPE_MODEL, 'status' => 1])->findOrEmpty();
        if ($product->isEmpty()) {
            throw new Exception('模型商品不存在或已下架');
        }
        self::saveDisplay($tenantId, $productId, $params);
    }

    private static function saveDisplay(int $tenantId, int $productId, array $params): void
    {
        $row = TenantPowerMarketProduct::where(['tenant_id' => $tenantId, 'product_id' => $productId])->findOrEmpty();
        $data = [
            'tenant_id' => $tenantId,
            'product_id' => $productId,
            'name' => mb_substr(trim((string)($params['name'] ?? '')), 0, 160, 'UTF-8'),
            'icon' => mb_substr(FileService::setFileUrl(trim((string)($params['icon'] ?? ''))), 0, 500, 'UTF-8'),
            'description' => mb_substr(trim((string)($params['description'] ?? '')), 0, 1000, 'UTF-8'),
            'update_time' => time(),
        ];
        if ($row->isEmpty()) {
            $data['create_time'] = time();
            TenantPowerMarketProduct::create($data);
            return;
        }
        $row->save($data);
    }

    public static function appDetail(int $tenantId, string $appCode): array
    {
        return MarketCatalogReadScope::run(static fn(): array => self::readAppDetail($tenantId, $appCode));
    }

    private static function readAppDetail(int $tenantId, string $appCode): array
    {
        $data = PowerMarketService::appDetail($appCode);
        if ($data === []) {
            return [];
        }
        self::applyProductDisplays($tenantId, $data['apis']);
        $apis = [];
        foreach ((array)($data['apis'] ?? []) as $api) {
            if ((int)($api['status'] ?? 0) !== 1) {
                continue;
            }
            $api['skus'] = array_values(array_filter((array)($api['skus'] ?? []), static fn (array $sku): bool => self::isPlatformAvailableSku($sku)));
            if ($api['skus'] === []) {
                continue;
            }
            $api['skus'] = self::applyTenantPrices($tenantId, $api['skus']);
            $apis[] = $api;
        }
        $data['apis'] = $apis;
        if ($data['apis'] === []) {
            return [];
        }
        $rows = $data['apis'];
        self::attachProductStats($tenantId, $rows);
        $available = array_filter($rows, static fn(array $row): bool => $row['sku_count'] > 0);
        $data['min_price'] = $available ? min(array_column($available, 'min_price')) : 0;
        $data['sku_count'] = array_sum(array_column($rows, 'sku_count'));
        $data['api_count'] = count($rows);
        $data['status'] = max(array_column($rows, 'status'));
        $data['status_text'] = (int)$data['status'] === 1 ? '上架' : '下架';
        $first = $data['apis'][0] ?? [];
        if (!empty($first['display_name_overridden'])) {
            $data['name'] = (string)($first['name'] ?? $data['name'] ?? $appCode);
        }
        if (!empty($first['display_description_overridden'])) {
            $data['description'] = (string)($first['description'] ?? $data['description'] ?? '');
        }
        if (!empty($first['display_icon_overridden'])) {
            $data['display_icon'] = (string)($first['display_icon'] ?? '');
        }
        return $data;
    }

    public static function saveAppDisplay(int $tenantId, string $appCode, array $params): void
    {
        $appCode = trim($appCode);
        if ($appCode === '') {
            throw new Exception('应用标识不能为空');
        }
        $products = PowerMarketProduct::where([
            'resource_type' => PowerMarketService::TYPE_APP_API,
            'upstream_app_code' => $appCode,
            'status' => 1,
        ])->select()->toArray();
        if ($products === []) {
            throw new Exception('应用 API 商品不存在或已下架');
        }
        Db::transaction(function () use ($tenantId, $products, $params): void {
            foreach ($products as $product) {
                self::saveDisplay($tenantId, (int)$product['id'], $params);
            }
        });
    }

    /**
     * @param array<int, array<string, mixed>> $prices
     */
    public static function savePrices(int $tenantId, int $productId, array $prices): void
    {
        if ($tenantId <= 0) {
            throw new Exception('租户信息无效');
        }
        $prices = MarketPriceWriteInput::rows($prices);
        MarketPriceWriteTransaction::run(function () use ($tenantId, $productId, $prices): void {
            // All price writers acquire owner 0, tenant, product, then SKU in that order.
            MarketPriceRuleService::lockOwner($tenantId);
            $product = PowerMarketProduct::where(['id' => $productId, 'status' => 1])->lock(true)->findOrEmpty();
            if ($product->isEmpty()) throw new Exception('商品已下架，不能配置');
            $skuById = [];
            foreach (PowerMarketSku::where('product_id', $productId)->order('id')->lock(true)->select()->toArray() as $sku) {
                $skuById[(int)$sku['id']] = $sku;
            }
            foreach ($prices as $price) {
                $skuId = $price['sku_id'];
                if (!isset($skuById[$skuId])) throw new Exception('计费 SKU 不存在');
                $sku = $skuById[$skuId];
                if (!self::isPlatformAvailableSku($sku)) throw new Exception('平台商品已下架，不能配置');
                MarketPriceRuleService::saveImageItems($tenantId, $sku, $price['item_prices'] ?? []);
                if (($price['items_only'] ?? false) === true) continue;
                $row = TenantPowerMarketSkuPrice::where(['tenant_id' => $tenantId, 'sku_id' => $skuId])->lock(true)->findOrEmpty();
                $current = MarketPriceRuleService::tenant($tenantId, $sku, $row->isEmpty() ? null : $row->toArray());
                $writePrice = empty($price['state_only']) && ($price['manual_override'] ?? true) !== false;
                $sale = $writePrice ? $price['sale_points'] : (float)$current['tenant']['price'];
                if ($writePrice) {
                    if (isset($sku['source_payload']['effective_rate_config'])) throw new Exception('分项 Token 费率请使用溢价设置');
                    MarketPriceWriteInput::assertExpected($price, (float)$current['tenant']['price']);
                    if ($sale < (float)$current['platform']['price']) throw new Exception('租户售价不能低于平台成本价');
                    MarketPriceRuleService::manual($tenantId, $productId, $skuId, $sale);
                }
                if ((int)($price['sale_status'] ?? 1) === 1) {
                    self::assertShelfPrices($tenantId, $sku);
                }
                $data = ['tenant_id' => $tenantId, 'sku_id' => $skuId,
                    'sale_status' => (int)($price['sale_status'] ?? 1) === 1 ? 1 : 0, 'update_time' => time()];
                // A shelf switch must never write a stale price or turn inheritance into manual pricing.
                if ($writePrice || $row->isEmpty()) $data['sale_points'] = $sale;
                if ($row->isEmpty()) TenantPowerMarketSkuPrice::create($data + ['create_time' => time()]);
                else $row->save($data);
            }
        });
    }

    /**
     * 批量更新租户模型 SKU 的上架状态。
     *
     * 已配置 SKU 只更新状态，保留租户自主定价；未配置 SKU 首次按平台成本价创建。
     * 当 all 为 true 时，按当前模型市场筛选条件处理全部匹配商品，而不受前端分页限制。
     *
     * @param array<int, mixed> $productIds
     * @return array{products: int, skus: int}
     */
    public static function batchShelf(
        int $tenantId,
        array $productIds,
        int $saleStatus,
        bool $all = false,
        string $keyword = '',
        string $modelType = '',
        $status = '',
        array $filters = []
    ): array {
        if ($tenantId <= 0) {
            throw new Exception('租户信息无效');
        }

        if ($all && (!in_array($modelType, ['', 'text', 'image', 'video', 'other'], true)
            || !in_array($filters['agent_only'] ?? 0, [0, '0', false], true))) {
            throw new Exception('当前模型筛选不支持批量上下架');
        }
        $query = PowerMarketProduct::where([
            'resource_type' => PowerMarketService::TYPE_MODEL,
            'status' => 1,
        ]);
        $modelType = trim($modelType);
        if (in_array($modelType, ['text', 'image', 'video', 'other'], true)) {
            $query->where('model_type', $modelType);
        }
        $keyword = trim($keyword);
        MarketModelFilter::applyApiStatus($query, $tenantId, $filters['api_status'] ?? '');
        self::applyModelKeyword($query, $tenantId, $keyword);
        if (!$all) {
            $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));
            if ($productIds === []) {
                throw new Exception('请选择模型商品');
            }
            $query->whereIn('id', $productIds);
        }

        $products = TenantModelPolicyService::filterProducts($tenantId, $query->select()->toArray());
        $products = MarketModelFilter::products($products, $filters);
        self::attachProductStats($tenantId, $products);
        $products = array_values(array_filter($products, static function (array $product) use ($all, $status): bool {
            if ((int)($product['platform_status'] ?? 0) !== 1) {
                return false;
            }
            return !$all || $status === '' || $status === null || (int)$product['status'] === (int)$status;
        }));
        if ($products === []) {
            throw new Exception('当前筛选条件下没有可操作的模型');
        }

        $productIds = array_values(array_unique(array_map(static fn (array $product): int => (int)$product['id'], $products)));
        $skus = PowerMarketSku::whereIn('product_id', $productIds)->select()->toArray();
        $skus = array_values(array_filter($skus, static fn (array $sku): bool => self::isPlatformAvailableSku($sku)));
        if ($skus === []) {
            throw new Exception('当前筛选条件下没有可操作的计费 SKU');
        }

        $skuIds = array_values(array_unique(array_map(static fn (array $sku): int => (int)$sku['id'], $skus)));
        $saleStatus = $saleStatus === 1 ? 1 : 0;
        $now = time();

        MarketPriceWriteTransaction::run(function () use ($tenantId, $skuIds, $saleStatus, $now): void {
            MarketPriceRuleService::lockOwner($tenantId);
            $skus = PowerMarketSku::whereIn('id', $skuIds)->order('id')->lock(true)->select()->toArray();
            $configuredBySku = array_column(TenantPowerMarketSkuPrice::where('tenant_id', $tenantId)
                ->whereIn('sku_id', $skuIds)->order('sku_id')->lock(true)->select()->toArray(), null, 'sku_id');
            foreach ($skus as $sku) {
                if (!self::isPlatformAvailableSku($sku)) throw new Exception('平台商品状态已更新，请刷新后重试');
                $skuId = (int)$sku['id'];
                $configured = $configuredBySku[$skuId] ?? null;
                if ($saleStatus === 1) self::assertShelfPrices($tenantId, $sku);
                if ($configured !== null) {
                    TenantPowerMarketSkuPrice::where('id', (int)$configured['id'])->update([
                        'sale_status' => $saleStatus,
                        'update_time' => $now,
                    ]);
                    continue;
                }
                TenantPowerMarketSkuPrice::create([
                    'tenant_id' => $tenantId,
                    'sku_id' => $skuId,
                    'sale_points' => MarketPriceRuleService::tenant($tenantId, $sku)['tenant']['price'],
                    'sale_status' => $saleStatus,
                    'create_time' => $now,
                    'update_time' => $now,
                ]);
            }
        });

        return ['products' => count($productIds), 'skus' => count($skus)];
    }

    private static function assertShelfPrices(int $tenantId, array $sku): void
    {
        $scalar = MarketPriceRuleService::tenant($tenantId, $sku);
        $tokens = MarketFileQaTokenPricing::display($sku, $tenantId);
        $image = MarketImageItemBilling::prices($sku, $tenantId);
        if (!$scalar['valid'] || !($tokens['valid'] ?? true) || !($image['valid'] ?? true)) {
            throw new Exception('规格「'.($sku['title'] ?: $sku['sku_key']).'」价格无效，请检查各项售价和进货价后再上架');
        }
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private static function attachProductStats(int $tenantId, array &$rows): void
    {
        $ids = array_values(array_filter(array_column($rows, 'id')));
        $stats = [];
        if ($ids !== []) {
            $skus = PowerMarketSku::whereIn('product_id', $ids)->select()->toArray();
            $skuIds = array_values(array_filter(array_column($skus, 'id')));
            $tenantPrices = $skuIds === [] ? [] : TenantPowerMarketSkuPrice::where('tenant_id', $tenantId)->whereIn('sku_id', $skuIds)->select()->toArray();
            $pricesBySku = [];
            foreach ($tenantPrices as $price) {
                $pricesBySku[(int)$price['sku_id']] = $price;
            }
            foreach ($skus as $sku) {
                $platformEnabled = self::isPlatformAvailableSku($sku);
                if (!$platformEnabled) {
                    continue;
                }
                $id = (int)$sku['product_id'];
                $stats[$id]['platform_sku_count'] = (int)($stats[$id]['platform_sku_count'] ?? 0) + 1;
                if (isset($sku['source_payload']['image_item_billing'])) $stats[$id]['has_image_billing_items'] = true;
                $tenantPrice = $pricesBySku[(int)$sku['id']] ?? null;
                $tenantEnabled = $platformEnabled && (int)($tenantPrice['sale_status'] ?? 1) === 1;
                if (!$tenantEnabled) {
                    continue;
                }
                if (isset($sku['source_payload']['effective_rate_config'])) $stats[$id]['has_token_rates'] = true;
                $resolved = MarketPriceRuleService::tenant($tenantId, $sku, $tenantPrice);
                $imageRates = MarketImageItemBilling::prices($sku, $tenantId);
                $tokenRates = MarketFileQaTokenPricing::display($sku, $tenantId);
                if (!$resolved['valid'] || !($imageRates['valid'] ?? true) || !($tokenRates['valid'] ?? true)) continue;
                $stats[$id]['sku_count'] = (int)($stats[$id]['sku_count'] ?? 0) + 1;
                if (($imageRates['mode'] ?? '') === 'token_items') $stats[$id]['has_token_rates'] = true;
                $input = $imageRates['items']['input_images']['tenant'] ?? null;
                if ($input !== null) $stats[$id]['min_input_points'] = min($stats[$id]['min_input_points'] ?? (float)$input,(float)$input);
                $price = (float)($imageRates['items']['base']['tenant'] ?? $resolved['tenant']['price']);
                $stats[$id]['min_price'] = isset($stats[$id]['min_price']) ? min($stats[$id]['min_price'], $price) : $price;
            }
        }
        foreach ($rows as &$row) {
            $id = (int)$row['id'];
            $row = PowerMarketService::formatProduct($row);
            $row['sku_count'] = (int)($stats[$id]['sku_count'] ?? 0);
            $row['min_input_points'] = $stats[$id]['min_input_points'] ?? null;
            $row['has_image_billing_items'] = !empty($stats[$id]['has_image_billing_items']);
            if (!empty($stats[$id]['has_token_rates'])) $row['has_token_rates'] = true;
            $row['min_price'] = (float)($stats[$id]['min_price'] ?? 0);
            $row['platform_status'] = (int)($stats[$id]['platform_sku_count'] ?? 0) > 0 ? 1 : 0;
            $row['status'] = $row['sku_count'] > 0 ? 1 : 0;
            $row['status_text'] = $row['status'] === 1 ? '上架' : '下架';
        }
        unset($row);
    }

    /**
     * @param array<int, array<string, mixed>> $skus
     * @return array<int, array<string, mixed>>
     */
    private static function applyTenantPrices(int $tenantId, array $skus): array
    {
        $ids = array_values(array_filter(array_column($skus, 'id')));
        $configured = $ids === [] ? [] : TenantPowerMarketSkuPrice::where('tenant_id', $tenantId)->whereIn('sku_id', $ids)->select()->toArray();
        $bySku = [];
        foreach ($configured as $row) {
            $bySku[(int)$row['sku_id']] = $row;
        }
        foreach ($skus as &$sku) {
            $price = $bySku[(int)$sku['id']] ?? null;
            $platformEnabled = self::isPlatformAvailableSku($sku);
            $resolved = MarketPriceRuleService::tenant($tenantId, $sku, $price);
            $platformSale = (float)$resolved['platform']['price'];
            $tenantSale = (float)$resolved['tenant']['price'];
            $sku['tenant_price_rule'] = $resolved['tenant'];
            $rates = MarketFileQaTokenPricing::display($sku, $tenantId);
            if ($rates !== null) {
                $sku['token_rates'] = $rates;
                unset($sku['source_payload']['effective_rate_config']);
            }
            $imageRates = MarketImageItemBilling::display(MarketImageItemBilling::prices($sku, $tenantId), $tenantId);
            if ($imageRates !== null) {
                $sku['image_billing_items'] = $imageRates;
                $sku['image_billing_items']['native_meter'] = \app\common\service\open_platform\OpenNativeImageItems::structure(
                    (array)$sku['source_payload']['image_item_billing']
                );
                unset($sku['source_payload']['image_item_billing']);
            } elseif (($included = MarketGenerationMeter::freeInputImages($sku)) !== null) {
                $sku['free_input_images'] = $included;
            }
            $sku['pricing_valid'] = $resolved['valid'] && ($rates['valid'] ?? true) && ($imageRates['valid'] ?? true);
            $sku['platform_sale_points'] = $platformSale;
            $sku['sale_points'] = $tenantSale;
            $sku['platform_sale_status'] = $platformEnabled ? 1 : 0;
            $sku['sale_status'] = $sku['pricing_valid'] && $platformEnabled && (int)($price['sale_status'] ?? 1) === 1 ? 1 : 0;
            $sku['gross_margin_points'] = round($tenantSale - $platformSale, 6);
            $sku += MarketGenerationMeter::priceDisplayFields($sku);
        }
        unset($sku);
        return $skus;
    }

    /** @param array<int, array<string, mixed>>|array<string, mixed> $rows */
    public static function applyProductDisplays(int $tenantId, array &$rows): void
    {
        $isOne = isset($rows['id']);
        $items = $isOne ? [&$rows] : $rows;
        $ids = array_values(array_filter(array_map(static fn (array $row): int => (int)($row['id'] ?? 0), $items)));
        if ($ids === []) {
            return;
        }
        $overrides = TenantPowerMarketProduct::where('tenant_id', $tenantId)->whereIn('product_id', $ids)->select()->toArray();
        $byProduct = array_column($overrides, null, 'product_id');
        foreach ($items as &$item) {
            $override = $byProduct[(int)$item['id']] ?? [];
            $item['origin_name'] = (string)($item['name'] ?? '');
            $item['origin_description'] = (string)($item['description'] ?? '');
            $item['display_name_overridden'] = !empty($override['name']);
            $item['display_icon_overridden'] = !empty($override['icon']);
            $item['display_description_overridden'] = !empty($override['description']);
            $item['display_overridden'] = $item['display_name_overridden'] || $item['display_icon_overridden'] || $item['display_description_overridden'];
            $item['display_name'] = trim((string)($override['name'] ?? '')) ?: $item['origin_name'];
            $icon = trim((string)($override['icon'] ?? ''));
            $item['display_icon'] = $icon === '' ? '' : FileService::getFileUrl($icon);
            $item['display_description'] = trim((string)($override['description'] ?? '')) ?: $item['origin_description'];
            $item['name'] = $item['display_name'];
            $item['description'] = $item['display_description'];
        }
        unset($item);
        if (!$isOne) {
            $rows = $items;
        }
    }

    /**
     * 平台商品状态是租户市场的硬上限。
     *
     * @param array<string, mixed> $sku
     */
    private static function isPlatformAvailableSku(array $sku): bool
    {
        return (int)($sku['status'] ?? 0) === 1 && (int)($sku['sale_status'] ?? 1) === 1;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     * @return array{lists: array<int, array<string, mixed>>, count: int}
     */
    private static function paginate(array $rows, int $pageNo, int $pageSize): array
    {
        $pageNo = max(1, $pageNo);
        $pageSize = min(100, max(1, $pageSize));
        return [
            'lists' => array_slice($rows, ($pageNo - 1) * $pageSize, $pageSize),
            'count' => count($rows),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function arrayValue($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || trim($value) === '') {
            return [];
        }
        $decoded = json_decode($value, true);
        return is_array($decoded) ? $decoded : [];
    }
}
