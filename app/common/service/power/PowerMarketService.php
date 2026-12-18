<?php

namespace app\common\service\power;

use app\common\model\power\PowerMarketProduct;
use app\common\model\power\PowerMarketSku;
use app\common\service\app\UpstreamPricingService;
use Exception;
use think\facade\Db;

class PowerMarketService
{
    public const SOURCE_LIKEADMIN_API = 'likeadmin_api';
    public const TYPE_MODEL = 'model';
    public const TYPE_APP_API = 'app_api';
    public const MODEL_TYPES = ['text', 'image', 'video', 'other'];
    private const UPSTREAM_RETRY_ATTEMPTS = 2;
    private const UPSTREAM_PRICING_BATCH_SIZE = 25;

    public static function productTypes(): array
    {
        return [
            self::TYPE_MODEL => '模型 API',
            self::TYPE_APP_API => '应用 API',
        ];
    }

    /** @return array<int, array{id:int,code:string,name:string}> */
    public static function appCategories(): array
    {
        return [
            ['id' => 1, 'code' => 'text', 'name' => '文本生成'],
            ['id' => 2, 'code' => 'image', 'name' => '图片生成'],
            ['id' => 3, 'code' => 'video', 'name' => '视频生成'],
            ['id' => 4, 'code' => 'audio', 'name' => '音频生成'],
            ['id' => 5, 'code' => 'other', 'name' => '其他'],
        ];
    }

    public static function detail(int $id): array
    {
        $product = PowerMarketProduct::findOrEmpty($id);
        if ($product->isEmpty()) {
            return [];
        }
        $data = self::formatProduct($product->toArray());
        // Only current upstream SKU rows belong in the editable market price
        // surface. Retired rows remain in storage for historical consumption
        // snapshots, but must never be displayed or made sellable again.
        $data['skus'] = PowerMarketSku::where('product_id', $id)
            ->where('status', 1)
            ->order(['sort' => 'desc', 'id' => 'asc'])
            ->select()
            ->toArray();
        foreach ($data['skus'] as &$sku) {
            $sku = self::formatSku($sku);
        }
        unset($sku);

        return $data;
    }

    /**
     * 保存平台给租户的成本价。上游结算价只由同步任务维护，不能被人工修改。
     *
     * @param array<int, array<string, mixed>> $prices
     */
    public static function savePrices(int $productId, array $prices, ?array $capabilityOverrides = null, int $adminId = 0): void
    {
        $prices = MarketPriceWriteInput::rows($prices);
        if ($capabilityOverrides !== null) $capabilityOverrides = MarketModelCapabilities::validate($capabilityOverrides);
        MarketPriceWriteTransaction::run(function () use ($prices, $productId, $capabilityOverrides, $adminId): void {
            MarketPriceRuleService::lockOwner(0);
            $product = PowerMarketProduct::where('id', $productId)->lock(true)->findOrEmpty();
            if ($product->isEmpty()) throw new Exception('商品不存在');
            if ($capabilityOverrides !== null) {
                if ($product['resource_type'] !== self::TYPE_MODEL || $adminId <= 0) throw new Exception('仅平台管理员可校正模型能力');
                $snapshot = self::arrayValue($product['source_payload']);
                $snapshot[MarketModelCapabilities::KEY] = ['identity'=>MarketModelCapabilityVerification::identity($product->toArray()),
                    'values'=>$capabilityOverrides, 'admin_id'=>$adminId, 'updated_at'=>time()];
                $product->save(['source_payload'=>$snapshot]);
            }
            $skuById = [];
            foreach (PowerMarketSku::where('product_id', $productId)->where('status', 1)->order('id')->lock(true)->select()->toArray() as $sku) {
                $skuById[(int)$sku['id']] = $sku;
            }
            foreach ($prices as $price) {
                $skuId = $price['sku_id'];
                if (!isset($skuById[$skuId])) throw new Exception('计费 SKU 不存在');
                $sku = $skuById[$skuId];
                MarketPriceRuleService::saveImageItems(0, $sku, $price['item_prices'] ?? []);
                if (($price['items_only'] ?? false) === true) continue;
                $writePrice = empty($price['state_only']) && ($price['manual_override'] ?? true) !== false;
                $data = ['sale_status' => (int)($price['sale_status'] ?? $price['status'] ?? 1) === 1 ? 1 : 0, 'update_time' => time()];
                if ($writePrice) {
                    if (isset($sku['source_payload']['effective_rate_config'])) throw new Exception('分项 Token 费率请使用溢价设置');
                    MarketPriceWriteInput::assertExpected($price, (float)$sku['sale_points']);
                    $sale = $price['sale_points'];
                    if ($sale < max(0, (float)($sku['upstream_price'] ?? 0))) throw new Exception('租户成本价不能低于上游结算价');
                    MarketPriceRuleService::manual(0, $productId, $skuId, $sale);
                    $data['sale_points'] = MarketPricePolicy::databaseValue($sale);
                }
                PowerMarketSku::where('id', $skuId)->update($data);
            }
        });
    }

    /** @param array<int, int> $productIds */
    public static function batchShelf(array $productIds, int $saleStatus): int
    {
        $productIds = array_values(array_unique(array_filter(array_map('intval', $productIds))));
        if ($productIds === []) {
            throw new Exception('请选择模型商品');
        }
        $saleStatus = $saleStatus === 1 ? 1 : 0;
        return MarketPriceWriteTransaction::run(static function () use ($productIds, $saleStatus): int {
            MarketPriceRuleService::lockOwner(0);
            return PowerMarketSku::whereIn('product_id', $productIds)->where('status', 1)
                ->update(['sale_status' => $saleStatus, 'update_time' => time()]);
        });
    }

