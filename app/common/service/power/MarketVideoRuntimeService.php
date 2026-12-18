<?php

namespace app\common\service\power;

use app\common\model\ai\AiAppTask;
use app\common\model\ai\AiConsumptionEvent;
use app\common\model\ai\AiConsumptionLog;
use app\common\model\power\PowerMarketProduct;
use app\common\model\power\PowerMarketSku;
use app\common\model\power\TenantPowerMarketSkuPrice;
use app\common\service\ai\AiTaskLifecycleEventService;
use app\common\service\ai\AiTaskJobService;
use app\common\service\ai\AiTaskResultUrlService;
use app\common\service\ai\AiTaskResultStorageService;
use app\common\service\ai\MarketAppGateService;
use app\common\service\ai\UpstreamErrorMessageService;
use app\common\service\app\aigc_video\AigcVideoAssetService;
use app\common\service\app\aigc_video\AigcVideoReferenceAssetService;
use app\common\service\point\PointService;
use app\common\service\update\UpdateSourceClient;
use Exception;
use think\facade\Db;
use think\facade\Log;

/**
 * Internal execution core for video products sold by the power market.
 * Legacy video-channel data is intentionally never consulted here: a new
 * submission is valid only while its product and SKU are market-sellable.
 */
class MarketVideoRuntimeService
{
    private const WAN_THREE_MIN_DURATION_SECONDS = 2;
    private const WAN_THREE_MAX_DURATION_SECONDS = 30;

    public static function options(int $tenantId, string $resourceType): array
    {
        return MarketCatalogReadScope::run(static fn(): array => MarketCatalogReadScope::remember('video:' . $tenantId . ':' . $resourceType, static fn(): array => self::buildOptions($tenantId, $resourceType)));
    }

    public static function motionSyncOptions(int $tenantId): array
    {
        return MarketCatalogReadScope::run(static fn(): array => MarketCatalogReadScope::remember('motion_sync:'.$tenantId, static fn(): array => self::buildOptions($tenantId, PowerMarketService::TYPE_MODEL, 'aigc_motion_sync')));
    }

    /** Read the selected model with the same SKU, visibility and capability
     * derivation as the full catalogue. Never populate the full list cache. */
    public static function selectedModelOptions(int $tenantId, int $productId): array
    {
        if ($productId < 1) return [];
        return MarketCatalogReadScope::run(static fn(): array => self::buildOptions($tenantId, PowerMarketService::TYPE_MODEL, '', $productId));
    }

    private static function buildOptions(int $tenantId, string $resourceType, string $appCode = '', ?int $productId = null): array
    {
        $where = ['resource_type' => $resourceType, 'status' => 1];
        if ($productId !== null) $where['id'] = $productId;
        if ($resourceType === PowerMarketService::TYPE_MODEL) {
            $where['model_type'] = $appCode === 'aigc_motion_sync' ? 'other' : 'video';
        }
        $products = PowerMarketProduct::where($where)->order(['update_time' => 'desc', 'id' => 'desc'])->select()->toArray();
        if ($resourceType === PowerMarketService::TYPE_MODEL) {
            $products = TenantModelPolicyService::filterProducts($tenantId, $products);
        }
        foreach ($products as $product) {
            MarketCatalogReadScope::remember('video_product:'.$product['id'], static fn(): array => $product);
            MarketCatalogReadScope::remember('market_price_product:'.$product['id'], static fn(): array => array_intersect_key($product, array_flip(['resource_type','upstream_api_code'])));
        }
        TenantPowerMarketService::applyProductDisplays($tenantId, $products);
        $catalogueSkus = MarketCatalogSkuReader::forProducts($tenantId, array_column($products, 'id'), ['sort' => 'desc', 'id' => 'asc']);
        foreach ($products as $product) {
            $available = $catalogueSkus[(int)$product['id']]['available'] ?? [];
            MarketCatalogReadScope::remember('video_available_skus:'.$tenantId.':'.$product['id'], static fn(): array => $available);
        }
        $options = [];
        foreach ($products as $product) {
            if ($appCode === 'aigc_motion_sync' && !MarketMotionSyncRuntimeService::supportsProduct($product)) continue;
            if ($resourceType === PowerMarketService::TYPE_APP_API
                && (!self::isVideoGenerationApi($product) || !self::isSupportedAppProduct($product))) {
                continue;
            }
            if ($resourceType === PowerMarketService::TYPE_APP_API && self::isShadowedAppApi($product, $products)) {
                continue;
            }
            $skus = $catalogueSkus[(int)$product['id']]['available'] ?? [];
            if ($skus === []) {
                $options[] = self::unavailableOption($resourceType, $product, '暂无可售 SKU');
                continue;
            }
            $validSkus = [];
            $unavailableReasons = [];
            foreach ($skus as $market) {
                // Catalogue choices must satisfy the same pre-submit budget
                // contract as quote/reserve. Do not offer unbounded Token SKUs
                // and let the creator discover the configuration error on send.
                if (self::isTokenSku($market['sku'])) {
                    try {
                        MarketGenerationMeter::tokenContract($market['sku']);
                    } catch (\InvalidArgumentException $error) {
                        $unavailableReasons[] = $error->getMessage();
                        continue;
                    }
                }
                $sku = self::formatSku($market, $product);
                $validSkus[] = $sku;
            }
            if ($validSkus === []) {
                $options[] = self::unavailableOption($resourceType, $product, $unavailableReasons[0] ?? '暂无可用规格');
                continue;
            }
            $metadata = self::metadata($product);
            $sellableModes = self::sellableGenerationModes($product, $metadata, $validSkus);
            $category = $resourceType === PowerMarketService::TYPE_APP_API
                ? PowerMarketService::appCategory($product)
                : ['id' => 0, 'code' => 'video', 'name' => '视频生成'];
            $categoryId = (int)($category['id'] ?? $category['category_id'] ?? ($category['category']['id'] ?? 0));
            $categoryCode = (string)($category['code'] ?? $category['category_code'] ?? ($category['category']['code'] ?? ''));
            $categoryName = (string)($category['name'] ?? $category['category_name'] ?? ($category['category']['name'] ?? ''));
            if ($resourceType === PowerMarketService::TYPE_APP_API && $categoryCode === '') {
                $categoryCode = 'video';
                $categoryName = $categoryName ?: '视频生成';
            }
            $id = self::optionId($resourceType, $product);
            $resolutions = array_values(array_unique(array_filter(array_map(static fn(array $row): string => (string)$row['resolution'], $validSkus))));
            if (in_array('', array_column($validSkus, 'resolution'), true)) {
                $schemaProperties = MarketGenerationSchema::properties(self::arrayValue($metadata['params_schema'] ?? []));
                $resolutions = array_values(array_unique(array_merge($resolutions, array_map(static fn($v)=>strtolower((string)$v), MarketGenerationSchema::choices($schemaProperties['resolution'] ?? $schemaProperties['quality'] ?? [])))));
            }
            $durations = array_values(array_unique(array_merge(...array_map(
                static fn(array $row): array => (array)($row['duration_options'] ?? []),
                $validSkus
            ))));
            $metadataDurations = self::durationOptionsForProduct($product, $metadata);
            if (self::hasConfigurableDurationSku($validSkus)) {
                // Only expose durations declared by the SKU or the synchronized
                // product schema. Provider-wide defaults are not a model contract.
                $durations = array_values(array_unique(array_merge($durations, $metadataDurations)));
            } elseif ($durations === []) {
                $durations = $metadataDurations;
            }
            sort($durations);
            $defaultDuration = self::defaultDurationOption($metadata, $durations);
            $requiresConcreteRatio = self::requiresConcreteTextToVideoRatio($product, $metadata);
            $restrictRatioOptions = $requiresConcreteRatio && !self::isFullVideoProduct($product) && !self::isH3Product($product);
            $ratios = self::ratioOptionsForProduct($product, $validSkus, $metadata);
            if ($restrictRatioOptions) {
                $ratios = self::concreteRatioOptions($ratios);
                if ($ratios === []) {
                    $ratios = [self::defaultConcreteTextToVideoRatio($validSkus, $metadata)];
                }
            }
            $qualities = array_map(static function (string $resolution) use ($product, $validSkus, $ratios, $restrictRatioOptions): array {
                $matched = array_values(array_filter($validSkus, static fn(array $sku): bool => (string)$sku['resolution'] === $resolution));
                $firstSku = $matched[0] ?? $validSkus[0] ?? [];
                $qualityRatios = self::ratioOptionsForProduct($product, $matched, []);
                if ($restrictRatioOptions) {
                    $qualityRatios = self::concreteRatioOptions($qualityRatios);
                }
                if ($qualityRatios === []) {
                    $qualityRatios = $ratios;
                }
                return [
                    'value' => $resolution,
                    'label' => strtoupper($resolution),
                    'resolution' => strtoupper($resolution),
                    'duration' => '',
                    'ratios' => array_map(static fn(string $ratio): array => [
                        'value' => $ratio,
                        'label' => $ratio,
                        'tenant_unit_price' => (float)($firstSku['tenant_unit_price'] ?? 0),
                        'usage_unit' => (string)($firstSku['usage_unit'] ?? ''),
                        'usage_unit_size' => (float)($firstSku['usage_unit_size'] ?? 1),
                    ], $qualityRatios),
                ];
            }, $resolutions);
            $first = $validSkus[0];
            $options[] = [
                ...MarketModelSource::product($product),
                'id' => $id,
                'value' => $id,
                'resource_type' => $resourceType,
                'resource_type_label' => $resourceType === PowerMarketService::TYPE_MODEL ? '模型 API' : '应用 API',
                'model_type' => (string)($product['model_type'] ?? ''),
                'category_id' => $categoryId,
                'category_code' => $categoryCode,
                'category_name' => $categoryName,
                'market_product_id' => (int)$product['id'],
                'name' => self::displayName($product),
                'description' => self::productDescription($product, $metadata),
                'display_icon' => (string)($product['display_icon'] ?? ''),
                'model_code' => (string)$product['upstream_model_code'],
                'official_parameter_model' => $product['upstream_channel_code'] === 'official'
                    && ($metadata['upstream_metadata']['model_code'] ?? '') === 'grok-imagine-video' ? 'grok-imagine-video' : '',
                'channel_code' => (string)$product['upstream_channel_code'],
                'app_code' => (string)$product['upstream_app_code'],
                'api_code' => (string)$product['upstream_api_code'],
                'resolutions' => array_map(static fn(string $value): array => ['value' => $value, 'label' => strtoupper($value)], $resolutions),
                'resolution_options' => array_map(static fn(string $value): array => ['value' => $value, 'label' => strtoupper($value)], $resolutions),
                'qualities' => $qualities,
                'mode_options' => self::generationModeOptions($product, $validSkus),
                'generation_variants' => self::generationVariants($product, $validSkus),
                'ratio_options' => $ratios,
                'specs' => array_map(static fn(array $row): array => ['generation_modes' => (array)($row['generation_modes'] ?? []), 'market_sku_id' => (int)$row['market_sku_id'], 'resolution' => (string)$row['resolution'], 'quality' => (string)$row['resolution'], 'duration' => (int)$row['duration'], 'duration_options' => (array)($row['duration_options'] ?? []), 'ratio' => self::skuRatio((array)$row['locked_params']), 'ratio_options' => self::skuRatios($row), 'model' => (string)($row['model'] ?? ''), 'pricing_variant' => (string)($row['pricing_variant'] ?? ''), 'tenant_unit_price' => (float)$row['tenant_unit_price'], 'platform_unit_cost' => (float)$row['platform_unit_cost'], 'usage_unit' => (string)$row['usage_unit'], 'usage_unit_size' => (float)($row['usage_unit_size'] ?? 1), 'settlement_mode' => (string)($row['settlement_mode'] ?? 'reserved'), 'input_mode' => (string)($row['input_mode'] ?? 'text_to_video'), 'provider_params_json' => $row['locked_params']]
                    + array_intersect_key($row, ['billing_basis' => true, 'bills_reference_images' => true]), $validSkus),
                'durations' => $durations,
                'duration_options' => $durations,
                'input_modes' => self::inputModes($resourceType, $product, $metadata),
                'material_modes' => MarketGenerationMaterials::modes($metadata),
                'params_schema' => self::arrayValue($metadata['params_schema'] ?? []),
                'default_params' => self::arrayValue($metadata['default_params'] ?? []),
                'content_schema' => self::arrayValue($metadata['content_schema'] ?? []),
                'capabilities' => self::arrayValue($metadata['capabilities'] ?? []),
                'capability_profile' => MarketModelCapabilities::profile($product),
                'developer_doc_slug' => (string)($metadata['developer_doc_slug'] ?? ''),
                'api_doc' => (string)($metadata['api_doc'] ?? ''),
                'supported_asset_types' => self::supportedAssetTypes($product, $metadata),
                'max_reference_images' => self::advertisedReferenceLimit($product, $metadata, 'image'),
                'supports_audio_output' => self::supportsAudioGeneration($product, $metadata, true),
                'max_reference_videos' => self::referenceLimit($product, $metadata, 'video'),
                'reference_video_duration_limits' => self::referenceVideoDurationLimits($product, $metadata),
                'max_reference_audios' => self::referenceLimit($product, $metadata, 'audio'),
                'max_reference_assets' => self::advertisedReferenceAssetLimit($product, $metadata),
                'reference_audio_requires_visual' => self::referenceAudioRequiresVisual($product, $metadata),
                'frame_and_reference_mutually_exclusive' => self::frameAndReferenceMutuallyExclusive($product, $metadata),
                'generation_modes' => $sellableModes,
                'min_reference_images_by_method' => MarketGenerationApplicationProtocol::referenceImageMinimums([
                    'resource_type' => $resourceType,
                    'app_code' => $product['upstream_app_code'],
                    'api_code' => $product['upstream_api_code'],
                    'market_metadata' => $metadata,
                ]),
                'supports_first_last_frame' => self::supportsFirstLastFrame($product, $metadata),
                'skus' => $validSkus,
                'default_resolution' => (string)($resolutions[0] ?? ''),
                'default_duration' => $defaultDuration,
                'billing_unit' => (string)$first['usage_unit'],
                'billing_unit_size' => (float)($first['usage_unit_size'] ?? 1),
                'platform_unit_cost' => min(array_column($validSkus, 'platform_unit_cost')),
                'tenant_unit_price' => min(array_column($validSkus, 'tenant_unit_price')),
                'status' => 1,
                'enabled' => true,
                'available' => true,
                'sort' => (int)$product['id'],
            ];
        }
        return MarketHealth::attachOptions(MarketModelSource::officialFirst($options));
    }

    /** Expose only sellable generation variants to every catalogue consumer. */
    private static function generationModeOptions(array $product, array $skus): array
    {
        $models = array_column($skus, 'model');
        $modes = [];
        foreach (self::generationModeModels($product) as $mode => $model) {
            if (in_array($model, $models, true)) $modes[] = $mode;
        }
        return $modes;
    }

    /** The same registered variant identity drives catalogue and live SKU selection. */
    private static function generationModeModels(array $product): array
    {
        return strtolower((string)($product['upstream_app_code'] ?? '')) === 'grok_video'
            ? ['fast' => 'grok-imagine-video-1.5-fast', 'standard' => 'grok-imagine-video-1.5'] : [];
    }

    /** Link public business choices to current sellable SKUs without tool-specific model rules. */
    private static function generationVariants(array $product, array $skus): array
    {
        $variants = [];
        foreach (self::generationModeModels($product) as $mode => $model) {
            $ids = array_values(array_unique(array_map(static fn(array $sku): int => (int)$sku['market_sku_id'],
                array_filter($skus, static fn(array $sku): bool => ($sku['model'] ?? '') === $model && (int)($sku['market_sku_id'] ?? 0) > 0))));
            if ($ids !== []) $variants[] = ['value' => $mode, 'market_sku_ids' => $ids];
        }
        return $variants;
    }

    private static function skuMatchesGenerationMode(array $product, array $locked, array $selection): bool
    {
        $models = self::generationModeModels($product);
        $mode = strtolower(self::value($selection, ['mode']));
        // Empty/pro are legacy generic defaults, not an explicit application variant.
        if ($models === [] || $mode === '' || $mode === 'pro') return true;
        if (!isset($models[$mode])) throw new Exception('当前模型不支持所选生成档位');
        return strtolower((string)($locked['model'] ?? '')) === $models[$mode];
    }

    public static function quote(int $tenantId, array $selection, string $appCode = ''): array
    {
        $normalized = self::normalizeDurationSelection(
            $tenantId,
            $selection,
            (int)self::value($selection, ['duration', 'seconds', 'video_duration']),
            $appCode
        );
        $selection = array_replace($selection, $normalized);
        $market = self::resolve($tenantId, $selection, $appCode);
        // Quote the same validated reference set that reserve will submit.
        // Otherwise an impossible request can receive a misleading price.
        self::assertAssets($market, $selection);
        self::assertTextToVideoRatio($market, $selection);
        $quantity = self::prepareQuantity($market, $selection, $tenantId, (int)(request()->userId ?? 0));
        return self::quoteMarket($market, $quantity);
    }

    /** Internal admission capture; never returned by public estimate endpoints. */
    public static function openPlatformAdmissionQuote(int $tenantId,array $selection,?int $userId=null,string $nativeAppModel=''): array
    {
        $market=self::resolve($tenantId,$selection);
        self::assertAssets($market,$selection,null,$nativeAppModel);self::assertTextToVideoRatio($market,$selection);
        if(self::isDeferredUsageSku($market['sku']))throw new \app\common\service\open_platform\OpenException('pricing_unavailable','当前视频规格缺少可信的实际用量额度边界',503);
        $quantity = self::prepareQuantity($market, $selection, $tenantId, $userId ?? (int)(request()->userId ?? 0));
        return ['market'=>$market,'quote'=>self::quoteMarket($market,$quantity)];
    }

    /** Full native bodies retain their own content slots and text items; the UI serializer must not replace them. */
    public static function openPlatformFullVideoAdmissionQuote(int $tenantId,array $selection,array $raw): array
    {
        $market=self::resolve($tenantId,$selection);$snapshot=self::snapshot($market,1);
        $projection=MarketGenerationMedia::withOwner($tenantId,(int)(request()->userId??0),
            static fn()=>MarketFullVideoBilling::inspectNativeForAdmission($snapshot,$raw));
        $market['full_video_native_projection']=$projection;
        return ['market'=>$market,'quote'=>self::quoteMarket($market,(float)$projection['context']['request_duration'])];
    }

    /**
     * Returns the supplier capabilities that are safe to expose to business
     * callers. These values describe implemented request adapters, not merely
     * catalog metadata.
     */
    public static function capabilities(int $tenantId, array $selection): array
    {
        $market = self::resolve($tenantId, $selection);
        $product = (array)$market['product'];
        $metadata = self::metadata($product);
        $sellableSkus = array_map(
            static fn(array $row): array => self::formatSku($row, $product),
            self::availableSkus($tenantId, (int)$product['id'])
        );
        return [
            'generation_modes' => self::sellableGenerationModes($product, $metadata, $sellableSkus),
            'material_modes' => MarketGenerationMaterials::modes($metadata),
            'supports_first_last_frame' => self::supportsFirstLastFrame($product, $metadata),
            'supported_asset_types' => self::supportedAssetTypes($product, $metadata),
            'max_reference_images' => self::advertisedReferenceLimit($product, $metadata, 'image'),
            'max_reference_videos' => self::referenceLimit($product, $metadata, 'video'),
            'reference_video_duration_limits' => self::referenceVideoDurationLimits($product, $metadata),
            'max_reference_audios' => self::referenceLimit($product, $metadata, 'audio'),
            'max_reference_assets' => self::advertisedReferenceAssetLimit($product, $metadata),
            'reference_audio_requires_visual' => self::referenceAudioRequiresVisual($product, $metadata),
            'frame_and_reference_mutually_exclusive' => self::frameAndReferenceMutuallyExclusive($product, $metadata),
        ];
    }

    /** Resolve a composed app's preferred ratio against its actual material mode, without billing or submission. */
    public static function normalizeRatioSelection(int $tenantId, array $selection): array
    {
        $market = self::resolve($tenantId, $selection);
        $result = MarketVideoRatioPolicy::normalize(self::metadata($market['product']), $selection);
        $locked = self::skuRatio(self::arrayValue($market['sku']['locked_params'] ?? []));
        if ($locked !== '' && $locked !== $result['ratio']) throw new Exception('当前规格的固定比例与生成方式不兼容');
        return $result;
    }

    public static function supportsGenerateAudio(int $tenantId, array $selection): bool
    {
        $market = self::resolve($tenantId, $selection);
        return self::supportsAudioGeneration((array)$market['product'], self::metadata((array)$market['product']));
    }

    private static function supportsAudioGeneration(array $product, array $metadata, bool $includeNativeSwitches = false): bool
    {
        $overrides=MarketModelCapabilities::overrides($product);
        if(array_key_exists('supports_audio_output',$overrides))return $overrides['supports_audio_output'];
        if (strtolower((string)($product['upstream_app_code'] ?? '')) === 'seedance'
            || strtolower((string)($product['upstream_model_code'] ?? '')) === 'wan3.0-video') {
            return true;
        }
        $schema = self::arrayValue($metadata['params_schema'] ?? []);
        return ($includeNativeSwitches && MarketVideoAudioOutput::field($schema) !== null)
            || self::schemaDeclaresParameter($schema, 'generate_audio')
            || self::schemaDeclaresParameter($schema, 'audio');
    }

    /** A locked SKU wins; configurable SKUs use the caller's requested duration. */
    public static function effectiveDuration(int $tenantId, array $selection, int $fallback = 0): int
    {
        $requestedDuration = $fallback > 0
            ? $fallback
            : (int)self::value($selection, ['duration', 'seconds', 'video_duration']);
        return (int)self::normalizeDurationSelection($tenantId, $selection, $requestedDuration)['duration'];
    }

    /**
     * Resolves the selected market SKU before a video task is quoted or
     * persisted. This keeps every caller on the same duration contract:
     * fixed-duration SKUs win, while configurable SKUs use the nearest
     * supported duration.
     *
     * @return array{duration:int,market_product_id:int,market_sku_id:int,sku_id:int}
     */
    public static function normalizeDurationSelection(int $tenantId, array $selection, int $requestedDuration = 0, string $appCode = ''): array
    {
        if (array_key_exists('duration', $selection) && (int)$selection['duration'] <= 0) {
            $market = self::resolve($tenantId, self::withoutDuration($selection), $appCode);
            $metadata = self::metadata($market['product']);
            if(MarketGenerationNativeContract::modes($metadata)!==[]){
                $mode=MarketGenerationMaterials::select($metadata,$selection);
                $definition=MarketGenerationNativeContract::durationDefinition($metadata,(string)($mode['native_mode']??''));
                $locked=self::duration(self::arrayValue($market['sku']['locked_params']??[]));
                $value=$locked>0?$locked:(int)$selection['duration'];
                self::assertWholeDuration($selection);
                if($locked<=0&&!(($definition===[]&&$value===0)||in_array($value,MarketGenerationNativeContract::durationChoices($metadata,(string)($mode['native_mode']??'')),true)))throw new Exception('当前模式不支持所选智能时长');
                return ['duration'=>$value,'market_product_id'=>(int)$market['product']['id'],'market_sku_id'=>(int)$market['sku']['id'],'sku_id'=>(int)$market['sku']['id']];
            }
            if (MarketGenerationMaterials::modes($metadata) !== [] && in_array((int)$selection['duration'], self::durationOptions($metadata), true)) {
                return ['duration'=>(int)$selection['duration'],'market_product_id'=>(int)$market['product']['id'],'market_sku_id'=>(int)$market['sku']['id'],'sku_id'=>(int)$market['sku']['id']];
            }
        }
        $requestedDuration = max(0, $requestedDuration);
        $requestedSelection = self::withoutDuration($selection);
        if ($requestedDuration > 0) {
            $requestedSelection['duration'] = $requestedDuration;
        }

        // A storyboard's narrative beat can be shorter than the minimum
        // renderable duration of a provider (for example, 2–3s versus a
        // provider's 4–15s contract). Resolve the sellable SKU without that
        // stale duration first, then negotiate a supported render duration.
        // This also keeps a locked-duration SKU authoritative.
        try {
            $market = self::resolve($tenantId, $requestedSelection, $appCode);
        } catch (Exception $error) {
            if ($requestedDuration <= 0) {
                throw $error;
            }
            try {
                $market = self::resolve($tenantId, self::withoutDuration($selection), $appCode);
            } catch (Exception) {
                throw $error;
            }
        }
        $metadata = self::metadata($market['product']);
        $bridged=MarketOwnedPlatformContractRules::normalizeVideoBusinessSelection($metadata,$selection,self::arrayValue($market['sku']['locked_params']??[]));
        $hasNativeDuration=array_key_exists('duration',(array)($selection['provider_params']??[]))
            ||array_key_exists('duration',(array)($selection['provider_params']['parameters']??[]));
        if($bridged!==$selection&&$hasNativeDuration&&array_key_exists('duration',$bridged)){
            if($requestedDuration>0&&$requestedDuration!==$bridged['duration'])throw new Exception('请勿同时提供不同的业务与原生时长');
            $requestedDuration=$bridged['duration'];
        }
        $selection=$bridged;
        $ownedWan=MarketOwnedPlatformContractRules::applies([
            'model_code'=>$market['product']['upstream_model_code'],'channel_code'=>$market['product']['upstream_channel_code'],
            'market_metadata'=>$metadata],'wan_video_media_v1');
        if($hasNativeDuration&&($selection['duration']??null)===-1&&$ownedWan)
            return ['duration'=>-1,'market_product_id'=>(int)$market['product']['id'],'market_sku_id'=>(int)$market['sku']['id'],'sku_id'=>(int)$market['sku']['id']];
        if($ownedWan&&!$hasNativeDuration&&$requestedDuration<=0
            &&array_intersect_key($selection,array_flip(['duration','seconds','video_duration']))===[]
            &&self::duration(self::arrayValue($market['sku']['locked_params']??[]))<=0)
            return ['duration'=>MarketOwnedPlatformContractRules::wanDefaultDuration($selection),
                'market_product_id'=>(int)$market['product']['id'],'market_sku_id'=>(int)$market['sku']['id'],'sku_id'=>(int)$market['sku']['id']];
        if(MarketGenerationNativeContract::modes($metadata)!==[])self::assertWholeDuration($selection);
        if (MarketGenerationMaterials::modes($metadata) !== []) {
            $mode=MarketGenerationMaterials::select($metadata,$selection);
            $schema=MarketGenerationNativeContract::schema($metadata,(string)($mode['native_mode']??''));
            // Generic material declarations use the public parameter schema.
            // An absent native contract is not evidence of follow-source duration.
            if ($schema === [] && MarketGenerationNativeContract::modes($metadata) === []
                && MarketGenerationReviewedContract::selected($metadata) === null) {
                $schema = MarketGenerationSchema::array($metadata['params_schema'] ?? []);
            }
            $values=array_replace((array)($selection['provider_params']??[]),MarketGenerationMaterials::serialize($metadata,$selection,$schema));
            $properties=MarketGenerationSchema::properties(MarketGenerationSchema::branch($schema,$values));
            // Follow-source/frames-per-second models do not accept a synthetic duration.
            if (!isset($properties['duration']) && !isset($properties['seconds']) && !isset($properties['video_duration'])
                && MarketGenerationNativeContract::durationDefinition($metadata,(string)($mode['native_mode']??''))===[]) {
                return ['duration'=>0,'market_product_id'=>(int)$market['product']['id'],'market_sku_id'=>(int)$market['sku']['id'],'sku_id'=>(int)$market['sku']['id']];
            }
        }
        $duration = self::effectiveDurationFromMarket($market, $requestedDuration);
        if(MarketGenerationReviewedContract::selected($metadata)!==null&&self::duration(self::arrayValue($market['sku']['locked_params']??[]))<=0){
            $choices=array_values(array_filter(MarketGenerationNativeContract::durationChoices($metadata,(string)($mode['native_mode']??'')),static fn($n)=>$n>0));
            if($choices!==[]){sort($choices);$duration=(int)end($choices);foreach($choices as$choice)if($choice>=$requestedDuration){$duration=(int)$choice;break;}}
        }

        // Validate and select using the negotiated duration, never the
        // original narrative duration. This prevents quote/reserve/submit
        // from disagreeing about the SKU or billed seconds.
        $normalizedSelection = self::withoutDuration($selection);
        $normalizedSelection['duration'] = max(1, min(60, $duration));
        $market = self::resolve($tenantId, $normalizedSelection, $appCode);

        return [
            'duration' => (int)$normalizedSelection['duration'],
            'market_product_id' => (int)($market['product']['id'] ?? 0),
            'market_sku_id' => (int)($market['sku']['id'] ?? 0),
            'sku_id' => (int)($market['sku']['id'] ?? 0),
        ];
    }