    /**
     * 应用 API 在市场中按应用聚合展示，价格仍以每个 API 的 SKU 为准。
     *
     * @return array{lists: array<int, array<string, mixed>>, count: int}
     */
    public static function apps(string $keyword = '', $status = '', int $pageNo = 1, int $pageSize = 15, string $categoryCode = '', $apiStatus = '', string $successOrder = ''): array
    {
        $query = PowerMarketProduct::where('resource_type', self::TYPE_APP_API);
        MarketModelFilter::applyApiStatus($query, 0, $apiStatus);
        $products = $query->order(['status' => 'desc', 'update_time' => 'desc', 'id' => 'desc'])
            ->select()
            ->toArray();
        $groups = self::groupApps($products);
        $keyword = trim($keyword);
        if ($keyword !== '') {
            $keyword = mb_strtolower($keyword);
            $groups = array_values(array_filter($groups, static function (array $item) use ($keyword): bool {
                return str_contains(mb_strtolower($item['name'] . ' ' . $item['app_code'] . ' ' . $item['description']), $keyword);
            }));
        }
        if ($status !== '' && $status !== null) {
            $groups = array_values(array_filter($groups, static fn (array $item): bool => (int)$item['status'] === (int)$status));
        }
        $categoryCode = strtolower(trim($categoryCode));
        if ($categoryCode !== '') {
            $groups = array_values(array_filter($groups, static fn (array $item): bool => (string)($item['category_code'] ?? '') === $categoryCode));
        }
        $groups = MarketHealth::sort(MarketHealth::attachGroups($groups, $products), $successOrder);
        $count = count($groups);
        $pageNo = max(1, $pageNo);
        $pageSize = min(100, max(1, $pageSize));
        return [
            'lists' => array_slice($groups, ($pageNo - 1) * $pageSize, $pageSize),
            'count' => $count,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function appDetail(string $appCode): array
    {
        $appCode = trim($appCode);
        if ($appCode === '') {
            return [];
        }
        $products = PowerMarketProduct::where('resource_type', self::TYPE_APP_API)
            ->where('upstream_app_code', $appCode)
            ->order(['status' => 'desc', 'update_time' => 'desc', 'id' => 'asc'])
            ->select()
            ->toArray();
        $groups = self::groupApps($products);
        if ($groups === []) {
            return [];
        }
        $data = $groups[0];
        $data['apis'] = [];
        foreach ($products as $product) {
            $item = self::formatProduct($product);
            $item['skus'] = PowerMarketSku::where('product_id', (int)$product['id'])
                ->where('status', 1)
                ->order(['sort' => 'desc', 'id' => 'asc'])
                ->select()
            ->toArray();
            foreach ($item['skus'] as &$sku) {
                $sku = self::formatSku($sku);
            }
            unset($sku);
            $data['apis'][] = $item;
        }
        return $data;
    }

    /**
     * 将上游 API Key 实际可调用的商品价格同步为本平台的结算成本。
     *
     * @return array<string, mixed>
     */
    /** Refresh one application without reconciling or changing other catalogue entries. */
    public static function syncApplicationFromUpstream(string $appCode): array
    {
        $app = null;
        foreach (UpstreamPricingService::queryApps() as $row) {
            if ((string)($row['code'] ?? '') === $appCode) { $app = $row; break; }
        }
        if ($app === null) throw new Exception('上游应用目录中不存在该应用');
        $requests = []; $metadata = [];
        foreach ((array)($app['apis'] ?? []) as $api) {
            $code = trim((string)($api['code'] ?? ''));
            if ($code === '') continue;
            $key = 'app_api:' . $appCode . ':' . $code;
            $requests[] = ['local_key' => $key, 'type' => self::TYPE_APP_API, 'app_code' => $appCode, 'api_code' => $code];
            $metadata[$key] = self::appApiMetadata($app, $api);
        }
        $items = (array)(UpstreamPricingService::queryBatch($requests)['items'] ?? []);
        if ($items === []) throw new Exception('上游未返回该应用的价格规格');
        return Db::transaction(function () use ($appCode, $items, $metadata) {
            $summary = ['app_code' => $appCode, 'products' => 0, 'skus' => 0];
            foreach ($items as $item) {
                $resource = (array)($item['resource'] ?? []);
                if ((string)($item['type'] ?? '') !== self::TYPE_APP_API || (string)($resource['app_code'] ?? '') !== $appCode) continue;
                $skus = array_values(array_filter((array)($item['pricing_v2']['items'] ?? []), 'is_array'));
                if (empty($item['available']) || ($skus === [] && (string)($resource['api_code'] ?? '') !== 'query')) continue;
                $item['market_metadata'] = $metadata[(string)($item['local_key'] ?? '')] ?? [];
                $product = self::upsertProduct(self::TYPE_APP_API, $resource, $item);
                if ($product === null) continue;
                $summary['products']++;
                // Only retire replaced specifications of this exact product after a complete response.
                if ($skus !== []) PowerMarketSku::where('product_id', (int)$product['id'])->update(['status' => 0, 'update_time' => time()]);
                foreach ($skus as $sku) { self::upsertSku((int)$product['id'], $sku, $item); $summary['skus']++; }
            }
            return $summary;
        });
    }

    /** Model-only maintenance leaves application products and pricing untouched. */
    /** Refresh one declared model series without retiring or repricing unrelated products. */
    public static function syncModelSeriesFromUpstream(string $code): array
    {
        if ($code === '' || strlen($code) > 160) throw new Exception('模型编码无效');
        $matches = array_values(array_filter(UpstreamPricingService::queryModels('text', true), static fn($m) =>
            (string)($m['model_code'] ?? $m['code'] ?? $m['id'] ?? '') === $code));
        if (!$matches) throw new Exception('上游目录尚未提供该模型系列');
        $ids = [];
        foreach ($matches as $model) {
            $model = self::mergeDeveloperDocModelDetail($model);
            $request = ['type'=>self::TYPE_MODEL, 'model'=>$code, 'channel'=>(string)($model['channel_code'] ?? ''),
                'catalog_model'=>$model, 'market_metadata'=>[
                    'model_name'=>$model['name'] ?? $code, 'model_type'=>'text', 'upstream_metadata'=>$model,
                    'protocol'=>$model['protocol'] ?? '', 'protocols'=>$model['protocols'] ?? [],
                    'capabilities'=>$model['capabilities'] ?? [], 'input_modalities'=>$model['input_modalities'] ?? [],
                    'default_params'=>$model['default_params'] ?? [], 'params_schema'=>$model['params_schema'] ?? [],
                    'max_tokens'=>$model['max_tokens'] ?? 0, 'context_window'=>self::modelContextWindow($model),
                    'developer_doc_slug'=>$model['developer_doc_slug'] ?? '', 'api_doc'=>$model['api_doc'] ?? '',
                ]];
            $item = self::catalogPricingItem($request);
            if (!$item) $item = UpstreamPricingService::queryModel($code, $request['channel']);
            if (empty($item['available']) || empty($item['pricing_v2']['items'])) throw new Exception('上游模型计价尚未就绪');
            $item['market_metadata'] = $request['market_metadata'];
            $item['request'] = ['type'=>'model','model'=>$code,'channel'=>$request['channel']];
            $ids[] = Db::transaction(static function() use ($item): int {
                $product = self::upsertProduct(self::TYPE_MODEL, $item['resource'], $item, true);
                if (!$product) throw new Exception('模型目录身份无效');
                PowerMarketSku::where('product_id', $product['id'])->update(['status'=>0,'update_time'=>time()]);
                foreach ($item['pricing_v2']['items'] as $sku) self::upsertSku((int)$product['id'], $sku, $item, 0);
                return (int)$product['id'];
            });
        }
        return ['model_code'=>$code,'product_ids'=>$ids];
    }

    public static function syncFromUpstream(bool $modelsOnly = false, ?array $modelTypes = null, bool $appsOnly = false, bool $bounded = false): array
    {
        $summary = UpstreamPricingService::withCatalogBatch(static fn(): array => self::readUpstreamSync($modelsOnly, $modelTypes, $appsOnly, $bounded));
        if (!$modelsOnly && $modelTypes === null && !$appsOnly && !$bounded && empty($summary['partial_success'])) {
            PowerMarketPriceSyncService::recordFullSync($summary);
        }
        return $summary;
    }

    private static function readUpstreamSync(bool $modelsOnly, ?array $modelTypes, bool $appsOnly, bool $bounded): array
    {
        $modelTypes = $appsOnly ? [] : ($modelTypes ?? self::MODEL_TYPES);
        if ((!$appsOnly && $modelTypes === []) || array_diff($modelTypes, self::MODEL_TYPES)) throw new Exception('模型同步分类无效');
        $modelTypes = array_values(array_unique($modelTypes));
        $requests = [];
        $models = [];
        $syncedModelTypes = [];
        $emptyModelTypes = [];
        $typeErrors = [];
        foreach ($modelTypes as $modelType) {
            try {
                $remoteModels = self::withUpstreamRetry(fn() => UpstreamPricingService::queryModels($modelType, true, $bounded ? 10 : 35), !$bounded);
                $syncedModelTypes[] = $modelType;
                UpstreamPricingService::prefetchMetadata($remoteModels);
                $acceptedModels = 0;
                foreach ($remoteModels as $model) {
                    $declaredType = self::syncModelType($model, ['model_type' => $modelType]);
                    if ($declaredType === '') continue;
                    $acceptedModels++;
                    $model = self::mergeDeveloperDocModelDetail($model);
                    $code = trim((string)($model['model_code'] ?? $model['code'] ?? ''));
                    if ($code === '') {
                        continue;
                    }
                    $channel = trim((string)($model['channel_code'] ?? ''));
                    $models[$code . '|' . $channel] = array_merge($model, [
                        'type_code' => $declaredType,
                    ]);
                }
                if ($acceptedModels === 0) $emptyModelTypes[] = $modelType;
            } catch (\Throwable $e) {
                // A single upstream type must not prevent other model types from reaching the market.
                $typeErrors[$modelType] = '同步失败';
            }
        }
        foreach ($models as $model) {
            $code = trim((string)($model['model_code'] ?? $model['code'] ?? ''));
            if ($code === '') {
                continue;
            }
            $modelType = self::normalizeModelType((string)($model['type_code'] ?? 'text'));
            $requests[] = [
                'local_key' => 'model:' . $code . ':' . trim((string)($model['channel_code'] ?? '')),
                'type' => self::TYPE_MODEL,
                'model' => $code,
                'channel' => trim((string)($model['channel_code'] ?? '')),
                'market_scope' => self::TYPE_MODEL . ':' . $modelType,
                // Factory models are returned by the catalogue with their
                // authoritative pricing_v2 payload. Keep it with the request
                // so an older upstream pricing/batch implementation which
                // cannot resolve a blank channel_code does not block a safe
                // market-price refresh.
                'catalog_model' => $model,
                'market_metadata' => [
                    'model_name' => trim((string)($model['model_name'] ?? $model['name'] ?? $code)),
                    'model_description' => trim((string)($model['description'] ?? '')),
                    'model_type' => $modelType,
                    // The current catalogue owns classification. pricing/batch may
                    // still return a former image/video type after reclassification.
                    'catalog_model_type' => $modelType,
                    'protocol' => (string)($model['protocol'] ?? ''),
                    'protocols' => is_array($model['protocols'] ?? null) ? $model['protocols'] : preg_split('/[,|\s]+/', (string)($model['protocols'] ?? ''), -1, PREG_SPLIT_NO_EMPTY),
                    'params_schema' => is_array($model['params_schema'] ?? null) ? $model['params_schema'] : [],
                    // These are model API defaults, not market pricing or SKU parameters.
                    // Keep them in the snapshot so business apps can call the selected model
                    // without depending on the legacy AIGC chat application's model tables.
                    'default_params' => is_array($model['default_params'] ?? null) ? $model['default_params'] : [],
                    'max_tokens' => (int)($model['max_tokens'] ?? 0),
                    // Keep a structured context limit when an upstream catalogue
                    // provides it. Do not parse prose documentation: it is neither
                    // stable nor suitable for request-admission decisions.
                    'context_window' => self::modelContextWindow($model),
                    'capabilities' => (array)($model['capabilities'] ?? []),
                    'input_modalities' => (array)($model['input_modalities'] ?? []),
                    'supports_vision' => !empty($model['supports_vision']),
                    'developer_doc_slug' => trim((string)($model['developer_doc_slug'] ?? '')),
                    'api_doc' => trim((string)($model['api_doc'] ?? '')),
                    'developer_doc_content' => trim((string)($model['developer_doc_content'] ?? '')),
                    // Keep the complete model response. New provider capability fields
                    // must be available to the market without another schema release.
                    'upstream_metadata' => $model,
                ],
            ];
        }
        self::appendExistingModelsForEmptyCatalogTypes($requests, $emptyModelTypes);

        $appsSynced = false;
        try {
            $remoteApps = $modelsOnly ? [] : self::withUpstreamRetry(fn() => UpstreamPricingService::queryApps($bounded ? 10 : 35), !$bounded);
            UpstreamPricingService::prefetchMetadata([], $remoteApps);
            foreach ($remoteApps as $app) {
                $appCode = trim((string)($app['code'] ?? ''));
                if ($appCode === '') {
                    continue;
                }
                foreach ((array)($app['apis'] ?? []) as $api) {
                    if (!is_array($api)) {
                        continue;
                    }
                    $apiCode = trim((string)($api['code'] ?? ''));
                    if ($apiCode === '') {
                        continue;
                    }
                    $requests[] = [
                        'local_key' => 'app_api:' . $appCode . ':' . $apiCode,
                        'type' => self::TYPE_APP_API,
                        'app_code' => $appCode,
                        'api_code' => $apiCode,
                        'market_scope' => self::TYPE_APP_API,
                        // The app catalogue declares capabilities per API. Persist
                        // that contract so every client uses supplier-backed data.
                        'market_metadata' => self::appApiMetadata($app, $api),
                    ];
                }
            }
            $appsSynced = !$modelsOnly;
        } catch (\Throwable $e) {
            $typeErrors['app_api'] = '同步失败';
        }

        $items = [];
        $metadataByLocalKey = [];
        $requestsByScope = [];
        foreach ($requests as $request) {
            $metadataByLocalKey[(string)$request['local_key']] = (array)($request['market_metadata'] ?? []);
            $scope = (string)($request['market_scope'] ?? '');
            if ($scope !== '') {
                $requestsByScope[$scope][] = $request;
            }
        }
        $syncedScopes = [];
        $failedPricingBatches = [];
        foreach ($requestsByScope as $scope => $scopeRequests) {
            $scopeItems = [];
            $scopeComplete = true;
            $batchRequests = [];
            foreach ($scopeRequests as $request) {
                $catalogItem = self::catalogPricingItem($request);
                if ($catalogItem !== []) {
                    $scopeItems[] = $catalogItem;
                    continue;
                }
                $batchRequests[] = $request;
            }
            $chunks = array_chunk($batchRequests, self::UPSTREAM_PRICING_BATCH_SIZE);
            UpstreamPricingService::prefetchPricing($chunks);
            foreach ($chunks as $chunkIndex => $chunk) {
                try {
                    $scopeItems = array_merge($scopeItems, self::withUpstreamRetry(fn() => UpstreamPricingService::queryBatch($chunk), !$bounded)['items'] ?? []);
                } catch (\Throwable $e) {
                    // Keep the last known price for this chunk. A partial
                    // upstream outage must not unpublish unrelated products.
                    $scopeComplete = false;
                    $failedPricingBatches[$scope][] = $chunkIndex + 1;
                }
            }
            // A successful transport response with no items is not proof that
            // every local product in this scope was removed upstream. This can
            // happen while an upstream catalogue is rebuilding. Only reconcile
            // missing local products after every batch in this scope completed.
            if ($scopeItems !== []) {
                $items = array_merge($items, $scopeItems);
            }
            if ($scopeComplete && $scopeItems !== []) {
                $syncedScopes[$scope] = true;
            } elseif (!$scopeComplete) {
                $typeErrors[str_replace(self::TYPE_MODEL . ':', '', $scope)] = '部分 SKU 价格同步失败，已保留旧价格';
            }
        }
        foreach ($items as &$item) {
            $item['market_metadata'] = $metadataByLocalKey[(string)($item['local_key'] ?? '')] ?? [];
            if (($item['type'] ?? '') === self::TYPE_MODEL) {
                $metadata=$item['market_metadata'];
                $bound=MarketGenerationSourceIdentity::bind((array)($metadata['upstream_metadata'] ?? []),(array)($item['resource'] ?? []));
                $bound=self::mergeDeveloperDocModelDetail($bound);
                $metadata['upstream_metadata']=$bound;
                if (($metadata['catalog_model_type'] ?? '') === 'other') {
                    $categories = self::developerDocSlugMaps()['other_categories'];
                    if ($categories['available']) {
                        $metadata['other_category'] = $categories['models'][(int)($item['resource']['model_id'] ?? 0)] ?? [];
                    } else {
                        $typeErrors['other_categories'] = '其他分类目录暂不可用，已保留原分类';
                    }
                }
                foreach (['params_schema','default_params','max_reference_images','max_reference_audios','max_reference_videos'] as $field) {
                    if (!self::metadataValuePresent($metadata[$field] ?? null) && self::metadataValuePresent($bound[$field] ?? null)) $metadata[$field]=$bound[$field];
                }
                foreach (['developer_doc_slug','developer_doc_content','api_doc'] as $field) if (self::metadataValuePresent($bound[$field] ?? null)) $metadata[$field]=$bound[$field];
                $item['market_metadata']=$metadata;
            }
        }
        unset($item);
        $items = self::deduplicatePricingItems($items);

        $seenByScope = [];
        $summary = ['products' => 0, 'skus' => 0, 'unavailable' => 0];
        Db::transaction(function () use ($items, &$seenByScope, &$summary, $syncedScopes) {
            foreach ($items as $item) {
                if (!is_array($item)) {
                    $summary['unavailable']++;
                    continue;
                }
                $resource = (array)($item['resource'] ?? []);
                $type = (string)($item['type'] ?? '');
                $pricing = (array)($item['pricing_v2'] ?? []);
                $skuItems = array_values(array_filter((array)($pricing['items'] ?? []), 'is_array'));
                // A query API is a lifecycle endpoint, not a billable product:
                // it legitimately has no pricing_v2 SKU rows. Keep it
                // published when upstream confirms availability so runtimes
                // can verify the submit API has a complete task loop.
                $isLifecycleApi = $type === self::TYPE_APP_API
                    && strtolower(trim((string)($resource['api_code'] ?? ''))) === 'query'
                    && !empty($item['available']);
                $available = !empty($item['available']) && ($skuItems !== [] || $isLifecycleApi);
                $product = self::upsertProduct($type, $resource, $item, $available);
                if ($product === null) {
                    $summary['unavailable']++;
                    continue;
                }
                $scope = $type === self::TYPE_MODEL
                    ? self::TYPE_MODEL . ':' . self::normalizeModelType((string)($product['model_type'] ?? 'text'))
                    : self::TYPE_APP_API;
                $seenByScope[$scope][] = (int)$product['id'];
                $summary['products']++;
                if (!$available) {
                    PowerMarketSku::where('product_id', (int)$product['id'])->update([
                        'status' => 0,
                        'sale_status' => 0,
                        'update_time' => time(),
                    ]);
                    $summary['unavailable']++;
                    continue;
                }
                PowerMarketSku::where('product_id', (int)$product['id'])->update([
                    'status' => 0,
                    'update_time' => time(),
                ]);
                $skuBatch=$skuItems ? new MarketSkuSyncBatch((int)$product['id']) : null;
                foreach ($skuItems as $sku) {
                    self::upsertSku(
                        (int)$product['id'],
                        $sku,
                        $item,
                        $type === self::TYPE_MODEL && (string)($product['model_type'] ?? '') === 'text' ? 0 : 1,
                        $skuBatch
                    );
                    $summary['skus']++;
                }
            }

            foreach (self::MODEL_TYPES as $modelType) {
                $scope = self::TYPE_MODEL . ':' . $modelType;
                if (!isset($syncedScopes[$scope])) {
                    continue;
                }
                $query = PowerMarketProduct::where('source_code', self::SOURCE_LIKEADMIN_API)
                    ->where('resource_type', self::TYPE_MODEL)
                    ->where('model_type', $modelType);
                $seen = array_values(array_unique($seenByScope[$scope] ?? []));
                if ($seen !== []) {
                    $query->whereNotIn('id', $seen);
                }
                $query->update(['status' => 0, 'update_time' => time()]);
            }
            if (isset($syncedScopes[self::TYPE_APP_API])) {
                $query = PowerMarketProduct::where('source_code', self::SOURCE_LIKEADMIN_API)
                    ->where('resource_type', self::TYPE_APP_API);
                $seen = array_values(array_unique($seenByScope[self::TYPE_APP_API] ?? []));
                if ($seen !== []) {
                    $query->whereNotIn('id', $seen);
                }
                $query->update(['status' => 0, 'update_time' => time()]);
            }
        });

        $summary['retired'] = self::retireExplicitlyUnavailableModels($emptyModelTypes);

        $summary['synced_at'] = date('Y-m-d H:i:s');
        $summary['synced_model_types'] = $syncedModelTypes;
        $summary['type_errors'] = $typeErrors;
        $summary['failed_pricing_batches'] = $failedPricingBatches;
        $summary['partial_success'] = $failedPricingBatches !== [] || $typeErrors !== [];
        return $summary;
    }

    /**
     * Store app/API capability data verbatim while also flattening the fields
     * that downstream selectors depend on. Missing ratio or duration data
     * remains missing: the market must never invent configurable parameters.
     */
    private static function appApiMetadata(array $app, array $api): array
    {
        $api = self::mergeAppDetailRequestMetadata($app, $api);
        $api = self::mergeDeveloperDocAppApiDetail($app, $api);
        $appCapabilities = self::arrayValue($app['capabilities'] ?? []);
        $apiCapabilities = self::arrayValue($api['capabilities'] ?? []);
        $capabilities = $appCapabilities;
        foreach ($apiCapabilities as $key => $value) {
            if (self::metadataValuePresent($value) || !array_key_exists($key, $capabilities)) {
                $capabilities[$key] = $value;
            }
        }
        $metadata = [
            'app_name' => trim((string)($app['name'] ?? $app['title'] ?? $app['code'] ?? '')),
            'app_description' => trim((string)($app['description'] ?? $app['remark'] ?? '')),
            'api_name' => trim((string)($api['name'] ?? $api['title'] ?? $api['code'] ?? '')),
            'api_code' => trim((string)($api['code'] ?? '')),
            'call_type' => (int)($api['call_type'] ?? 0),
            'method' => strtoupper(trim((string)($api['method'] ?? ''))),
            'params_schema' => self::arrayValue($api['params_schema'] ?? []),
            'request_schema_source' => (string)($api['request_schema_source'] ?? ''),
            'default_params' => self::arrayValue($api['default_params'] ?? []),
            'pricing_v2' => self::compactPricingV2(self::arrayValue($api['pricing_v2'] ?? [])),
            'api_doc' => trim((string)($api['api_doc'] ?? '')),
            'developer_doc_content' => trim((string)($api['developer_doc_content'] ?? '')),
            'content_schema' => self::arrayValue($api['content_schema'] ?? []),
            'developer_doc_slug' => trim((string)($api['developer_doc_slug'] ?? '')),
            'capabilities' => $capabilities,
            'upstream_app_metadata' => self::compactAppMetadata($app),
            'upstream_api_metadata' => self::compactApiMetadata($api),
        ];
        $category = self::categoryFields([$app, $api, $appCapabilities, $apiCapabilities]);
        $metadata['category_id'] = $category['id'];
        $metadata['category_code'] = $category['code'];
        $metadata['category_name'] = $category['name'];
        $metadata['category'] = $category;
        foreach ([
            'supported_ratios', 'ratio_options', 'ratios', 'aspect_ratio',
            'supported_durations', 'duration_options', 'durations',
            'default_params',
            'supported_asset_types', 'input_modes', 'generation_modes',
            'supports_first_last_frame', 'supports_reference_images',
            'supports_vision', 'supports_reasoning',
            'max_reference_images', 'max_reference_audios', 'max_reference_videos',
            'max_reference_assets',
            'generation_protocol',
        ] as $field) {
            foreach ([$api, $app, $apiCapabilities, $appCapabilities] as $source) {
                if (array_key_exists($field, $source) && self::metadataValuePresent($source[$field])) {
                    $metadata[$field] = $source[$field];
                    continue 2;
                }
            }
        }
        return $metadata;
    }

    private static function mergeAppDetailRequestMetadata(array $app, array $api): array
    {
        if (self::metadataValuePresent($api['params_schema'] ?? null)) return $api;
        $appCode = trim((string)($app['code'] ?? ''));
        if ($appCode === '') return $api;
        static $details = [];
        if (!array_key_exists($appCode, $details)) {
            try { $details[$appCode] = UpstreamPricingService::queryAppDetail($appCode); }
            catch (\Throwable) { $details[$appCode] = []; }
        }
        $detail = $details[$appCode];
        if (($detail['app']['code'] ?? '') !== $appCode) return $api;
        return self::mergeAppApiRequestFields($api, (array)($detail['apis'] ?? []));
    }

    /** Exact API identity and a request-only allowlist keep commercial overrides untouched. */
    private static function mergeAppApiRequestFields(array $api, array $rows): array
    {
        foreach ($rows as $row) {
            if (!is_array($row) || ($row['code'] ?? '') !== ($api['code'] ?? '') || empty($api['code'])) continue;
            if (!empty($api['id']) && !empty($row['id']) && (int)$api['id'] !== (int)$row['id']) continue;
            foreach (['params_schema', 'default_params', 'api_doc', 'endpoint_path', 'method', 'call_type', 'generation_protocol'] as $field) {
                if (!self::metadataValuePresent($api[$field] ?? null) && self::metadataValuePresent($row[$field] ?? null)) $api[$field] = $row[$field];
            }
            if (self::metadataValuePresent($row['params_schema'] ?? null)) $api['request_schema_source'] = 'app_detail';
            break;
        }
        return $api;
    }

    private static function metadataValuePresent($value): bool
    {
        if ($value === null) {
            return false;
        }
        if (is_string($value)) {
            return trim($value) !== '';
        }
        if (is_array($value)) {
            return $value !== [];
        }
        return true;
    }

    private static function mergeDeveloperDocAppApiDetail(array $app, array $api): array
    {
        $appCode = trim((string)($app['code'] ?? $app['app_code'] ?? ''));
        $apiCode = trim((string)($api['code'] ?? $api['api_code'] ?? ''));
        if ($appCode === '' || $apiCode === '') {
            return $api;
        }
        $apiId=MarketGenerationSourceIdentity::appApiId($api);
        $hasId=isset($api['id']) || isset($api['api_id']) || isset($api['ai_app_api_id']);
        if ($hasId && $apiId===0) return $api;
        $detail = self::developerDocDetailForAppApi($appCode, $apiCode, $apiId);
        $identity=['app_code'=>$appCode,'api_code'=>$apiCode];
        if ($hasId) $identity['api_id']=$apiId;
        if (!MarketGenerationSourceIdentity::matchesApplicationDetail($identity,$detail)) return $api;
        $pricing = self::arrayValue($detail['api_pricing'] ?? []);
        $doc = self::arrayValue($detail['doc'] ?? []);
        if ($pricing === [] && $doc === []) {
            return $api;
        }
        foreach ([
            'params_schema', 'default_params', 'pricing_v2', 'supports_vision',
            'supports_reasoning', 'max_reference_images', 'max_reference_audios',
            'max_reference_videos', 'pricing_rules', 'pricing_matrix',
        ] as $field) {
            if (!self::metadataValuePresent($api[$field] ?? null) && self::metadataValuePresent($pricing[$field] ?? null)) {
                $api[$field] = $pricing[$field];
            }
        }
        if (!self::metadataValuePresent($api['api_doc'] ?? null) && self::metadataValuePresent($pricing['api_doc'] ?? null)) {
            $api['api_doc'] = $pricing['api_doc'];
        }
        if (self::metadataValuePresent($doc['content'] ?? null)) {
            $api['developer_doc_content'] = (string)$doc['content'];
        }
        $contentSchema = self::contentSchemaFromDeveloperDoc((string)($doc['content'] ?? ''));
        if ($contentSchema !== []) {
            $api['content_schema'] = $contentSchema;
        }
        if (self::metadataValuePresent($doc['slug'] ?? null)) {
            $api['developer_doc_slug'] = $doc['slug'];
        }
        return $api;
    }

    private static function mergeDeveloperDocModelDetail(array $model): array
    {
        $detail = self::developerDocDetailForModel($model);
        if (!MarketGenerationSourceIdentity::matchesDetail($model,$detail)) return $model;
        $pricing = self::arrayValue($detail['model_pricing'] ?? []);
        $doc = self::arrayValue($detail['doc'] ?? []);
        if ($pricing === [] && $doc === []) {
            return $model;
        }
        foreach ([
            'params_schema', 'default_params', 'supports_vision', 'supports_reasoning',
            'max_reference_images', 'max_reference_audios', 'max_reference_videos',
            'max_tokens', 'protocol', 'protocols',
        ] as $field) {
            if (!self::metadataValuePresent($model[$field] ?? null) && self::metadataValuePresent($pricing[$field] ?? null)) {
                $model[$field] = $pricing[$field];
            }
        }
        if (!self::metadataValuePresent($model['api_doc'] ?? null) && self::metadataValuePresent($pricing['api_doc'] ?? null)) {
            $model['api_doc'] = $pricing['api_doc'];
        }
        if (self::metadataValuePresent($doc['content'] ?? null)) {
            $model['developer_doc_content'] = (string)$doc['content'];
        }
        if (self::metadataValuePresent($doc['slug'] ?? null)) {
            $model['developer_doc_slug'] = $doc['slug'];
        }
        return $model;
    }

    private static function developerDocDetailForAppApi(string $appCode, string $apiCode, $apiId = 0, ?string &$lookupStrategy = null): array
    {
        static $cache = [];
        $id=MarketGenerationSourceIdentity::appApiId(['id'=>$apiId]);
        $lookupStrategy='missing_application_document_binding';
        if ($appCode==='' || $apiCode==='') return [];
        if ($apiId!==0 && $id===0) { $lookupStrategy='invalid_app_api_id';return []; }
        $identity=['app_code'=>$appCode,'api_code'=>$apiCode];
        if ($id>0) $identity['api_id']=$id;
        $key=json_encode(['app_api',$appCode,$apiCode,$id],JSON_THROW_ON_ERROR);
        if (array_key_exists($key,$cache)) {
            $lookupStrategy=$cache[$key]['strategy'];
            $detail=$cache[$key]['detail'];
            return MarketGenerationSourceIdentity::matchesApplicationDetail($identity,$detail) ? $detail : [];
        }
        $mismatch=false;
        if ($id>0) {
            try { $detail=UpstreamPricingService::queryDeveloperDocDetailByAppApiId($id); }
            catch (\Throwable) { $detail=[]; }
            if (MarketGenerationSourceIdentity::matchesApplicationDetail($identity,$detail)) {
                $lookupStrategy='app_api_id';$cache[$key]=['strategy'=>$lookupStrategy,'detail'=>$detail];return $detail;
            }
            $mismatch=$detail!==[];
        }
        $slug=$id>0 ? (self::developerDocSlugMaps()['app_api'][$id] ?? '') : '';
        $strategy='document_tree';
        if ($slug==='') {
            $slug=str_replace('_','-',strtolower($appCode)).'-'.str_replace('_','-',strtolower($apiCode));
            $strategy='api_slug';
        }
        try { $detail=UpstreamPricingService::queryDeveloperDocDetail($slug); }
        catch (\Throwable) { $detail=[]; }
        if (MarketGenerationSourceIdentity::matchesApplicationDetail($identity,$detail)) {
            $lookupStrategy=$strategy.($id>0?'_after_app_api_id':'');
            $cache[$key]=['strategy'=>$lookupStrategy,'detail'=>$detail];return $detail;
        }
        $lookupStrategy=($mismatch || $detail!==[]) ? 'application_identity_mismatch' : 'application_document_unavailable';
        $cache[$key]=['strategy'=>$lookupStrategy,'detail'=>[]];
        return [];
    }

    private static function developerDocDetailForModel(array $model, ?string &$lookupStrategy = null): array
    {
        static $cache = [];
        $modelId = MarketGenerationSourceIdentity::modelId($model);
        $code=(string)($model['model_code'] ?? $model['code'] ?? '');
        $lookupStrategy='missing_model_document_binding';
        // A local product's id or a guessed slug must never supply the upstream ID.
        if ($modelId<=0 || $code==='') return [];
        if (!MarketGenerationSourceIdentity::hasConsistentModelIdentity($model)) {
            $lookupStrategy='conflicting_model_document_binding';return [];
        }
        $key=json_encode(['model',$modelId,$code,(string)($model['channel_code']??'')],JSON_THROW_ON_ERROR);
        if (array_key_exists($key,$cache)) {
            $lookupStrategy=$cache[$key]['strategy'];
            $detail=$cache[$key]['detail'];
            return MarketGenerationSourceIdentity::matchesDetail($model,$detail) ? $detail : [];
        }
        try { $detail=UpstreamPricingService::queryDeveloperDocDetailByModelId($modelId); }
        catch (\Throwable) { $detail=[]; }
        if (MarketGenerationSourceIdentity::matchesDetail($model,$detail)) {
            $lookupStrategy='model_id';$cache[$key]=['strategy'=>$lookupStrategy,'detail'=>$detail];return $detail;
        }
        $mismatch=$detail!==[];
        $slug=self::developerDocSlugMaps()['model'][$modelId] ?? '';
        if ($slug!=='') {
            try { $detail=UpstreamPricingService::queryDeveloperDocDetail($slug); }
            catch (\Throwable) { $detail=[]; }
            if (MarketGenerationSourceIdentity::matchesDetail($model,$detail)) {
                $lookupStrategy='document_tree_after_model_id';
                $cache[$key]=['strategy'=>$lookupStrategy,'detail'=>$detail];return $detail;
            }
            $mismatch=$mismatch || $detail!==[];
        }
        $lookupStrategy=$mismatch ? 'model_identity_mismatch' : 'model_document_unavailable';
        $cache[$key]=['strategy'=>$lookupStrategy,'detail'=>[]];
        return [];
    }

    private static function developerDocSlugMaps(): array
    {
        static $maps = null;
        if ($maps !== null) {
            return $maps;
        }
        $maps = ['app_api' => [], 'model' => [], 'other_categories' => ['available' => false, 'models' => []]];
        try {
            $tree = UpstreamPricingService::queryDeveloperDocTree();
            self::collectDeveloperDocSlugs($tree, $maps);
            $maps['other_categories'] = MarketOtherModelCategory::index($tree);
        } catch (\Throwable) {
        }
        return $maps;
    }

    private static function collectDeveloperDocSlugs(array $nodes, array &$maps): void
    {
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $slug = trim((string)($node['slug'] ?? ''));
            $apiId = (int)($node['ai_app_api_id'] ?? 0);
            $modelId = (int)($node['ai_model_id'] ?? 0);
            if ($slug !== '' && $apiId > 0) {
                $maps['app_api'][$apiId] = $slug;
            }
            if ($slug !== '' && $modelId > 0) {
                $maps['model'][$modelId] = $slug;
            }
            self::collectDeveloperDocSlugs((array)($node['children'] ?? []), $maps);
        }
    }

    private static function compactAppMetadata(array $app): array
    {
        return array_intersect_key($app, array_flip([
            'id', 'name', 'title', 'code', 'description', 'remark', 'icon',
            'driver_code', 'billing_mode', 'category_id', 'category_name',
            'category_code', 'tenant_sort', 'capabilities',
        ]));
    }

    private static function compactApiMetadata(array $api): array
    {
        return array_intersect_key($api, array_flip([
            'id', 'code', 'name', 'title', 'description', 'category_id',
            'category_name', 'category_code', 'call_type', 'method',
            'supports_vision', 'supports_reasoning', 'max_reference_images',
            'max_reference_audios', 'max_reference_videos', 'capabilities',
            'developer_doc_slug', 'marketing_tags', 'channel_source', 'is_official_channel', 'new_until',
        ]));
    }

    private static function contentSchemaFromDeveloperDoc(string $content): array
    {
        if (trim($content) === '' || mb_stripos($content, 'content 元素', 0, 'UTF-8') === false) {
            return [];
        }
        $items = [];
        foreach ([
            'text' => ['asset_type' => 'text', 'roles' => [], 'required_field' => 'text'],
            'image_url' => ['asset_type' => 'image', 'roles' => ['first_frame', 'last_frame', 'reference_image'], 'required_field' => 'image_url.url'],
            'video_url' => ['asset_type' => 'video', 'roles' => ['reference_video'], 'required_field' => 'video_url.url'],
            'audio_url' => ['asset_type' => 'audio', 'roles' => ['reference_audio'], 'required_field' => 'audio_url.url'],
        ] as $type => $definition) {
            if (mb_stripos($content, '`' . $type . '`', 0, 'UTF-8') !== false || mb_stripos($content, $type, 0, 'UTF-8') !== false) {
                $items[$type] = $definition;
            }
        }
        $limits = [];
        if (preg_match('/首帧(?:和|、|\/)?尾帧[^。；;\\n]{0,20}各最多\\s*(\\d+)/iu', $content, $match)) {
            $limits['first_frame'] = (int)$match[1];
            $limits['last_frame'] = (int)$match[1];
        }
        if (preg_match('/参考视频(?:和|、|\/)?参考音频[^。；;\\n]{0,20}各最多\\s*(\\d+)/iu', $content, $match)) {
            $limits['reference_video'] = (int)$match[1];
            $limits['reference_audio'] = (int)$match[1];
        }
        foreach ([
            'first_frame' => ['首帧', 'first_frame'],
            'last_frame' => ['尾帧', 'last_frame'],
            'reference_image' => ['参考图', '参考图片', 'reference_image'],
            'reference_video' => ['参考视频', 'reference_video'],
            'reference_audio' => ['参考音频', 'reference_audio'],
        ] as $role => $needles) {
            if (isset($limits[$role])) {
                continue;
            }
            foreach ($needles as $needle) {
                if (preg_match('/' . preg_quote($needle, '/') . '[^。；;，,\\n]{0,40}最多\\s*(\\d+)/iu', $content, $match)) {
                    $limits[$role] = (int)$match[1];
                    break;
                }
            }
        }
        foreach ([
            'reference_image' => 'image_url',
            'reference_video' => 'video_url',
            'reference_audio' => 'audio_url',
        ] as $role => $type) {
            if (isset($limits[$role]) || mb_stripos($content, '`' . $type . '`', 0, 'UTF-8') === false) {
                continue;
            }
            if (preg_match('/`' . preg_quote($type, '/') . '`[\\s\\S]{0,360}最多\\s*(\\d+)/iu', $content, $match)) {
                $limits[$role] = (int)$match[1];
            }
        }
        return [
            'items' => $items,
            'limits' => $limits,
            'rules' => [
                'requires_text' => mb_stripos($content, '至少一个非空文本项', 0, 'UTF-8') !== false,
                'frame_and_reference_mutually_exclusive' => mb_stripos($content, '互斥', 0, 'UTF-8') !== false,
                'reference_audio_requires_visual' => mb_stripos($content, '不能只传音频', 0, 'UTF-8') !== false,
            ],
        ];
    }

    /**
     * When an upstream model catalogue temporarily has no rows for a type, do
     * not infer that every local model was removed. Verify existing products via
     * the pricing endpoint and only retire models explicitly reported as gone.
     *
     * @param array<int, string> $modelTypes
     */
    private static function retireExplicitlyUnavailableModels(array $modelTypes): int
    {
        $modelTypes = array_values(array_intersect(self::MODEL_TYPES, array_unique($modelTypes)));
        if ($modelTypes === []) {
            return 0;
        }

        $products = PowerMarketProduct::where('source_code', self::SOURCE_LIKEADMIN_API)
            ->where('resource_type', self::TYPE_MODEL)
            ->where('status', 1)
            ->whereIn('model_type', $modelTypes)
            ->select()
            ->toArray();
        if ($products === []) {
            return 0;
        }

        $requests = [];
        foreach ($products as $product) {
            $model = trim((string)($product['upstream_model_code'] ?? ''));
            if ($model === '') {
                continue;
            }
            $requests[] = [
                'local_key' => (string)$product['id'],
                'type' => self::TYPE_MODEL,
                'model' => $model,
                'channel' => trim((string)($product['upstream_channel_code'] ?? '')),
            ];
        }
        if ($requests === []) {
            return 0;
        }

        $retiredIds = [];
        try {
            foreach (array_chunk($requests, 100) as $chunk) {
                $items = self::withUpstreamRetry(fn() => UpstreamPricingService::queryBatch($chunk))['items'] ?? [];
                foreach ($items as $item) {
                    if (!is_array($item) || !empty($item['available'])) {
                        continue;
                    }
                    // An empty response can be transient. Retire only when the
                    // upstream explicitly states that this model/channel is gone.
                    if (strtolower(trim((string)($item['error_code'] ?? ''))) !== 'model_not_found') {
                        continue;
                    }
                    $id = (int)($item['local_key'] ?? 0);
                    if ($id > 0) {
                        $retiredIds[$id] = $id;
                    }
                }
            }
        } catch (\Throwable $e) {
            return 0;
        }

        if ($retiredIds === []) {
            return 0;
        }
        return PowerMarketProduct::whereIn('id', array_values($retiredIds))
            ->update(['status' => 0, 'update_time' => time()]);
    }

    /**
     * The upstream catalogue can contain both a default model descriptor and a
     * channel-specific descriptor. Pricing resolves both to the same resource;
     * preserve the descriptor whose requested model/channel exactly match the
     * resolved resource so its capability metadata is not overwritten.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array<int, array<string, mixed>>
     */
    private static function deduplicatePricingItems(array $items): array
    {
        $unique = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $resource = (array)($item['resource'] ?? []);
            $type = trim((string)($item['type'] ?? ''));
            if ($type === self::TYPE_MODEL) {
                $code = strtolower(trim((string)($resource['model_code'] ?? '')));
                $channel = strtolower(trim((string)($resource['channel_code'] ?? '')));
                $key = $code === ''
                    ? 'local:' . (string)($item['local_key'] ?? uniqid('', true))
                    : implode(':', [$type, $code, $channel]);
            } else {
                $appCode = strtolower(trim((string)($resource['app_code'] ?? '')));
                $apiCode = strtolower(trim((string)($resource['api_code'] ?? '')));
                $key = $appCode === '' || $apiCode === ''
                    ? 'local:' . (string)($item['local_key'] ?? uniqid('', true))
                    : implode(':', [$type, $appCode, $apiCode]);
            }
            if (!isset($unique[$key]) || (!self::isExactPricingResourceRequest($unique[$key]) && self::isExactPricingResourceRequest($item))) {
                $unique[$key] = $item;
            }
        }
        return array_values($unique);
    }

    /**
     * Turns a complete factory-model catalogue price into the same internal
     * item shape returned by pricing/batch. This is deliberately limited to
     * blank-channel model records: normal channel-bound models retain the
     * pricing/batch source of truth and its availability checks.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private static function catalogPricingItem(array $request): array
    {
        if ((string)($request['type'] ?? '') !== self::TYPE_MODEL || trim((string)($request['channel'] ?? '')) !== '') {
            return [];
        }
        $model = self::arrayValue($request['catalog_model'] ?? []);
        $modelType = self::syncModelType($model, self::arrayValue($request['market_metadata'] ?? []));
        if ($modelType === '') return [];
        $pricing = self::arrayValue($model['pricing'] ?? []);
        $pricingV2 = self::arrayValue($pricing['pricing_v2'] ?? []);
        $skuItems = array_values(array_filter((array)($pricingV2['items'] ?? []), 'is_array'));
        $modelCode = trim((string)($request['model'] ?? $model['model_code'] ?? $model['code'] ?? ''));
        if ($modelCode === '' || $skuItems === [] || (string)($pricingV2['resource_type'] ?? '') !== 'factory_model') {
            return [];
        }

        $resourceId = (int)($pricingV2['resource_id'] ?? $model['model_id'] ?? 0);
        $requestPayload = ['type' => self::TYPE_MODEL, 'model' => $modelCode];
        return [
            'available' => true,
            'type' => self::TYPE_MODEL,
            'resource' => [
                'model_id' => $resourceId,
                'model_code' => $modelCode,
                'model_name' => trim((string)($model['model_name'] ?? $model['name'] ?? $modelCode)),
                'channel_code' => '',
                'channel_name' => '',
                'type_code' => $modelType,
                'type_name' => trim((string)($model['type_name'] ?? '')),
                'call_type' => $model['call_type'] ?? null,
                'supports_vision' => !empty($model['supports_vision']),
                'supports_reasoning' => !empty($model['supports_reasoning']),
                'max_reference_images' => (int)($model['max_reference_images'] ?? 0),
                'max_reference_audios' => (int)($model['max_reference_audios'] ?? 0),
                'max_reference_videos' => (int)($model['max_reference_videos'] ?? 0),
                'capabilities' => self::arrayValue($model['capabilities'] ?? []),
            ],
            'pricing' => $pricing,
            'pricing_v2' => $pricingV2,
            'price_view' => self::arrayValue($pricingV2['price_view'] ?? $pricing['price_view'] ?? []),
            'pricing_source' => ['code' => (string)($pricing['pricing_source'] ?? 'catalog'), 'name' => '模型目录定价'],
            'error_code' => '',
            'message' => '',
            'raw' => $model,
            'local_key' => (string)($request['local_key'] ?? ''),
            'request' => $requestPayload,
        ];
    }

    /**
     * The upstream model catalogue is an index, while pricing/batch is the
     * pricing authority. When an index temporarily has no rows for a model
     * type, continue reconciling existing products through pricing/batch so
     * valid SKUs and prices stay current and explicitly unavailable models are
     * retired together with their SKUs.
     *
     * @param array<int, array<string, mixed>> $requests
     * @param array<int, string> $modelTypes
     */
    private static function appendExistingModelsForEmptyCatalogTypes(array &$requests, array $modelTypes): void
    {
        $modelTypes = array_values(array_intersect(self::MODEL_TYPES, array_unique($modelTypes)));
        if ($modelTypes === []) {
            return;
        }

        $products = PowerMarketProduct::where('source_code', self::SOURCE_LIKEADMIN_API)
            ->where('resource_type', self::TYPE_MODEL)
            ->whereIn('model_type', $modelTypes)
            ->select()
            ->toArray();
        foreach ($products as $product) {
            $model = trim((string)($product['upstream_model_code'] ?? ''));
            if ($model === '') {
                continue;
            }
            $channel = trim((string)($product['upstream_channel_code'] ?? ''));
            $snapshot = self::arrayValue($product['source_payload'] ?? []);
            $metadata = self::arrayValue($snapshot['market_metadata'] ?? []);
            // Historical metadata must not impersonate a freshly fetched catalogue.
            unset($metadata['catalog_model_type']);
            $modelType = self::normalizeModelType((string)($product['model_type'] ?? 'text'));
            $metadata['model_type'] = $modelType;
            $metadata['fallback_model_type'] = $modelType;
            $requests[] = [
                'local_key' => 'model:' . $model . ':' . $channel,
                'type' => self::TYPE_MODEL,
                'model' => $model,
                'channel' => $channel,
                'market_scope' => self::TYPE_MODEL . ':' . $modelType,
                'market_metadata' => $metadata,
            ];
        }
    }