    private static function effectiveDurationFromMarket(array $market, int $requestedDuration): int
    {
        $lockedDuration = self::duration(self::arrayValue($market['sku']['locked_params'] ?? []));
        if ($lockedDuration > 0) {
            return $lockedDuration;
        }
        $metadata = self::metadata($market['product']);
        return self::configurableDuration($market['product'], $metadata, $requestedDuration);
    }

    private static function configurableDuration(array $product, array $metadata, int $requestedDuration): int
    {
        if ($requestedDuration > 0) {
            return self::preferredSupportedDuration($product, $requestedDuration, $metadata);
        }
        $durationSchema = self::durationSchema($metadata);
        foreach ([$metadata['default_duration'] ?? null, $durationSchema['default'] ?? null, $durationSchema['value'] ?? null] as $value) {
            if (is_numeric($value) && (int)$value > 0) {
                return self::preferredSupportedDuration($product, (int)$value, $metadata);
            }
        }
        return self::preferredSupportedDuration($product, 0, $metadata);
    }

    /** @return array{app_task_id:int,consumption_id:int,consume_no:string,market_snapshot:array<string,mixed>} */
    public static function reserve(int $tenantId, int $userId, string $appCode, string $action, string $businessTable, string $businessTaskId, array $selection, array $request, array $billingOverride = []): array
    {
        if (MarketAppGateService::requiresGate($appCode)) {
            MarketAppGateService::requireMarket($tenantId, $userId, $appCode, (string)($request['idempotency_key'] ?? $businessTaskId));
        }
        $idempotencyKey = self::reservationKey($tenantId, $appCode, $action, $businessTable, $businessTaskId);
        $existing = self::existingReservation($tenantId, $idempotencyKey, false, $userId);
        if ($existing !== null) {
            return $existing;
        }
        $originalDuration=array_intersect_key($request,array_flip(['duration','seconds','video_duration']));
        $requestedDuration = (int)self::value($request, ['duration', 'seconds', 'video_duration']);
        if ($requestedDuration <= 0) {
            $requestedDuration = (int)self::value($selection, ['duration', 'seconds', 'video_duration']);
        }
        $normalized = self::normalizeDurationSelection($tenantId, $selection, $requestedDuration, $appCode);
        $selection = array_replace($selection, $normalized);
        $request['duration'] = (int)$normalized['duration'];
        CanvasVideoPromptSubmissionGuard::assertPrepared($appCode, $selection);
        $market = self::resolve($tenantId, $selection, $appCode);
        if(MarketGenerationNativeContract::modes(self::metadata($market['product']))!==[])self::assertWholeDuration($originalDuration);
        self::assertAssets($market, $request);
        self::assertTextToVideoRatio($market, $request);
        $billingRequest = self::billingRequest($selection, $request);
        $quantity = self::prepareQuantity($market, $billingRequest, $tenantId, $userId);
        $quote = self::applyBillingOverride(self::quoteMarket($market, $quantity), $billingOverride);
        $deferredUsage = self::isTokenSku($market['sku']) && !MarketGenerationMeter::boundedToken((array)($market['billing_meter'] ?? []));
        if (self::isTokenSku($market['sku']) && $billingOverride !== []) {
            throw new Exception('按应用售价结算暂不支持按实际用量计费的视频 SKU');
        }
        if (!$deferredUsage) {
            try {
                PointService::assertCanConsumeAmounts($tenantId, $userId, (float)$quote['tenant_cost_points'], (float)$quote['user_charge_points']);
            } catch (\RuntimeException $error) {
                // This read-only check precedes the reservation transaction and
                // Provider I/O. Callers can safely distinguish it from a lost
                // response after a paid submission. Do not classify later errors.
                throw new \app\common\service\ai\PreSubmissionRejected($error->getMessage(), 0, $error);
            }
        }
        return Db::transaction(function () use ($tenantId, $userId, $appCode, $action, $businessTable, $businessTaskId, $request, $market, $quantity, $quote, $deferredUsage, $billingOverride, $idempotencyKey) {
            $existing = self::existingReservation($tenantId, $idempotencyKey, true, $userId);
            if ($existing !== null) {
                return $existing;
            }
            $now = time();
            $appTask = AiAppTask::create([
                'task_no' => self::no('AT'), 'tenant_id' => $tenantId, 'user_id' => $userId,
                'app_code' => $appCode, 'action_code' => $action, 'business_table' => $businessTable, 'business_id' => 0, 'parent_task_id' => 0,
                'status' => 'running', 'progress' => 10, 'request_summary' => self::requestSummary($request), 'result_summary' => [],
                'estimated_tenant_cost' => $quote['tenant_cost_points'], 'estimated_user_price' => $quote['user_charge_points'],
                'actual_tenant_cost' => 0, 'actual_user_price' => 0,
                'idempotency_key' => $idempotencyKey,
                'create_time' => $now, 'update_time' => $now, 'finish_time' => 0,
            ]);
            $consumeNo = self::no('C');
            $snapshot = self::applyBillingOverrideToSnapshot(self::snapshot($market, $quantity), $quote, $billingOverride);
            if (array_key_exists('duration',$request) && (int)$request['duration']<=0 && self::isDurationBillingUnit(strtolower((string)$snapshot['usage_unit']))) $snapshot['requires_actual_duration']=true;
            $consumption = AiConsumptionLog::create([
                'consume_no' => $consumeNo, 'app_task_id' => (int)$appTask['id'], 'tenant_id' => $tenantId, 'user_id' => $userId,
                'app_code' => $appCode, 'action_code' => $action, 'resource_type' => (string)$market['product']['resource_type'],
                'product_id' => (int)$market['product']['id'], 'sku_id' => (int)$market['sku']['id'],
                'model_code' => (string)$market['product']['upstream_model_code'], 'api_code' => (string)($market['product']['upstream_api_code'] ?: $market['product']['upstream_channel_code']),
                'protocol' => (string)$snapshot['protocol'], 'provider' => 'power_market', 'upstream_request_id' => '', 'upstream_task_id' => '',
                'quantity' => $deferredUsage ? 0 : $quantity, 'usage_unit' => (string)$market['sku']['usage_unit'], 'usage_snapshot' => ['settlement_basis' => $deferredUsage ? 'awaiting_actual_usage' : 'submit_snapshot', 'quantity' => $deferredUsage ? 0 : $quantity],
                'price_snapshot' => $snapshot, 'request_summary' => self::requestSummary($request), 'response_summary' => [],
                'run_status' => 'reserved', 'billing_status' => $deferredUsage ? 'pending_usage' : 'reserved',
                'reserved_tenant_cost' => $quote['tenant_cost_points'], 'reserved_user_price' => $quote['user_charge_points'], 'actual_tenant_cost' => 0, 'actual_user_price' => 0,
                'tenant_point_sn' => $consumeNo . '-reserve', 'user_point_sn' => $consumeNo . '-reserve',
                'error_code' => '', 'error_message' => '', 'refresh_requested_at' => 0, 'create_time' => $now, 'update_time' => $now, 'finish_time' => 0,
            ]);
            if (!$deferredUsage) {
                PointService::reserveBusinessAmountsInCurrentTransaction($tenantId, $userId, (float)$quote['tenant_cost_points'], (float)$quote['user_charge_points'], $consumeNo . '-reserve', '算力市场视频预占', self::extra($appTask, $consumption, 'reserved'));
            }
            self::event((int)$consumption['id'], 'reserve', 'success', ['quantity' => $quantity, 'settlement_mode' => $deferredUsage ? 'actual_usage' : 'reserved']);
            return ['app_task_id' => (int)$appTask['id'], 'consumption_id' => (int)$consumption['id'], 'consume_no' => $consumeNo, 'market_snapshot' => $snapshot];
        });
    }

    /** Preserve an owned legacy reservation; all newly supplied client keys include the user boundary. */
    public static function userRequestBusinessId(int $tenantId,int $userId,string $appCode,string $action,string $businessTable,string $requestKey): string
    {
        $legacy=self::reservationKey($tenantId,$appCode,$action,$businessTable,$requestKey);
        if(AiAppTask::where(['tenant_id'=>$tenantId,'user_id'=>$userId,'app_code'=>$appCode,'business_table'=>$businessTable,'idempotency_key'=>$legacy])->find())return $requestKey;
        return hash('sha256',implode('|',[$tenantId,$userId,$appCode,$action,$businessTable,$requestKey]));
    }

    private static function reservationKey(int $tenantId, string $appCode, string $action, string $businessTable, string $businessTaskId): string
    {
        return sha1($tenantId . '|' . $appCode . '|' . $action . '|' . $businessTable . '|' . $businessTaskId . '|market_video');
    }

    private static function existingReservation(int $tenantId, string $idempotencyKey, bool $lock = false, ?int $userId = null): ?array
    {
        $taskQuery = AiAppTask::where(['tenant_id' => $tenantId, 'idempotency_key' => $idempotencyKey]);
        if ($lock) {
            $taskQuery->lock(true);
        }
        $task = $taskQuery->findOrEmpty();
        if ($task->isEmpty()) {
            return null;
        }
        $consumptionQuery = AiConsumptionLog::where('app_task_id', (int)$task['id'])->order('id', 'asc');
        if ($lock) {
            $consumptionQuery->lock(true);
        }
        $consumption = $consumptionQuery->findOrEmpty();
        if ($consumption->isEmpty()) {
            throw new Exception('Existing idempotent market task has no consumption record');
        }
        if($userId!==null&&((int)$task['user_id']!==$userId||(int)$consumption['user_id']!==$userId||(int)$consumption['tenant_id']!==$tenantId))throw new Exception('生成请求所属用户不一致');
        return [
            'app_task_id' => (int)$task['id'],
            'consumption_id' => (int)$consumption['id'],
            'consume_no' => (string)$consumption['consume_no'],
            'market_snapshot' => self::arrayValue($consumption['price_snapshot'] ?? []),
        ];
    }

    public static function linkBusinessTask(int $appTaskId, int $businessId): void
    {
        if ($appTaskId > 0 && $businessId > 0) {
            AiAppTask::where('id', $appTaskId)->update(['business_id' => $businessId, 'update_time' => time()]);
        }
    }