    /** @param array<string, mixed> $item */
    private static function isExactPricingResourceRequest(array $item): bool
    {
        if (($item['type'] ?? '') !== self::TYPE_MODEL) {
            return true;
        }
        $request = (array)($item['request'] ?? []);
        $resource = (array)($item['resource'] ?? []);
        return strtolower(trim((string)($request['model'] ?? ''))) === strtolower(trim((string)($resource['model_code'] ?? '')))
            && strtolower(trim((string)($request['channel'] ?? ''))) === strtolower(trim((string)($resource['channel_code'] ?? '')));
    }

    /**
     * Restores distinct SKU rows from pricing snapshots created before sku_key was
     * correctly treated as a public business identifier.
     *
     * @return array{products: int, skus: int}
     */
    public static function repairMaskedSkusFromSnapshots(): array
    {
        $summary = ['products' => 0, 'skus' => 0];
        Db::transaction(function () use (&$summary): void {
            foreach (PowerMarketProduct::where('source_code', self::SOURCE_LIKEADMIN_API)->select() as $product) {
                $productId = (int)$product['id'];
                $snapshot = self::arrayValue($product['source_payload'] ?? []);
                $skuItems = array_values(array_filter((array)($snapshot['pricing_v2']['items'] ?? []), 'is_array'));
                if ($skuItems === [] || !PowerMarketSku::where(['product_id' => $productId, 'sku_key' => '******'])->count()) {
                    continue;
                }

                PowerMarketSku::where(['product_id' => $productId, 'sku_key' => '******'])->update([
                    'status' => 0,
                    'update_time' => time(),
                ]);
                foreach ($skuItems as $sku) {
                    // The old snapshot has only a masked key. The immutable pricing
                    // specification remains sufficient to generate a stable local key.
                    unset($sku['sku_key']);
                    self::upsertSku($productId, $sku, ['type' => $product['resource_type'], 'resource' => [
                        'app_code' => $product['upstream_app_code'], 'api_code' => $product['upstream_api_code'],
                    ]]);
                    $summary['skus']++;
                }
                $summary['products']++;
            }
        });
        return $summary;
    }

    public static function formatProduct(array $product): array
    {
        $product = array_merge($product, MarketModelSource::product($product));
        $product['type_text'] = self::productTypes()[$product['resource_type'] ?? ''] ?? '';
        $product['status_text'] = (int)($product['status'] ?? 0) === 1 ? '上架' : '下架';
        if (($product['resource_type'] ?? '') === self::TYPE_APP_API) {
            $product = array_merge($product, self::appCategory($product));
        }
        if (($product['resource_type'] ?? '') === self::TYPE_MODEL && ($product['model_type'] ?? '') === 'other') {
            $category = MarketOtherModelCategory::category($product);
            $product['other_category'] = $category;
            $product['other_category_code'] = $category['code'];
            $product['other_category_name'] = $category['name'];
        }
        $capability = self::capability($product);
        $product['capability'] = $capability;
        $product['capability_tags'] = self::capabilityTags($capability);
        if (($product['resource_type'] ?? '') === self::TYPE_MODEL) $product['capability_profile'] = MarketModelCapabilities::profile($product);
        return $product;
    }

    /** @return array{category_id:int,category_code:string,category_name:string,category:array{id:int,code:string,name:string}} */
    public static function appCategory(array $product): array
    {
        $snapshot = self::arrayValue($product['source_payload'] ?? []);
        $metadata = self::arrayValue($snapshot['market_metadata'] ?? []);
        $category = self::categoryFields([
            self::arrayValue($metadata['upstream_app_metadata'] ?? []),
            self::arrayValue($metadata['upstream_api_metadata'] ?? []),
            $metadata,
            self::arrayValue($snapshot['resource'] ?? []),
            self::arrayValue($snapshot['raw'] ?? []),
        ]);
        return [
            'category_id' => $category['id'],
            'category_code' => $category['code'],
            'category_name' => $category['name'],
            'category' => $category,
        ];
    }