    public static function submit(int $consumptionId, array $request): array
    {
        $context = self::context($consumptionId, false);
        if ($context === null) throw new Exception('市场视频消耗记录不存在');
        if ((string)$context['consumption']['run_status'] !== 'reserved') return self::response($context['consumption']->toArray());
        $microSubmission = \app\common\service\ai\MarketVideoSubmissionService::applies($context['consumption']->toArray());
        if ($microSubmission && !\app\common\service\ai\MarketVideoSubmissionService::begin($consumptionId)) return self::response(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
        $snapshot = self::arrayValue($context['consumption']['price_snapshot'] ?? []);
        $reservedRequest = self::arrayValue($context['app_task']['request_summary'] ?? []);
        if ((int)($reservedRequest['duration'] ?? 0) > 0) {
            // Reserve owns the authoritative, negotiated provider duration.
            // A caller may still hold the original storyboard beat length.
            $request['duration'] = (int)$reservedRequest['duration'];
        }
        \app\common\service\open_platform\OpenSubmission::start($consumptionId);
        try {
            $consumption = $context['consumption'];
            $response = MarketGenerationMedia::withOwner((int)$consumption['tenant_id'], (int)$consumption['user_id'],
                static fn() => self::submitRequest($snapshot, $request, (string)$consumption['consume_no'], $consumptionId));
            $taskId = self::taskId($response);
            \app\common\service\open_platform\OpenSubmission::capture($consumptionId,$response,$taskId,self::requestId($response));
            if ($microSubmission) \app\common\service\ai\MarketVideoSubmissionService::capture($consumptionId,$response,$taskId,self::requestId($response));
            $videos = self::videos(
                $response,
                (int)$context['consumption']['tenant_id'],
                (int)$context['consumption']['user_id'],
                self::requiresDurableResultStorage((string)$context['app_task']['app_code'])
            );
            $requestId = self::requestId($response);
            if ($videos === [] && $taskId === '') {
                throw new Exception('上游未返回视频任务号');
            }
            Db::transaction(function () use ($consumptionId, $taskId, $videos, $requestId) {
                $ctx = self::context($consumptionId, true); if ($ctx === null) return;
                $c = $ctx['consumption']; if (!in_array((string)$c['billing_status'], ['reserved', 'pending_usage'], true)) return;
                $summary=['video_count' => count($videos), 'videos' => $videos];
                if (\app\common\service\ai\MarketVideoSubmissionService::applies($c->toArray())) $summary += array_intersect_key(self::arrayValue($c['response_summary']), ['micro_provider_receipt'=>true]);
                $c->save(['run_status' => $videos === [] ? 'running' : 'success', 'upstream_task_id' => $taskId, 'upstream_request_id' => $requestId, 'response_summary' => $summary, 'update_time' => time()]);
                self::event((int)$c['id'], 'submit', 'success', ['upstream_task_id' => $taskId, 'video_count' => count($videos)]);
            });
            if ($videos !== []) {
                self::settle($consumptionId, $videos, $requestId, $taskId, $response);
                AiTaskJobService::enqueueProcessResult($consumptionId);
            }
            else AiTaskJobService::enqueueQueryResult($consumptionId);
            if ($microSubmission || MarketGenerationMeter::boundedToken((array)($snapshot['billing_meter'] ?? []))) return self::response(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
            return ['status' => $videos === [] ? 'running' : 'success', 'provider_task_id' => $taskId, 'provider_request_id' => $requestId, 'videos' => $videos];
        } catch (\Throwable $e) {
            if (MarketGenerationMeter::boundedToken((array)($snapshot['billing_meter'] ?? [])) && isset($response)
                && (self::taskId($response)!=='' || !empty($videos))) {
                self::recordRefreshError($consumptionId,self::taskId($response),$e);
                return self::response(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
            }
            if ($microSubmission && \app\common\service\ai\MarketVideoSubmissionService::hold($consumptionId,$e->getMessage())) return self::response(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
            if (\app\common\service\open_platform\OpenSubmission::holdUnknown($consumptionId)) return self::response(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
            self::fail($consumptionId, $e->getMessage(), 'submit_failed');
            throw $e instanceof Exception ? $e : new Exception('视频任务提交失败');
        }
    }

    public static function refresh(int $consumptionId): array
    {
        $context = self::context($consumptionId, false);
        if ($context === null) throw new Exception('市场视频消耗记录不存在');
        $c = $context['consumption'];
        if (\app\common\service\ai\MarketVideoSubmissionService::pending($c->toArray())) return self::response($c->toArray());
        if (\app\common\service\open_platform\OpenSubmission::pending($c->toArray())) return self::response($c->toArray());
        if (!in_array((string)$c['billing_status'], ['reserved', 'pending_usage'], true)) {
            self::clearTerminalRefreshDiagnostics((int)$c['id']);
            return self::response($c->toArray());
        }
        $snapshot = self::arrayValue($c['price_snapshot'] ?? []);
        $storedSummary = self::arrayValue($c['response_summary'] ?? []);
        if ((string)$c['run_status'] === 'success' && !empty($snapshot['requires_actual_duration'])
            && !self::isTokenSnapshot($snapshot) && !empty($storedSummary['videos'])) {
            try { return self::resumeMeasuredVideoResult($consumptionId, $c->toArray()); }
            catch (\Throwable $error) {
                self::recordRefreshError($consumptionId, (string)$c['upstream_task_id'], $error);
                return self::response(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
            }
        }
        $taskId = trim((string)$c['upstream_task_id']);
        if (\app\common\service\ai\MarketVideoSubmissionService::applies($c->toArray())) {
            $summary=self::arrayValue($c['response_summary']);
            $receipt=\app\common\service\ai\MarketVideoSubmissionService::receipt($c->toArray());
            try {
                $completed=(array)($summary['videos']??[]);
                if ($completed===[]&&$receipt!==null) $completed=self::videos($receipt,(int)$c['tenant_id'],(int)$c['user_id'],self::requiresDurableResultStorage((string)$context['app_task']['app_code']));
                if ($completed!==[]) {
                    self::settle($consumptionId,$completed,(string)$c['upstream_request_id'],$taskId,$receipt??$summary);
                    return self::response(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
                }
            } catch (\Throwable $e) {
                self::recordRefreshError($consumptionId,$taskId,$e);
                return self::response(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
            }
        }
        if ($taskId === '' && ($receipt=(\app\common\service\ai\MarketVideoSubmissionService::receipt($c->toArray()) ?? \app\common\service\open_platform\OpenSubmission::receipt($c->toArray())))!==null) {
            try{
                $videos=self::videos($receipt,(int)$c['tenant_id'],(int)$c['user_id'],self::requiresDurableResultStorage((string)$context['app_task']['app_code']));
                if($videos!==[]){
                    self::settle($consumptionId,$videos,self::requestId($receipt),'',$receipt);
                    $snapshot=self::arrayValue($c['price_snapshot'] ?? []);
                    if (MarketGenerationMeter::boundedToken((array)($snapshot['billing_meter'] ?? []))) return self::response(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
                    return ['status'=>'success','provider_task_id'=>'','videos'=>$videos];
                }
            }catch(\Throwable $e){self::recordRefreshError($consumptionId,'',$e);}
        }
        if ($taskId === '') {
            self::recordRefreshError($consumptionId, '', new Exception('视频任务尚未返回上游任务号'));
            return self::response($c->toArray());
        }
        try {
            $snapshot = self::arrayValue($c['price_snapshot'] ?? []);
            $response = self::queryRequest($snapshot, $taskId);
            if (\app\common\service\ai\MarketVideoSubmissionService::applies($c->toArray()) && empty($response['error']) && (!isset($response['code']) || !is_numeric($response['code']) || (int)$response['code']===1)) \app\common\service\ai\MarketVideoSubmissionService::capture($consumptionId,$response,$taskId,self::requestId($response));
            $videos = self::videos(
                $response,
                (int)$c['tenant_id'],
                (int)$c['user_id'],
                self::requiresDurableResultStorage((string)$context['app_task']['app_code'])
            );
            $upstreamStatus = self::status($response);
            $upstreamRejected = !empty($response['error'])
                || (isset($response['code']) && is_numeric($response['code']) && (int)$response['code'] !== 1);
            if ($upstreamRejected || in_array($upstreamStatus, ['failed', 'error', 'canceled', 'cancelled', 'rejected'], true)) {
                $message = self::error($response);
                self::fail($consumptionId, $message, 'upstream_failed');
                return self::failureResponse($taskId, $message);
            }
            if ($videos !== []) {
                self::settle($consumptionId, $videos, self::requestId($response), $taskId, $response);
                if (\app\common\service\ai\MarketVideoSubmissionService::applies($c->toArray()) || MarketGenerationMeter::boundedToken((array)($snapshot['billing_meter'] ?? []))) return self::response(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
                return ['status' => 'success', 'provider_task_id' => $taskId, 'videos' => $videos];
            }
            if ((self::isTokenSnapshot($snapshot) && ((string)$c['billing_status']==='pending_usage' || MarketGenerationMeter::boundedToken((array)($snapshot['billing_meter'] ?? [])))) || !empty($snapshot['requires_actual_duration'])) {
                $usage = self::usage($response, (float)($snapshot['quantity']??0), $snapshot);
                if ((float)($usage['actual_quantity'] ?? 0) > 0) {
                    $stored = self::arrayValue($c['response_summary'] ?? []);
                    $settleVideos = $videos !== [] ? $videos : (array)($stored['videos'] ?? []);
                    self::settle($consumptionId, $settleVideos, self::requestId($response), $taskId, $response);
                    if (MarketGenerationMeter::boundedToken((array)($snapshot['billing_meter'] ?? []))) return self::response(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
                    return ['status' => 'success', 'provider_task_id' => $taskId, 'videos' => $settleVideos];
                }
                $stored = self::arrayValue($c['response_summary'] ?? []);
                $storedVideos = (array)($stored['videos'] ?? []);
                if ($storedVideos !== []) {
                    if (MarketGenerationMeter::boundedToken((array)($snapshot['billing_meter'] ?? []))) return self::response($c->toArray());
                    return ['status' => 'success', 'provider_task_id' => $taskId, 'videos' => $storedVideos];
                }
            }
            if (AiTaskLifecycleEventService::isTerminalSuccess($upstreamStatus)) {
                if (AiTaskLifecycleEventService::terminalResultMissing($consumptionId, $upstreamStatus, $taskId)) {
                    $message = '上游视频任务已完成，但未返回可用结果文件';
                    self::fail($consumptionId, $message, 'upstream_result_missing');
                    return self::failureResponse($taskId, $message);
                }
                return ['status' => 'running', 'provider_task_id' => $taskId, 'videos' => []];
            }
            self::event($consumptionId, 'poll', 'running', ['upstream_task_id' => $taskId, 'upstream_status' => $upstreamStatus]);
            return ['status' => 'running', 'provider_task_id' => $taskId, 'videos' => []];
        } catch (\Throwable $e) {
            // A query or result-download failure is never evidence that the
            // upstream task failed. Keep it active until the supplier returns
            // an explicit terminal status.
            self::recordRefreshError($consumptionId, $taskId, $e);
            return ['status' => 'running', 'provider_task_id' => $taskId, 'videos' => []];
        }
    }

    public static function cancel(int $consumptionId): void
    {
        $context = self::context($consumptionId, false); if ($context === null) throw new Exception('市场视频消耗记录不存在');
        $c = $context['consumption'];
        if (!in_array((string)$c['billing_status'], ['reserved', 'pending_usage'], true)) return;
        if ((string)$c['run_status'] !== 'reserved') throw new Exception('video task already submitted');
        self::fail($consumptionId, '用户取消任务', 'canceled');
    }

    public static function fail(int $consumptionId, string $message, string $code = 'failed'): void
    {
        Db::transaction(function () use ($consumptionId, $message, $code) {
            $ctx = self::context($consumptionId, true); if ($ctx === null) return;
            $c = $ctx['consumption']; $task = $ctx['app_task'];
            if (in_array((string)$c['billing_status'], ['settled', 'refunded'], true)) return;
            if ((float)$c['reserved_tenant_cost'] > 0 || (float)$c['reserved_user_price'] > 0) {
                PointService::releaseReservedBusinessAmountsInCurrentTransaction((int)$c['tenant_id'], (int)$c['user_id'], (float)$c['reserved_tenant_cost'], (float)$c['reserved_user_price'], (string)$c['consume_no'] . '-release', 'power market video failed refund', self::extra($task, $c, 'refunded'));
            }
            $now = time(); $status = $code === 'canceled' ? 'canceled' : 'failed';
            $c->save(['run_status' => $status, 'billing_status' => 'refunded', 'error_code' => $code, 'error_message' => mb_substr($message, 0, 1000), 'finish_time' => $now, 'update_time' => $now]);
            $task->save(['status' => $status, 'progress' => 100, 'result_summary' => ['error' => mb_substr($message, 0, 500)], 'finish_time' => $now, 'update_time' => $now]);
            self::event((int)$c['id'], $code === 'canceled' ? 'cancel' : 'refund', 'success', ['reason' => mb_substr($message, 0, 300)]);
        });
    }

    private static function settle(int $consumptionId, array $videos, string $requestId, string $taskId, array $response): void
    {
        Db::transaction(function () use ($consumptionId, $videos, $requestId, $taskId, $response) {
            $ctx = self::context($consumptionId, true); if ($ctx === null) return;
            $c = $ctx['consumption']; $task = $ctx['app_task']; if (!in_array((string)$c['billing_status'], ['reserved', 'pending_usage'], true)) return;
            $snapshot = self::arrayValue($c['price_snapshot'] ?? []);
            $submittedQuantity = max(1, (float)($snapshot['quantity'] ?? $c['quantity']));
            $usage = self::usage($response, $submittedQuantity, $snapshot);
            if (self::isTokenSnapshot($snapshot)) {
                $usage['actual_quantity'] = self::tokenUsage($snapshot, $response);
            }
            if ((float)($usage['actual_quantity'] ?? 0) <= 0) {
                $measured = self::measuredOutputSeconds($snapshot, $videos);
                if ($measured > 0) {
                    $usage['actual_quantity'] = $measured;
                    $usage['actual_quantity_source'] = 'managed_output_metadata';
                }
            }
            if ((self::isTokenSnapshot($snapshot) || !empty($snapshot['requires_actual_duration'])) && (float)($usage['actual_quantity'] ?? 0) <= 0) {
                $now = time();
                $usage['settlement_basis'] = 'awaiting_actual_usage';
                $bounded=MarketGenerationMeter::boundedToken((array)($snapshot['billing_meter'] ?? []));
                $c->save(self::clearRefreshDiagnostics([
                    'run_status' => $bounded ? 'running' : 'success', 'billing_status' => $bounded || !empty($snapshot['requires_actual_duration']) ? 'reserved' : 'pending_usage',
                    'upstream_request_id' => $requestId ?: (string)$c['upstream_request_id'],
                    'upstream_task_id' => $taskId ?: (string)$c['upstream_task_id'],
                    'usage_snapshot' => $usage,
                    'response_summary' => ['video_count' => count($videos), 'videos' => $videos],
                    'update_time' => $now,
                ]));
                $task->save(['status' => $bounded ? 'running' : 'success', 'progress' => $bounded ? 95 : 100, 'finish_time' => $bounded ? 0 : $now, 'update_time' => $now]);
                self::event((int)$c['id'], 'await_usage', 'pending', ['video_count' => count($videos)]);
                return;
            }
            $quantity = self::settlementQuantity($snapshot, $submittedQuantity, $usage);
            $tenant = self::priceForQuantity((float)($snapshot['platform_price'] ?? 0), $quantity, $snapshot);
            $user = array_key_exists('fixed_user_price', $snapshot)
                ? self::points((float)$snapshot['fixed_user_price'])
                : self::priceForQuantity((float)($snapshot['tenant_price'] ?? 0), $quantity, $snapshot);
            if ((string)$c['billing_status'] === 'pending_usage') {
                PointService::assertCanConsumeAmounts((int)$c['tenant_id'], (int)$c['user_id'], $tenant, $user);
                PointService::consumeBusinessAmountsInCurrentTransaction((int)$c['tenant_id'], (int)$c['user_id'], $tenant, $user, (string)$c['consume_no'], '算力市场视频实际用量结算', self::extra($task, $c, 'settled'));
            } else {
                PointService::settleReservedBusinessAmountsInCurrentTransaction((int)$c['tenant_id'], (int)$c['user_id'], (float)$c['reserved_tenant_cost'], (float)$c['reserved_user_price'], $tenant, $user, (string)$c['consume_no'], '算力市场视频结算', self::extra($task, $c, 'settled'));
            }
            $now = time();
            $usage['settled_quantity'] = $quantity;
            $usage['settlement_basis'] = $quantity !== $submittedQuantity ? 'actual_usage' : 'submit_snapshot';
            $c->save(self::clearRefreshDiagnostics(['run_status' => 'success', 'billing_status' => 'settled', 'upstream_request_id' => $requestId ?: (string)$c['upstream_request_id'], 'upstream_task_id' => $taskId ?: (string)$c['upstream_task_id'], 'quantity' => $quantity, 'usage_snapshot' => $usage, 'response_summary' => ['video_count' => count($videos), 'videos' => $videos], 'actual_tenant_cost' => $tenant, 'actual_user_price' => $user, 'finish_time' => $now, 'update_time' => $now]));
            $task->save(['status' => 'success', 'progress' => 100, 'actual_tenant_cost' => $tenant, 'actual_user_price' => $user, 'finish_time' => $now, 'update_time' => $now]);
            self::event((int)$c['id'], 'settle', 'success', ['video_count' => count($videos), 'quantity' => $quantity]);
        });
    }

    /** Finish an accepted result from its owned managed file, without another provider query/upload. */
    private static function resumeMeasuredVideoResult(int $consumptionId, array $consumption): array
    {
        $assets = \app\common\service\ai\AiTaskResultAssetService::recordConsumptionAssets($consumptionId, true);
        foreach ($assets as $asset) {
            if (($asset['asset_type'] ?? '') !== 'video' || ($asset['transfer_status'] ?? '') !== 'stored') continue;
            \app\common\service\ai\AiTaskResultAssetService::measureStoredVideo((int)$asset['id'], $consumptionId,
                (int)$consumption['tenant_id'], (int)$consumption['user_id']);
        }
        $current = AiConsumptionLog::findOrEmpty($consumptionId);
        $summary = self::arrayValue($current['response_summary'] ?? []);
        $usage = self::arrayValue($current['usage_snapshot'] ?? []);
        $receipt = $summary + ['usage'=>self::arrayValue($usage['upstream_usage'] ?? [])];
        self::settle($consumptionId, (array)($summary['videos'] ?? []), (string)$current['upstream_request_id'], (string)$current['upstream_task_id'], $receipt);
        return self::response(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
    }

    private static function measuredOutputSeconds(array $snapshot, array $videos): float
    {
        if (empty($snapshot['requires_actual_duration']) || self::isTokenSnapshot($snapshot)) return 0.;
        $basis = $snapshot['billing_meter']['basis'] ?? '';
        if ($basis !== '' && !in_array($basis, ['output','output_plus_video','output_plus_max_video'], true)) return 0.;
        if ($basis === '' && !in_array(strtolower((string)($snapshot['usage_unit'] ?? '')), ['output_second','second','seconds','sec'], true)) return 0.;
        $seconds = 0.; $seen = [];
        foreach ($videos as $video) {
            $uri = (string)($video['video_uri'] ?? '');
            $duration = $video['duration'] ?? null;
            if ($uri === '' || empty($video['storage_scope']) || empty($video['storage_engine'])
                || !is_numeric($duration) || !is_finite((float)$duration) || (float)$duration <= 0) return 0.;
            if (!isset($seen[$uri])) $seconds += (float)$duration;
            $seen[$uri] = true;
        }
        return is_finite($seconds) ? $seconds : 0.;
    }

    private static function resolve(int $tenantId, array $selection, string $appCode = ''): array
    {
        // Only the advisory catalog owns a read scope. Quotes outside it must
        // continue to resolve live availability and prices on every call.
        return MarketCatalogReadScope::derive('video_market_resolution', [$tenantId, $selection, $appCode],
            static fn(): array => self::resolveUncached($tenantId, $selection, $appCode));
    }

    private static function resolveUncached(int $tenantId, array $selection, string $appCode = ''): array
    {
        $frozen=\app\common\service\open_platform\OpenVideoPricing::market($tenantId,$selection);
        if($frozen!==null){self::assertSkuMatchesSelection($frozen,$selection);return $frozen;}
        $skuId = self::intSelection($selection, ['market_sku_id', 'sku_id']);
        $requestedProductId = self::productId($selection);
        $resourceType = self::resourceType($selection);
        if ($skuId > 0) {
            $sku = MarketCatalogReadScope::remember('video_sku:' . $skuId, static fn(): array => PowerMarketSku::where(['id' => $skuId, 'status' => 1, 'sale_status' => 1])->find()?->toArray() ?? []);
            // If the caller explicitly selected a product (e.g. switched models in the
            // canvas UI), never let a stale SKU from another product hijack resolution.
            if ($requestedProductId > 0 && ($sku === [] || (int)$sku['product_id'] !== $requestedProductId)) {
                $selection = self::withoutSku($selection);
            } else {
                if ($sku === []) throw new Exception('所选视频规格已下架');
                $product = self::catalogProduct((int)$sku['product_id']);
                if ($product === [] || !self::productAllowed($product, $resourceType, $appCode)) throw new Exception('所选视频商品已下架');
                TenantModelPolicyService::assertAllowedForTenant($tenantId, $product);
                $market = self::marketRow($tenantId, $product, $sku);
                try {
                    self::assertSkuMatchesSelection($market, $selection);
                } catch (Exception $e) {
                    // The UI can keep a stale SKU while resolution, duration, or
                    // reference input mode changes. Resolve inside the same product
                    // so price and provider payload follow the current selection.
                    if (!in_array($e->getMessage(), [
                        '所选市场 SKU 不支持当前分辨率',
                        '所选市场 SKU 不支持当前输入模式',
                        'selected market SKU does not support current aspect ratio',
                        'market sku does not support current input mode',
                        '所选市场 SKU 不支持当前时长',
                        '所选市场 SKU 不支持当前生成档位',
                    ], true)) {
                        throw $e;
                    }
                    $fallback = self::resolveProduct($tenantId, $product, self::withoutSku($selection));
                    self::assertSkuMatchesSelection($fallback, $selection);
                    return $fallback;
                }
                return $market;
            }
        }
        $productId = $requestedProductId; if ($productId <= 0) throw new Exception('请选择算力市场视频模型');
        $product = self::catalogProduct($productId);
        if ($product === [] || !self::productAllowed($product, $resourceType, $appCode)) throw new Exception('所选视频商品已下架');
        TenantModelPolicyService::assertAllowedForTenant($tenantId, $product);
        return self::resolveProduct($tenantId, $product, $selection);
    }

    /** Raw catalogue reads are memoized only inside an explicit display scope. */
    private static function catalogProduct(int $productId): array
    {
        return MarketCatalogReadScope::remember('video_product:' . $productId, static fn(): array => PowerMarketProduct::where(['id' => $productId, 'status' => 1])->find()?->toArray() ?? []);
    }

    private static function tenantSkuPrice(int $tenantId, int $skuId): array
    {
        return MarketCatalogReadScope::remember('video_tenant_price:' . $tenantId . ':' . $skuId, static fn(): array => TenantPowerMarketSkuPrice::where(['tenant_id' => $tenantId, 'sku_id' => $skuId])->find()?->toArray() ?? []);
    }

    private static function resolveProduct(int $tenantId, array $productData, array $selection): array
    {
        $selection=MarketOwnedPlatformContractRules::normalizeVideoBusinessSelection(self::metadata($productData),$selection);
        $productId = (int)$productData['id'];
        $matches = self::availableSkus($tenantId, $productId); $quality = self::value($selection, ['resolution', 'quality']); $duration = (int)self::value($selection, ['duration']); $ratio = self::value($selection, ['ratio', 'aspect_ratio', 'size']); $mode = self::inputMode($selection);
        $matches = array_values(array_filter($matches, static function (array $row) use ($quality, $duration, $ratio, $mode, $productData, $selection): bool {
            $locked = self::arrayValue($row['sku']['locked_params'] ?? []); $resolution = self::resolution($locked); $lockedDuration = self::duration($locked); $skuMode = self::skuInputMode($locked);
            if (!empty($selection['require_generated_audio']) && !MarketVideoAudioOutput::allowsSound($locked)) return false;
            if (!self::skuMatchesGenerationMode($productData, $locked, $selection)) return false;
            if ($quality !== '' && $resolution !== '' && strtolower($quality) !== strtolower($resolution)) return false;
            if ($duration > 0 && $lockedDuration > 0 && $lockedDuration !== $duration) return false;
            if (!self::skuSupportsRatio($locked, self::arrayValue($row['sku']['selectable_params'] ?? []), $ratio)) return false;
            if (!self::contractSkuMatches($productData, $locked, $selection, $skuMode, $mode)) return false;
            return true;
        }));
        if ($matches === []) {
            if (isset(self::generationModeModels($productData)[strtolower(self::value($selection, ['mode']))])) {
                throw new Exception('所选生成档位不支持当前生成方式、素材或规格，请调整参数');
            }
            throw new Exception('当前模型没有可用的市场计费 SKU');
        }
        $market = self::marketRow($tenantId, $productData, (array)$matches[0]['sku']);
        self::assertSkuMatchesSelection($market, $selection);
        return $market;
    }

    private static function productAllowed(array $product, string $wanted = '', string $appCode = ''): bool
    {
        $type = (string)$product['resource_type'];
        if ($wanted !== '' && $type !== $wanted) return false;
        if ($appCode === 'aigc_motion_sync') return MarketMotionSyncRuntimeService::supportsProduct($product);
        if ($appCode === MarketAnimateReplace::APP) return MarketAnimateReplace::supportsProduct($product);
        if ($type === PowerMarketService::TYPE_MODEL) return (string)$product['model_type'] === 'video';
        return $type === PowerMarketService::TYPE_APP_API && self::isSupportedAppProduct($product);
    }

    public static function isSupportedAppProduct(array $product): bool
    {
        if (!MarketGenerationAdapterRegistry::supportsVideoApplication((string)($product['upstream_app_code'] ?? ''))) return false;
        // The market catalogue is the source of truth for an app API's
        // business category. Video-capable adapters such as lip-sync or
        // action-transfer must not be promoted to video-generation options.
        if (!self::isVideoAppCategory($product)) {
            return false;
        }
        if (!self::isVideoGenerationApi($product)) {
            return false;
        }
        if (self::hasNonVideoAppIdentity($product)) {
            return false;
        }
        $metadata = self::metadata($product);
        $generationModes = self::generationModes($product, $metadata);
        $assetTypes = self::supportedAssetTypes($product, $metadata);
        $videoModes = ['text_to_video', 'image_to_video', 'video_edit', 'omni_reference', 'start_end', 'multi_frame'];
        $hasVideoCapability = $generationModes !== [] && array_intersect($generationModes, $videoModes) !== [];
        if (!$hasVideoCapability && !in_array('video', $assetTypes, true) && !self::hasVideoAppIdentity($product)) {
            return false;
        }
        $app = strtolower((string)($product['upstream_app_code'] ?? ''));
        // query is an internal task-lifecycle contract, not a separately sold
        // SKU. Its product only needs to remain published by the platform.
        $query = MarketCatalogReadScope::remember('video_query_product:' . $app, static fn(): array => PowerMarketProduct::where([
            'resource_type' => PowerMarketService::TYPE_APP_API,
            'upstream_app_code' => $app,
            'upstream_api_code' => 'query',
            'status' => 1,
        ])->find()?->toArray() ?? []);
        return $query !== [];
    }

    private static function isVideoAppCategory(array $product): bool
    {
        return (string)(PowerMarketService::appCategory($product)['category_code'] ?? '') === 'video';
    }

    /**
     * Only task-generation APIs are selectable. Query and asset-management
     * endpoints remain internal dependencies of a submitted task.
     */
    private static function isVideoGenerationApi(array $product): bool
    {
        $api = strtolower(trim((string)($product['upstream_api_code'] ?? '')));
        if ($api === '') {
            return false;
        }
        return !preg_match('/(?:^|[_-])(query|status|detail|list|template|asset|group|upload|download|delete|remove|update|lyrics|vox|midi|wav|mp4|timing|voice|clone|stt|tts)(?:$|[_-])/i', $api)
            && !in_array($api, ['query', 'getasset', 'createasset', 'creategroup', 'updateasset', 'deleteasset'], true);
    }

    /**
     * Happy Horse publishes both `create` and `submit` for the same task
     * family. The submit contract is the superset (it also accepts video
     * references), so expose one stable application option and keep create as
     * a synchronized compatibility product only.
     */
    private static function isShadowedAppApi(array $product, array $products): bool
    {
        if (strtolower((string)($product['upstream_app_code'] ?? '')) !== 'happy_horse'
            || strtolower((string)($product['upstream_api_code'] ?? '')) !== 'create') {
            return false;
        }
        foreach ($products as $candidate) {
            if (strtolower((string)($candidate['upstream_app_code'] ?? '')) === 'happy_horse'
                && strtolower((string)($candidate['upstream_api_code'] ?? '')) === 'submit'
                && (int)($candidate['status'] ?? 0) === 1) {
                return true;
            }
        }
        return false;
    }

    /**
     * Some legacy application catalogues do not publish generation modes, but
     * their app identity is unambiguous (for example `full_video` or
     * `action_transfer`). Keep those adapters usable without making every
     * metadata-less API text-to-video by default.
     */
    private static function hasVideoAppIdentity(array $product): bool
    {
        $identity = strtolower(implode(' ', [
            (string)($product['upstream_app_code'] ?? ''),
            (string)($product['name'] ?? ''),
            (string)($product['description'] ?? ''),
        ]));
        if ($identity === '') {
            return false;
        }
        if (self::hasNonVideoAppIdentity($product)) {
            return false;
        }
        $asciiIdentity = preg_replace('/[^\x00-\x7F]/', '', $identity) ?: $identity;
        if (preg_match('/(?:video|wan|seedance|grok|happy[_-]?horse|full[_-]?video|image[_-]?human|lipsync|action[_-]?transfer|person[_-]?replacement)/i', $asciiIdentity) === 1) {
            return true;
        }
        return preg_match('/(?:video|wan|seedance|grok|happy[_-]?horse|full[_-]?video|image[_-]?human|lipsync|action[_-]?transfer|person[_-]?replacement|dressing[_-]?diffusion|视频|数字人|口型|动作迁移|人物替换|换装|全驱动)/iu', $identity) === 1;
    }

    private static function hasNonVideoAppIdentity(array $product): bool
    {
        $identity = strtolower(implode(' ', [
            (string)($product['upstream_app_code'] ?? ''),
            (string)($product['name'] ?? ''),
            (string)($product['description'] ?? ''),
        ]));
        $asciiIdentity = preg_replace('/[^\x00-\x7F]/', '', $identity) ?: $identity;
        if ($asciiIdentity !== '' && preg_match('/(?:music|audio|voice|tts|stt|watermark|nano[_-]?banana|smart[_-]?clip|dressing[_-]?diffusion|flashvsr|lyrics|midi|wav|mp4|timing)/i', $asciiIdentity) === 1) {
            return true;
        }
        return false;
    }

    private static function marketRow(int $tenantId, array $product, array $sku): array
    {
        $tenant = self::tenantSkuPrice($tenantId, (int)$sku['id']);
        if ($tenant !== [] && (int)$tenant['sale_status'] !== 1) throw new Exception('租户未上架该视频规格');
        return ['product' => $product] + MarketCatalogSkuReader::requirePriced($tenantId, $sku, $tenant);
    }

    private static function availableSkus(int $tenantId, int $productId): array
    {
        return MarketCatalogReadScope::remember('video_available_skus:' . $tenantId . ':' . $productId, static fn(): array => self::readAvailableSkus($tenantId, $productId));
    }

    private static function readAvailableSkus(int $tenantId, int $productId): array
    {
        return MarketCatalogSkuReader::forProducts($tenantId, [$productId], ['sort' => 'desc', 'id' => 'asc'])[$productId]['available'] ?? [];
    }

    private static function quoteMarket(array $market, float $quantity): array
    {
        $quantity = max(1, $quantity); $sku = $market['sku']; $snapshot = self::snapshot($market, $quantity);
        $deferred = self::isTokenSnapshot($snapshot) && !MarketGenerationMeter::boundedToken((array)($snapshot['billing_meter'] ?? []));
        return [
            'billing_unit' => self::billingUnit((array)$market['product'], (array)$sku), 'billing_unit_size' => (float)($snapshot['usage_unit_size'] ?? 1),
            'quantity' => $deferred ? 0 : $quantity,
            'tenant_unit_points' => self::points((float)$sku['sale_points']), 'user_unit_points' => self::points((float)$market['tenant_price']),
            'tenant_cost_points' => $deferred ? 0 : self::priceForQuantity((float)$sku['sale_points'], $quantity, $snapshot),
            'user_charge_points' => $deferred ? 0 : self::priceForQuantity((float)$market['tenant_price'], $quantity, $snapshot),
            'settlement_mode' => self::isTokenSnapshot($snapshot) ? 'actual_usage' : 'reserved', 'price_source' => 'power_market_video',
            'market_product_id' => (int)$market['product']['id'], 'market_sku_id' => (int)$sku['id'], 'market_snapshot' => $snapshot,
        ] + MarketGenerationMeter::priceDisplayFields($snapshot);
    }

    private static function snapshot(array $market, float $quantity): array
    {
        $product = $market['product']; $sku = $market['sku']; $meta = self::metadata($product);
        $requiresConcreteRatio = self::requiresConcreteTextToVideoRatio($product, $meta);
        // Receipt routing is a local lifecycle contract; supplier wire protocols stay in market_metadata.
        $snapshot = MarketGenerationApplicationProtocol::bindNewSnapshot(['billing_meter' => $market['billing_meter'] ?? null, 'meter_context' => $market['meter_context'] ?? [], 'requires_actual_duration' => isset($market['billing_meter']) && in_array($market['billing_meter']['basis'], ['output','output_plus_video','output_plus_max_video'], true), 'product_id' => (int)$product['id'], 'sku_id' => (int)$sku['id'], 'sku_key' => (string)$sku['sku_key'], 'resource_type' => (string)$product['resource_type'], 'model_code' => (string)$product['upstream_model_code'], 'channel_code' => (string)$product['upstream_channel_code'], 'app_code' => (string)$product['upstream_app_code'], 'api_code' => (string)$product['upstream_api_code'], 'market_metadata' => $meta, 'params_schema' => self::arrayValue($meta['params_schema'] ?? []), 'locked_params' => self::arrayValue($sku['locked_params'] ?? []), 'requires_concrete_text_to_video_ratio' => $requiresConcreteRatio, 'default_text_to_video_ratio' => $requiresConcreteRatio ? self::defaultConcreteTextToVideoRatio([$market], $meta) : '', 'reference_audio_requires_visual' => self::referenceAudioRequiresVisual($product, $meta), 'frame_and_reference_mutually_exclusive' => self::frameAndReferenceMutuallyExclusive($product, $meta), 'usage_unit' => self::billingUnit($product, $sku), 'usage_unit_size' => self::billingUnitSize($product, $sku), 'upstream_price' => (float)$sku['upstream_price'], 'platform_price' => (float)$sku['sale_points'], 'tenant_price' => (float)$market['tenant_price'], 'quantity' => $quantity, 'protocol' => 'video_generate', 'model_type' => (string)($product['model_type'] ?? '')]);
        if (array_key_exists('full_video_native_projection',$market)) $snapshot['full_video_native_projection']=$market['full_video_native_projection'];
        return $snapshot;
    }

    private static function submitRequest(array $snapshot, array $request, string $idempotency, int $consumptionId): array
    {
        $prepared = self::prepareRequest($snapshot, $request, $idempotency);
        if (MarketGenerationAdapterRegistry::requiresAssetPreparation($snapshot)) {
            $request = $prepared->requestInput;
            self::seedanceAssets($request, $consumptionId);
            // Uploads preserve the original reservation's material metering.
            // Their asset IDs replace URLs only in the supplier request.
            $prepared = $prepared->withApplicationInput(MarketGenerationRequest::normalizeLegacyPayload($snapshot,
                self::appPayload($snapshot, $request, $idempotency), $request));
        }
        $plan = MarketGenerationAdapterRegistry::transport($snapshot, 'submit');
        $payload = $prepared->nativeInput;
        if (MarketGenerationAdapterRegistry::resourceType($snapshot) === PowerMarketService::TYPE_MODEL) {
            $payload = MarketModelTaskRequest::payload($payload);
        }
        return self::request($plan['method'], self::origin() . $plan['path'], $payload, false, $consumptionId);
    }

    /** No supplier uploads or task/point writes: safe before quote/reservation. */
    public static function prepareRequest(array $snapshot, array $request, string $idempotency = ''): PreparedMarketGeneration
    {
        $ownedFlatPrompt=($snapshot['resource_type']??'model')==='model'
            &&in_array(MarketOwnedPlatformFlatSourceRules::family((string)($snapshot['model_code']??''),(string)($snapshot['channel_code']??'')),['veo','grok'],true)
            &&MarketOwnedPlatformFlatSourceRules::applies($snapshot);
        $ownedQ4=($snapshot['resource_type']??'model')==='model'&&MarketOwnedPlatformContractRules::applies($snapshot,'q4_video_v1');
        $ownedWan=($snapshot['resource_type']??'model')==='model'&&MarketOwnedPlatformContractRules::applies($snapshot,'wan_video_media_v1');
        $hadBusinessPrompt=array_key_exists('prompt',$request);
        if(($ownedFlatPrompt||$ownedQ4||$ownedWan)&&$hadBusinessPrompt&&!is_string($request['prompt']))
            throw new \InvalidArgumentException('业务视频提示词必须为字符串');
        // A native prompt is already complete. The legacy business helper
        // supplies an empty top-level prompt when absent, masking that input.
        if((!$ownedFlatPrompt&&!$ownedQ4)||$hadBusinessPrompt)$request = self::requestWithReferenceAliases($request);
        if($ownedWan&&$hadBusinessPrompt&&is_array($request['provider_params']['input']??null)
            &&array_key_exists('prompt',$request['provider_params']['input'])){
            $nativePrompt=$request['provider_params']['input']['prompt'];
            if(!is_string($nativePrompt)||self::wanThreeReferencePrompt($request['prompt'])!==$nativePrompt)
                throw new \InvalidArgumentException('Wan 原生提示词与业务提示词冲突');
        }
        $request = MarketOwnedPlatformContractRules::normalizeH3Request($snapshot,$request);
        $request = MarketOwnedPlatformContractRules::normalizeVideoBusinessSelection(MarketGenerationRequest::metadata($snapshot),
            $request,self::arrayValue($snapshot['locked_params']??[]));
        $meter = $snapshot['billing_meter'] ?? null;
        if (MarketGenerationAdapterRegistry::resourceType($snapshot) === PowerMarketService::TYPE_MODEL) {
            MarketGenerationAdapterRegistry::modelProtocol('video', $snapshot);
            $payload = self::modelPayload($snapshot, $request, $idempotency);
            if (MarketGenerationMaterials::modes(MarketGenerationRequest::metadata($snapshot)) === []) $payload = MarketGenerationRequest::normalizeLegacyPayload($snapshot, $payload, $request);
            $publicModel = $snapshot['market_metadata']['upstream_metadata']['model_code'] ?? $snapshot['model_code'] ?? '';
            if (($snapshot['channel_code'] ?? '') === 'official' && $publicModel === 'grok-imagine-video'
                && ($payload['mode'] ?? '') === 'spicy' && !empty($payload['image_urls'])) {
                throw new \InvalidArgumentException('Grok 使用外部参考图时不支持 spicy 模式');
            }
            MarketGenerationReviewedContract::validatePayload($snapshot,$request,$payload);
            $prepared = PreparedMarketGeneration::model($payload, $meter, $request);
        } else {
            // Validate registration before allowing a legacy default adapter to
            // interpret an unknown app as a Wan request.
            MarketGenerationApplicationProtocol::assertSnapshotContract($snapshot);
            MarketGenerationAdapterRegistry::transport($snapshot, 'submit');
            $metadata = MarketGenerationRequest::metadata($snapshot);
            if (!empty($metadata['params_schema']) || !empty($metadata['content_schema'])
                || !empty($metadata['generation_modes']) || !empty($metadata['supported_asset_types'])) {
                // Re-check the frozen declaration for admission and retries;
                // never fetch today's catalogue to reinterpret an old snapshot.
                self::assertAssets(['product' => ['resource_type' => PowerMarketService::TYPE_APP_API,
                    'upstream_app_code' => $snapshot['app_code'] ?? '', 'upstream_api_code' => $snapshot['api_code'] ?? '',
                    'upstream_model_code' => $snapshot['model_code'] ?? '', 'upstream_channel_code' => $snapshot['channel_code'] ?? ''],
                    'sku' => ['locked_params' => $snapshot['locked_params'] ?? []]], $request, $metadata);
            }
            $payload = MarketGenerationRequest::normalizeLegacyPayload($snapshot, self::appPayload($snapshot, $request, $idempotency), $request);
            MarketGenerationApplicationProtocol::assertPreparedVideo($snapshot, $payload);
            $prepared = PreparedMarketGeneration::application($payload, $meter, $request);
        }
        if (!empty($request['require_generated_audio'])) {
            MarketVideoAudioOutput::assertEnabled($prepared->nativeInput);
        }
        MarketGenerationMaterials::assertPreserved($request, $prepared->nativeInput, static fn($asset)=>
            str_starts_with((string)$asset['url'], 'asset://') ? $asset['url'] : AigcVideoReferenceAssetService::publicUrl($asset));
        return $prepared;
    }

    private static function prepareQuantity(array &$market, array $request, int $tenantId, int $userId): float
    {
        return MarketGenerationMedia::withOwner($tenantId, $userId, static function () use (&$market, $request, $tenantId, $userId): float {
            $prepared = self::prepareMarketRequest($market, $request, $tenantId, $userId);
            return self::quantity($market, $request, $prepared);
        });
    }

    private static function prepareMarketRequest(array &$market, array $request, int $tenantId, int $userId): PreparedMarketGeneration
    {
        $meter = self::isTokenSku($market['sku']) ? MarketGenerationMeter::tokenContract($market['sku']) : MarketGenerationMeter::contract($market['sku']);
        if (in_array($meter['basis'], ['image','megapixel'], true)) throw new Exception('该视频模型计费数量规则尚未适配');
        if (MarketGenerationMeter::isExplicit($meter)) $market['billing_meter'] = $meter;
        $prepared = self::prepareRequest(self::snapshot($market, 1), $request);
        $metadata = self::metadata($market['product']);
        $limits = self::referenceVideoDurationLimits($market['product'], $metadata);
        if ($limits) {
            MarketReferenceVideoDuration::validate($prepared->nativeInput, $limits,
                MarketGenerationMaterials::nativeMediaKinds($metadata, $prepared->requestInput),
                MarketReferenceVideoDuration::probeForOwner($tenantId, $userId),
                MarketReferenceVideoDuration::visualProbeForOwner($tenantId, $userId));
        }
        if (MarketGenerationMeter::isExplicit($meter)) $market['meter_context'] = $prepared->meterContext;
        return $prepared;
    }

    private static function requestWithReferenceAliases(array $request): array
    {
        // Providers address references by their typed ordinal, while the UI
        // keeps the user's readable @asset-name prompt intact for auditing.
        $request['prompt'] = AigcVideoReferenceAssetService::promptWithReferenceAliases(
            (string)($request['prompt'] ?? ''),
            $request
        );
        return $request;
    }

    private static function queryRequest(array $snapshot, string $taskId): array
    {
        $plan = MarketGenerationAdapterRegistry::transport($snapshot, 'query', $taskId);
        return self::request($plan['method'], self::origin() . $plan['path'], $plan['payload'], true);
    }

    /** Only user-facing generation options declared by this model may cross the boundary. */
    private static function declaredVideoOptions(array $schema, array $request): array
    {
        $result = [];
        foreach ([...MarketVideoAudioOutput::SWITCHES, 'seed', 'watermark', 'aigc_watermark', 'camera_fixed', 'prompt_extend', 'negative_prompt', 'draft', 'service_tier', 'audio_setting', 'frames', 'fps', 'motion_bucket_id', 'cfg_scale', 'enhance_prompt'] as $key) {
            $definition = self::schemaParameterDefinition($schema, $key);
            if ($definition === [] || !array_key_exists($key, $request) || $request[$key] === null) continue;
            $value = $request[$key];
            $type = strtolower((string)($definition['type'] ?? ''));
            if ($type === 'boolean') {
                $value = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
                if ($value === null) throw new Exception('视频参数格式不正确: ' . $key);
            } elseif (in_array($type, ['integer', 'number'], true)) {
                if (!is_numeric($value) || ($type === 'integer' && (float)$value != (int)$value)) throw new Exception('视频参数格式不正确: ' . $key);
                $value = $type === 'integer' ? (int)$value : (float)$value;
                $min = $definition['minimum'] ?? $definition['min'] ?? null;
                $max = $definition['maximum'] ?? $definition['max'] ?? null;
                if (($min !== null && $value < $min) || ($max !== null && $value > $max)) throw new Exception('视频参数超出范围: ' . $key);
            } elseif (!is_scalar($value)) {
                continue;
            }
            $options = self::schemaOptionValues($schema, $key);
            if ($options !== [] && !in_array(is_bool($value) ? ($value ? 'true' : 'false') : (string)$value, array_map('strval', $options), true)) throw new Exception('视频参数选项不支持: ' . $key);
            $result[$key] = $value;
        }
        foreach (MarketGenerationParameters::definitions(['params_schema'=>$schema], 'video') as $field) {
            $key=$field['key'];
            if (isset($result[$key])) continue;
            if (!array_key_exists($key,(array)($request['provider_params'] ?? [])) && !array_key_exists($key,$request)) continue;
            $raw=$request['provider_params'][$key] ?? $request[$key];
            $definition=MarketGenerationSchema::properties($schema)[$key] ?? [];
            $value=MarketGenerationSchema::normalize([$key=>$definition],[$key=>$raw],'',false);
            MarketGenerationSchema::validate([$key=>$definition],$value);
            if (array_key_exists($key,$value)) $result[$key]=$value[$key];
        }
        return $result;
    }

    private static function modelPayload(array $snapshot, array $request, string $idempotency): array
    {
        if (!empty($request['require_generated_audio'])) {
            $request = MarketVideoAudioOutput::enable($snapshot, $request);
        }
        if(MarketOwnedPlatformContractRules::applies($snapshot,'q4_video_v1')){
            $body=MarketOwnedPlatformContractRules::q4Payload($snapshot,$request);
            return array_merge(self::marketContext($snapshot,'power_market_video'),$body,
                ['model'=>(string)$snapshot['model_code'],'channel'=>(string)$snapshot['channel_code'],'idempotency_key'=>$idempotency]);
        }
        if (MarketGenerationMaterials::modes(MarketGenerationRequest::metadata($snapshot)) !== []
            && (MarketGenerationAdapterRegistry::modelProtocol('video',$snapshot)==='native_v1'||MarketOwnedPlatformFlatSourceRules::applies($snapshot))) {
            $request['reference_assets'] = array_map(static function ($asset) { $asset['url'] = AigcVideoReferenceAssetService::publicUrl($asset); return $asset; }, AigcVideoReferenceAssetService::normalizeForMarket($request));
            unset($request['reference_images']);
            $body=MarketOwnedPlatformFlatSourceRules::applies($snapshot)?MarketOwnedPlatformFlatSourceRules::payload($snapshot,$request)
                :MarketGenerationRequest::payload($snapshot, $request);
            return array_merge(self::marketContext($snapshot, 'power_market_video'), $body, ['model'=>(string)$snapshot['model_code'], 'channel'=>(string)$snapshot['channel_code'], 'idempotency_key'=>$idempotency]);
        }
        $locked = self::arrayValue($snapshot['locked_params'] ?? []);
        $assets = self::assets($request);
        $schema = self::arrayValue($snapshot['params_schema'] ?? []);
        if (MarketGenerationAdapterRegistry::modelProtocol('video', $snapshot) === 'q4_video_v1') {
            return Q4VideoContract::payload($snapshot, array_replace($request, array_intersect_key($locked, array_flip(Q4VideoContract::OPTIONS))), $assets, self::resolution($locked) ?: self::value($request, ['quality','resolution']), self::duration($locked) ?: (int)($request['duration'] ?? 5), $idempotency, self::marketContext($snapshot, 'power_market_video'));
        }
        $locked = array_merge(self::declaredVideoOptions($schema, $request), $locked);
        $requestedDuration = (int)($request['duration'] ?? $request['seconds'] ?? $request['video_duration'] ?? 0);
        $schemaDuration = (int)self::schemaDefaultValue($schema, 'duration', 0);
        $duration = self::duration($locked) ?: ($requestedDuration > 0 ? $requestedDuration : $schemaDuration);
        if(self::duration($locked)<=0&&$requestedDuration<=0&&self::canEncodeDuration($snapshot,$request,$requestedDuration))$duration=$requestedDuration;
        $quality = self::resolution($locked)
            ?: self::value($request, ['quality', 'resolution'])
            ?: (string)self::schemaDefaultValue($schema, 'quality', self::schemaDefaultValue($schema, 'resolution', ''));
        $prompt = trim((string)($request['prompt'] ?? ''));
        $ratio = self::payloadRatio($snapshot, $request, $assets);
        if ($ratio === '') {
            $ratio = (string)self::schemaDefaultValue($schema, 'aspect_ratio', self::schemaDefaultValue($schema, 'ratio', ''));
        }
        if (self::isH3Snapshot($snapshot)) {
            return self::h3Payload($snapshot, $request, $locked, $prompt, $ratio, $quality, $duration, $idempotency);
        }
        if (self::usesStructuredModelTaskPayload($snapshot)) {
            return self::structuredModelPayload($snapshot, $request, $locked, $prompt, $ratio, $quality, $duration, $idempotency);
        }
        $promptKey = self::schemaParameterName($snapshot, ['content', 'prompt'], 'prompt');
        $ratioKey = self::schemaParameterName($snapshot, ['ratio', 'aspect_ratio', 'size'], 'aspect_ratio');
        $hasSchema = $schema !== [];
        // The model API accepts one contract-defined field for each value. Do
        // not retain aliases from a SKU when the upstream schema uses another
        // name; strict providers reject unknown or duplicate input fields.
        foreach (['prompt', 'content', 'aspect_ratio', 'ratio', 'size', 'quality', 'resolution', 'duration', 'n', 'negative_prompt', 'image_urls', 'video_urls', 'audio_urls', 'generation_type'] as $key) {
            unset($locked[$key]);
        }
        $payload = array_merge($locked, self::marketContext($snapshot, 'power_market_video'), [
            'model' => (string)$snapshot['model_code'],
            'channel' => (string)$snapshot['channel_code'],
            'idempotency_key' => $idempotency,
        ]);
        if (!$hasSchema || self::schemaDeclaresParameter($schema, 'n')) {
            $payload['n'] = max(1, (int)($request['quantity'] ?? 1));
        }
        $resolutionKey = self::schemaParameterName($snapshot, ['quality', 'resolution'], $hasSchema ? '' : 'quality');
        if ($resolutionKey !== '' && $quality !== '') {
            $payload[$resolutionKey] = $quality;
        }
        if (!$hasSchema || self::schemaDeclaresParameter($schema, 'duration')) {
            $payload['duration'] = self::canEncodeDuration($snapshot,$request,$duration) ? $duration : null;
        }
        if (!$hasSchema || self::schemaDeclaresParameter($schema, 'negative_prompt')) {
            $payload['negative_prompt'] = trim((string)($request['negative_prompt'] ?? ''));
        }
        if (!$hasSchema || self::schemaDeclaresParameter($schema, 'image_urls')) {
            $payload['image_urls'] = $assets['image'];
        }
        if (!$hasSchema || self::schemaDeclaresParameter($schema, 'video_urls')) {
            $payload['video_urls'] = $assets['video'];
        }
        if (!$hasSchema || self::schemaDeclaresParameter($schema, 'audio_urls')) {
            $payload['audio_urls'] = $assets['audio'];
        }
        if (self::schemaDeclaresParameter($schema, 'generation_type')) {
            $generationType = self::isVeoThreeSnapshot($snapshot)
                ? (self::generationTypeForSchema($snapshot, $request, $assets)
                    ?: self::value($request, ['generation_type', 'generationType']))
                : (self::value($request, ['generation_type', 'generationType'])
                    ?: self::generationTypeForSchema($snapshot, $request, $assets));
            if ($generationType !== '') {
                $payload['generation_type'] = $generationType;
            }
        }
        $payload[$promptKey] = self::schemaParameterUsesArray($snapshot, $promptKey)
            ? self::schemaTextContent($snapshot, $promptKey, $prompt)
            : $prompt;
        $payload[$ratioKey] = $ratio;
        return array_filter($payload, static fn($value) => $value !== '' && $value !== null && $value !== []);
    }

    /**
     * A consuming app may define its tenant-facing sale price, but it can
     * never lower the platform cost sourced from the market SKU.
     */
    private static function applyBillingOverride(array $quote, array $billingOverride): array
    {
        if ($billingOverride === []) {
            return $quote;
        }
        if (array_key_exists('tenant_cost_points', $billingOverride)
            && abs((float)$billingOverride['tenant_cost_points'] - (float)$quote['tenant_cost_points']) > 0.000001) {
            throw new Exception('应用不能覆盖算力市场平台成本');
        }
        if (array_key_exists('user_charge_points', $billingOverride)) {
            $quote['user_charge_points'] = self::points((float)$billingOverride['user_charge_points']);
        }
        return $quote;
    }

    private static function applyBillingOverrideToSnapshot(array $snapshot, array $quote, array $billingOverride): array
    {
        if (!array_key_exists('user_charge_points', $billingOverride)) {
            return $snapshot;
        }
        $snapshot['fixed_user_price'] = self::points((float)$quote['user_charge_points']);
        $snapshot['app_sale_price_override'] = true;
        return $snapshot;
    }

    /** Terminal success must not retain a transient polling diagnostic. */
    private static function clearRefreshDiagnostics(array $state): array
    {
        $state['error_code'] = '';
        $state['error_message'] = '';
        $state['refresh_requested_at'] = 0;
        return $state;
    }

    private static function clearTerminalRefreshDiagnostics(int $consumptionId): void
    {
        AiConsumptionLog::where([
            'id' => $consumptionId,
            'run_status' => 'success',
            'billing_status' => 'settled',
        ])->where('error_code', '<>', '')->update([
            'error_code' => '',
            'error_message' => '',
            'refresh_requested_at' => 0,
            'update_time' => time(),
        ]);
    }

    private static function isH3Snapshot(array $snapshot): bool
    {
        return MarketGenerationAdapterRegistry::modelProtocol('video', $snapshot) === 'h3_content_v1';
    }

    private static function usesStructuredModelTaskPayload(array $snapshot): bool
    {
        return in_array(MarketGenerationAdapterRegistry::modelProtocol('video', $snapshot), ['wan_video_media_v1','video_input_parameters_v1'], true);
    }

    private static function canEncodeDuration(array $snapshot,array $request,int $duration): bool
    {
        if(MarketOwnedPlatformContractRules::applies($snapshot,'wan_video_media_v1'))return $duration===-1||$duration>0;
        if($duration>0)return true;$metadata=MarketGenerationRequest::metadata($snapshot);
        if(MarketGenerationReviewedContract::selected($metadata)===null)return false;
        $mode=MarketGenerationMaterials::select($metadata,$request);
        return in_array($duration,MarketGenerationNativeContract::durationChoices($metadata,(string)($mode['native_mode']??'')),true);
    }

    private static function assertWholeDuration(array $request): void
    {
        foreach(['duration','seconds','video_duration']as$key)if(array_key_exists($key,$request)){
            $value=$request[$key];
            if(!is_numeric($value)||!is_finite((float)$value)||(float)$value!==(float)(int)$value)throw new Exception('视频时长必须为整数');
            return;
        }
    }

    private static function structuredModelPayload(array $snapshot, array $request, array $locked, string $prompt, string $ratio, string $resolution, int $duration, string $idempotency): array
    {
        $ownedWan=MarketOwnedPlatformContractRules::applies($snapshot,'wan_video_media_v1');
        if($ownedWan)MarketOwnedPlatformContractRules::assertEnvelope($snapshot,$request);
        $providerParams = self::arrayValue($request['provider_params'] ?? []);
        $input = array_replace_recursive(
            self::arrayValue($locked['input'] ?? []),
            self::arrayValue($providerParams['input'] ?? [])
        );
        $parameters = array_replace_recursive(
            self::arrayValue($locked['parameters'] ?? []),
            self::arrayValue($providerParams['parameters'] ?? [])
        );
        unset($locked['input'], $locked['parameters'], $providerParams['input'], $providerParams['parameters']);
        $locked = self::providerParamsForStructuredModelPayload($locked);
        $providerParams = self::providerParamsForStructuredModelPayload($providerParams);
        $parameters = array_merge($providerParams, $locked, $parameters);

        if ($prompt !== '') {
            $input['prompt'] = MarketGenerationAdapterRegistry::modelProtocol('video', $snapshot) === 'wan_video_media_v1'
                ? self::wanThreeReferencePrompt($prompt) : $prompt;
        }
        $media = self::structuredModelMedia($request,$snapshot);
        if ($media !== []) {
            $input['media'] = $media;
        }
        if ($input === []) {
            throw new Exception('video generation requires a text prompt or reference media.');
        }
        if($ownedWan){
            foreach(['resolution'=>$resolution,'ratio'=>$ratio]as$key=>$value)
                if($value!==''&&array_key_exists($key,$parameters)&&(!is_string($parameters[$key])||strcasecmp($parameters[$key],$value)!==0))
                    throw new Exception('原生视频参数与业务或冻结 SKU 不一致');
        }
        if ($resolution !== '') {
            $parameters['resolution'] = strtoupper($resolution);
        }
        if ($ratio !== '') {
            $parameters['ratio'] = $ratio;
        }
        $explicitDuration=self::duration(self::arrayValue($snapshot['locked_params']??[]))>0
            ||array_intersect_key($request,array_flip(['duration','seconds','video_duration']))!==[];
        if ((!$ownedWan||$explicitDuration)&&self::canEncodeDuration($snapshot,$request,$duration)) {
            if($ownedWan&&array_key_exists('duration',$parameters)&&(!is_scalar($parameters['duration'])||(string)$parameters['duration']!==(string)$duration))
                throw new Exception('原生视频时长与业务或冻结 SKU 不一致');
            $parameters['duration'] = $duration;
        }
        foreach (['audio', 'seed', 'watermark'] as $key) {
            if (array_key_exists($key, $request)) {
                $parameters[$key] = $request[$key];
            }
        }
        if (!isset($request['audio']) && isset($request['generate_audio']) && $request['generate_audio'] !== ''
            && (MarketGenerationAdapterRegistry::modelProtocol('video', $snapshot) === 'wan_video_media_v1'
                || self::schemaDeclaresParameter(self::arrayValue($snapshot['params_schema'] ?? []), 'audio'))) {
            $audio = filter_var($request['generate_audio'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($audio === null || !is_scalar($request['generate_audio'])) throw new Exception('生成音频参数格式不正确');
            $parameters['audio'] = $audio;
        }

        $payload = array_merge(self::marketContext($snapshot, 'power_market_video'), [
            'model' => (string)$snapshot['model_code'],
            'channel' => (string)$snapshot['channel_code'],
            'input' => $input,
            'parameters' => $parameters,
            'idempotency_key' => $idempotency,
        ]);
        $callback = trim((string)($request['callback_url'] ?? $request['callbackUrl'] ?? ''));
        if ($callback !== '') {
            $payload['callback_url'] = $callback;
        }
        return self::filterEmptyPayload($payload);
    }

    /** Wan's documented media references are 图1 / 视频1 / 音频1, not the canvas chip labels. */
    private static function wanThreeReferencePrompt(string $prompt): string
    {
        return (string)preg_replace_callback(
            '/@(图片|视频|音频)([1-9]\d*)/u',
            static fn(array $match): string => ($match[1] === '图片' ? '图' : $match[1]) . $match[2],
            $prompt
        );
    }

    private static function providerParamsForStructuredModelPayload(array $params): array
    {
        foreach (['prompt', 'content', 'aspect_ratio', 'ratio', 'size', 'quality', 'image_urls', 'video_urls', 'audio_urls', 'n', 'negative_prompt'] as $key) {
            unset($params[$key]);
        }
        foreach (array_keys($params) as $key) {
            if (is_string($key) && str_starts_with($key, '_')) {
                unset($params[$key]);
            }
        }
        return $params;
    }

    private static function generationTypeForSchema(array $snapshot, array $request, array $assets): string
    {
        $schema = self::arrayValue($snapshot['params_schema'] ?? []);
        $allowed = array_map('strtoupper', self::schemaOptionValues($schema, 'generation_type'));
        $default = trim((string)self::schemaDefaultValue($schema, 'generation_type', ''));
        $method = strtolower(trim((string)($request['generation_method'] ?? $request['generationMethod'] ?? '')));
        $roles = array_column(AigcVideoReferenceAssetService::normalizeForMarket($request), 'role');
        if (in_array($method, ['image_to_video', 'start_end'], true)
            || in_array('first_frame_image', $roles, true)
            || in_array('last_frame_image', $roles, true)) {
            return in_array('FIRST&LAST', $allowed, true) ? 'FIRST&LAST' : ($default !== '' ? $default : '');
        }
        if ($assets['image'] !== []) {
            return in_array('REFERENCE', $allowed, true) ? 'REFERENCE' : ($default !== '' ? $default : '');
        }
        return in_array('TEXT', $allowed, true) ? 'TEXT' : $default;
    }

    private static function isVeoThreeSnapshot(array $snapshot): bool
    {
        return MarketGenerationAdapterRegistry::modelProtocol('video', $snapshot) === 'veo_video_v1';
    }

    private static function structuredModelMedia(array $request,array $snapshot=[]): array
    {
        $metadata=MarketGenerationRequest::metadata($snapshot);$documents=[];
        if(MarketGenerationReviewedContract::selected($metadata)!==null){
            $mode=MarketGenerationMaterials::select($metadata,$request);
            $documents=array_values(array_intersect(array_column($mode['fields']??[],'kind'),['file','link']));
        }
        return MarketGenerationMaterialEncoding::wanMedia($request,$documents,
            MarketOwnedPlatformContractRules::applies($snapshot,'wan_video_media_v1')?null:15);
    }

    private static function filterEmptyPayload(array $payload): array
    {
        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $value = self::filterEmptyPayload($value);
            }
            if ($value === '' || $value === [] || $value === null) {
                unset($payload[$key]);
                continue;
            }
            $payload[$key] = $value;
        }
        return $payload;
    }

    private static function h3Payload(array $snapshot, array $request, array $locked, string $prompt, string $ratio, string $resolution, int $duration, string $idempotency): array
    {
        $owned=MarketOwnedPlatformContractRules::applies($snapshot,'h3_content_v1');
        $provider=(array)($request['provider_params']??[]);$nativeContent=$owned&&array_key_exists('content',$provider);
        if($owned)MarketOwnedPlatformContractRules::assertEnvelope($snapshot,$request);
        if($nativeContent){
            if(!is_array($provider['content'])||!array_is_list($provider['content']))throw new Exception('原生 content 必须为数组');
            if(MarketGenerationMaterials::assets($request)!==[])throw new Exception('请勿同时使用业务素材和原生参数提供同一请求的素材');
            $texts=[];foreach($provider['content']as$item)if(is_array($item)&&($item['type']??'')==='text'&&is_string($item['text']??null))$texts[]=trim($item['text']);
            if($prompt!==''&&!in_array($prompt,$texts,true))throw new Exception('请勿同时提供不同的文本来源');
        }
        if ($prompt === '' && !$nativeContent) {
            throw new Exception('H3 video generation requires a text prompt.');
        }
        // H3 uses the documented public model-task contract.  The market SKU
        // context and local idempotency key are for our own accounting only;
        // forwarding them makes a strict provider reject an otherwise valid
        // multi-modal content request as containing unknown top-level fields.
        $payload = [
            'model' => (string)$snapshot['model_code'],
            'ratio' => $ratio,
            'resolution' => $resolution,
            // H3's duration catalogue is represented as a string enum by the
            // active gateway. Keep local SKU and billing calculations numeric,
            // while serializing only its outbound duration value as a string.
            'duration' => self::canEncodeDuration($snapshot,$request,$duration) ? (string)$duration : null,
            'content' => $nativeContent?$provider['content']:self::h3Content($request, $prompt),
        ];
        if($owned){
            $payload['channel']=(string)$snapshot['channel_code'];
            foreach(['duration','resolution','ratio']as$key)if(array_key_exists($key,$provider)){
                $value=$provider[$key];
                if(!is_string($value)&&!is_int($value))throw new Exception('原生视频参数类型不正确');
                $lockedValue=$key==='duration'?self::duration($locked):($key==='resolution'?self::resolution($locked):($locked['ratio']??$locked['aspect_ratio']??''));
                $lockedSame=$key==='resolution'?strcasecmp((string)$value,(string)$lockedValue)===0:(string)$value===(string)$lockedValue;
                if($lockedValue!==''&&$lockedValue!==0&&!$lockedSame)throw new Exception('原生参数与冻结 SKU 不一致');
                $aliases=$key==='duration'?['duration','seconds','video_duration']:($key==='resolution'?['quality','resolution']:['ratio','aspect_ratio']);
                foreach($aliases as$alias)if(array_key_exists($alias,$request)){
                    if(!is_string($request[$alias])&&!is_int($request[$alias]))throw new Exception('业务视频参数类型不正确');
                    $same=$key==='resolution'?strcasecmp((string)$request[$alias],(string)$value)===0:(string)$request[$alias]===(string)$value;
                    if((string)$request[$alias]!==''&&!$same)throw new Exception('请勿同时提供不同的业务与原生参数');
                }
                $payload[$key]=$key==='duration'&&is_scalar($value)?(string)$value:$value;
            }
        }
        $payload = array_merge(self::declaredVideoOptions(self::arrayValue($snapshot['params_schema'] ?? []), $request), $payload);
        $callbackUrl = trim((string)($request['callback_url'] ?? $request['callbackUrl'] ?? ($owned?($provider['callback_url']??''):'')));
        if ($callbackUrl !== '') {
            $payload['callback_url'] = $callbackUrl;
        }
        return array_filter($payload, static fn($value) => $value !== '' && $value !== null && $value !== []);
    }

    private static function h3Content(array $request, string $prompt): array
    {
        return MarketGenerationMaterialEncoding::content($request, $prompt);
    }

    private static function schemaParameterName(array $snapshot, array $candidates, string $fallback): string
    {
        $schema = self::arrayValue($snapshot['params_schema'] ?? []);
        foreach ($candidates as $candidate) {
            if (self::schemaDeclaresParameter($schema, $candidate)) {
                return $candidate;
            }
        }
        return $fallback;
    }

    private static function schemaDeclaresParameter(array $schema, string $parameter, int $depth = 0): bool
    {
        if ($depth > 6) {
            return false;
        }
        foreach ($schema as $key => $definition) {
            if (is_string($key) && strcasecmp($key, $parameter) === 0) {
                return true;
            }
            if (!is_array($definition)) {
                continue;
            }
            foreach (['name', 'key', 'field'] as $nameKey) {
                if (isset($definition[$nameKey]) && is_string($definition[$nameKey]) && strcasecmp($definition[$nameKey], $parameter) === 0) {
                    return true;
                }
            }
            if (self::schemaDeclaresParameter($definition, $parameter, $depth + 1)) {
                return true;
            }
        }
        return false;
    }

    private static function schemaParameterUsesArray(array $snapshot, string $parameter): bool
    {
        $definition = self::schemaParameterDefinition(self::arrayValue($snapshot['params_schema'] ?? []), $parameter);
        $type = strtolower(trim((string)($definition['type'] ?? $definition['data_type'] ?? $definition['value_type'] ?? '')));
        return in_array($type, ['array', 'list'], true);
    }

    private static function schemaTextContent(array $snapshot, string $parameter, string $prompt): array
    {
        $definition = self::schemaParameterDefinition(self::arrayValue($snapshot['params_schema'] ?? []), $parameter);
        $items = self::arrayValue($definition['items'] ?? $definition['item'] ?? []);
        $itemType = strtolower(trim((string)($items['type'] ?? $items['data_type'] ?? '')));
        if ($itemType === 'string') {
            return [$prompt];
        }
        return [['type' => 'text', 'text' => $prompt]];
    }

    private static function schemaParameterDefinition(array $schema, string $parameter, int $depth = 0): array
    {
        if ($depth > 6) {
            return [];
        }
        foreach ($schema as $key => $definition) {
            if (is_string($key) && strcasecmp($key, $parameter) === 0) {
                return is_array($definition) ? $definition : ['type' => (string)$definition];
            }
            if (!is_array($definition)) {
                continue;
            }
            foreach (['name', 'key', 'field'] as $nameKey) {
                if (isset($definition[$nameKey]) && is_string($definition[$nameKey]) && strcasecmp($definition[$nameKey], $parameter) === 0) {
                    return $definition;
                }
            }
            $nested = self::schemaParameterDefinition($definition, $parameter, $depth + 1);
            if ($nested !== []) {
                return $nested;
            }
        }
        return [];
    }

    private static function schemaDefaultValue(array $schema, string $parameter, $fallback)
    {
        $definition = self::schemaParameterDefinition($schema, $parameter);
        foreach (['default', 'value'] as $key) {
            if (array_key_exists($key, $definition) && $definition[$key] !== '' && $definition[$key] !== null) {
                return $definition[$key];
            }
        }
        $options = self::schemaOptionValues($schema, $parameter);
        return count($options) === 1 ? $options[0] : $fallback;
    }

    /** @return array<int,string> */
    private static function schemaOptionValues(array $schema, string $parameter): array
    {
        $definition = self::schemaParameterDefinition($schema, $parameter);
        $values = [];
        foreach (['options', 'enum', 'values', 'allowed_values'] as $key) {
            if (!array_key_exists($key, $definition)) {
                continue;
            }
            $raw = is_array($definition[$key])
                ? $definition[$key]
                : (preg_split('~\s*[,|/]\s*~', (string)$definition[$key]) ?: []);
            foreach ($raw as $value) {
                if (is_array($value)) {
                    $value = $value['value'] ?? $value['code'] ?? $value['name'] ?? '';
                }
                $value = trim((string)$value);
                if ($value !== '') {
                    $values[] = $value;
                }
            }
        }
        return array_values(array_unique($values));
    }

    private static function appPayload(array $snapshot, array $request, string $idempotency): array
    {
        if (!empty($request['require_generated_audio'])) {
            $request = MarketVideoAudioOutput::enable($snapshot, $request);
        }
        $locked = self::arrayValue($snapshot['locked_params'] ?? []);
        $assets = self::assets($request);
        return MarketGenerationApplicationProtocol::video($snapshot, $request, $idempotency, $assets,
            self::marketContext($snapshot, 'power_market_app_api'),
            self::resolution($locked) ?: self::value($request, ['resolution','quality']),
            self::duration($locked) ?: (int)($request['duration'] ?? 0),
            static fn() => self::payloadRatio($snapshot, $request, $assets));
    }

    private static function appRequestOptions(array $request, array $allowed): array
    {
        return array_intersect_key($request, array_flip($allowed));
    }

    private static function happyHorseModel(array $locked, array $assets, string $method): string
    {
        return MarketGenerationApplicationProtocol::happyHorseModel($locked, $assets, $method);
    }

    /** Seedance accepts multimodal media in content, not top-level URL arrays. */
    private static function seedanceContent(array $request): array
    {
        return MarketGenerationMaterialEncoding::seedance($request);
    }

    /** Wan 2.7 r2v requires typed image roles, unlike videoedit's image_urls. */
    private static function wanImageWithRoles(array $request): array
    {
        return MarketGenerationMaterialEncoding::wanImages($request);
    }

    private static function seedanceAssets(array &$request, int $consumptionId): void
    {
        $assets = AigcVideoReferenceAssetService::normalizeForMarket($request);
        if ($assets === []) return;
        $group = self::request('POST', self::endpoint('seedance', 'createGroup'), [
            'Name' => 'aigc-video-' . $consumptionId,
            'GroupType' => 'AIGC',
            'Description' => mb_substr(trim((string)($request['prompt'] ?? '')), 0, 120, 'UTF-8'),
            'ProjectName' => 'default',
        ]);
        // App API responses are not uniform: both `data.result.id` and
        // `data.data.GroupId` occur in deployed Seedance gateways.
        $groupId = self::seedanceResponseIdentifier($group, ['group_id', 'groupid', 'id']);
        if ($groupId === '') {
            self::event($consumptionId, 'asset_group', 'failed', ['response_keys' => self::responseKeys($group)]);
            throw new Exception('Seedance素材服务暂未返回可用素材组，请稍后重试');
        }
        $uploaded = ['image' => [], 'video' => [], 'audio' => []];
        $lockedAssets = [];
        foreach ($assets as $index => $asset) {
            $type = (string)($asset['type'] ?? '');
            if (!isset($uploaded[$type])) continue;
            $url = AigcVideoReferenceAssetService::publicUrl($asset);
            if ($url === '') continue;
            $created = self::request('POST', self::endpoint('seedance', 'createAsset'), [
                'URL' => $url,
                'Name' => $type . '-' . $index,
                'GroupId' => $groupId,
                'AssetType' => ucfirst($type),
                'ProjectName' => 'default',
            ]);
            $id = self::seedanceResponseIdentifier($created, ['asset_id', 'assetid', 'id']);
            if ($id === '') throw new Exception('Seedance素材上传失败：未返回AssetId');
            $reference = 'asset://' . $id;
            $uploaded[$type][] = $reference;
            $locked = ['type' => $type, 'uri' => $reference, 'url' => $reference];
            if (!empty($asset['role'])) $locked['role'] = (string)$asset['role'];
            $lockedAssets[] = $locked;
        }
        if ($lockedAssets === []) throw new Exception('Seedance素材上传失败：未生成可用素材ID');
        // Remove the original aliases so the create request cannot mix public
        // URLs with the provider-side assets that were just locked for it.
        $request['reference_assets'] = $lockedAssets;
        $request['seedance_asset_references'] = $uploaded;
        $request['seedance_asset_group_id'] = $groupId;
        unset($request['reference_images'], $request['image_urls'], $request['video_urls'], $request['audio_urls'], $request['image'], $request['first_frame_image'], $request['last_frame_image']);
        self::event($consumptionId, 'asset_upload', 'success', ['group_id' => $groupId, 'asset_count' => count($uploaded['image']) + count($uploaded['video']) + count($uploaded['audio'])]);
    }

    private static function assets(array $request): array
    {
        $assets = AigcVideoReferenceAssetService::normalizeForMarket($request); $result = ['image' => [], 'video' => [], 'audio' => []];
        // normalize already deduplicates by media identity AND semantic role.
        // URL-only dedup here would collapse identical first/last frame slots.
        foreach ($assets as $asset) { $type = (string)($asset['type'] ?? ''); if (!isset($result[$type])) continue; $raw = trim((string)($asset['url'] ?? $asset['uri'] ?? '')); $url = str_starts_with($raw, 'asset://') ? $raw : AigcVideoReferenceAssetService::publicUrl($asset); if ($url !== '') $result[$type][] = $url; }
        return $result;
    }

    private static function assertAssets(array $market, array $request, ?array $frozenMetadata = null, string $nativeAppModel = ''): void
    {
        $product = $market['product']; $metadata = $frozenMetadata ?? self::metadata($product);
        if (($product['resource_type'] ?? '') === 'model' && MarketGenerationMaterials::modes($metadata) !== []) {
            self::modelPayload(self::snapshot($market, 1), $request, 'admission');
            return;
        }
        $assets = self::assets($request);
        if (!empty($request['tools']) && array_filter($assets)) throw new Exception('联网搜索仅支持文生视频，请移除参考素材或关闭联网搜索');
        $referenceAssets = AigcVideoReferenceAssetService::normalizeForMarket($request);
        if (($product['resource_type'] ?? '') === PowerMarketService::TYPE_APP_API) {
            foreach ($referenceAssets as $asset) {
                // Legacy application encoders own content/media grouping. They
                // cannot reinterpret a named subject field as a plain reference.
                if (!empty($asset['field'])) throw new Exception('当前应用尚未声明此素材分组，请清除分组或切换支持的模型');
            }
        }
        if (Q4VideoContract::matches($product)) Q4VideoContract::validate($request, $assets);
        $generationMethod = self::canonicalGenerationMethod(
            $product,
            $metadata,
            strtolower(trim((string)($request['generation_method'] ?? $request['generationMethod'] ?? ''))),
            $assets
        );
        if (Q4VideoContract::matches($product) && empty($request['generation_method']) && empty($request['generationMethod'])) $generationMethod = 'image_to_video';
        $supportedMethods = self::generationModes($product, $metadata);
        if ($generationMethod !== '' && !in_array($generationMethod, $supportedMethods, true)) {
            if ($supportedMethods === ['image_reference'] && $assets['image'] === []) {
                throw new Exception('请添加参考图片');
            }
            throw new Exception('当前模型不支持所选生成方式');
        }
        $assetCount = count($assets['image']) + count($assets['video']) + count($assets['audio']);
        if (str_starts_with(strtolower((string)($product['upstream_model_code'] ?? '')), 'veo3.1-')) {
            self::assertVeoThreeAssets($market, $request, $assets, $generationMethod);
        }
        if ((string)($product['resource_type'] ?? '') === PowerMarketService::TYPE_APP_API) {
            $app = strtolower((string)($product['upstream_app_code'] ?? ''));
            if ($app === 'wan') {
                self::assertWanAppAssets($market, $assets);
            } elseif ($app === 'seedance') {
                AigcVideoReferenceAssetService::assertSeedanceSupported($referenceAssets);
            } elseif ($app === 'happy_horse') {
                self::assertHappyHorseAssets($market, $assets, $generationMethod, $nativeAppModel);
            }
        }
        if (self::isFullVideoProduct($product) && (string)($product['resource_type'] ?? '') === PowerMarketService::TYPE_APP_API) {
            self::assertFullVideoAssets($referenceAssets, $assets, $assetCount, $generationMethod);
            self::assertReferenceLimits($product, $metadata, $assets, $assetCount, $generationMethod);
            return;
        }
        if ($generationMethod === 'text_to_video' && $assetCount > 0) {
            throw new Exception('text-to-video generation does not accept reference assets');
        }
        if ($generationMethod === 'image_to_video') {
            $roles = array_column($referenceAssets, 'role');
            if (
                count($assets['image']) !== 1 ||
                $assets['video'] !== [] ||
                $assets['audio'] !== [] ||
                (!in_array('first_frame_image', $roles, true) && !Q4VideoContract::matches($product))
                || (Q4VideoContract::matches($product) && in_array('last_frame_image', $roles, true))
            ) {
                throw new Exception('image-to-video generation requires exactly one first-frame image');
            }
        }
        if ($generationMethod === 'image_reference') {
            if ($assets['image'] === []) {
                throw new Exception('请添加参考图片');
            }
            if ($assets['video'] !== [] || $assets['audio'] !== []) {
                throw new Exception('当前生成方式只支持参考图片');
            }
        }
        if ($generationMethod === 'video_edit' && $assets['video'] === []) {
            throw new Exception('video reference generation requires one or more reference videos');
        }
        if ($generationMethod === 'start_end') {
            $roles = array_column($referenceAssets, 'role');
            if (
                count($assets['image']) !== 2 ||
                $assets['video'] !== [] ||
                $assets['audio'] !== [] ||
                !in_array('first_frame_image', $roles, true) ||
                !in_array('last_frame_image', $roles, true)
            ) {
                throw new Exception('start/end frame generation requires both first and last frame images');
            }
        }
        if ($generationMethod === 'multi_frame' && (count($assets['image']) < 2 || $assets['video'] !== [] || $assets['audio'] !== [])) {
            throw new Exception('multi-frame generation requires at least two reference images');
        }
        if ($generationMethod === 'audio_reference') {
            if ($assets['audio'] === []) {
                throw new Exception('audio reference generation requires one or more reference audios');
            }
            if (self::referenceAudioRequiresVisual($product, $metadata)) {
                if ($assets['image'] === [] && $assets['video'] === []) {
                    throw new Exception('audio reference generation requires at least one reference image or video');
                }
            } elseif ($assets['image'] !== [] || $assets['video'] !== []) {
                throw new Exception('audio reference generation requires one or more reference audios only');
            }
        }
        if ($generationMethod === 'omni_reference') {
            if ($assetCount < 1) {
                throw new Exception('omni reference generation requires at least one reference asset');
            }
            if (self::referenceAudioRequiresVisual($product, $metadata) && $assets['audio'] !== [] && $assets['image'] === [] && $assets['video'] === []) {
                throw new Exception('omni reference generation requires at least one reference image or video when reference audio is used');
            }
        }
        if (self::frameAndReferenceMutuallyExclusive($product, $metadata)) {
            $hasFrame = false;
            $hasReference = $assets['video'] !== [] || $assets['audio'] !== [];
            foreach ($referenceAssets as $asset) {
                $role = (string)($asset['role'] ?? '');
                if (in_array($role, ['first_frame_image', 'last_frame_image'], true)) {
                    $hasFrame = true;
                } elseif (($asset['type'] ?? '') === 'image') {
                    $hasReference = true;
                }
            }
            if ($hasFrame && $hasReference) {
                throw new Exception('first/last frame mode cannot be mixed with reference media mode');
            }
        }
        self::assertReferenceLimits($product, $metadata, $assets, $assetCount, $generationMethod);
    }

    /** Every application/model path must enforce the same published capacity and local overrides. */
    private static function assertReferenceLimits(array $product, array $metadata, array $assets, int $assetCount, string $generationMethod): void
    {
        foreach ($assets as $type => $items) {
            $count = count($items); if ($count === 0) continue;
            $limit = self::referenceLimit($product, $metadata, $type); $supported = self::supportedAssetTypes($product, $metadata);
            if (!in_array($type, $supported, true)) throw new Exception('selected video model does not support reference ' . self::assetLabel($type));
            // A declared modality does not imply unlimited reference capacity.
            // Explicit total limits and the validated one/two-frame contracts
            // remain sufficient bounds when no per-modality limit is supplied.
            if ($limit <= 0 && self::referenceAssetLimit($product, $metadata) <= 0
                && !in_array($generationMethod, ['image_to_video', 'start_end'], true)) {
                throw new Exception('selected video model reference limit is unavailable; refresh model capabilities before generating');
            }
            if ($limit > 0 && $count > $limit) throw new Exception('selected video model supports at most ' . $limit . ' reference ' . self::assetLabel($type));
        }
        $totalLimit = self::referenceAssetLimit($product, $metadata);
        if ($totalLimit > 0 && $assetCount > $totalLimit) {
            throw new Exception('selected video model supports at most ' . $totalLimit . ' reference assets');
        }
    }

    private static function assertWanAppAssets(array $market, array $assets): void
    {
        $locked = self::arrayValue($market['sku']['locked_params'] ?? []);
        $protocol = MarketGenerationAdapterRegistry::applicationProtocol('wan', ['locked_params'=>$locked,
            'source_payload'=>$market['product']['source_payload'] ?? []]);
        $model = trim((string)($locked['model'] ?? ''));
        if ($model === '') {
            $model = $assets['video'] !== [] ? 'wan2.7-videoedit'
                : ($assets['image'] !== [] ? 'wan2.7-r2v' : 'wan2.7');
        }
        if (count($assets['audio']) > 1) {
            throw new Exception('Wan 2.7 supports only one reference audio');
        }
        if (($protocol === 'wan_reference_v1' || $model === 'wan2.7-r2v') && (count($assets['image']) < 1 || count($assets['image']) > 2 || $assets['video'] !== [])) {
            throw new Exception('Wan 2.7 r2v requires one or two reference images and no video');
        }
        if (($protocol === 'wan_edit_v1' || $model === 'wan2.7-videoedit') && (count($assets['video']) !== 1 || count($assets['image']) > 4)) {
            throw new Exception('Wan 2.7 videoedit requires one video and at most four reference images');
        }
        if (($protocol === 'wan_text_v1' || $model === 'wan2.7') && ($assets['video'] !== [] || count($assets['image']) > 2)) {
            throw new Exception('Wan 2.7 text mode accepts at most two images and no video');
        }
    }

    private static function assertHappyHorseAssets(array $market, array $assets, string $generationMethod, string $nativeModel = ''): void
    {
        $model = self::happyHorseModel(
            self::arrayValue($market['sku']['locked_params'] ?? []),
            $assets,
            $generationMethod
        );
        if ($nativeModel !== '' && $model !== $nativeModel) throw new Exception('Happy Horse 型号与当前素材和生成方式不匹配');
        $images = count($assets['image']);
        $videos = count($assets['video']);
        if ($assets['audio'] !== []) throw new Exception('Happy Horse does not accept reference audio');
        if ($model === 'happyhorse-1.1-t2v' && ($images !== 0 || $videos !== 0)) {
            throw new Exception('Happy Horse text mode does not accept reference media');
        }
        if ($model === 'happyhorse-1.1-i2v' && ($images !== 1 || $videos !== 0)) {
            throw new Exception('Happy Horse i2v requires exactly one image');
        }
        if ($model === 'happyhorse-1.1-r2v' && ($images < 1 || $images > 9 || $videos !== 0)) {
            throw new Exception('Happy Horse r2v requires one to nine images and no video');
        }
        if ($model === 'happyhorse-1.0-video-edit' && ($videos !== 1 || $images > 5)) {
            throw new Exception('Happy Horse video edit requires one video and at most five images');
        }
    }

    private static function assertVeoThreeAssets(array $market, array $request, array $assets, string $generationMethod): void
    {
        if ($assets['video'] !== [] || $assets['audio'] !== []) {
            throw new Exception('Veo 3.1 accepts image references only');
        }
        $roles = array_column(AigcVideoReferenceAssetService::normalizeForMarket($request), 'role');
        $frameMode = in_array($generationMethod, ['image_to_video', 'start_end'], true)
            || in_array('first_frame_image', $roles, true)
            || in_array('last_frame_image', $roles, true);
        if ($frameMode && count($assets['image']) > 2) {
            throw new Exception('Veo 3.1 first/last frame mode supports at most two images');
        }
        if (!$frameMode && count($assets['image']) > 3) {
            throw new Exception('Veo 3.1 reference mode supports at most three images');
        }
        $ratio = self::value(self::arrayValue($market['sku']['locked_params'] ?? []), ['ratio', 'aspect_ratio', 'size'])
            ?: self::value($request, ['ratio', 'aspect_ratio', 'size']);
        if (!$frameMode && $assets['image'] !== [] && $ratio !== '' && $ratio !== '16:9') {
            throw new Exception('Veo 3.1 reference mode requires 16:9 aspect ratio');
        }
    }

    private static function assertFullVideoAssets(array $referenceAssets, array $assets, int $assetCount, string $generationMethod): void
    {
        $firstFrames = 0;
        $lastFrames = 0;
        $referenceImages = 0;
        foreach ($referenceAssets as $asset) {
            if (($asset['type'] ?? '') !== 'image') {
                continue;
            }
            $role = (string)($asset['role'] ?? 'reference_image');
            if ($role === 'first_frame_image') {
                $firstFrames++;
            } elseif ($role === 'last_frame_image') {
                $lastFrames++;
            } else {
                $referenceImages++;
            }
        }
        $referenceVideos = count($assets['video']);
        $referenceAudios = count($assets['audio']);
        $hasFrame = $firstFrames > 0 || $lastFrames > 0;
        $hasReference = $referenceImages > 0 || $referenceVideos > 0 || $referenceAudios > 0;

        // The public full_video API selects its mode from content roles rather
        // than from a generation_method field. Derive it here so storefront
        // submissions and direct market calls share the documented validation.
        if ($generationMethod === '') {
            if ($firstFrames === 1 && $lastFrames === 1) {
                $generationMethod = 'start_end';
            } elseif ($hasFrame) {
                $generationMethod = 'image_to_video';
            } elseif ($hasReference) {
                $generationMethod = 'omni_reference';
            } else {
                $generationMethod = 'text_to_video';
            }
        }

        if ($generationMethod === 'text_to_video' && $assetCount > 0) {
            throw new Exception('text-to-video generation does not accept reference assets');
        }
        if ($firstFrames > 1) {
            throw new Exception('full_video supports at most one first-frame image');
        }
        if ($lastFrames > 1) {
            throw new Exception('full_video supports at most one last-frame image');
        }
        if ($hasFrame && $hasReference) {
            throw new Exception('full_video first/last frame mode cannot be mixed with reference media mode');
        }
        if ($generationMethod === 'image_to_video' && ($assetCount !== 1 || ($firstFrames + $lastFrames) !== 1)) {
            throw new Exception('full_video image-to-video generation requires exactly one first or last frame image');
        }
        if ($generationMethod === 'start_end' && ($firstFrames !== 1 || $lastFrames !== 1 || $assetCount !== 2)) {
            throw new Exception('full_video start/end generation requires one first-frame and one last-frame image');
        }
        if ($generationMethod === 'image_reference' && ($referenceImages < 1 || $referenceVideos > 0 || $referenceAudios > 0 || $hasFrame)) {
            throw new Exception('full_video image reference generation requires one or more reference images only');
        }
        if ($generationMethod === 'video_edit' && ($referenceVideos < 1 || $hasFrame)) {
            throw new Exception('full_video video reference generation requires one or more reference videos');
        }
        if ($generationMethod === 'omni_reference' && (!$hasReference || $hasFrame)) {
            throw new Exception('full_video omni reference generation requires reference media');
        }
        if ($generationMethod === 'omni_reference' && $referenceAudios > 0 && $referenceImages === 0 && $referenceVideos === 0) {
            throw new Exception('full_video reference audio requires at least one reference image or video');
        }
    }

    private static function assertSkuMatchesSelection(array $market, array $selection): void
    {
        $locked = self::arrayValue($market['sku']['locked_params'] ?? []);
        if(($market['product']['resource_type']??'')===PowerMarketService::TYPE_MODEL)
            $selection=MarketOwnedPlatformContractRules::normalizeVideoBusinessSelection(self::metadata($market['product']),$selection,$locked);
        if (!self::skuMatchesGenerationMode($market['product'], $locked, $selection)) {
            throw new Exception('所选市场 SKU 不支持当前生成档位');
        }
        $requestedResolution = self::value($selection, ['resolution', 'quality']);
        $lockedResolution = self::resolution($locked);
        if ($requestedResolution !== '' && $lockedResolution !== '' && strtolower($requestedResolution) !== strtolower($lockedResolution)) {
            throw new Exception('所选市场 SKU 不支持当前分辨率');
        }
        if (!self::skuSupportsRatio($locked, self::arrayValue($market['sku']['selectable_params'] ?? []), self::value($selection, ['ratio', 'aspect_ratio', 'size']))) {
            throw new Exception('selected market SKU does not support current aspect ratio');
        }
        $requestedDuration = (int)self::value($selection, ['duration', 'seconds', 'video_duration']);
        $lockedDuration = self::duration($locked);
        if (strtolower((string)($market['product']['upstream_app_code'] ?? '')) === 'grok_video'
            && strtolower((string)($locked['model'] ?? '')) === 'grok-imagine-video-1.5' && $requestedDuration > 15) {
            throw new Exception('Grok 标准版仅支持 1–15 秒，请调整时长或选择快速版');
        }
        if (strtolower((string)($market['product']['upstream_app_code'] ?? '')) === 'wan'
            && strtolower((string)($locked['model'] ?? '')) === 'wan2.7-videoedit' && $requestedDuration > 10) {
            throw new Exception('Wan 视频编辑仅支持 2–10 秒，请调整时长');
        }
        if ($requestedDuration > 0 && $lockedDuration > 0 && $requestedDuration !== $lockedDuration) {
            throw new Exception('所选市场 SKU 不支持当前时长');
        }
        if ($requestedDuration > 0 && $lockedDuration === 0) {
            $allowedDurations = self::durationOptionsForProduct(
                $market['product'],
                self::metadata($market['product'])
            );
            if ($allowedDurations !== [] && !in_array($requestedDuration, $allowedDurations, true)) {
                throw new Exception('当前视频模型不支持所选时长');
            }
        }
        $mode = self::inputMode($selection); $app = strtolower((string)($market['product']['upstream_app_code'] ?? ''));
        if (!self::contractSkuMatches($market['product'], $locked, $selection, self::skuInputMode($locked), $mode)) {
            throw new Exception('所选市场 SKU 不支持当前输入模式');
        }
    }

    private static function formatSku(array $market, array $product): array
    {
        $sku = $market['sku']; $locked = self::arrayValue($sku['locked_params'] ?? []);
        $selectable = self::arrayValue($sku['selectable_params'] ?? []);
        $lockedDuration = self::duration($locked);
        $durationOptions = $lockedDuration > 0
            ? [$lockedDuration]
            : self::durationOptionsFromParams($selectable);
        $inputMode = strtolower((string)($product['upstream_app_code'] ?? '')) === 'seedance'
            && self::seedanceVideoInputVariant($locked)
            ? 'video_edit'
            : self::skuInputMode($locked);
        if (strtolower((string)($product['upstream_app_code'] ?? '')) === 'grok_video' && strtolower((string)($locked['model'] ?? '')) === 'grok-imagine-video-1.5') {
            $durationOptions = array_values(array_filter($durationOptions ?: range(1, 15), static fn($value): bool => (int)$value >= 1 && (int)$value <= 15));
        }
        if (strtolower((string)($product['upstream_app_code'] ?? '')) === 'wan' && strtolower((string)($locked['model'] ?? '')) === 'wan2.7-videoedit') {
            $durationOptions = array_values(array_filter($durationOptions ?: range(2, 10), static fn($value): bool => (int)$value >= 2 && (int)$value <= 10));
        }
        $modes = self::sellableGenerationModes($product, self::metadata($product), [['input_mode'=>$inputMode,'locked_params'=>$locked]]);
        return ['generation_modes' => $modes, 'market_sku_id' => (int)$sku['id'], 'sku_key' => (string)$sku['sku_key'], 'title' => (string)$sku['title'], 'resolution' => self::resolution($locked), 'duration' => $lockedDuration, 'duration_options' => $durationOptions, 'model' => (string)($locked['model'] ?? $product['upstream_model_code'] ?? ''), 'pricing_variant' => (string)($locked['_pricing_variant'] ?? $locked['pricing_variant'] ?? ''), 'input_mode' => $inputMode, 'locked_params' => $locked, 'selectable_params' => $selectable, 'usage_unit' => self::billingUnit($product, $sku), 'usage_unit_size' => self::billingUnitSize($product, $sku), 'settlement_mode' => self::isTokenSku($sku) ? 'actual_usage' : 'reserved', 'platform_unit_cost' => self::points((float)$sku['sale_points']), 'tenant_unit_price' => self::points((float)$market['tenant_price'])]
            + MarketGenerationMeter::priceDisplayFields($sku);
    }

    private static function inputModes(string $resourceType, array $product, array $meta): array
    {
        $capabilities = self::arrayValue($meta['capabilities'] ?? []);
        $configured = $meta['input_modes'] ?? $capabilities['input_modes'] ?? [];
        if (is_string($configured)) {
            $configured = preg_split('~\\s*[,|/]\\s*~', $configured) ?: [];
        }
        $values = [];
        foreach ((array)$configured as $mode) {
            $value = is_array($mode) ? ($mode['value'] ?? $mode['code'] ?? '') : $mode;
            $value = strtolower(trim((string)$value));
            $value = match ($value) {
                't2v', 'text', 'text2video', 'text-to-video' => 'text_to_video',
                'i2v', 'image', 'image2video', 'image-to-video', 'singleimage2video', 'single-image-to-video' => 'image_to_video',
                'frames2video', 'frames-to-video' => 'start_end',
                'mixed2video', 'mixed-to-video' => 'omni_reference',
                'reference_image', 'image-reference' => 'image_reference',
                'video_reference', 'video-reference', 'video_to_video', 'video-to-video', 'videoedit2video', 'video2video', 'video-edit-to-video' => 'video_edit',
                'audio2video', 'audio_to_video', 'audio-to-video', 'audio_reference', 'audio-reference' => 'audio_reference',
                default => $value,
            };
            if (in_array($value, ['text_to_video', 'image_to_video', 'image_reference', 'omni_reference', 'start_end', 'multi_frame', 'video_edit', 'audio_reference'], true) && !in_array($value, $values, true)) {
                $values[] = $value;
            }
        }
        if ($values === []) {
            $values = self::schemaVideoCapabilities($meta)['generation_modes'];
        }
        if ($values === [] && $resourceType === PowerMarketService::TYPE_APP_API) {
            return [];
        }
        if ($values === []) {
            $values[] = 'text_to_video';
            $types = self::supportedAssetTypes($product, $meta);
            if (in_array('image', $types, true)) {
                $values[] = 'image_reference';
            }
            if (in_array('video', $types, true)) {
                $values[] = 'video_edit';
            }
            if (in_array('audio', $types, true)) {
                $values[] = 'audio_reference';
            }
        }
        $labels = [
            'text_to_video' => 'Text to video',
            'image_to_video' => 'Image to video',
            'image_reference' => 'Image reference',
            'omni_reference' => 'Omni reference',
            'start_end' => 'Start/end frame',
            'multi_frame' => 'Multi-frame',
            'video_edit' => '全能参考',
            'audio_reference' => '全能参考',
        ];
        return array_map(static fn(string $value): array => ['value' => $value, 'label' => $labels[$value]], $values);
    }
    private static function supportedAssetTypes(array $product, array $meta): array
    {
        $overrides=MarketModelCapabilities::overrides($product);
        if(array_key_exists('supported_asset_types',$overrides))return array_values(array_intersect(['image','video','audio'],$overrides['supported_asset_types']));
        if (MarketGenerationMaterials::modes($meta) !== []) return array_values(array_filter(['image','video','audio'], static fn($type)=>MarketGenerationMaterials::limit($meta,$type)>0));
        $types = self::assetTypes($meta);
        // The connected Grok app create endpoint only encodes image_urls.
        if (self::isGrokPerCallProduct($product)) return array_values(array_intersect($types, ['image']));
        // Older H3 market rows may omit both a content schema and
        // supported_asset_types. Its documented nine-image reference contract
        // still makes image input valid; do not turn missing catalogue text
        // into an artificial provider rejection.
        if ($types === [] && self::isH3Product($product)) {
            return ['image'];
        }
        return $types;
    }
    private static function referenceLimit(array $product, array $meta, string $type): int
    {
        $overrides=MarketModelCapabilities::overrides($product);
        $key=['image'=>'max_reference_images','video'=>'max_reference_videos','audio'=>'max_reference_audios'][$type]??'';
        if(array_key_exists($key,$overrides))return $overrides[$key];
        if (MarketGenerationMaterials::modes($meta) !== []) return MarketGenerationMaterials::limit($meta, $type);
        if ((string)($product['resource_type'] ?? '') === PowerMarketService::TYPE_APP_API) {
            $app = strtolower((string)($product['upstream_app_code'] ?? ''));
            if ($app === 'wan') return ['image' => 4, 'video' => 1, 'audio' => 1][$type] ?? 0;
            if ($app === 'seedance') return ['image' => 9, 'video' => 3, 'audio' => 3][$type] ?? 0;
        }
        $configured = self::capabilityLimit($meta, $type);
        if ($configured > 0) {
            return $configured;
        }
        // H3's supplier contract permits up to nine ordinary image
        // references. This is deliberately distinct from the two images used
        // by its first/last-frame mode. Some older market records have no
        // reference limit in their metadata, so keep the documented fallback
        // at the shared runtime boundary instead of silently clipping every
        // consumer to the minimum start/end pair.
        if ($type === 'image' && self::isH3Product($product)) {
            return 9;
        }
        return 0;
    }
    private static function assetTypes(array $meta): array { $cap = self::arrayValue($meta['capabilities'] ?? []); $values = $meta['supported_asset_types'] ?? $cap['supported_asset_types'] ?? []; if ($values === []) $values = self::schemaVideoCapabilities($meta)['asset_types']; if ($values === []) { foreach (['image','video','audio'] as $type) if (self::capabilityLimit($meta, $type) > 0) $values[] = $type; } return array_values(array_intersect(['image','video','audio'], array_map(static fn($v) => strtolower((string)$v), (array)$values))); }
    private static function capabilityLimit(array $meta, string $type): int { $cap = self::arrayValue($meta['capabilities'] ?? []); $keys = ['image' => ['max_reference_images','max_reference_image_count','reference_image_limit'], 'video' => ['max_reference_videos','max_reference_video_count','reference_video_limit'], 'audio' => ['max_reference_audios','max_reference_audio_count','reference_audio_limit']]; foreach ($keys[$type] as $key) foreach ([$meta, $cap] as $source) if (isset($source[$key]) && (int)$source[$key] > 0) return max(0, (int)$source[$key]); return self::docReferenceLimit($meta, $type); }
    private static function schemaVideoCapabilities(array $meta): array
    {
        return MarketCatalogReadScope::derive('video_schema_capabilities', $meta, static fn(): array => self::buildSchemaVideoCapabilities($meta));
    }

    /**
     * A flat contract with a required image list and no alternative media or
     * mode fields accepts references, even though it also declares a prompt.
     */
    private static function requiresFlatImageReferences(array $meta): bool
    {
        $schema = self::arrayValue($meta['params_schema'] ?? []);
        if (!empty($meta['content_schema']) || array_intersect_key($schema, array_flip(['oneOf', 'anyOf', 'allOf', 'if']))) {
            return false;
        }
        $properties = MarketGenerationSchema::properties($schema);
        $images = $properties['image_urls'] ?? [];
        return ($images['type'] ?? null) === 'array'
            && (MarketGenerationSchema::required($images) || in_array('image_urls', (array)($schema['required'] ?? []), true))
            && array_diff(array_keys($properties), [
                'prompt', 'content', 'duration', 'seconds', 'video_duration',
                'aspect_ratio', 'ratio', 'resolution', 'quality', 'image_urls',
            ]) === [];
    }

    private static function buildSchemaVideoCapabilities(array $meta): array
    {
        if (self::requiresFlatImageReferences($meta)) {
            return ['asset_types'=>['image'], 'generation_modes'=>['image_reference']];
        }
        if (self::hasImageAndAudioReferenceContent($meta)) {
            return [
                'asset_types' => ['image', 'audio'],
                'generation_modes' => ['text_to_video', 'image_reference', 'omni_reference', 'audio_reference'],
            ];
        }
        $schema = self::arrayValue($meta['params_schema'] ?? []);
        $rawTypes = [];
        $rawRoles = [];
        $hasPrompt = false;
        $contentSchema = self::arrayValue($meta['content_schema'] ?? []);
        if ($schema === [] && $contentSchema === [] && trim((string)($meta['api_doc'] ?? '') . (string)($meta['developer_doc_content'] ?? '')) === '') {
            return ['asset_types' => [], 'generation_modes' => []];
        }
        foreach (self::arrayValue($contentSchema['items'] ?? []) as $type => $definition) {
            $type = is_string($type) ? $type : (string)($definition['type'] ?? '');
            if ($type !== '') {
                $rawTypes[] = $type;
            }
            foreach ((array)($definition['roles'] ?? []) as $role) {
                $rawRoles[] = $role;
            }
            if (($definition['asset_type'] ?? '') === 'text' || $type === 'text') {
                $hasPrompt = true;
            }
        }
        self::appendVideoSchemaFieldSignals($schema, $rawTypes, $rawRoles, $hasPrompt);
        $queue = [$schema];
        while ($queue !== []) {
            $node = array_shift($queue);
            if (!is_array($node)) {
                continue;
            }
            foreach ($node as $key => $value) {
                $name = strtolower(str_replace(['_', '-', ' '], '', (string)$key));
                if (in_array($name, ['prompt', 'textprompt'], true)) {
                    $hasPrompt = true;
                }
                if (in_array($name, ['type', 'mediatype', 'assettype', 'filetype', 'inputtype'], true)) {
                    self::appendSchemaValues($rawTypes, $value);
                }
                if (in_array($name, ['role', 'assetrole', 'framerole'], true)) {
                    self::appendSchemaValues($rawRoles, $value);
                }
                if (is_array($value)) {
                    $queue[] = $value;
                }
            }
        }
        $assetTypes = [];
        foreach ($rawTypes as $type) {
            $type = strtolower(str_replace(['-', ' '], '_', trim((string)$type)));
            $mapped = match ($type) {
                'image', 'image_url', 'image_urls', 'reference_image', 'first_frame', 'last_frame' => 'image',
                'video', 'video_url', 'video_urls', 'reference_video' => 'video',
                'audio', 'audio_url', 'audio_urls', 'reference_audio' => 'audio',
                default => '',
            };
            if ($mapped !== '' && !in_array($mapped, $assetTypes, true)) {
                $assetTypes[] = $mapped;
            }
            if ($type === 'text') {
                $hasPrompt = true;
            }
        }
        $roles = array_values(array_unique(array_map(
            static fn($role): string => strtolower(str_replace(['-', ' '], '_', trim((string)$role))),
            $rawRoles
        )));
        $docText = self::videoCapabilityDocText($meta, $schema);
        if ($docText !== '' && (preg_match('/(?:^|[^a-z])text(?:[^a-z]|$)|文本生视频|文生视频/iu', $docText) === 1)) {
            $hasPrompt = true;
        }
        foreach ([
            'first_frame' => ['first_frame', '首帧'],
            'last_frame' => ['last_frame', '尾帧'],
            'reference_image' => ['reference_image', '参考图', '参考图片'],
            'reference_video' => ['reference_video', '参考视频'],
            'reference_audio' => ['reference_audio', '参考音频'],
        ] as $role => $needles) {
            foreach ($needles as $needle) {
                if ($docText !== '' && mb_stripos($docText, $needle, 0, 'UTF-8') !== false && !in_array($role, $roles, true)) {
                    $roles[] = $role;
                    break;
                }
            }
        }
        foreach ([
            'image' => ['image_url', 'reference_image', 'first_frame', 'last_frame', '参考图', '首帧', '尾帧'],
            'video' => ['video_url', 'reference_video', '参考视频', '视频参考'],
            'audio' => ['audio_url', 'reference_audio', '参考音频', '音频参考'],
        ] as $type => $needles) {
            foreach ($needles as $needle) {
                if ($docText !== '' && mb_stripos($docText, $needle, 0, 'UTF-8') !== false && !in_array($type, $assetTypes, true)) {
                    $assetTypes[] = $type;
                    break;
                }
            }
        }
        foreach ($roles as $role) {
            $mapped = match ($role) {
                'first_frame', 'first_frame_image', 'last_frame', 'last_frame_image', 'reference_image' => 'image',
                'reference_video' => 'video',
                'reference_audio' => 'audio',
                default => '',
            };
            if ($mapped !== '' && !in_array($mapped, $assetTypes, true)) {
                $assetTypes[] = $mapped;
            }
        }
        $modes = [];
        if ($hasPrompt) {
            $modes[] = 'text_to_video';
        }
        $hasFirstFrame = in_array('first_frame', $roles, true) || in_array('first_frame_image', $roles, true);
        $hasLastFrame = in_array('last_frame', $roles, true) || in_array('last_frame_image', $roles, true);
        if ($hasFirstFrame || in_array('image', $assetTypes, true)) {
            $modes[] = 'image_to_video';
        }
        if ($hasFirstFrame && $hasLastFrame) {
            $modes[] = 'start_end';
        }
        if (in_array('reference_image', $roles, true) || in_array('image', $assetTypes, true)) {
            $modes[] = 'image_reference';
        }
        if (in_array('reference_video', $roles, true) || in_array('video', $assetTypes, true)) {
            $modes[] = 'video_edit';
        }
        if (in_array('reference_audio', $roles, true) || in_array('audio', $assetTypes, true)) {
            $modes[] = 'audio_reference';
        }
        if (count(array_intersect(['image', 'video', 'audio'], $assetTypes)) >= 2) {
            $modes[] = 'omni_reference';
        }
        $order = ['text_to_video', 'omni_reference', 'image_to_video', 'start_end', 'image_reference', 'video_edit', 'multi_frame', 'audio_reference'];
        return [
            'asset_types' => array_values(array_filter(['image', 'video', 'audio'], static fn(string $type): bool => in_array($type, $assetTypes, true))),
            'generation_modes' => array_values(array_filter($order, static fn(string $mode): bool => in_array($mode, $modes, true))),
        ];
    }
    /** An ordinary reference image has different semantics from an explicit first or last frame. */
    private static function hasImageAndAudioReferenceContent(array $meta): bool
    {
        $schema = MarketGenerationSchema::properties(self::arrayValue($meta['params_schema'] ?? []));
        $fields = self::arrayValue($schema['content']['items']['properties'] ?? []);
        if (!is_array($fields['role'] ?? null) || !is_array($fields['type'] ?? null)) return false;
        $types = MarketGenerationSchema::choices($fields['type'] ?? []);
        $roles = MarketGenerationSchema::choices($fields['role'] ?? []);
        sort($types);
        sort($roles);
        return $types === ['audio_url', 'image_url', 'text'] && $roles === ['reference_audio', 'reference_image'];
    }

    private static function videoCapabilityDocText(array $meta, array $schema = []): string
    {
        $parts = [
            (string)($meta['api_doc'] ?? ''),
            (string)($meta['developer_doc_content'] ?? ''),
        ];
        if ($schema !== []) {
            $parts[] = json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
        }
        return trim(implode("\n", array_filter($parts)));
    }
    private static function appendVideoSchemaFieldSignals(array $schema, array &$rawTypes, array &$rawRoles, bool &$hasPrompt): void
    {
        $queue = [$schema];
        while ($queue !== []) {
            $node = array_shift($queue);
            if (!is_array($node)) {
                continue;
            }
            foreach ($node as $key => $value) {
                $name = strtolower(preg_replace('/[^a-z0-9]+/', '', (string)$key) ?: '');
                $text = $name;
                if (is_array($value)) {
                    // In a JSON Schema properties map, these names can be
                    // nested field definitions rather than human-readable text.
                    foreach (['description', 'label', 'title'] as $labelKey) {
                        if (isset($value[$labelKey]) && is_scalar($value[$labelKey])) {
                            $text .= ' ' . strtolower((string)$value[$labelKey]);
                            break;
                        }
                    }
                    $queue[] = $value;
                } elseif (is_scalar($value)) {
                    $text .= ' ' . strtolower((string)$value);
                }
                if (preg_match('/(^|[^a-z])(prompt|text)([^a-z]|$)|文本|提示词|文生视频/u', $text) === 1) {
                    $hasPrompt = true;
                }
                if (str_contains($name, 'firstframe') || str_contains($text, '首帧')) {
                    $rawTypes[] = 'image_url';
                    $rawRoles[] = 'first_frame';
                }
                if (str_contains($name, 'lastframe') || str_contains($text, '尾帧')) {
                    $rawTypes[] = 'image_url';
                    $rawRoles[] = 'last_frame';
                }
                if (str_contains($name, 'referenceimage') || str_contains($name, 'imageurl') || str_contains($name, 'imageurls') || str_contains($name, 'images') || str_contains($text, '参考图') || str_contains($text, '参考图片')) {
                    $rawTypes[] = 'image_url';
                    if (!str_contains($name, 'firstframe') && !str_contains($name, 'lastframe')) {
                        $rawRoles[] = 'reference_image';
                    }
                }
                if (str_contains($name, 'referencevideo') || str_contains($name, 'videourl') || str_contains($name, 'videourls') || str_contains($name, 'videos') || str_contains($text, '参考视频')) {
                    $rawTypes[] = 'video_url';
                    $rawRoles[] = 'reference_video';
                }
                if (str_contains($name, 'referenceaudio') || str_contains($name, 'audiourl') || str_contains($name, 'audiourls') || str_contains($name, 'audios') || str_contains($text, '参考音频')) {
                    $rawTypes[] = 'audio_url';
                    $rawRoles[] = 'reference_audio';
                }
            }
        }
    }
    private static function docReferenceLimit(array $meta, string $type): int
    {
        $text = self::videoCapabilityDocText($meta, self::arrayValue($meta['params_schema'] ?? []));
        if ($text === '') {
            return 0;
        }
        $patterns = [
            'image' => ['reference_image', '参考图', '参考图片'],
            'video' => ['reference_video', '参考视频'],
            'audio' => ['reference_audio', '参考音频'],
        ][$type] ?? [];
        $contentLimits = self::arrayValue(self::arrayValue($meta['content_schema'] ?? [])['limits'] ?? []);
        $roleKey = ['image' => 'reference_image', 'video' => 'reference_video', 'audio' => 'reference_audio'][$type] ?? '';
        if ($roleKey !== '' && (int)($contentLimits[$roleKey] ?? 0) > 0) {
            return (int)$contentLimits[$roleKey];
        }
        foreach ($patterns as $pattern) {
            if (preg_match('/' . preg_quote($pattern, '/') . '[^。；;\\n]{0,80}最多\\s*(\\d+)/iu', $text, $match)) {
                return max(0, (int)$match[1]);
            }
        }
        return 0;
    }
    private static function appendSchemaValues(array &$values, $node): void
    {
        if (is_array($node)) {
            foreach (['enum', 'options', 'values', 'allowed_values', 'items'] as $key) {
                if (array_key_exists($key, $node)) {
                    self::appendSchemaValues($values, $node[$key]);
                }
            }
            foreach ($node as $key => $value) {
                if (is_int($key)) {
                    self::appendSchemaValues($values, $value);
                } elseif (in_array($key, ['value', 'code', 'type', 'role', 'default'], true) && is_scalar($value)) {
                    $values[] = (string)$value;
                }
            }
            return;
        }
        if (is_scalar($node) && trim((string)$node) !== '') {
            $values[] = (string)$node;
        }
    }
    private static function supportsFirstLastFrame(array $product, array $meta): bool
    {
        return in_array('start_end', self::generationModes($product, $meta), true);
    }
    private static function canonicalGenerationMethod(array $product, array $meta, string $method, array $assets = []): string
    {
        if ($method === '') {
            return '';
        }
        $modes = self::generationModes($product, $meta);
        // Older clients used the inferred first-frame mode for the same image list.
        if ($method === 'image_to_video' && $modes === ['image_reference'] && self::requiresFlatImageReferences($meta)) {
            return 'image_reference';
        }
        if (in_array('omni_reference', $modes, true) && in_array($method, ['video_edit', 'audio_reference'], true)) {
            return 'omni_reference';
        }
        if ($method === 'omni_reference' && !in_array('omni_reference', $modes, true)) {
            if (($assets['video'] ?? []) !== [] && in_array('video_edit', $modes, true)) {
                return 'video_edit';
            }
            if (($assets['audio'] ?? []) !== [] && in_array('audio_reference', $modes, true)) {
                return 'audio_reference';
            }
            if (($assets['image'] ?? []) !== [] && in_array('image_reference', $modes, true)) {
                return 'image_reference';
            }
        }
        return $method;
    }
    private static function referenceAudioRequiresVisual(array $product, array $meta): bool
    {
        return MarketCatalogReadScope::derive('referenceAudioRequiresVisual:'.($product['id'] ?? ''), [$product, $meta],
            static fn(): array => ['value' => self::buildReferenceAudioRequiresVisual($product, $meta)])['value'];
    }

    private static function buildReferenceAudioRequiresVisual(array $product, array $meta): bool
    {
        $cap = self::arrayValue($meta['capabilities'] ?? []);
        $rules = self::arrayValue(self::arrayValue($meta['content_schema'] ?? [])['rules'] ?? []);
        foreach ([$meta, $cap, $rules] as $source) {
            foreach (['reference_audio_requires_visual', 'audio_reference_requires_visual', 'audio_requires_visual_reference'] as $key) {
                $value = $source[$key] ?? null;
                if ($value === true || $value === 1 || in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes'], true)) {
                    return true;
                }
            }
        }
        $text = self::videoCapabilityDocText($meta, self::arrayValue($meta['params_schema'] ?? []));
        if ($text !== '' && (
            mb_stripos($text, '参考音频不能单独使用', 0, 'UTF-8') !== false ||
            mb_stripos($text, '不能单独使用音频', 0, 'UTF-8') !== false ||
            mb_stripos($text, '不能只传音频', 0, 'UTF-8') !== false ||
            mb_stripos($text, '同时有一个参考图片或参考视频', 0, 'UTF-8') !== false ||
            mb_stripos($text, '同时上传图片或视频参考', 0, 'UTF-8') !== false
        )) {
            return true;
        }
        return self::isH3Product($product);
    }
    private static function frameAndReferenceMutuallyExclusive(array $product, array $meta): bool
    {
        return MarketCatalogReadScope::derive('frameAndReferenceMutuallyExclusive:'.($product['id'] ?? ''), [$product, $meta],
            static fn(): array => ['value' => self::buildFrameAndReferenceMutuallyExclusive($product, $meta)])['value'];
    }

    private static function buildFrameAndReferenceMutuallyExclusive(array $product, array $meta): bool
    {
        $cap = self::arrayValue($meta['capabilities'] ?? []);
        $rules = self::arrayValue(self::arrayValue($meta['content_schema'] ?? [])['rules'] ?? []);
        foreach ([$meta, $cap, $rules] as $source) {
            foreach (['frame_and_reference_mutually_exclusive', 'frames_and_references_mutually_exclusive'] as $key) {
                $value = $source[$key] ?? null;
                if ($value === true || $value === 1 || in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes'], true)) {
                    return true;
                }
            }
        }
        $text = self::videoCapabilityDocText($meta, self::arrayValue($meta['params_schema'] ?? []));
        if ($text !== '' && (
            mb_stripos($text, '首尾帧模式与多模态参考模式互斥', 0, 'UTF-8') !== false ||
            mb_stripos($text, '不能同时出现 `first_frame` 或 `last_frame`', 0, 'UTF-8') !== false ||
            mb_stripos($text, '不能同时出现 first_frame 或 last_frame', 0, 'UTF-8') !== false ||
            mb_stripos($text, 'frame mode cannot be mixed with reference media', 0, 'UTF-8') !== false
        )) {
            return true;
        }
        // Wan 3.0 uses the same mutually-exclusive media contract documented
        // by the supplier: first/last-frame inputs cannot be mixed with
        // ordinary reference media. Keep this at the shared runtime boundary
        // so every caller is protected, not just the short-drama workbench.
        return self::isH3Product($product) || self::isWanThreeProduct($product);
    }
    private static function referenceAssetLimit(array $product, array $meta): int
    {
        $cap = self::arrayValue($meta['capabilities'] ?? []);
        foreach ([$meta, $cap] as $source) {
            foreach (['max_reference_assets', 'max_reference_asset_count', 'reference_asset_limit'] as $key) {
                if (isset($source[$key])) return max(0, (int)$source[$key]);
            }
        }
        return self::referenceLimit($product, $meta, 'image')
            + self::referenceLimit($product, $meta, 'video')
            + self::referenceLimit($product, $meta, 'audio');
    }
    private static function generationModes(array $product, array $meta): array
    {
        $modes=self::declaredGenerationModes($product,$meta);
        if (self::isGrokPerCallProduct($product)) $modes=array_values(array_diff($modes,['video_edit','audio_reference']));
        $overrides=MarketModelCapabilities::overrides($product);
        if(($overrides['supports_first_last_frame']??null)===false)$modes=array_values(array_diff($modes,['start_end']));
        if(array_key_exists('input_modes',$overrides))$modes=array_values(array_intersect($modes,$overrides['input_modes']));
        return $modes;
    }

    private static function declaredGenerationModes(array $product, array $meta): array
    {
        $contractModes = MarketGenerationMaterials::modes($meta);
        if ($contractModes !== []) return array_values(array_unique(array_column($contractModes, 'method')));
        $isH3 = self::isH3Product($product);
        if ($isH3 && self::hasImageAndAudioReferenceContent($meta)) {
            return self::schemaVideoCapabilities($meta)['generation_modes'];
        }
        $supportsStartEndFrames = self::supportsStartEndFrames($product);
        $cap = self::arrayValue($meta['capabilities'] ?? []);
        $configured = $meta['generation_modes'] ?? $cap['generation_modes'] ?? [];
        if (is_string($configured)) $configured = preg_split('~\s*[,|/]\s*~', $configured) ?: [];
        $configured = array_values(array_filter(array_map(static function ($value): string {
            if (is_array($value)) $value = $value['value'] ?? $value['code'] ?? $value['mode'] ?? '';
            $value = strtolower(trim((string)$value));
            return match ($value) {
                't2v', 'text', 'text2video', 'text-to-video' => 'text_to_video',
                'i2v', 'image', 'image2video', 'image-to-video', 'singleimage2video', 'single-image-to-video' => 'image_to_video',
                'frames2video', 'frames-to-video' => 'start_end',
                'mixed2video', 'mixed-to-video' => 'omni_reference',
                'reference_image', 'image-reference' => 'image_reference',
                'video_reference', 'video-reference', 'video_to_video', 'video-to-video', 'videoedit2video', 'video2video', 'video-edit-to-video' => 'video_edit',
                'audio2video', 'audio_to_video', 'audio-to-video', 'audio_reference', 'audio-reference' => 'audio_reference',
                default => $value,
            };
        }, (array)$configured)));
        $order = ['text_to_video', 'omni_reference', 'image_to_video', 'start_end', 'image_reference', 'video_edit', 'multi_frame', 'audio_reference'];
        // The market catalogue currently declares Wan 3.0 as text +
        // start/end only. Its provider contract additionally supports a
        // single first frame and the documented reference media types. Do not
        // let that incomplete catalogue hint hide supplier capabilities from
        // every app that uses the shared market runtime.
        if (self::isWanThreeProduct($product)) {
            return $order;
        }
        $declared = array_values(array_intersect($order, array_unique($configured)));
        if ($declared !== []) {
            if (!$supportsStartEndFrames) {
                $declared = array_values(array_diff($declared, ['start_end']));
            }
            if ($supportsStartEndFrames && !in_array('start_end', $declared, true)) {
                $declared[] = 'start_end';
            }
            if (in_array('omni_reference', $declared, true)
                && ($isH3 || self::referenceLimit($product, $meta, 'image') >= 2)) {
                $declared[] = 'multi_frame';
            }
            return array_values(array_filter($order, static fn(string $mode): bool => in_array($mode, $declared, true)));
        }
        $schemaModes = self::schemaVideoCapabilities($meta)['generation_modes'];
        if ($schemaModes !== []) {
            if (!$supportsStartEndFrames) {
                $schemaModes = array_values(array_diff($schemaModes, ['start_end']));
            }
            if ($supportsStartEndFrames && !in_array('start_end', $schemaModes, true)) {
                $schemaModes[] = 'start_end';
            }
            if (in_array('omni_reference', $schemaModes, true)
                && ($isH3 || self::referenceLimit($product, $meta, 'image') >= 2)) {
                $schemaModes[] = 'multi_frame';
            }
            return array_values(array_filter($order, static fn(string $mode): bool => in_array($mode, $schemaModes, true)));
        }
        if ($isH3) {
            return ['omni_reference', 'start_end', 'multi_frame'];
        }
        $configuredInputModes = $meta['input_modes'] ?? $cap['input_modes'] ?? [];
        if (is_string($configuredInputModes)) $configuredInputModes = preg_split('~\s*[,|/]\s*~', $configuredInputModes) ?: [];
        $declaredInputModes = [];
        foreach ((array)$configuredInputModes as $mode) {
            $value = is_array($mode) ? ($mode['value'] ?? $mode['code'] ?? '') : $mode;
            $value = strtolower(trim((string)$value));
            $value = match ($value) {
                't2v', 'text', 'text2video', 'text-to-video' => 'text_to_video',
                'i2v', 'image', 'image2video', 'image-to-video', 'singleimage2video', 'single-image-to-video' => 'image_to_video',
                'frames2video', 'frames-to-video' => 'start_end',
                'mixed2video', 'mixed-to-video' => 'omni_reference',
                'reference_image', 'image-reference' => 'image_reference',
                'video_reference', 'video-reference', 'video_to_video', 'video-to-video', 'videoedit2video', 'video2video', 'video-edit-to-video' => 'video_edit',
                'audio2video', 'audio_to_video', 'audio-to-video', 'audio_reference', 'audio-reference' => 'audio_reference',
                default => $value,
            };
            if (in_array($value, $order, true)) $declaredInputModes[] = $value;
        }
        $declaredInputModes = array_values(array_intersect($order, array_unique($declaredInputModes)));
        if ($declaredInputModes !== []) {
            if ($supportsStartEndFrames && !in_array('start_end', $declaredInputModes, true)) {
                $declaredInputModes[] = 'start_end';
            }
            return array_values(array_filter($order, static fn(string $mode): bool => in_array($mode, $declaredInputModes, true)));
        }
        $resourceType = (string)($product['resource_type'] ?? PowerMarketService::TYPE_MODEL);
        $inputModes = array_column(self::inputModes($resourceType, $product, $meta), 'value');
        $supported = [];
        if (in_array('text_to_video', $inputModes, true)) {
            $supported[] = 'text_to_video';
        }
        if (in_array('image_to_video', $inputModes, true) || in_array('image_reference', $inputModes, true)) {
            $supported[] = 'image_to_video';
        }
        if (in_array('image_reference', $inputModes, true)) {
            $supported[] = 'image_reference';
        }
        if (in_array('video_edit', $inputModes, true)) {
            $supported[] = 'video_edit';
        }
        foreach (['omni_reference', 'start_end', 'multi_frame'] as $mode) {
            if (in_array($mode, $inputModes, true)) $supported[] = $mode;
        }
        $assetTypes = self::supportedAssetTypes($product, $meta);
        if (in_array('image', $assetTypes, true)) $supported[] = 'image_reference';
        if (in_array('video', $assetTypes, true)) $supported[] = 'video_edit';
        if (in_array('audio', $assetTypes, true)) $supported[] = 'audio_reference';
        foreach (['omni_reference', 'multi_frame'] as $mode) {
            if (in_array($mode, $configured, true)) {
                $supported[] = $mode;
            }
        }
        if ($supportsStartEndFrames) {
            $supported[] = 'start_end';
        }
        return array_values(array_filter($order, static fn(string $mode): bool => in_array($mode, $supported, true)));
    }

    /** H3 and Wan 3.0 accept an image pair as the first and last frame. */
    private static function supportsStartEndFrames(array $product): bool
    {
        if (self::isH3Product($product) || self::isWanThreeProduct($product)) return true;
        $model = strtolower((string)($product['upstream_model_code'] ?? $product['model_code'] ?? ''));
        if (str_starts_with($model, 'veo3.1-')) return true;
        return (string)($product['resource_type'] ?? '') === PowerMarketService::TYPE_APP_API
            && in_array(strtolower((string)($product['upstream_app_code'] ?? '')),
                ['full_video', 'seedance', 'wan'], true);
    }

    private static function isWanThreeProduct(array $product): bool
    {
        if (($product['resource_type'] ?? '') === 'app_api') return false;
        try { return MarketGenerationAdapterRegistry::modelProtocol('video', $product) === 'wan_video_media_v1'; }
        catch (\InvalidArgumentException) { return false; }
    }

    /** First/last-frame adapters always need exactly two image inputs. */
    private static function advertisedReferenceLimit(array $product, array $meta, string $type): int
    {
        $limit = self::referenceLimit($product, $meta, $type);
        return $type === 'image' && self::supportsStartEndFrames($product) ? max(2, $limit) : $limit;
    }

    private static function advertisedReferenceAssetLimit(array $product, array $meta): int
    {
        $limit = self::referenceAssetLimit($product, $meta);
        return self::supportsStartEndFrames($product) ? max(2, $limit) : $limit;
    }
    private static function ratiosForSkus(array $skus, array $metadata): array
    {
        $sets = array_map(static fn(array $row): array => self::skuRatios($row), $skus);
        $ratios = $sets === [] ? [] : array_values(array_unique(array_merge(...$sets)));
        return $ratios !== [] ? $ratios : self::ratioOptions($metadata);
    }

    /**
     * The market catalog sometimes publishes a default ratio but omits the
     * selectable capability. Keep SKU/metadata contracts authoritative and
     * apply the narrow protocol fallback only when neither one declares ratios.
     */
    private static function ratioOptionsForProduct(array $product, array $skus, array $metadata): array
    {
        // Q4 derives the aspect ratio from its mandatory first frame.
        if (Q4VideoContract::matches($product)) return ['adaptive'];
        $ratios = self::ratiosForSkus($skus, $metadata);
        if (self::hasSkuRatioContract($skus) || self::hasMetadataRatioContract($metadata)) {
            return $ratios;
        }

        $fallback = self::protocolRatioFallback($product);
        return $fallback === [] ? $ratios : array_values(array_unique(array_merge($fallback, $ratios)));
    }

    private static function hasSkuRatioContract(array $skus): bool
    {
        foreach ($skus as $sku) {
            if (self::skuRatios($sku) !== []) {
                return true;
            }
        }
        return false;
    }

    private static function hasMetadataRatioContract(array $metadata): bool
    {
        $capabilities = self::arrayValue($metadata['capabilities'] ?? []);
        $schema = self::arrayValue($metadata['params_schema'] ?? []);
        $properties = self::arrayValue($schema['properties'] ?? []);
        $parameters = self::arrayValue($schema['parameters'] ?? $properties['parameters'] ?? []);
        $parameterProperties = self::arrayValue($parameters['properties'] ?? []);
        foreach ([
            $metadata['supported_ratios'] ?? null,
            $metadata['ratio_options'] ?? null,
            $metadata['ratios'] ?? null,
            $capabilities['supported_ratios'] ?? null,
            $capabilities['ratio_options'] ?? null,
        ] as $values) {
            if (self::ratioValues(['ratio_options' => $values]) !== []) {
                return true;
            }
        }
        foreach ([
            $schema['ratio'] ?? [],
            $schema['aspect_ratio'] ?? [],
            $properties['ratio'] ?? [],
            $properties['aspect_ratio'] ?? [],
            $parameters['ratio'] ?? [],
            $parameters['aspect_ratio'] ?? [],
            $parameterProperties['ratio'] ?? [],
            $parameterProperties['aspect_ratio'] ?? [],
        ] as $definition) {
            $definition = self::arrayValue($definition);
            foreach (['options', 'enum', 'values', 'allowed_values'] as $key) {
                if (self::ratioValues(['ratio_options' => $definition[$key] ?? null]) !== []) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function protocolRatioFallback(array $product): array
    {
        $model = strtolower(trim((string)($product['upstream_model_code'] ?? '')));
        if ($model === 'wan3.0-video') {
            return ['adaptive', '16:9', '4:3', '1:1', '3:4', '9:16'];
        }
        if (self::isFullVideoProduct($product)) {
            // Full Video uses the MiniMax H3-compatible v2 contract.
            return ['adaptive', '21:9', '16:9', '4:3', '1:1', '3:4', '9:16'];
        }
        return [];
    }
    private static function skuRatios(array $sku): array
    {
        $lockedRatio = self::skuRatio(self::arrayValue($sku['locked_params'] ?? []));
        if ($lockedRatio !== '') return [$lockedRatio];
        return self::ratioValues(self::arrayValue($sku['selectable_params'] ?? []));
    }
    private static function skuRatio(array $locked): string { return self::ratioValues($locked)[0] ?? ''; }
    private static function skuSupportsRatio(array $locked, array $selectable, string $ratio): bool
    {
        if ($ratio === '') return true;
        $lockedRatio = self::skuRatio($locked);
        if ($lockedRatio !== '') return strtolower($lockedRatio) === strtolower($ratio);
        $allowed = self::ratioValues($selectable);
        return $allowed === [] || in_array(strtolower($ratio), array_map('strtolower', $allowed), true);
    }
    private static function ratioValues(array $params): array
    {
        $values = [];
        $queue = [$params];
        while ($queue !== []) {
            $node = array_shift($queue);
            if (!is_array($node)) continue;
            foreach ($node as $key => $value) {
                $name = strtolower(str_replace(['_', '-', ' '], '', (string)$key));
                if (in_array($name, ['ratio', 'aspectratio', 'aspectratiooptions', 'size', 'ratios', 'ratiooptions', 'supportedratios'], true)) {
                    self::appendRatioValues($values, $value);
                }
                if (is_array($value)) {
                    $queue[] = $value;
                }
            }
        }
        return array_values(array_unique($values));
    }
    private static function appendRatioValues(array &$values, $value): void
    {
        if (is_array($value)) {
            foreach ($value as $item) self::appendRatioValues($values, $item);
            return;
        }
        $ratio = trim((string)$value);
        if (preg_match('/^\d+\s*:\s*\d+$/', $ratio) || in_array(strtolower($ratio), ['adaptive', 'auto'], true)) {
            $values[] = str_replace(' ', '', $ratio);
            return;
        }
        if (preg_match_all('/\d+\s*:\s*\d+|\badaptive\b|\bauto\b/i', $ratio, $matches)) {
            foreach ($matches[0] as $match) {
                $values[] = in_array(strtolower($match), ['adaptive', 'auto'], true) ? strtolower($match) : str_replace(' ', '', $match);
            }
        }
    }
    private static function concreteRatio(string $ratio): string
    {
        if (!preg_match('/^([1-9]\d{0,3})\s*:\s*([1-9]\d{0,3})$/', trim($ratio), $matches)) {
            return '';
        }
        return (int)$matches[1] . ':' . (int)$matches[2];
    }
    private static function concreteRatioOptions(array $ratios): array
    {
        $result = [];
        foreach ($ratios as $ratio) {
            $concrete = self::concreteRatio((string)$ratio);
            if ($concrete !== '' && !in_array($concrete, $result, true)) {
                $result[] = $concrete;
            }
        }
        return $result;
    }
    private static function requiresConcreteTextToVideoRatio(array $product, array $metadata): bool
    {
        foreach ([$metadata, self::arrayValue($metadata['capabilities'] ?? []), self::arrayValue($metadata['params_schema'] ?? [])] as $source) {
            foreach (['text_to_video_requires_concrete_ratio', 'ratio_required_for_text_to_video', 'require_concrete_ratio'] as $key) {
                $value = $source[$key] ?? null;
                if ($value === true || $value === 1 || in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes'], true)) {
                    return true;
                }
            }
        }
        return self::isH3Product($product) || self::isFullVideoProduct($product);
    }
    private static function isFullVideoProduct(array $product): bool
    {
        return strtolower(trim((string)($product['upstream_app_code'] ?? $product['app_code'] ?? ''))) === 'full_video';
    }
    private static function isH3Product(array $product): bool
    {
        if (($product['resource_type'] ?? '') === 'app_api') return false;
        try { return MarketGenerationAdapterRegistry::modelProtocol('video', $product) === 'h3_content_v1'; }
        catch (\InvalidArgumentException) { return false; }
    }
    private static function defaultConcreteTextToVideoRatio(array $skus, array $metadata): string
    {
        foreach ($skus as $sku) {
            $locked = self::arrayValue($sku['locked_params'] ?? self::arrayValue($sku['sku'] ?? [])['locked_params'] ?? []);
            $selectable = self::arrayValue($sku['selectable_params'] ?? self::arrayValue($sku['sku'] ?? [])['selectable_params'] ?? []);
            $lockedRatios = self::concreteRatioOptions(self::ratioValues($locked));
            if ($lockedRatios !== []) {
                return $lockedRatios[0];
            }
            $selectableRatios = self::concreteRatioOptions(self::ratioValues($selectable));
            if ($selectableRatios !== []) {
                return in_array('16:9', $selectableRatios, true) ? '16:9' : $selectableRatios[0];
            }
        }
        $metadataRatios = self::concreteRatioOptions(self::ratioOptions($metadata));
        return in_array('16:9', $metadataRatios, true) ? '16:9' : ($metadataRatios[0] ?? '16:9');
    }
    private static function assertTextToVideoRatio(array $market, array $request): void
    {
        $metadata = self::metadata($market['product']);
        if (!self::requiresConcreteTextToVideoRatio($market['product'], $metadata)) {
            return;
        }
        $assets = self::assets($request);
        if ($assets['image'] !== [] || $assets['video'] !== [] || $assets['audio'] !== []) {
            return;
        }
        $ratio = self::concreteRatio(self::value($request, ['ratio', 'aspect_ratio', 'size']));
        if ($ratio !== '') {
            return;
        }
        $fallback = self::defaultConcreteTextToVideoRatio([$market], $metadata);
        if ($fallback === '') {
            throw new Exception('H3 text-to-video requires a concrete aspect ratio.');
        }
    }
    private static function payloadRatio(array $snapshot, array $request, array $assets): string
    {
        $locked = self::arrayValue($snapshot['locked_params'] ?? []);
        $ratio = self::value($locked, ['ratio', 'aspect_ratio', 'size']) ?: self::value($request, ['ratio', 'aspect_ratio', 'size']);
        $isTextToVideo = $assets['image'] === [] && $assets['video'] === [] && $assets['audio'] === [];
        if (empty($snapshot['requires_concrete_text_to_video_ratio']) || !$isTextToVideo) {
            return $ratio;
        }
        $concrete = self::concreteRatio($ratio);
        if ($concrete !== '') {
            return $concrete;
        }
        $fallback = self::concreteRatio((string)($snapshot['default_text_to_video_ratio'] ?? ''));
        if ($fallback !== '') {
            return $fallback;
        }
        throw new Exception('H3 text-to-video requires a concrete aspect ratio.');
    }
    private static function ratioOptions(array $meta): array
    {
        $ratios = self::ratioValues($meta);
        if ($ratios !== []) return $ratios;
        $cap = self::arrayValue($meta['capabilities'] ?? []); $schema = self::arrayValue($meta['params_schema'] ?? []); $values = $meta['supported_ratios'] ?? $meta['ratio_options'] ?? $meta['ratios'] ?? $cap['supported_ratios'] ?? $cap['ratio_options'] ?? $schema['aspect_ratio']['options'] ?? []; if (is_string($values)) $values = preg_split('~\s*[,|/]\s*~', $values) ?: []; return array_values(array_filter(array_map('strval', (array)$values)));
    }
    private static function durationOptions(array $meta): array
    {
        $nativeDurations=[];
        foreach (MarketGenerationNativeContract::modes($meta) as $nativeMode=>$_) {
            $native=MarketGenerationNativeContract::schema($meta,(string)$nativeMode);
            $nativeDurations=array_merge($nativeDurations,MarketGenerationNativeContract::durationChoices($meta,(string)$nativeMode));
        }
        if ($nativeDurations!==[]) { $nativeDurations=array_values(array_unique($nativeDurations));sort($nativeDurations);return $nativeDurations; }
        $cap = self::arrayValue($meta['capabilities'] ?? []);
        $durationSchema = self::durationSchema($meta);
        $declared = MarketGenerationSchema::durationChoices($durationSchema);
        if ($declared !== []) return $declared;
        $minimum = (int)($durationSchema['minimum'] ?? $durationSchema['min'] ?? 0);
        $maximum = (int)($durationSchema['maximum'] ?? $durationSchema['max'] ?? 0);
        if ($minimum > 0 && $maximum >= $minimum && $maximum - $minimum <= 120) {
            return range($minimum, $maximum);
        }
        $durations = [];
        foreach ([
            $meta['supported_durations'] ?? null,
            $meta['duration_options'] ?? null,
            $meta['durations'] ?? null,
            $cap['supported_durations'] ?? null,
            $cap['duration_options'] ?? null,
            $cap['durations'] ?? null,
            $durationSchema['options'] ?? null,
            $durationSchema['enum'] ?? null,
            $durationSchema['values'] ?? null,
            $durationSchema['allowed_values'] ?? null,
            $durationSchema['description'] ?? null,
        ] as $values) {
            if ($values === null || $values === [] || $values === '') {
                continue;
            }
            foreach (is_array($values) ? $values : [$values] as $item) {
                self::appendDurationOptions($durations, $item);
            }
        }
        $durations = array_values(array_unique($durations));
        sort($durations);
        return $durations;
    }

    private static function durationOptionsForProduct(array $product, array $meta): array
    {
        if(MarketGenerationReviewedContract::selected($meta)!==null)return self::durationOptions($meta);
        if (strtolower(trim((string)($product['upstream_model_code'] ?? ''))) === 'wan3.0-video') {
            return range(self::WAN_THREE_MIN_DURATION_SECONDS, self::WAN_THREE_MAX_DURATION_SECONDS);
        }
        return self::durationOptions($meta);
    }

    private static function durationSchema(array $meta): array
    {
        $schema = self::arrayValue($meta['params_schema'] ?? []);
        $properties = self::arrayValue($schema['properties'] ?? []);
        $definition = self::arrayValue(
            $schema['duration']
                ?? $schema['seconds']
                ?? $schema['video_duration']
                ?? $properties['duration']
                ?? $properties['seconds']
                ?? $properties['video_duration']
                ?? []
        );
        if ($definition !== []) {
            return $definition;
        }

        // Structured model contracts wrap provider parameters in an object.
        // Wan 3.0 currently publishes its default only in that object's example.
        $parameters = self::arrayValue($schema['parameters'] ?? $properties['parameters'] ?? []);
        $parameterProperties = self::arrayValue($parameters['properties'] ?? []);
        $definition = self::arrayValue(
            $parameters['duration']
                ?? $parameters['seconds']
                ?? $parameters['video_duration']
                ?? $parameterProperties['duration']
                ?? $parameterProperties['seconds']
                ?? $parameterProperties['video_duration']
                ?? []
        );
        if ($definition !== []) {
            return $definition;
        }

        $example = self::arrayValue($parameters['example'] ?? []);
        foreach (['duration', 'seconds', 'video_duration'] as $key) {
            if (isset($example[$key]) && is_numeric($example[$key]) && (int)$example[$key] > 0) {
                return ['default' => (int)$example[$key]];
            }
        }
        return [];
    }

    private static function defaultDurationOption(array $meta, array $durations): int
    {
        $schema = self::durationSchema($meta);
        foreach ([$meta['default_duration'] ?? null, $schema['default'] ?? null, $schema['value'] ?? null] as $value) {
            if (!is_numeric($value)) {
                continue;
            }
            $duration = (int)$value;
            if ($duration < 0 && !in_array($duration,$durations,true)) continue;
            if ($durations === [] || in_array($duration, $durations, true)) {
                return $duration;
            }
        }
        return (int)($durations[0] ?? 0);
    }

    private static function durationOptionsFromParams(array $params): array
    {
        $durations = [];
        $queue = [$params];
        while ($queue !== []) {
            $node = array_shift($queue);
            if (!is_array($node)) continue;
            foreach ($node as $key => $value) {
                $name = strtolower(str_replace(['_', '-', ' '], '', (string)$key));
                if (in_array($name, ['duration', 'durations', 'durationoptions', 'seconds', 'videoduration', 'supporteddurations'], true)) {
                    self::appendDurationOptions($durations, $value);
                }
                if (is_array($value)) $queue[] = $value;
            }
        }
        $durations = array_values(array_unique($durations));
        sort($durations);
        return $durations;
    }
    private static function appendDurationOptions(array &$durations, $value): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                self::appendDurationOptions($durations, $item);
            }
            return;
        }
        $value = trim((string)$value);
        if ($value === '') {
            return;
        }
        if (preg_match_all('/(?<![-\d])(\d{1,3})\s*(?:-|~|～|至|到)\s*(\d{1,3})(?!\d)/u', $value, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $match) {
                $start = (int)$match[1];
                $end = (int)$match[2];
                if ($start > 0 && $end >= $start && $end - $start <= 120) {
                    $durations = array_merge($durations, range($start, $end));
                }
            }
            return;
        }
        if (preg_match_all('/(?<![-\d])\d{1,3}(?!\d)/', $value, $matches)) {
            foreach ($matches[0] as $duration) {
                if ((int)$duration > 0) {
                    $durations[] = (int)$duration;
                }
            }
        }
    }
    /** Price the normalized request that will be submitted, retaining model selection fields. */
    private static function billingRequest(array $selection, array $request): array
    {
        return array_replace($selection, $request);
    }

    private static function quantity(array &$market, array $selection, ?PreparedMarketGeneration $prepared = null): float
    {
        $locked = self::arrayValue($market['sku']['locked_params'] ?? []);
        $unit = strtolower(self::billingUnit((array)($market['product'] ?? []), (array)$market['sku']));
        $meter = self::isTokenSku($market['sku']) ? MarketGenerationMeter::tokenContract($market['sku']) : MarketGenerationMeter::contract($market['sku']);
        if (MarketGenerationMeter::boundedToken($meter)) return (float)$meter['maximum_quantity'];
        if (MarketGenerationMeter::isExplicit($meter)) {
            $market['billing_meter'] = $meter;
            $native = $prepared?->nativeInput ?? (MarketGenerationMaterials::modes(self::metadata($market['product'])) !== []
                ? MarketGenerationRequest::payload(self::snapshot($market, 1), $selection) : $selection);
            $market['meter_context'] = $prepared?->meterContext ?? MarketGenerationMeter::context($meter, $native);
            if ($meter['basis'] === 'call') return 1;
            if ($meter['basis'] === 'input') return MarketGenerationMedia::seconds($native);
            if (in_array($meter['basis'], ['output', 'output_plus_video', 'output_plus_max_video'], true)) $unit = 'output_second';
        }
        $lockedDuration = self::duration($locked);
        if (self::isDurationBillingUnit($unit)) {
            if ($lockedDuration <= 0 && array_key_exists('duration',$selection) && (int)$selection['duration']<=0 && MarketGenerationMaterials::modes(self::metadata($market['product']))!==[]) {
                $durations=array_filter(self::durationOptions(self::metadata($market['product'])),static fn($duration)=>$duration>0);
                if ($durations!==[]) return max($durations);
            }
            $metadata=self::metadata($market['product']);
            if (MarketGenerationMaterials::modes($metadata)!==[] || (MarketGenerationMeter::isExplicit($meter) && $prepared !== null)) {
                $native=$prepared?->nativeInput ?? MarketGenerationRequest::payload(self::snapshot($market,1),$selection);
                if ($unit==='input_second') return max(1,MarketGenerationMedia::seconds($native));
                foreach ([$native, self::arrayValue($native['parameters'] ?? [])] as $parameters) {
                    $seconds=(float)($parameters['duration'] ?? $parameters['seconds'] ?? $parameters['video_duration'] ?? 0);
                    if (is_finite($seconds) && $seconds>0) return max(1,$seconds);
                    if (isset($parameters['num_frames'],$parameters['frames_per_second']) && (float)$parameters['frames_per_second']>0) return max(1,(float)$parameters['num_frames']/(float)$parameters['frames_per_second']);
                }
                // The upstream meter estimates an unspecified generated clip at 60 seconds.
                // This is an estimate, never a duration sent to the model or a hard limit;
                // the actual measured receipt is mandatory for final settlement.
                return max(1,MarketGenerationMedia::seconds($native,true));
            }
            return max(1, $lockedDuration ?: self::requestedDuration($selection));
        }
        // Per-call SKU pricing is one submitted request regardless of a model
        // parameter such as duration or n in its locked request contract.
        return 1;
    }
    private static function requestedDuration(array $selection): int
    {
        foreach (['duration', 'seconds', 'video_duration'] as $key) {
            if (isset($selection[$key]) && is_numeric($selection[$key]) && (int)$selection[$key] > 0) {
                return (int)$selection[$key];
            }
        }
        return 1;
    }
    private static function isDurationBillingUnit(string $unit): bool
    {
        return preg_match('/(?:^|_)(?:input_|output_)?(?:second|seconds|sec)(?:$|_)/', $unit) === 1;
    }
    private static function isTokenSku(array $sku): bool { return str_contains(strtolower((string)($sku['usage_unit'] ?? '')), 'token'); }
    private static function isDeferredUsageSku(array $sku): bool
    {
        if (!self::isTokenSku($sku)) return false;
        if (!MarketGenerationMeter::hasDeclaration($sku)) return true;
        return !MarketGenerationMeter::boundedToken(MarketGenerationMeter::tokenContract($sku));
    }
    private static function isTokenSnapshot(array $snapshot): bool { return str_contains(strtolower((string)($snapshot['usage_unit'] ?? '')), 'token'); }
    private static function priceForQuantity(float $unitPrice, float $quantity, array $snapshot): float
    {
        return MarketGenerationMeter::price($unitPrice, $quantity, $snapshot);
    }
    private static function billingUnit(array $product, array $sku): string
    {
        return trim((string)($sku['usage_unit'] ?? '')) ?: 'per_call';
    }
    private static function billingUnitSize(array $product, array $sku): float
    {
        return max(1, (float)($sku['usage_unit_size'] ?? 1));
    }
    private static function isGrokPerCallProduct(array $product): bool
    {
        return (string)($product['resource_type'] ?? '') === PowerMarketService::TYPE_APP_API
            && strtolower(trim((string)($product['upstream_app_code'] ?? ''))) === 'grok_video';
    }
    private static function lockedQuantity(array $locked): float { foreach (['quantity','billing_quantity','usage_quantity','tokens','duration'] as $key) if (isset($locked[$key]) && is_numeric($locked[$key]) && (float)$locked[$key] > 0) return (float)$locked[$key]; return 0; }
    private static function resolution(array $locked): string { return (string)($locked['resolution'] ?? $locked['quality'] ?? $locked['size'] ?? ''); }
    private static function duration(array $locked): int { foreach (['duration','seconds','video_duration'] as $key) if (isset($locked[$key]) && is_numeric($locked[$key])) return max(0, (int)$locked[$key]); return 0; }
    private static function hasConfigurableDurationSku(array $skus): bool { foreach ($skus as $sku) if ((int)($sku['duration'] ?? 0) === 0) return true; return false; }
    private static function preferredSupportedDuration(array $product, int $duration, array $metadata = []): int
    {
        $durations = self::durationOptionsForProduct($product, $metadata ?: self::metadata($product));
        if ($durations === []) {
            return max(0, $duration);
        }

        sort($durations);
        $requested = max(0, $duration);
        if ($requested <= 0) {
            return (int)$durations[0];
        }

        // Never shorten the narrative beat when a provider publishes a
        // discrete duration set: use the first supported value that can hold
        // it. This turns a 2–3s storyboard beat into a provider's 4s minimum
        // instead of rejecting it before the task is created.
        foreach ($durations as $supported) {
            if ((int)$supported >= $requested) {
                return (int)$supported;
            }
        }

        // Providers cannot render beyond their published maximum. Clamp to
        // that maximum so every shared caller follows the same contract.
        return (int)end($durations);
    }
    private static function displayName(array $product): string
    {
        if ((string)($product['resource_type'] ?? '') !== PowerMarketService::TYPE_APP_API) {
            return (string)($product['name'] ?? '视频模型');
        }
        if (!empty($product['display_name_overridden'])) {
            return (string)($product['name'] ?? '视频生成');
        }
        return match (strtolower((string)($product['upstream_app_code'] ?? ''))) {
            'seedance' => 'Seedance 2.0',
            'seedance2_pro' => 'Seedance 2.0 Pro',
            'wan' => 'Wan 视频生成',
            'happy_horse' => 'Happy Horse',
            default => preg_replace('/\s*\/\s*(?:创建|提交).*/u', '', (string)($product['name'] ?? '视频生成')) ?: '视频生成',
        };
    }
    private static function productDescription(array $product, array $metadata = []): string
    {
        foreach ([
            $product['description'] ?? '',
            $metadata['description'] ?? '',
            $metadata['model_description'] ?? '',
            $metadata['app_description'] ?? '',
            $metadata['summary'] ?? '',
            $metadata['introduction'] ?? '',
        ] as $value) {
            $description = trim((string)$value);
            if ($description === '' || preg_match('/^market_(?:video|image|audio|text|app)(?:_|:)/i', $description) === 1) {
                continue;
            }
            return $description;
        }
        return '';
    }
    private static function resourceType(array $selection): string { $value = (string)($selection['resource_type'] ?? ''); if (in_array($value, [PowerMarketService::TYPE_MODEL, PowerMarketService::TYPE_APP_API], true)) return $value; $model = implode('|', array_map('strval', [$selection['model_id'] ?? '', $selection['channel'] ?? ''])); return str_contains($model, 'market_video_app:') ? PowerMarketService::TYPE_APP_API : PowerMarketService::TYPE_MODEL; }
    private static function optionId(string $type, array $product): string { return $type === PowerMarketService::TYPE_MODEL ? 'market_video_model:' . (int)$product['id'] : 'market_video_app:' . (string)$product['upstream_app_code'] . ':' . (int)$product['id']; }
    private static function unavailableOption(string $type, array $product, string $reason): array
    {
        $category = $type === PowerMarketService::TYPE_APP_API
            ? PowerMarketService::appCategory($product)
            : ['id' => 0, 'code' => 'video', 'name' => '视频生成'];
        $id = self::optionId($type, $product);
        return [
            'id' => $id,
            'value' => $id,
            'channel_code' => $id,
            ...MarketModelSource::product($product),
            'market_product_id' => (int)$product['id'],
            'resource_type' => $type,
            'resource_type_label' => $type === PowerMarketService::TYPE_APP_API ? '应用 API' : '模型 API',
            'category_id' => (int)($category['id'] ?? 0),
            'category_code' => (string)($category['code'] ?? 'video'),
            'category_name' => (string)($category['name'] ?? '视频生成'),
            'name' => (string)($product['name'] ?? ''),
            'description' => self::productDescription($product, self::metadata($product)),
            'display_icon' => (string)($product['display_icon'] ?? ''),
            'app_code' => (string)($product['upstream_app_code'] ?? ''),
            'api_code' => (string)($product['upstream_api_code'] ?? ''),
            'model_code' => (string)($product['upstream_model_code'] ?? ''),
            'skus' => [],
            'qualities' => [],
            'status' => 0,
            'enabled' => false,
            'available' => false,
            'unavailable_reason' => trim($reason) ?: 'No sellable video runtime option',
            'sort' => (int)($product['id'] ?? 0),
        ];
    }
    private static function productId(array $selection): int { $value = self::intSelection($selection, ['market_product_id']); if ($value > 0) return $value; foreach ([$selection['model_id'] ?? '', $selection['video_model_id'] ?? '', $selection['channel'] ?? '', self::arrayValue($selection['params'] ?? [])['model_id'] ?? ''] as $value) if (preg_match('/^market_video_(?:model|app):(?:[a-z_]+:)?(\d+)$/', (string)$value, $m)) return (int)$m[1]; return 0; }
    private static function intSelection(array $selection, array $keys): int { $nested = self::arrayValue($selection['params'] ?? []); foreach ($keys as $key) { $value = $selection[$key] ?? $nested[$key] ?? 0; if (is_string($value)) $value = preg_replace('/^market_sku:/', '', $value); if ((int)$value > 0) return (int)$value; } return 0; }
    private static function value(array $source, array $keys): string { $nested = self::arrayValue($source['params'] ?? []); foreach ($keys as $key) { $value = trim((string)($source[$key] ?? $nested[$key] ?? '')); if ($value !== '') return $value; } return ''; }
    private static function withoutDuration(array $selection): array
    {
        unset($selection['duration'], $selection['seconds'], $selection['video_duration']);
        if (isset($selection['params'])) {
            $selection['params'] = self::arrayValue($selection['params']);
            unset($selection['params']['duration'], $selection['params']['seconds'], $selection['params']['video_duration']);
        }
        return $selection;
    }
    private static function withoutSku(array $selection): array
    {
        unset($selection['market_sku_id'], $selection['sku_id']);
        if (isset($selection['params'])) {
            $selection['params'] = self::arrayValue($selection['params']);
            unset($selection['params']['market_sku_id'], $selection['params']['sku_id']);
        }
        return $selection;
    }
    private static function inputMode(array $selection): string
    {
        $assets = self::assets($selection);
        $method = strtolower(trim((string)($selection['generation_method'] ?? $selection['generationMethod'] ?? '')));
        if ($method === 'text_to_video') return 'text_to_video';
        if ($method === 'video_edit') return 'video_edit';
        if ($method === 'audio_reference') return 'audio_reference';
        if ($method === 'omni_reference') {
            if ($assets['video'] !== []) return 'video_edit';
            if ($assets['image'] !== []) return 'image_reference';
            if ($assets['audio'] !== []) return 'audio_reference';
            return 'text_to_video';
        }
        if (in_array($method, ['image_to_video', 'image_reference', 'start_end', 'multi_frame'], true)) {
            return 'image_reference';
        }
        if ($assets['video'] !== []) return 'video_edit';
        if ($assets['audio'] !== []) return 'audio_reference';
        if ($assets['image'] !== []) return 'image_reference';
        return 'text_to_video';
    }
    private static function skuInputMode(array $locked): string
    {
        $declared = match ($locked['_generation_protocol'] ?? '') {
            'wan_edit_v1'=>'video_edit', 'wan_reference_v1'=>'image_reference', 'wan_text_v1'=>'text_to_video', default=>null,
        };
        if ($declared !== null) return $declared;
        $model = strtolower((string)($locked['model'] ?? ''));
        if ($model === 'grok-imagine-video-1.5') return 'image_reference';
        if (str_contains($model, 'a2v') || str_contains($model, 'audio2video') || str_contains($model, 'audio-to-video')) return 'audio_reference';
        if (str_contains($model, 'videoedit') || str_contains($model, 'video-2-video')) return 'video_edit';
        if (str_contains($model, 'r2v') || str_contains($model, 'i2v') || str_contains($model, 'image-2-video') || str_contains($model, 'reference')) return 'image_reference';
        if ($model === 'seedance2_pro' || str_contains($model, 'seedance2_pro')) return 'image_reference';
        return 'text_to_video';
    }
    private static function seedanceVideoInputVariant(array $locked): bool
    {
        $variant = strtolower(trim((string)($locked['_pricing_variant'] ?? $locked['pricing_variant'] ?? '')));
        return str_contains(str_replace(['_', '-', ' '], '', $variant), 'withvideo');
    }
    private static function contractSkuMatches(array $product, array $locked, array $selection, string $skuMode, string $mode): bool
    {
        $metadata = self::metadata($product);
        if(MarketOwnedPlatformContractRules::applies(['model_code'=>$product['upstream_model_code']??'',
            'channel_code'=>$product['upstream_channel_code']??'','market_metadata'=>$metadata],'wan_video_media_v1')){
            try{MarketOwnedPlatformContractRules::normalizeVideoBusinessSelection($metadata,$selection,$locked);}
            catch(\InvalidArgumentException){return false;}
        }
        if (($product['resource_type'] ?? '') !== 'model' || MarketGenerationMaterials::modes($metadata) === []) return self::skuSupportsInputMode($skuMode, $mode, $product, $locked);
        // Product fallback checks every SKU against the same material request.
        // Resolve that request once within catalogue discovery, independently of SKU locks.
        $inputs = MarketCatalogReadScope::derive('video_material_selection', [$metadata, $selection], static fn(): array => [
            'native_mode' => MarketGenerationMaterials::select($metadata, $selection)['native_mode'] ?? '',
            'billing' => MarketGenerationMaterials::billingInputs($metadata, $selection),
        ]);
        if (!empty($locked['generation_type']) && $locked['generation_type'] !== $inputs['native_mode']) return false;
        $billingInputs = $inputs['billing'];
        foreach ($locked as $key=>$value) {
            if (is_array($value) || is_object($value)) continue;
            if (array_key_exists($key,$billingInputs) && (bool)$value !== $billingInputs[$key]) return false;
            if (str_starts_with($key,'_') || !array_key_exists($key,(array)($selection['provider_params'] ?? []))) continue;
            if (strcasecmp((string)$value,(string)$selection['provider_params'][$key]) !== 0) return false;
        }
        return true;
    }

    private static function skuSupportsInputMode(string $skuMode, string $requestedMode, array $product, array $locked): bool
    {
        if (Q4VideoContract::matches($product)) return $requestedMode === 'image_reference';
        if (self::isH3Product($product)) {
            return in_array($requestedMode, self::generationModes($product, self::metadata($product)), true);
        }
        // Wan 3.0's model API prices by resolution and duration, not by
        // reference modality. Its market SKUs are labelled text-to-video,
        // while the same SKU accepts image, video and audio reference media.
        if (self::isWanThreeProduct($product)) {
            return in_array($requestedMode, ['text_to_video', 'image_reference', 'video_edit', 'audio_reference'], true);
        }
        $app = strtolower((string)($product['upstream_app_code'] ?? ''));
        if ($app === 'wan') {
            try { $protocol = MarketGenerationAdapterRegistry::applicationProtocol('wan', ['locked_params'=>$locked,
                'source_payload'=>$product['source_payload'] ?? []]); }
            catch (\InvalidArgumentException) { return false; }
            $declared = match ($protocol) {
                'wan_edit_v1'=>'video_edit', 'wan_reference_v1'=>'image_reference', 'wan_text_v1'=>'text_to_video', default=>null,
            };
            if ($declared !== null) return $requestedMode === $declared;
        }
        if ($app === 'grok_video' && strtolower((string)($locked['model'] ?? '')) === 'grok-imagine-video-1.5') {
            return $requestedMode === 'image_reference';
        }
        if (in_array($app, ['happy_horse', 'grok_video', 'full_video', 'seedance2_pro'], true)) {
            $modes = self::generationModes($product, self::metadata($product));
            return in_array($requestedMode, $modes, true) || $skuMode === $requestedMode;
        }
        if ($app === 'seedance') {
            return self::seedanceVideoInputVariant($locked)
                ? $requestedMode === 'video_edit'
                : in_array($requestedMode, ['text_to_video', 'image_reference'], true);
        }
        // Model API video SKUs without a mode-lock use one price for text and
        // image-reference calls. App API SKU rows must declare an explicit
        // model variant (for example wan2.7-r2v) before image input is allowed.
        if ($requestedMode === 'image_reference' && $skuMode === 'text_to_video'
            && (string)($product['resource_type'] ?? '') === PowerMarketService::TYPE_MODEL
            && trim((string)($locked['model'] ?? '')) === '') return true;
        return $skuMode === $requestedMode;
    }
    /** Do not advertise a provider capability that no currently sellable SKU can price. */
    private static function sellableGenerationModes(array $product, array $metadata, array $skus): array
    {
        if (MarketGenerationMaterials::modes($metadata) !== []) {
            return array_values(array_filter(self::generationModes($product, $metadata), static function ($method) use ($metadata,$skus): bool {
                foreach (MarketGenerationMaterials::modes($metadata) as $mode) {
                    if ($mode['method'] !== $method) continue;
                    foreach ($skus as $sku) {
                        $locked = self::arrayValue($sku['locked_params'] ?? []);
                        if (empty($locked['generation_type']) || $locked['generation_type'] === $mode['native_mode']) return true;
                    }
                }
                return false;
            }));
        }
        $inputModes = [
            'text_to_video'=>['text_to_video'],
            'image_to_video'=>['image_reference'],
            'start_end'=>['image_reference'],
            'image_reference'=>['image_reference'],
            'multi_frame'=>['image_reference'],
            'video_edit'=>['video_edit'],
            'audio_reference'=>['audio_reference'],
            'omni_reference'=>['image_reference','video_edit','audio_reference'],
        ];
        return array_values(array_filter(self::generationModes($product,$metadata), static function (string $mode) use ($product,$skus,$inputModes): bool {
            foreach ($skus as $sku) {
                foreach ($inputModes[$mode]??[] as $inputMode) {
                    if (self::skuSupportsInputMode((string)($sku['input_mode']??''),$inputMode,$product,(array)($sku['locked_params']??[]))) return true;
                }
            }
            return false;
        }));
    }
    private static function selectionKey(array $market): string { return (string)$market['product']['id'] . ':' . (string)$market['sku']['id']; }
    private static function metadata(array $product): array
    {
        return MarketCatalogReadScope::derive('video_metadata', $product, static fn(): array => self::buildMetadata($product));
    }

    private static function referenceVideoDurationLimits(array $product, array $metadata): array
    {
        return MarketReferenceVideoDuration::limits($metadata, (string)($product['upstream_model_code'] ?? ''),
            (string)($product['upstream_app_code'] ?? ''), (string)($product['upstream_api_code'] ?? ''));
    }

    private static function buildMetadata(array $product): array
    {
        $source = self::arrayValue($product['source_payload'] ?? []);
        $raw = self::arrayValue($source['raw'] ?? []);
        $metadata = self::arrayValue($source['market_metadata'] ?? []);
        $metadata = MarketGenerationSourceIdentity::metadata($product,$metadata);
        foreach ([self::arrayValue($source['resource'] ?? []), self::arrayValue($raw['resource'] ?? [])] as $resource) {
            $metadata = array_merge($resource, $metadata);
            $metadata['capabilities'] = array_merge(self::arrayValue($resource['capabilities'] ?? []), self::arrayValue($metadata['capabilities'] ?? []));
        }
        $metadata = self::inheritReferenceModelMetadata($product, $metadata);
        foreach ([
            'supported_ratios', 'ratio_options', 'ratios', 'aspect_ratio',
            'supported_durations', 'duration_options', 'durations',
            'default_params',
            'supported_asset_types', 'input_modes', 'generation_modes',
            'supports_first_last_frame', 'supports_reference_images',
            'supports_vision', 'supports_reasoning',
            'max_reference_images', 'max_reference_audios', 'max_reference_videos',
            'max_reference_assets', 'reference_video_duration_limits',
        ] as $field) {
            if (!array_key_exists($field, $metadata) && array_key_exists($field, $source)) {
                $metadata[$field] = $source[$field];
            }
            if (!array_key_exists($field, $metadata) && array_key_exists($field, $raw)) {
                $metadata[$field] = $raw[$field];
            }
        }

        // Application catalogues commonly publish duration/ratio choices in
        // pricing_v2.attributes rather than capability metadata. Preserve
        // those upstream-declared values so the runtime can build selectable
        // SKUs without inventing provider defaults.
        foreach ([self::arrayValue($metadata['pricing_v2'] ?? []), self::arrayValue($source['pricing_v2'] ?? []), self::arrayValue($raw['pricing_v2'] ?? [])] as $pricing) {
            foreach ((array)($pricing['attributes'] ?? []) as $attribute) {
                if (!is_array($attribute)) {
                    continue;
                }
                $code = strtolower(str_replace(['-', ' ', '_'], '', (string)($attribute['code'] ?? $attribute['name'] ?? '')));
                $options = $attribute['options'] ?? $attribute['enum'] ?? $attribute['values'] ?? [];
                if ($options === [] || $options === null) {
                    continue;
                }
                if (in_array($code, ['duration', 'durations', 'durationoptions', 'seconds', 'videoduration'], true)
                    && empty($metadata['supported_durations'])) {
                    $metadata['supported_durations'] = $options;
                }
                if (in_array($code, ['ratio', 'ratios', 'ratiooptions', 'aspectratio', 'aspectratiooptions', 'sizeratio'], true)
                    && empty($metadata['supported_ratios'])) {
                    $metadata['supported_ratios'] = $options;
                }
            }
        }
        return MarketModelCapabilities::applyMetadata($product, MarketGenerationReviewedContract::attachProduct($product,Q4VideoContract::metadata($product, $metadata),'video'));
    }
    private static function inheritReferenceModelMetadata(array $product, array $metadata): array
    {
        if ((string)($product['resource_type'] ?? '') !== PowerMarketService::TYPE_APP_API) {
            return $metadata;
        }
        $app = strtolower(trim((string)($product['upstream_app_code'] ?? $product['app_code'] ?? '')));
        $referenceModel = match ($app) {
            'grok_video' => 'grok-video',
            default => '',
        };
        if ($referenceModel === '') {
            return $metadata;
        }
        $reference = self::referenceModelMetadata($referenceModel);
        if ($reference === []) {
            return $metadata;
        }
        foreach ([
            'params_schema',
            'default_params',
            'supported_ratios',
            'ratio_options',
            'ratios',
            'aspect_ratio',
            'supported_durations',
            'duration_options',
            'durations',
            'input_modes',
            'generation_modes',
            'supported_asset_types',
            'content_schema',
        ] as $field) {
            if (empty($metadata[$field]) && !empty($reference[$field])) {
                $metadata[$field] = $reference[$field];
            }
        }
        $metadata['capabilities'] = array_merge(
            self::arrayValue($reference['capabilities'] ?? []),
            self::arrayValue($metadata['capabilities'] ?? [])
        );
        return $metadata;
    }
    private static function referenceModelMetadata(string $modelCode): array
    {
        static $cache = [];
        $modelCode = trim($modelCode);
        if ($modelCode === '') {
            return [];
        }
        if (array_key_exists($modelCode, $cache)) {
            return $cache[$modelCode];
        }
        $product = PowerMarketProduct::where([
            'resource_type' => PowerMarketService::TYPE_MODEL,
            'model_type' => 'video',
            'upstream_model_code' => $modelCode,
            'status' => 1,
        ])->order(['id' => 'desc'])->find();
        if (empty($product)) {
            return $cache[$modelCode] = [];
        }
        return $cache[$modelCode] = self::metadata($product->toArray());
    }
    private static function requestSummary(array $request): array { $assets = self::assets($request); return ['prompt_length' => mb_strlen((string)($request['prompt'] ?? '')), 'duration' => (int)($request['duration'] ?? 0), 'resolution' => self::value($request, ['resolution','quality']), 'reference_images' => count($assets['image']), 'reference_videos' => count($assets['video']), 'reference_audios' => count($assets['audio'])]; }
    private static function usage(array $response, float $quantity, array $snapshot = []): array
    {
        $root = self::root($response);
        $result = self::arrayValue($root['result'] ?? $root['Result'] ?? []);
        $usage = self::arrayValue($root['usage'] ?? $response['usage'] ?? $result['usage'] ?? $result['Usage'] ?? []);
        $actual = self::isTokenSnapshot($snapshot)
            ? self::tokenUsage($snapshot, $response)
            : (self::openPlatformSettlementQuantity($snapshot,$response) ?? 0.0);
        return ['actual_quantity' => $actual, 'submitted_quantity' => $quantity, 'upstream_usage' => $usage];
    }
    private static function tokenUsage(array $snapshot, array $response): float
    {
        $meter=(array)($snapshot['billing_meter'] ?? []);
        return MarketGenerationMeter::boundedToken($meter)
            ? MarketUsageSettlementService::boundedTokenUsage($response,$meter)
            : MarketUsageSettlementService::tokenUsage($response);
    }
    private static function settlementQuantity(array $snapshot, float $submitted, array $usage): float
    {
        $unit = strtolower((string)($snapshot['usage_unit'] ?? ''));
        $actual = (float)($usage['actual_quantity'] ?? 0);
        // Fixed-call SKUs are always settled as one submitted call. Only
        // measured second/token SKUs can change the reserved quantity.
        if ($actual > 0 && (isset($snapshot['billing_meter']) || str_contains($unit, 'second') || str_contains($unit, 'sec') || str_contains($unit, 'token'))) {
            return max(1, $actual);
        }
        return $submitted;
    }
    /** Pricing-only reuse for the raw protocol gateway, without changing its payload. */
    public static function openPlatformSettlementQuantity(array $snapshot, array $response): ?float
    {
        $fullNative=MarketFullVideoBilling::frozenNativeUnits($snapshot);
        if($fullNative!==null)return (float)$fullNative;
        $unit = strtolower((string)($snapshot['usage_unit'] ?? ''));
        if ($unit === 'per_call') return 1.;
        if (self::isTokenSnapshot($snapshot)) {
            $tokens = self::tokenUsage($snapshot, $response);
            return $tokens > 0 ? $tokens : null;
        }
        if (isset($snapshot['billing_meter'])) {
            $basis = $snapshot['billing_meter']['basis'];
            if ($basis === 'call') return 1.;
            $unit = $basis === 'input' ? 'input_second' : 'output_second';
        }
        if (!in_array($unit, ['input_second','output_second','second','seconds','sec'], true)) return null;
        $root = self::root($response);
        $result = self::arrayValue($root['result'] ?? $root['Result'] ?? []);
        $usage = self::arrayValue($root['usage'] ?? $response['usage'] ?? $result['usage'] ?? $result['Usage'] ?? []);
        $specific = $unit === 'input_second' ? ['input_seconds','input_duration','input_video_duration'] : ['output_seconds','output_duration','output_video_duration'];
        if (in_array($unit, ['second','seconds','sec'], true)) $specific = ['output_seconds','output_duration','output_video_duration'];
        foreach (array_merge($specific, ['duration','seconds']) as $field) {
            foreach ([$usage, $result, $root, $response] as $source) {
                $value = $source[$field] ?? null;
                if (is_numeric($value) && is_finite((float)$value) && (float)$value > 0) return (float)$value;
            }
        }
        // Only input seconds are known from the accepted input; output requires a receipt.
        $submitted = (float)($snapshot['quantity'] ?? 0);
        return $unit === 'input_second' && $submitted > 0 ? $submitted : null;
    }
    private static function root(array $data): array { return self::arrayValue($data['data'] ?? $data); }
    private static function status(array $data): string { $root = self::root($data); return strtolower((string)($data['status'] ?? $data['state'] ?? $root['status'] ?? $root['state'] ?? $root['task_status'] ?? '')); }
    private static function taskId(array $data): string
    {
        $root = self::root($data);
        $result = self::arrayValue($root['result'] ?? $root['Result'] ?? []);
        foreach ([
            $data['task_id'] ?? null, $data['TaskId'] ?? null, $data['upstream_task_id'] ?? null, $data['upstreamTaskId'] ?? null, $data['id'] ?? null,
            $root['task_id'] ?? null, $root['TaskId'] ?? null, $root['upstream_task_id'] ?? null, $root['upstreamTaskId'] ?? null, $root['id'] ?? null,
            $root['task']['id'] ?? null, $root['task']['task_id'] ?? null,
            $result['task_id'] ?? null, $result['TaskId'] ?? null, $result['id'] ?? null,
        ] as $value) if (is_scalar($value) && (string)$value !== '') return (string)$value;
        return '';
    }
    private static function requestId(array $data): string
    {
        $root = self::root($data);
        foreach ([$data['request_id'] ?? null, $data['requestId'] ?? null, $root['request_id'] ?? null, $root['requestId'] ?? null, $root['RequestId'] ?? null] as $value) {
            if (is_scalar($value) && (string)$value !== '') return (string)$value;
        }
        return '';
    }
    private static function responseIdentifier(array $data, array $keys): string
    {
        $wanted = array_flip(array_map(static fn(string $key): string => strtolower(str_replace('_', '', $key)), $keys));
        $queue = [$data];
        while ($queue !== []) {
            $node = array_shift($queue);
            if (!is_array($node)) continue;
            foreach ($node as $key => $value) {
                if (is_array($value)) {
                    $queue[] = $value;
                    continue;
                }
                $normalized = strtolower(str_replace('_', '', (string)$key));
                if (isset($wanted[$normalized]) && is_scalar($value) && trim((string)$value) !== '') {
                    return trim((string)$value);
                }
            }
        }
        return '';
    }
    /** Seedance gateways may serialize `data`/`result` once more before returning it. */
    private static function seedanceResponseIdentifier(array $data, array $keys): string
    {
        $identifier = self::responseIdentifier($data, $keys);
        if ($identifier !== '') {
            return $identifier;
        }
        foreach (['data', 'result', 'Result'] as $key) {
            $value = $data[$key] ?? null;
            if (!is_string($value)) {
                continue;
            }
            $value = trim($value);
            if ($value === '' || in_array(strtolower($value), ['success', 'ok', 'true', 'false', 'null'], true)) {
                continue;
            }
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                $identifier = self::responseIdentifier($decoded, $keys);
                if ($identifier !== '') {
                    return $identifier;
                }
                continue;
            }
            return $value;
        }
        return '';
    }
    /** @return array<int, string> */
    private static function responseKeys(array $data): array
    {
        return array_slice(array_values(array_filter(array_map(static fn($key): string => is_string($key) ? $key : '', array_keys($data)))), 0, 20);
    }
    private static function marketContext(array $snapshot, string $priceSource): array { $skuKey = trim((string)($snapshot['sku_key'] ?? '')); $skuId = (int)($snapshot['sku_id'] ?? 0); return ['market_product_id' => (int)($snapshot['product_id'] ?? 0), 'market_sku_id' => $skuId, 'sku_id' => $skuId, 'market_sku_key' => $skuKey, 'sku_key' => $skuKey, 'pricing_sku_key' => $skuKey, 'price_source' => $priceSource]; }
    private static function error(array $data): string
    {
        return UpstreamErrorMessageService::fromResponse($data);
    }
    /**
     * These composed apps retain user-visible result histories. Their videos
     * must survive provider URL expiry regardless of the tenant's optional
     * transfer setting.
     */
    private static function requiresDurableResultStorage(string $appCode): bool
    {
        return in_array($appCode, ['aigc_short_drama', 'aigc_product_promo_video', 'aigc_product_video', 'aigc_sale_video', 'aigc_video_replication', 'aigc_motion_sync', 'aigc_story_commerce', 'aigc_store_visit', MarketAnimateReplace::APP], true);
    }

    private static function videos(array $data, int $tenantId, int $userId, bool $forceTransfer = false): array
    {
        $urls = self::videoUrls($data);
        if ($urls === []) {
            return [];
        }
        $rows = [];
        $errors = [];
        foreach ($urls as $url) {
            try {
                if (!AiTaskResultStorageService::transferEnabled($tenantId, $forceTransfer)) {
                    $rows[] = [
                        'video_uri' => $url,
                        'width' => 0,
                        'height' => 0,
                        'storage_scope' => '',
                        'storage_engine' => '',
                        'storage_domain' => '',
                    ];
                    continue;
                }
                $stored = AigcVideoAssetService::persistGeneratedVideo($url, $tenantId, $userId, AiTaskResultStorageService::resolveStorageConfig($tenantId));
                $rows[] = [
                    'video_uri' => (string)$stored['uri'],
                    'width' => (int)($stored['width'] ?? 0),
                    'height' => (int)($stored['height'] ?? 0),
                    'storage_scope' => (string)($stored['storage_scope'] ?? 'tenant'),
                    'storage_engine' => (string)($stored['storage_engine'] ?? ''),
                    'storage_domain' => (string)($stored['storage_domain'] ?? ''),
                ] + array_intersect_key($stored, array_flip(['duration','mime_type','file_size','stored']));
            } catch (\Throwable $e) {
                $errors[] = $e->getMessage();
            }
        }
        if ($rows === [] && $errors !== []) {
            throw new Exception('video result save failed: ' . mb_substr((string)$errors[0], 0, 500));
        }
        return $rows;
    }

    /** Match the established Happy Horse result contract, including signed URLs without a file extension. */
    private static function videoUrls(array $data): array
    {
        $candidates = [
            $data['video_url'] ?? null, $data['videoUrl'] ?? null, $data['url'] ?? null,
            $data['data']['video_url'] ?? null, $data['data']['videoUrl'] ?? null, $data['data']['url'] ?? null,
            $data['result']['video_url'] ?? null, $data['result']['videoUrl'] ?? null,
            $data['data']['result']['video_url'] ?? null, $data['data']['result']['videoUrl'] ?? null,
            $data['result']['videos'] ?? null, $data['data']['result']['videos'] ?? null,
            $data['videos'] ?? null, $data['data']['videos'] ?? null,
            $data['results'] ?? null, $data['data']['results'] ?? null,
            $data['outputs'] ?? null, $data['data']['outputs'] ?? null,
            $data['output'] ?? null, $data['data']['output'] ?? null,
            $data['content'] ?? null, $data['data']['content'] ?? null,
            $data['display'] ?? null, $data['data']['display'] ?? null,
            $data['result'] ?? null, $data['data']['result'] ?? null,
        ];
        $urls = [];
        foreach ($candidates as $candidate) {
            self::collectVideoUrls($candidate, $urls);
            if ($urls !== []) {
                break;
            }
        }
        return array_values(array_unique($urls !== [] ? $urls : AiTaskResultUrlService::collect($data)));
    }

    private static function collectVideoUrls($value, array &$urls, int $depth = 0): void
    {
        if ($depth > 8) return;
        if (is_string($value)) {
            if (self::isVideoUrlCandidate($value)) $urls[] = trim($value);
            return;
        }
        if (!is_array($value)) return;
        foreach (['url', 'video_url', 'videoUrl', 'video', 'uri', 'src', 'origin_url', 'download_url', 'file_url', 'output_url'] as $key) {
            if (!empty($value[$key]) && is_string($value[$key]) && self::isVideoUrlCandidate($value[$key])) {
                $urls[] = trim($value[$key]);
            }
        }
        foreach (['outputs', 'output', 'videos', 'results', 'result', 'content', 'display', 'data'] as $key) {
            if (array_key_exists($key, $value)) self::collectVideoUrls($value[$key], $urls, $depth + 1);
        }
        foreach ($value as $item) {
            if (is_string($item) && self::isVideoUrlCandidate($item)) {
                $urls[] = trim($item);
            } elseif (is_array($item)) {
                self::collectVideoUrls($item, $urls, $depth + 1);
            }
        }
    }

    private static function isVideoUrlCandidate(string $value): bool
    {
        $value = trim($value);
        if ($value === '') return false;
        if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://') || str_starts_with($value, 'data:video/')) return true;
        $path = ltrim((string)(parse_url($value, PHP_URL_PATH) ?: $value), '/');
        return (str_starts_with($path, 'uploads/') || str_starts_with($path, 'resource/'))
            && in_array(strtolower(pathinfo($path, PATHINFO_EXTENSION)), ['mp4', 'webm', 'mov', 'm4v'], true);
    }
    private static function origin(): string { $source = UpdateSourceClient::getSource(); $parts = parse_url(trim((string)($source['active_base_url'] ?? $source['base_url'] ?? ''))); if (empty($parts['host'])) throw new Exception('视频 API 暂不可用'); return (string)($parts['scheme'] ?? 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . (int)$parts['port'] : ''); }
    private static function endpoint(string $app, string $api): string { return self::origin() . '/api/v1/apps/' . rawurlencode($app) . '/' . rawurlencode($api); }
    private static function request(string $method, string $url, array $payload = [], bool $allowApplicationError = false, int $consumptionId = 0): array { $source = UpdateSourceClient::getSource(); $key = trim((string)($source['active_api_key'] ?? $source['api_key'] ?? $source['license_key'] ?? '')); if ($key === '') throw new Exception('视频 API 暂不可用'); $ch = curl_init(); curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $key, 'Accept: application/json', 'Content-Type: application/json'], CURLOPT_SSL_VERIFYPEER => UpdateSourceClient::sslVerify($source), CURLOPT_SSL_VERIFYHOST => UpdateSourceClient::sslVerify($source) ? 2 : 0]); if ($method === 'POST') { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); } $body = curl_exec($ch); $errno = curl_errno($ch); $error = curl_error($ch); $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch); if ($errno) throw new Exception($error ?: '视频 API 网络请求失败'); $data = json_decode((string)$body, true); if ($method === 'POST' && is_array($data)) \app\common\service\open_platform\OpenCallContext::providerFailure($http, (string)$body, self::taskId($data) !== ''); if (!is_array($data)) throw new Exception('视频 API 响应格式错误'); $hasApplicationError = isset($data['error']) || (isset($data['code']) && is_numeric($data['code']) && (int)$data['code'] !== 1); if (($http >= 400 || $hasApplicationError) && !$allowApplicationError) { MarketProviderReceipt::record($consumptionId,$http,$data); throw new Exception(self::error($data)); } return $data; }
    private static function recordRefreshError(int $consumptionId, string $taskId, \Throwable $e): void
    {
        $message = mb_substr($e->getMessage() ?: '视频任务查询失败', 0, 1000);
        try {
            AiConsumptionLog::where('id', $consumptionId)->update([
                'error_code' => 'refresh_retrying',
                'error_message' => $message,
                'refresh_requested_at' => time(),
                'update_time' => time(),
            ]);
            self::event($consumptionId, 'poll', 'retrying', [
                'upstream_task_id' => $taskId,
                'error' => mb_substr($message, 0, 300),
            ]);
        } catch (\Throwable) {
            // Diagnostics must not interrupt the next provider retry.
        }
        Log::warning('Market video refresh retrying: consumption=' . $consumptionId . ' task=' . $taskId . ' error=' . $message);
    }
    private static function context(int $id, bool $lock): ?array { $query = AiConsumptionLog::where('id', $id); if ($lock) $query->lock(true); $c = $query->findOrEmpty(); if ($c->isEmpty()) return null; $taskQuery = AiAppTask::where('id', (int)$c['app_task_id']); if ($lock) $taskQuery->lock(true); $task = $taskQuery->findOrEmpty(); return $task->isEmpty() ? null : ['consumption' => $c, 'app_task' => $task]; }
    private static function response(array $c): array
    {
        $summary = self::arrayValue($c['response_summary'] ?? []);
        $response = [
            'status' => (string)$c['run_status'],
            'provider_task_id' => (string)$c['upstream_task_id'],
            'provider_request_id' => (string)$c['upstream_request_id'],
            'videos' => (array)($summary['videos'] ?? []),
        ];
        $snapshot=self::arrayValue($c['price_snapshot'] ?? []);
        if ((\app\common\service\ai\MarketVideoSubmissionService::applies($c) || MarketGenerationMeter::boundedToken((array)($snapshot['billing_meter'] ?? []))) && ($c['billing_status']??'')!=='settled') {
            $response['videos']=[];
            if (!in_array($response['status'],['failed','canceled','pending_confirmation','submitting'],true)) $response['status']='running';
        }
        $message = trim((string)($c['error_message'] ?? ''));
        return $message !== '' ? array_merge($response, self::failureFields($message)) : $response;
    }
    private static function failureResponse(string $taskId, string $message): array { return array_merge(['status' => 'failed', 'provider_task_id' => $taskId, 'videos' => []], self::failureFields($message)); }
    private static function failureFields(string $message): array { return ['error' => $message, 'error_msg' => $message, 'errorDetails' => $message]; }
    private static function event(int $id, string $type, string $status, array $summary): void { AiConsumptionEvent::create(['consumption_id' => $id, 'event_type' => $type, 'event_status' => $status, 'attempt_no' => 1, 'payload_summary' => $summary, 'payload_ciphertext' => '', 'http_status' => 0, 'elapsed_ms' => 0, 'create_time' => time()]); }
    private static function extra(AiAppTask $task, AiConsumptionLog $c, string $stage): array { return ['app_code' => (string)$task['app_code'], 'app_task_id' => (int)$task['id'], 'app_task_no' => (string)$task['task_no'], 'consumption_id' => (int)$c['id'], 'consume_no' => (string)$c['consume_no'], 'billing_stage' => $stage]; }
    private static function assetLabel(string $type): string { return ['image' => 'image', 'video' => 'video', 'audio' => 'audio'][$type] ?? 'asset'; }
    private static function arrayValue($value): array { if (is_array($value)) return $value; if (is_string($value) && $value !== '') { $data = json_decode($value, true); return is_array($data) ? $data : []; } return []; }
    private static function points(float $value): float { return round(max(0, $value), 6); }
    private static function timestamp($value): int
    {
        if (is_numeric($value)) return (int)$value;
        $time = strtotime(trim((string)$value));
        return $time === false ? 0 : $time;
    }
    private static function no(string $prefix): string { return $prefix . date('YmdHis') . strtoupper(bin2hex(random_bytes(5))); }
}