    /**
     * Normalizes provider-specific capability metadata into a stable market contract.
     * Raw provider metadata remains untouched in source_payload.market_metadata.
     *
     * @param array<string, mixed> $product
     * @return array<string, mixed>
     */
    public static function capability(array $product): array
    {
        $snapshot = self::arrayValue($product['source_payload'] ?? []);
        $metadata = self::arrayValue($snapshot['market_metadata'] ?? []);
        // The app catalogue snapshot contains every endpoint under `apis`.
        // It is useful for audit, but must not participate in capability
        // resolution for one product/API or limits leak between endpoints.
        $metadataForCapability = $metadata;
        unset($metadataForCapability['upstream_app_metadata']);
        $sources = [
            $metadataForCapability,
            self::arrayValue($metadata['upstream_metadata'] ?? []),
            self::arrayValue($snapshot['resource'] ?? []),
            self::arrayValue($snapshot['raw'] ?? []),
        ];

        // SKU configuration is part of the provider specification. It often carries
        // media-reference limits even when the model catalogue does not.
        foreach ((array)($snapshot['pricing_v2']['items'] ?? []) as $sku) {
            if (!is_array($sku)) {
                continue;
            }
            $sources[] = $sku;
            $sources[] = self::arrayValue($sku['locked_params'] ?? []);
            $sources[] = self::arrayValue($sku['selectable_params'] ?? []);
        }

        $modalities = self::stringValues($sources, [
            'input_modalities', 'modalities', 'supported_input_modalities', 'supported_asset_types', 'inputs',
            'features', 'supported_features',
        ]);
        $vision = self::boolValue($sources, [
            'supports_vision', 'vision', 'supports_image_input', 'image_input', 'multimodal',
        ]) || in_array('image', $modalities, true) || in_array('vision', $modalities, true);
        // Older catalogues encode capabilities as a list instead of boolean fields.
        foreach ([$metadata['capabilities'] ?? [], $snapshot['resource']['capabilities'] ?? []] as $list) {
            foreach ((array)$list as $value) {
                if (is_string($value) && in_array(strtolower($value), ['vision', 'image', 'image_input'], true)) $vision = true;
            }
        }
        if (MarketModelCapabilityVerification::vision($product)) {
            $vision = true;
            $modalities = array_values(array_unique(array_merge($modalities, ['image'])));
        }
        $thinking = self::boolValue($sources, [
            'supports_thinking', 'thinking', 'supports_reasoning', 'reasoning', 'deep_thinking',
        ]) || self::hasKey($sources, ['enable_thinking', 'thinking_enabled', 'reasoning_enabled'])
            || in_array('thinking', $modalities, true) || in_array('reasoning', $modalities, true);

        $maxImages = self::positiveInt($sources, [
            'max_reference_images', 'max_reference_image_count', 'reference_image_limit', 'max_image_references',
        ]);
        $maxVideos = self::positiveInt($sources, [
            'max_reference_videos', 'max_reference_video_count', 'reference_video_limit', 'max_video_references',
        ]);
        $maxAudios = self::positiveInt($sources, [
            'max_reference_audios', 'max_reference_audio_count', 'reference_audio_limit', 'max_audio_references',
        ]);
        $maxAssets = self::positiveInt($sources, ['max_reference_assets', 'max_reference_files', 'reference_asset_limit']);

        $capability = [
            'supports_vision' => $vision,
            'supports_thinking' => $thinking,
            'max_reference_images' => $maxImages,
            'max_reference_videos' => $maxVideos,
            'max_reference_audios' => $maxAudios,
            'max_reference_assets' => $maxAssets,
            'input_modalities' => $modalities,
        ];
        if (($product['resource_type'] ?? '') === self::TYPE_MODEL) {
            foreach (MarketModelCapabilities::profile($product)['fields'] as $field) {
                if ($field['value'] !== null) $capability[$field['key']] = $field['value'];
            }
            if (isset($capability['supports_reasoning'])) $capability['supports_thinking'] = $capability['supports_reasoning'];
        }
        return $capability;
    }

    /**
     * @param array<string, mixed> $capability
     * @return array<int, array{key: string, label: string, value: int|string|bool}>
     */
    public static function capabilityTags(array $capability): array
    {
        $tags = [];
        if (!empty($capability['supports_vision'])) {
            $tags[] = ['key' => 'vision', 'label' => '支持视觉', 'value' => true];
        }
        if (!empty($capability['supports_thinking'])) {
            $tags[] = ['key' => 'thinking', 'label' => '支持深度思考', 'value' => true];
        }
        foreach (['supports_audio'=>'音频理解','supports_video'=>'视频理解','supports_tools'=>'工具调用',
            'supports_structured_output'=>'结构化输出','supports_streaming'=>'流式输出','supports_search'=>'联网搜索',
            'supports_audio_output'=>'音频输出','supports_reference_images'=>'参考图生成','supports_first_last_frame'=>'首尾帧'] as $key=>$label) {
            if (!empty($capability[$key])) $tags[]=['key'=>$key,'label'=>$label,'value'=>true];
        }
        foreach ([
            'max_reference_images' => ['reference_images', '参考图', '张'],
            'max_reference_videos' => ['reference_videos', '参考视频', '个'],
            'max_reference_audios' => ['reference_audios', '参考音频', '个'],
            'max_reference_assets' => ['reference_assets', '参考素材', '个'],
        ] as $field => [$key, $label, $unit]) {
            $value = max(0, (int)($capability[$field] ?? 0));
            if ($value > 0) {
                $tags[] = ['key' => $key, 'label' => $label . ' ' . $value . ' ' . $unit, 'value' => $value];
            }
        }
        return $tags;
    }

    private static function upsertProduct(string $type, array $resource, array $item, bool $available = true): ?PowerMarketProduct
    {
        if (!isset(self::productTypes()[$type])) {
            return null;
        }
        $isModel = $type === self::TYPE_MODEL;
        $metadata = (array)($item['market_metadata'] ?? []);
        $modelType = $isModel ? self::syncModelType($resource, $metadata) : '';
        if ($isModel && $modelType === '') return null;
        $code = trim((string)($isModel ? ($resource['model_code'] ?? '') : ($resource['app_code'] ?? '')));
        $apiCode = $isModel ? '' : trim((string)($resource['api_code'] ?? ''));
        if ($code === '' || (!$isModel && $apiCode === '')) {
            return null;
        }
        $channelCode = $isModel ? trim((string)($resource['channel_code'] ?? '')) : '';
        $resourceKey = $isModel
            ? 'model:' . $code . ':' . $channelCode
            : 'app_api:' . $code . ':' . $apiCode;
        $name = $isModel
            ? trim((string)($resource['model_name'] ?? $metadata['model_name'] ?? $code))
            : trim((string)($resource['app_name'] ?? $metadata['app_name'] ?? $code)) . ' / ' . trim((string)($resource['api_name'] ?? $apiCode));
        $row = PowerMarketProduct::where([
            'source_code' => self::SOURCE_LIKEADMIN_API,
            'upstream_resource_key' => $resourceKey,
        ])->findOrEmpty();
        $data = [
            'product_code' => $resourceKey,
            'resource_type' => $type,
            'name' => $name,
            'description' => trim((string)($resource['description'] ?? $metadata['model_description'] ?? $metadata['app_description'] ?? '')),
            'source_code' => self::SOURCE_LIKEADMIN_API,
            'upstream_resource_key' => $resourceKey,
            'upstream_app_code' => $isModel ? '' : $code,
            'upstream_api_code' => $apiCode,
            'upstream_model_code' => $isModel ? $code : '',
            'upstream_channel_code' => $channelCode,
            'model_type' => $modelType,
            'source_payload' => self::productSnapshot($item),
            'status' => $available ? 1 : 0,
            'update_time' => time(),
        ];
        // Batch pricing can carry newer presentation fields than its catalog. Absent fields
        // on a partial read keep the last declaration for this exact resource; [] clears tags.
        $catalog = $metadata[$isModel ? 'upstream_metadata' : 'upstream_api_metadata'] ?? [];
        $badges = MarketCatalogBadges::fields($resource) + MarketCatalogBadges::fields($item['raw'] ?? []) + MarketCatalogBadges::fields($catalog);
        $previousSnapshot = self::arrayValue($row['source_payload'] ?? []);
        $identityField = $isModel ? 'model_id' : 'api_id';
        $oldId = (int)($previousSnapshot['resource'][$identityField] ?? 0);
        $newId = (int)($resource[$identityField] ?? 0);
        $previousBadges = $oldId && $newId && $oldId !== $newId ? [] : ($previousSnapshot['market_metadata']['catalog_badges'] ?? []);
        if (array_key_exists('marketing_tags', $badges)) unset($previousBadges['new_until']);
        $data['source_payload']['market_metadata']['catalog_badges'] = $badges + $previousBadges;
        if ($row->isEmpty()) {
            $data['create_time'] = time();
            return PowerMarketProduct::create($data);
        }
        if ($modelType === 'other' && !array_key_exists('other_category', $metadata)) {
            // A document-tree outage must not erase the last known grouping.
            $previous = self::arrayValue($row['source_payload']);
            if (array_key_exists('other_category', $previous['market_metadata'] ?? [])) {
                $data['source_payload']['market_metadata']['other_category'] = $previous['market_metadata']['other_category'];
            }
        }
        $data['source_payload'] = MarketModelCapabilityVerification::carryForward($data['source_payload'], $row->toArray(), $data);
        $data['source_payload'] = MarketModelCapabilities::carryForward($data['source_payload'], $row->toArray(), $data);
        $row->save($data);
        return $row;
    }

    private static function upsertSku(int $productId, array $sku, array $item, int $defaultSaleStatus = 1, ?MarketSkuSyncBatch $batch = null): void
    {
        $upstreamKey = trim((string)($sku['sku_key'] ?? ''));
        $fallbackKey = self::fallbackSkuKey($sku);
        $key = $upstreamKey ?: $fallbackKey;
        if ($batch !== null) {
            if ($batch->productId() !== $productId) throw new Exception('SKU 批次与商品不一致');
            $row = $batch->find($key) ?? ($upstreamKey !== '' ? $batch->find($fallbackKey) : null);
            if ($row === null) foreach ($batch->masked() as $legacyRow) {
                // Read identity fields only: toArray appends price rules and would
                // turn a legacy-key repair back into one price query per row.
                $identity=[];
                foreach (['title','locked_params','selectable_params','usage_unit','usage_unit_size','billing_mode'] as $field) $identity[$field]=$legacyRow[$field];
                if (self::fallbackSkuKey($identity) === $fallbackKey) { $row=$legacyRow;break; }
            }
            $row ??= new PowerMarketSku();
        } else {
            $row = PowerMarketSku::where(['product_id' => $productId, 'sku_key' => $key])->findOrEmpty();
            if ($row->isEmpty() && $upstreamKey !== '') {
                $row = PowerMarketSku::where(['product_id' => $productId, 'sku_key' => $fallbackKey])->findOrEmpty();
            }
            if ($row->isEmpty()) {
                // Older syncs masked sku_key as a secret. Restore the one legacy row only
                // when its immutable billing specification proves it is the same SKU.
                foreach (PowerMarketSku::where(['product_id' => $productId, 'sku_key' => '******'])->select()->toArray() as $legacyRow) {
                    if (self::fallbackSkuKey($legacyRow) === $fallbackKey) {
                        $row = PowerMarketSku::findOrEmpty((int)$legacyRow['id']);
                        break;
                    }
                }
            }
        }
        $price = (array)($sku['price'] ?? []);
        $usageUnit = self::normalizedUsageUnit($sku, $item);
        $source = self::skuSnapshot($sku);
        $resource = $item['resource'] ?? [];
        if (($resource['type_code'] ?? '') === 'image' || ($item['market_metadata']['catalog_model_type'] ?? '') === 'image'
            || ($item['market_metadata']['model_type'] ?? '') === 'image') {
            $oldContract = $row->isEmpty() ? null : (self::arrayValue($row['source_payload'])['image_item_billing'] ?? null);
            $modelCode = trim((string)($resource['model_code'] ?? ''));
            $channelCode = trim((string)($resource['channel_code'] ?? ''));
            try {
                $contract = MarketImageItemBilling::declaration($sku, $modelCode, $channelCode);
                if ($contract !== null) {
                    $source['image_item_billing'] = $contract;
                } elseif ($oldContract !== null && !MarketImageItemBilling::isEconomyFixedRate($sku, $modelCode, $channelCode)) {
                    $source['image_item_billing'] = ['error'=>'上游未返回生图分项费率，请核对后重新同步'] + $oldContract;
                }
            } catch (\InvalidArgumentException $exception) {
                $source['image_item_billing'] = ['error'=>$exception->getMessage()] + ($oldContract ?? []);
            }
        }
        if (MarketFileQaTokenPricing::supports($item['type'] ?? '', $resource['app_code'] ?? '', $resource['api_code'] ?? '')
            && $usageUnit === 'token' && !array_key_exists('effective_rate_config', $source)
            && (array_key_exists('effective_rate_config', $sku) || (float)($price['points'] ?? 0) === 0.0)) {
            $source['effective_rate_config'] = MarketFileQaTokenPricing::rates($sku);
        }
        $data = [
            'title' => trim((string)($sku['title'] ?? $key)),
            'billing_mode' => trim((string)($sku['billing_mode'] ?? 'fixed')),
            'locked_params' => self::arrayValue($sku['locked_params'] ?? []),
            'selectable_params' => self::arrayValue($sku['selectable_params'] ?? []),
            'usage_unit' => $usageUnit,
            // PDO string conversion must not discard the sixth decimal of a
            // large unit/price before the DECIMAL column receives it.
            'usage_unit_size' => MarketPricePolicy::databaseValue(max(1, (float)($sku['usage_unit_size'] ?? 1))),
            'upstream_price' => MarketPricePolicy::databaseValue(max(0, (float)($price['points'] ?? 0))),
            'price_hash' => sha1(json_encode($sku, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            'source_payload' => $source,
            'status' => 1,
            'update_time' => time(),
        ];
        if ($row->isEmpty()) {
            $data['product_id'] = $productId;
            $data['sku_key'] = $key;
            $data['sale_points'] = $data['upstream_price'];
            // Text models are intentionally opt-in. Platform staff select the
            // small set of models to sell after reviewing the synced catalogue.
            $data['sale_status'] = $defaultSaleStatus === 1 ? 1 : 0;
            $data['sort'] = 0;
            $data['create_time'] = time();
            $created=PowerMarketSku::create($data);
            $batch?->remember($created);
            return;
        }
        $oldKey=(string)$row['sku_key'];
        if ($oldKey !== $key) {
            $data['sku_key'] = $key;
        }
        // Existing tenant prices are preserved, except when an upstream cost
        // increase would make the configured platform-to-tenant price invalid.
        // Price rules are resolved on read. Never turn a stale manual price into a silent new price.
        $row->save($data);
        $batch?->remember($row,$oldKey);
    }

    private static function normalizeModelType(string $type): string
    {
        $type = strtolower(trim($type));
        return in_array($type, self::MODEL_TYPES, true) ? $type : 'text';
    }

    /** The current catalogue owns type changes; an empty index preserves its last
     * known type while pricing is refreshed. Legacy responses retain strict typing. */
    private static function syncModelType(array $resource, array $metadata = []): string
    {
        foreach ([$metadata['catalog_model_type'] ?? null, $metadata['fallback_model_type'] ?? null, $resource['type_code'] ?? null, $metadata['upstream_metadata']['type_code'] ?? null, $metadata['model_type'] ?? null] as $raw) {
            if ($raw === null || $raw === '') continue;
            if (!is_string($raw)) return '';
            $type = strtolower(trim($raw));
            if ($type === '') continue;
            return in_array($type, self::MODEL_TYPES, true) ? $type : '';
        }
        return '';
    }

    /** @param array<string, mixed> $model */
    private static function modelContextWindow(array $model): int
    {
        $capabilities = (array)($model['capabilities'] ?? []);
        foreach ([
            $model['context_window'] ?? null,
            $model['context_length'] ?? null,
            $model['max_context_tokens'] ?? null,
            $model['max_input_tokens'] ?? null,
            $capabilities['context_window'] ?? null,
            $capabilities['context_length'] ?? null,
            $capabilities['max_context_tokens'] ?? null,
            $capabilities['max_input_tokens'] ?? null,
        ] as $value) {
            $value = is_int($value) || is_float($value) || (is_string($value) && ctype_digit($value)) ? (int)$value : 0;
            if ($value > 0) {
                return $value;
            }
        }
        return 0;
    }

    private static function normalizedUsageUnit(array $sku, array $item): string
    {
        $price = (array)($sku['price'] ?? []);
        return trim((string)($sku['usage_unit'] ?? $price['unit'] ?? 'per_call')) ?: 'per_call';
    }

    private static function withUpstreamRetry(callable $callback, bool $retry = true)
    {
        $lastException = null;
        // A browser-scoped sync already has bounded batches and reports failed
        // scopes. Replaying cached timeouts here only extends the HTTP request.
        $attempts = $retry ? self::UPSTREAM_RETRY_ATTEMPTS : 1;
        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                return $callback();
            } catch (\Throwable $e) {
                $lastException = $e;
                if ($attempt < $attempts && self::isRetryableUpstreamError($e)) {
                    usleep(500000 * $attempt);
                    continue;
                }
                break;
            }
        }
        throw $lastException;
    }

    private static function isRetryableUpstreamError(\Throwable $exception): bool
    {
        $message = mb_strtolower($exception->getMessage(), 'UTF-8');
        return str_contains($message, '超时')
            || str_contains($message, 'timeout')
            || str_contains($message, 'timed out')
            || str_contains($message, 'connection')
            || str_contains($message, 'temporarily')
            || str_contains($message, '429')
            || str_contains($message, '502')
            || str_contains($message, '503')
            || str_contains($message, '504');
    }

    private static function fallbackSkuKey(array $sku): string
    {
        $fingerprint = [
            'title' => (string)($sku['title'] ?? ''),
            'locked_params' => self::arrayValue($sku['locked_params'] ?? []),
            'selectable_params' => self::arrayValue($sku['selectable_params'] ?? []),
            'usage_unit' => (string)($sku['usage_unit'] ?? ''),
            'usage_unit_size' => (float)($sku['usage_unit_size'] ?? 1),
            'billing_mode' => (string)($sku['billing_mode'] ?? ''),
        ];
        return 'legacy_' . substr(sha1(json_encode($fingerprint, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), 0, 32);
    }

    private static function productSnapshot(array $item): array
    {
        return [
            'type' => (string)($item['type'] ?? ''),
            'resource' => (array)($item['resource'] ?? []),
            'pricing_v2' => self::compactPricingV2((array)($item['pricing_v2'] ?? [])),
            'price_view' => (array)($item['price_view'] ?? []),
            'pricing_source' => (array)($item['pricing_source'] ?? []),
            'market_metadata' => (array)($item['market_metadata'] ?? []),
            'synced_at' => date('c'),
        ];
    }

    private static function compactPricingV2(array $pricing): array
    {
        if ($pricing === []) {
            return [];
        }
        return [
            'resource_type' => (string)($pricing['resource_type'] ?? ''),
            'resource_id' => (int)($pricing['resource_id'] ?? 0),
            'billing_mode' => (string)($pricing['billing_mode'] ?? ''),
            'attributes' => array_values(array_filter((array)($pricing['attributes'] ?? []), 'is_array')),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $products
     * @return array<int, array<string, mixed>>
     */
    private static function groupApps(array $products): array
    {
        if ($products === []) {
            return [];
        }
        $productIds = array_values(array_filter(array_column($products, 'id')));
        $stats = [];
        if ($productIds !== []) {
            foreach (PowerMarketSku::whereIn('product_id', $productIds)->where('status', 1)->select()->toArray() as $sku) {
                if ((int)($sku['sale_status'] ?? 1) !== 1) {
                    continue;
                }
                $productId = (int)$sku['product_id'];
                $stats[$productId]['sku_count'] = (int)($stats[$productId]['sku_count'] ?? 0) + 1;
                if (isset($sku['source_payload']['effective_rate_config'])) $stats[$productId]['has_token_rates'] = true;
                $price = (float)($sku['upstream_price'] ?? 0);
                $stats[$productId]['min_price'] = isset($stats[$productId]['min_price'])
                    ? min($stats[$productId]['min_price'], $price)
                    : $price;
            }
        }
        $groups = [];
        foreach ($products as $product) {
            $appCode = trim((string)($product['upstream_app_code'] ?? ''));
            if ($appCode === '') {
                continue;
            }
            $snapshot = self::arrayValue($product['source_payload'] ?? []);
            $resource = (array)($snapshot['resource'] ?? []);
            $metadata = (array)($snapshot['market_metadata'] ?? []);
            if (!isset($groups[$appCode])) {
                $category = self::categoryFields([
                    self::arrayValue($metadata['upstream_app_metadata'] ?? []),
                    self::arrayValue($metadata['upstream_api_metadata'] ?? []),
                    $metadata,
                    $resource,
                ]);
                $groups[$appCode] = [
                    'app_code' => $appCode,
                    'name' => trim((string)($resource['app_name'] ?? $metadata['app_name'] ?? $appCode)),
                    'description' => trim((string)($metadata['app_description'] ?? $resource['description'] ?? '')),
                    'category_id' => $category['id'],
                    'category_code' => $category['code'],
                    'category_name' => $category['name'],
                    'category' => $category,
                    'api_count' => 0,
                    'sku_count' => 0,
                    'min_price' => null,
                    'status' => 0,
                    'status_text' => '下架',
                    'update_time' => 0,
                ];
            }
            $group = &$groups[$appCode];
            $productId = (int)$product['id'];
            if (!empty($stats[$productId]['has_token_rates'])) $group['has_token_rates'] = true;
            $group['api_count']++;
            $group['sku_count'] += (int)($stats[$productId]['sku_count'] ?? 0);
            if (isset($stats[$productId]['min_price'])) {
                $group['min_price'] = $group['min_price'] === null
                    ? $stats[$productId]['min_price']
                    : min($group['min_price'], $stats[$productId]['min_price']);
            }
            $productAvailable = (int)($product['status'] ?? 0) === 1 && (int)($stats[$productId]['sku_count'] ?? 0) > 0;
            $group['status'] = max($group['status'], $productAvailable ? 1 : 0);
            $group['status_text'] = $group['status'] === 1 ? '上架' : '下架';
            $group['update_time'] = max($group['update_time'], (int)($product['update_time'] ?? 0));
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
        usort($groups, static fn (array $left, array $right): int => [$right['status'], $right['update_time'], $left['app_code']] <=> [$left['status'], $left['update_time'], $right['app_code']]);
        return $groups;
    }

    /**
     * @param array<int, array<string, mixed>> $sources
     * @return array{id:int,code:string,name:string}
     */
    private static function categoryFields(array $sources): array
    {
        $id = 0;
        $code = '';
        $name = '';
        foreach ($sources as $source) {
            if (!is_array($source)) {
                continue;
            }
            $nested = is_array($source['category'] ?? null) ? $source['category'] : [];
            // Only explicit category fields are valid. The generic id/code/name
            // fields belong to the app/API itself in legacy snapshots.
            $values = [
                'category_id' => $source['category_id'] ?? $nested['id'] ?? null,
                'category_code' => $source['category_code'] ?? $nested['code'] ?? null,
                'category_name' => $source['category_name'] ?? $nested['name'] ?? $nested['title'] ?? null,
            ];
            if ($id <= 0) {
                $id = max(0, (int)($values['category_id'] ?? 0));
            }
            if ($code === '') {
                $code = trim((string)($values['category_code'] ?? ''));
            }
            if ($name === '') {
                $name = trim((string)($values['category_name'] ?? ''));
            }
            if ($id > 0 && $code !== '' && $name !== '') {
                break;
            }
        }
        if ($id <= 0 && $code === '' && $name === '') {
            return ['id' => 0, 'code' => '', 'name' => ''];
        }
        return self::normalizeAppCategory($id, $code, $name);
    }

    /** @return array{id:int,code:string,name:string} */
    private static function normalizeAppCategory(int $id, string $code, string $name): array
    {
        $code = strtolower(trim($code));
        $normalized = str_replace(['-', ' '], '_', $code);
        $aliases = [
            'text' => ['text', 'text_generation', 'llm', 'language', 'language_generation'],
            'image' => ['image', 'image_generation', 'image_edit', 'image_editing'],
            'video' => ['video', 'video_generation', 'video_editing'],
            'audio' => ['audio', 'audio_generation', 'music', 'music_generation', 'tts', 'speech'],
            'other' => ['other', 'utility', 'tool'],
        ];
        $canonicalCode = '';
        foreach ($aliases as $candidate => $values) {
            if (in_array($normalized, $values, true)) {
                $canonicalCode = $candidate;
                break;
            }
        }
        if ($canonicalCode === '') {
            $canonicalCode = match ($id) {
                1 => 'text',
                2 => 'image',
                3 => 'video',
                4 => 'audio',
                5 => 'other',
                default => '',
            };
        }
        if ($canonicalCode === '') {
            $name = trim($name);
            $canonicalCode = str_contains($name, '文本') ? 'text'
                : (str_contains($name, '图片') ? 'image'
                : (str_contains($name, '视频') ? 'video'
                : (str_contains($name, '音频') || str_contains($name, '音乐') ? 'audio' : 'other')));
        }
        foreach (self::appCategories() as $category) {
            if ($category['code'] === $canonicalCode) {
                return $category;
            }
        }
        return ['id' => 5, 'code' => 'other', 'name' => '其他'];
    }

    private static function skuSnapshot(array $sku): array
    {
        $snapshot = [
            'sku_key' => (string)($sku['sku_key'] ?? ''),
            'title' => (string)($sku['title'] ?? ''),
            'billing_mode' => (string)($sku['billing_mode'] ?? ''),
            'locked_params' => self::arrayValue($sku['locked_params'] ?? []),
            'selectable_params' => self::arrayValue($sku['selectable_params'] ?? []),
            'usage_unit' => (string)($sku['usage_unit'] ?? ''),
            'usage_unit_size' => (float)($sku['usage_unit_size'] ?? 1),
            'price' => (array)($sku['price'] ?? []),
            'meter_summary' => (string)($sku['meter_summary'] ?? ''),
            'pricing_rule_key' => (string)($sku['pricing_rule_key'] ?? ''),
        ];
        // Preserve presence, including invalid declarations, so quote admission
        // fails closed rather than silently falling back to a different meter.
        if (array_key_exists('meter_contract', $sku)) $snapshot['meter_contract'] = $sku['meter_contract'];
        // Empty optional rates also occur on scalar Token SKUs (for example
        // video output tokens). Token units alone do not declare split pricing.
        // Validate every nonempty split declaration. File QA still rejects an
        // explicit incomplete declaration or zero placeholder in upsertSku.
        if (array_key_exists('effective_rate_config', $sku)
            && !in_array($sku['effective_rate_config'], [[], null], true)) {
            $snapshot['effective_rate_config'] = MarketFileQaTokenPricing::rates($sku);
        }
        return $snapshot;
    }

    /**
     * @param array<string, mixed> $sku
     * @return array<string, mixed>
     */
    private static function formatSku(array $sku): array
    {
        $sku['locked_params'] = self::arrayValue($sku['locked_params'] ?? []);
        $sku['selectable_params'] = self::arrayValue($sku['selectable_params'] ?? []);
        $sku['upstream_price'] = round(max(0, (float)($sku['upstream_price'] ?? 0)), 6);
        $sku['sale_points'] = round(max(0, (float)($sku['sale_points'] ?? $sku['upstream_price'])), 6);
        $sku['sale_status'] = (int)($sku['sale_status'] ?? 1) === 1 ? 1 : 0;
        $imageRates = MarketImageItemBilling::display(MarketImageItemBilling::prices($sku, 0), 0);
        if ($imageRates !== null) {
            $sku['image_billing_items'] = $imageRates;
            $sku['pricing_valid'] = $imageRates['valid'];
        } elseif (($included = MarketGenerationMeter::freeInputImages($sku)) !== null) {
            $sku['free_input_images'] = $included;
        }
        $rates = MarketFileQaTokenPricing::display($sku, 0);
        if ($rates !== null) {
            $sku['token_rates'] = $rates;
            $sku['pricing_valid'] = $rates['valid'];
        }
        $sku['gross_margin_points'] = round($sku['sale_points'] - $sku['upstream_price'], 6);
        return $sku + MarketGenerationMeter::priceDisplayFields($sku);
    }

    private static function arrayValue($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && $value !== '') {
            $decoded = json_decode($value, true);
            return is_array($decoded) ? $decoded : [];
        }
        return [];
    }

    /**
     * @param array<int, array<string, mixed>> $sources
     * @param array<int, string> $keys
     */
    private static function boolValue(array $sources, array $keys): bool
    {
        foreach ($sources as $source) {
            foreach (self::valuesByKeys($source, $keys) as $value) {
                if (is_bool($value)) {
                    if ($value) {
                        return true;
                    }
                    continue;
                }
                if (is_numeric($value)) {
                    if ((float)$value > 0) {
                        return true;
                    }
                    continue;
                }
                if (is_string($value) && in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on', 'supported', 'enable', 'enabled'], true)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * A parameter existing in a schema/defaults means the provider accepts it,
     * including enable_thinking=false as the provider's default.
     *
     * @param array<int, array<string, mixed>> $sources
     * @param array<int, string> $keys
     */
    private static function hasKey(array $sources, array $keys): bool
    {
        foreach ($sources as $source) {
            if (self::valuesByKeys($source, $keys) !== []) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<int, array<string, mixed>> $sources
     * @param array<int, string> $keys
     */
    private static function positiveInt(array $sources, array $keys): int
    {
        $max = 0;
        foreach ($sources as $source) {
            foreach (self::valuesByKeys($source, $keys) as $value) {
                if (is_numeric($value)) {
                    $max = max($max, (int)$value);
                }
            }
        }
        return $max;
    }

    /**
     * @param array<int, array<string, mixed>> $sources
     * @param array<int, string> $keys
     * @return array<int, string>
     */
    private static function stringValues(array $sources, array $keys): array
    {
        $values = [];
        foreach ($sources as $source) {
            foreach (self::valuesByKeys($source, $keys) as $value) {
                self::appendStringValues($values, $value);
            }
        }
        return array_values($values);
    }

    /** @param array<string, string> $values */
    private static function appendStringValues(array &$values, $value): void
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                // Some providers use {"image": true}, while others use
                // ["image"]. Keep both forms equivalent.
                if (!is_int($key) && (is_bool($item) || is_numeric($item)) && (bool)$item) {
                    self::appendStringValues($values, (string)$key);
                }
                self::appendStringValues($values, $item);
            }
            return;
        }
        if (!is_scalar($value)) {
            return;
        }
        foreach (preg_split('/[,|\\s]+/', (string)$value, -1, PREG_SPLIT_NO_EMPTY) as $item) {
            $item = strtolower(trim($item));
            if ($item !== '') {
                $values[$item] = $item;
            }
        }
    }

    /**
     * Recursively finds values by normalized field name. Provider formats vary
     * between snake_case, kebab-case and camelCase.
     *
     * @param array<string, mixed> $source
     * @param array<int, string> $keys
     * @return array<int, mixed>
     */
    private static function valuesByKeys(array $source, array $keys): array
    {
        $wanted = [];
        foreach ($keys as $key) {
            $wanted[self::normalizeCapabilityKey($key)] = true;
        }
        $values = [];
        $walk = static function ($value, $key = null) use (&$walk, $wanted, &$values): void {
            if ($key !== null && isset($wanted[PowerMarketService::normalizeCapabilityKey((string)$key)])) {
                $values[] = $value;
            }
            if (!is_array($value)) {
                return;
            }
            foreach ($value as $childKey => $childValue) {
                $walk($childValue, $childKey);
            }
        };
        $walk($source);
        return $values;
    }

    private static function normalizeCapabilityKey(string $key): string
    {
        return (string)preg_replace('/[^a-z0-9]+/', '', strtolower($key));
    }
}
