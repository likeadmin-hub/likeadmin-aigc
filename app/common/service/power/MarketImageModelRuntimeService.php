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
use app\common\service\ai\UpstreamErrorMessageService;
use app\common\service\app\aigc_image\AigcImageAssetService;
use app\common\service\point\PointService;
use app\common\service\ai\MarketVideoSubmissionService;
use app\common\service\update\UpdateSourceClient;
use Exception;
use think\facade\Cache;
use think\facade\Db;
use think\facade\Log;

/**
 * A provider can explicitly reject a request before it has accepted any work.
 * Keep that fact separate from ambiguous transport errors: only explicit,
 * retryable rejections are safe to submit again with the same idempotency key.
 */
final class MarketImageProviderRequestException extends Exception
{
    private $retryable;
    private $accepted;
    private array $providerReceipt;

    public function __construct(string $message, bool $retryable = false, int $code = 0, bool $accepted = false,array $providerReceipt = [])
    {
        $this->retryable = $retryable;
        $this->accepted = $accepted;
        $this->providerReceipt=$providerReceipt;
        parent::__construct($message, $code);
    }

    public function isRetryable(): bool
    {
        return $this->retryable;
    }

    public function wasAccepted(): bool { return $this->accepted; }
    public function receipt(): array { return $this->providerReceipt; }
}

/**
 * Executes image models sold through the power market. Business apps select a
 * market SKU; this runtime owns supplier access and settlement.
 */
class MarketImageModelRuntimeService
{
    public const APP_CODE = 'aigc_short_drama';
    /**
     * Qwen Image exposes dimensions through parameters.size rather than an
     * aspect_ratio schema field. Keep the common ratio picker usable when a
     * market product only publishes its size pricing attributes.
     */
    private const QWEN_IMAGE_RATIOS = ['1:1', '3:2', '2:3', '4:3', '3:4', '5:4', '4:5', '16:9', '9:16', '2:1', '1:2', '3:1', '1:3', '21:9', '9:21'];
    /** Explicit supplier rejections only; never retry an ambiguous timeout. */
    private const SUBMIT_MAX_ATTEMPTS = 3;
    private const SUBMIT_RETRY_DELAYS_MS = [700, 1800];
    private const SUBMIT_LANE_INTERVAL_MS = 400;
    private const SUBMIT_LANE_WAIT_SECONDS = 30;
    /** @return array{key:string,label:string,type:string,options:array<int,array<string,mixed>>,default:string} */
    public static function modelGroup(int $tenantId): array
    {
        $options = self::options($tenantId);
        return [
            'key' => 'image',
            'label' => '生图模型',
            'type' => 'image',
            'description' => '通过算力市场图片模型生成主体图、场景图和分镜图',
            'options' => $options,
            'default' => (string)($options[0]['id'] ?? ''),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    public static function options(int $tenantId): array
    {
        return MarketCatalogReadScope::run(static fn(): array => MarketCatalogReadScope::remember('image:' . $tenantId, static fn(): array => self::buildOptions($tenantId)));
    }

    private static function buildOptions(int $tenantId): array
    {
        $products = PowerMarketProduct::where([
            'resource_type' => PowerMarketService::TYPE_MODEL,
            'model_type' => 'image',
            'status' => 1,
        ])->order(['update_time' => 'desc', 'id' => 'desc'])->select()->toArray();
        $products = TenantModelPolicyService::filterProducts($tenantId, $products);
        TenantPowerMarketService::applyProductDisplays($tenantId, $products);
        $catalogueSkus = MarketCatalogSkuReader::forProducts($tenantId, array_column($products, 'id'));
        $options = [];
        foreach ($products as $product) {
            $meta = self::metadata($product);
            $platformSkuCount = $catalogueSkus[(int)$product['id']]['platform_count'] ?? 0;
            $skus = [];
            $meterReason = '';
            $officialModel = ($product['upstream_channel_code'] ?? '') === 'official'
                ? ($meta['upstream_metadata']['model_code'] ?? $product['upstream_model_code']) : '';
            foreach ($catalogueSkus[(int)$product['id']]['available'] ?? [] as $market) {
                $sku = $market['sku'];
                $locked = self::arrayValue($sku['locked_params'] ?? []);
                if (!empty($meta['_ideogram_generate_remix']) && isset($locked['generation_type'])
                    && !in_array($locked['generation_type'], IdeogramV3Generation::MODES, true)) continue;
                if (!empty($meta['_ideogram_character_auto']) && isset($locked['generation_type'])
                    && !in_array($locked['generation_type'], IdeogramCharacterGeneration::MODES, true)) continue;
                try {
                    [$imagePricing, $meter] = self::pricingContracts($sku, $tenantId);
                } catch (\InvalidArgumentException $error) {
                    $meterReason = $meterReason ?: $error->getMessage();
                    continue;
                }
                $quality = self::skuQuality($sku, $locked, $meta);
                $skus[] = [
                    ...MarketGenerationMeter::priceDisplayFields($sku + ['billing_meter' => $meter ?: null]),
                    'market_sku_id' => (int)$sku['id'],
                    'sku_key' => (string)$sku['sku_key'],
                    'title' => (string)$sku['title'],
                    'quality' => $quality,
                    'quality_options' => self::skuQualityChoices($sku, $meta, $product),
                    'resolution' => $quality,
                    'ratio_options' => array_values(array_diff(
                        self::ratioOptions($locked, $meta, (string)$product['upstream_model_code']),
                        self::excludedRatios($officialModel, $locked['resolution'] ?? $quality)
                    )),
                    'locked_params' => $locked,
                    'unavailable_parameters' => self::excludedRatios($officialModel, $locked['resolution'] ?? $quality) ? ['background'] : [],
                    'platform_unit_cost' => self::points((float)$sku['sale_points']),
                    'tenant_unit_price' => self::points((float)($imagePricing['items']['base']['tenant'] ?? $market['tenant_price'])),
                    'usage_unit' => (string)$sku['usage_unit'],
                    'usage_unit_size' => MarketUsageSettlementService::unitSize($sku),
                    'settlement_mode' => ($imagePricing['mode'] ?? '')==='token_items' || MarketUsageSettlementService::isActualUsageSku($sku) ? 'actual_usage' : 'reserved',
                    'billing_details' => $imagePricing ? MarketImageItemBilling::details($imagePricing, [], 1) : null,
                ];
            }
            $available = $skus !== [];
            $unavailableReason = $available ? '' : ($meterReason ?: ((int)$platformSkuCount > 0 ? '租户未上架该图片模型 SKU' : '暂无可售 SKU'));
            $qualities = array_values(array_unique(array_merge(...array_map(static fn(array $item): array => $item['quality_options'], $skus))));
            if ($qualities === []) {
                $qualities = self::modelQualityOptions($product, $meta);
            }
            $ratios = $skus !== []
                ? array_values(array_unique(array_merge(...array_map(static fn(array $item): array => (array)$item['ratio_options'], $skus))))
                : self::ratioOptions([], $meta, (string)($product['upstream_model_code'] ?? ''));
            $first = $skus[0] ?? [];
            $modelId = self::modelId((int)$product['id']);
            $schema = self::arrayValue($meta['params_schema'] ?? []);
            if (!empty($meta['_ideogram_generate_remix'])) {
                unset($schema['mask_url'], $schema['properties']['mask_url']);
            }
            if (!empty($meta['_ideogram_character_auto'])) {
                foreach (['mask_url', 'reference_mask_urls', 'image_urls'] as $field) unset($schema[$field], $schema['properties'][$field]);
            }
            $options[] = [
                ...MarketModelSource::product($product),
                'id' => $modelId,
                'value' => $modelId,
                'market_product_id' => (int)$product['id'],
                'resource_type' => PowerMarketService::TYPE_MODEL,
                'model_type' => 'image',
                'official_parameter_model' => in_array($officialModel, ['wan-2-7-image', 'wan-2-7-image-pro'], true) ? $officialModel : '',
                'category_code' => 'image',
                'category_name' => '图片生成',
                'market_sku_id' => 0,
                'name' => (string)$product['name'],
                'description' => self::productDescription($product, $meta),
                'display_icon' => (string)($product['display_icon'] ?? ''),
                'model_code' => (string)$product['upstream_model_code'],
                'channel_code' => $modelId,
                'provider_model' => (string)$product['upstream_model_code'],
                'quality_options' => $qualities,
                'resolution_options' => array_map(static fn(string $quality): array => ['value' => $quality, 'label' => self::qualityLabel($quality)], $qualities),
                'ratio_options' => $ratios,
                'default_quality' => (string)($qualities[0] ?? ''),
                'default_ratio' => (string)($first['ratio_options'][0] ?? $ratios[0] ?? ''),
                'skus' => $skus,
                'quantity_options' => self::itemizedOutputOptions($meta,$skus),
                'material_modes' => MarketGenerationMaterials::modes($meta),
                'params_schema' => $schema,
                'default_params' => self::arrayValue($meta['default_params'] ?? []),
                'content_schema' => self::arrayValue($meta['content_schema'] ?? []),
                'capabilities' => self::arrayValue($meta['capabilities'] ?? []),
                'capability_profile' => MarketModelCapabilities::profile($product),
                'developer_doc_slug' => (string)($meta['developer_doc_slug'] ?? ''),
                'api_doc' => (string)($meta['api_doc'] ?? ''),
                'max_reference_images' => self::referenceLimit($meta),
                'supports_reference_images' => self::supportsReferenceImages($meta),
                'reference_input_field' => self::referenceImageField(['market_metadata' => $meta]),
                'platform_unit_cost' => $available ? min(array_column($skus, 'platform_unit_cost')) : '0.00',
                'tenant_unit_price' => $available ? min(array_column($skus, 'tenant_unit_price')) : '0.00',
                'usage_unit' => (string)($first['usage_unit'] ?? ''),
                'enabled' => $available,
                'status' => $available ? 1 : 0,
                'available' => $available,
                'unavailable_reason' => $unavailableReason,
                'sort' => (int)$product['id'],
            ];
        }
        return MarketHealth::attachOptions(MarketModelSource::officialFirst($options));
    }

    /**
     * Return the reference-image cap that was captured with a market model
     * selection.  Callers must use the snapshot instead of a generic image
     * channel fallback: a market model can have a stricter limit than the
     * application's default channel limit.
     */
    public static function referenceImageLimitFromSnapshot(array $snapshot): int
    {
        return self::referenceLimit(self::metadata($snapshot));
    }

    /** @return array<string, mixed> */
    public static function quote(int $tenantId, array $selection, int $quantity = 1, array $billingOverride = [], bool $tenantAdminConsumption = false, string $appCode = ''): array
    {
        return self::quoteInternal($tenantId, $selection, $quantity, $billingOverride, $tenantAdminConsumption, false, $appCode);
    }

    /** For preliminary estimates before the business has created a prompt. Never use for admission. */
    public static function quoteForFuturePrompt(int $tenantId, array $selection, int $quantity = 1, bool $tenantAdminConsumption = false): array
    {
        return self::quoteInternal($tenantId, $selection, $quantity, [], $tenantAdminConsumption, true);
    }

    /** Resolve the model contract before assembling the same references used at submission. */
    public static function selectionSnapshot(int $tenantId, array $selection, string $appCode = ''): array
    {
        return self::snapshot(self::resolve($tenantId, $selection, $appCode));
    }

    private static function quoteInternal(int $tenantId, array $selection, int $quantity, array $billingOverride, bool $tenantAdminConsumption, bool $deferMissingPrompt, string $appCode = ''): array
    {
        \app\common\service\open_platform\OpenImagePricing::assertQuantity($tenantId, $quantity);
        $market = self::tenantAdminMarket(self::resolve($tenantId, $selection, $appCode), $tenantId, 0, $tenantAdminConsumption);
        if ($tenantAdminConsumption && $billingOverride !== []) throw new Exception('租户后台调用不能覆盖用户售价');
        if (MarketPriceRuleService::followsApps($tenantId)) unset($billingOverride['user_unit_price'], $billingOverride['user_charge_points']);
        $market = self::meterMarket($market, $selection, $deferMissingPrompt, $tenantId, $quantity, $appCode);
        return self::quoteMarket($market, $quantity, $billingOverride) + ['follow_market_prices' => MarketPriceRuleService::followsApps($tenantId)];
    }

    /** Server-side admission only; never included in public estimate responses. */
    public static function openPlatformAdmissionQuote(int $tenantId, array $selection, int $quantity): array
    {
        $market = self::resolve($tenantId, $selection);
        $market = self::meterMarket($market, $selection, false, $tenantId, $quantity);
        return ['market' => $market, 'quote' => self::quoteMarket($market, $quantity, [])];
    }

    private static function meterMarket(array $market, array $selection, bool $deferMissingPrompt = false, int $tenantId = 0, ?int $quantity = null, string $appCode = ''): array
    {
        [$itemPricing, $meter] = self::pricingContracts($market['sku'], $tenantId);
        $fixedLayerLimit = $appCode === MarketLayerDecomposition::APP ? MarketLayerDecomposition::fixedOutputLimit($market['product']) : null;
        if ($fixedLayerLimit !== null) {
            if (!MarketLayerDecomposition::supportsFixedOutputBilling($market['sku'])
                || (float)$market['sku']['sale_points'] <= 0 || (float)$market['tenant_price'] <= 0) {
                throw new \InvalidArgumentException('该图层分离规格暂无有效的输出张数计费');
            }
            if ($quantity !== null && $quantity !== 1) throw new \InvalidArgumentException('图层拆分每次任务只处理 1 张输入图');
            $market['image_item_facts'] = ['output_limit' => $fixedLayerLimit];
        }
        if ($itemPricing !== null) {
            $market['image_item_pricing'] = $itemPricing;
            $prepared = self::prepareRequest(self::snapshot($market), $selection, $tenantId, $deferMissingPrompt);
            $market['image_item_facts'] = MarketImageItemBilling::facts($itemPricing, $prepared->nativeInput);
            if (isset($market['image_item_facts']['output_limit']) && $quantity !== null && $quantity !== 1) {
                throw new Exception('图层拆分每次任务只处理 1 张输入图');
            }
            $quantityField = $prepared->nativeInput['count'] ?? $prepared->nativeInput['n'] ?? $prepared->nativeInput['num_images'] ?? 1;
            if (($itemPricing['basis'] ?? '') === 'image' && $quantity !== null && (int)$quantityField !== $quantity) {
                throw new Exception('请求的出图数量与模型计费数量不一致');
            }
            return $market;
        }
        // Legacy image channels priced each requested image even when their unit was per_call.
        // Only an explicit supplier meter may change that established contract.
        if (MarketGenerationMeter::isExplicit($meter)) $market['billing_meter'] = $meter;
        // Fixed-price legacy models also need full preflight before a quote or
        // reservation. Their historical per-image billing semantics stay intact.
        $snapshot=self::snapshot($market);
        if (MarketGenerationPixelMeter::applies($meter) && $quantity!==null) $snapshot['reserved_image_quantity']=$quantity;
        $prepared = self::prepareRequest($snapshot, $selection, $tenantId, $deferMissingPrompt);
        if (MarketGenerationMeter::isExplicit($meter)) $market['meter_context'] = $prepared->meterContext;
        return $market;
    }

    /** Shared compilation for estimates, reservation and outbound submission. No task or point writes. */
    public static function prepareRequest(array $snapshot, array $request, int $tenantId = 0, bool $deferMissingPrompt = false): PreparedMarketGeneration
    {
        $request=MarketOwnedPlatformFlatSourceRules::normalizeRequest($snapshot,$request);
        $request=MarketImageReferenceUrlService::normalizeRequest($request,$tenantId);
        MarketGenerationAdapterRegistry::modelProtocol('image', $snapshot);
        if (self::isQwenImage($snapshot) && (int)($request['quantity'] ?? 1) > 1) throw new Exception('当前图片模型每次任务仅支持生成 1 张图片');
        $metadata = self::metadata($snapshot);
        if (MarketGenerationMaterials::modes($metadata) === []) {
            $count = count(array_filter((array)($request['reference_images'] ?? [])));
            $limit = self::referenceImageLimitFromSnapshot($snapshot);
            if ($count > 0 && !self::supportsReferenceImages($metadata)) throw new Exception('所选图片模型不支持参考图');
            if ($limit > 0 && $count > $limit) throw new Exception('所选图片模型最多支持 ' . $limit . ' 张参考图');
        }
        $declaredKinds=($snapshot['media_meter_revision']??0)===1
            ? MarketGenerationMaterials::nativeMediaKinds($metadata,$request):[];
        $payload = self::payload($snapshot, $request, '', $tenantId, $deferMissingPrompt);
        $prepared = PreparedMarketGeneration::model(
            self::applyImageConstraints($snapshot, $payload),
            $snapshot['billing_meter'] ?? null, [], $declaredKinds
        );
        $pixelMeter=(array)($snapshot['billing_meter']??[]);
        if (MarketGenerationPixelMeter::applies($pixelMeter)) {
            $reserved=$snapshot['reserved_image_quantity']??$pixelMeter['maximum_images'];
            if (!is_int($reserved)) throw new Exception('冻结图片预占数量无效');
            MarketGenerationPixelMeter::assertRequestQuantity($pixelMeter,$prepared->nativeInput,$reserved,
                MarketGenerationAdapterRegistry::modelProtocol('image',$snapshot));
        }
        $schema=self::arrayValue($metadata['params_schema']??[]);$schema=self::arrayValue($schema['properties']??$schema);
        $imageUses=count(array_filter(MarketGenerationMaterials::assets($request),static fn($a)=>($a['type']??'image')==='image'));
        $undeclaredReferenceField=$imageUses>0 && $schema!==[] && MarketGenerationMaterials::modes($metadata)===[]
            && !self::usesStructuredTaskPayload($snapshot) && !array_key_exists(self::referenceImageField($snapshot),$schema);
        if(($snapshot['media_meter_revision']??0)===1 && isset($snapshot['billing_meter']['image_denominator'])
            && ($undeclaredReferenceField || $imageUses>(int)($prepared->meterContext['reference_images']??0)))
            throw new Exception('参考素材计费数量尚不能完整核验，请切换模型或规格');
        MarketGenerationReviewedContract::validatePayload($snapshot,$request,$prepared->nativeInput,$deferMissingPrompt);
        MarketGenerationMaterials::assertPreserved($request, $prepared->nativeInput, static fn($asset)=>
            ($asset['type'] ?? 'image') === 'image' ? (MarketImageReferenceUrlService::resolve([(string)$asset['url']], $tenantId)[0] ?? '') : $asset['url']);
        return $prepared;
    }

    private static function applyImageConstraints(array $snapshot, array $payload): array
    {
        if (($snapshot['channel_code'] ?? '') !== 'official') return $payload;
        $outputLimit = MarketImageItemBilling::outputLimit($snapshot['image_item_pricing'] ?? [], $payload);
        if ($outputLimit !== null) $payload['max_images'] = $outputLimit;
        $model = $snapshot['market_metadata']['upstream_metadata']['model_code'] ?? $snapshot['model_code'] ?? '';
        $resolution = $payload['params']['resolution'] ?? $payload['resolution'] ?? $snapshot['locked_params']['resolution'] ?? '';
        $excluded = self::excludedRatios($model, $resolution);
        if ($excluded !== []) {
            unset($payload['background']);
            // Historical frozen submissions may wrap native input in params.
            if (is_array($payload['params'] ?? null)) {
                unset($payload['params']['background']);
            }
            if (in_array($payload['aspect_ratio'] ?? '', $excluded, true)) {
                throw new \InvalidArgumentException($resolution . ' 不支持所选图片比例 ' . $payload['aspect_ratio']);
            }
        }
        if (in_array($model, ['wan-2-7-image', 'wan-2-7-image-pro'], true)
            && (!empty($payload['input_urls']) || !empty($payload['enable_sequential']))) {
            unset($payload['thinking_mode']);
            if ($model === 'wan-2-7-image-pro' && strtoupper($resolution) === '4K') {
                throw new \InvalidArgumentException('Wan 2.7 Image Pro 的 4K 仅支持无参考图的单图生成');
            }
        }
        return $payload;
    }

    /** Both generation modes of each official GPT model share these resolution restrictions. */
    private static function excludedRatios(string $model, mixed $resolution): array
    {
        $tier = is_string($resolution) ? strtoupper($resolution) : '';
        if (!in_array($tier, ['2K', '4K'], true)) return [];
        return match ($model) {
            'gpt-image-2-official' => $tier === '2K'
                ? ['5:4', '4:5', '3:1', '1:3', '9:21'] : ['3:1', '1:3', '9:21'],
            'gpt-image-2-5-flare', 'gpt-image-2-5-sunburst' => ['27:16', '16:27', '9:8', '8:9'],
            default => [],
        };
    }

    /**
     * Use the same price validation for the picker, automatic SKU selection and admission.
     * @return array{0: ?array, 1: array}
     */
    private static function pricingContracts(array $sku, int $tenantId): array
    {
        $itemPricing = MarketImageItemBilling::prices($sku, $tenantId);
        if ($itemPricing !== null) {
            if (!$itemPricing['valid']) throw new \InvalidArgumentException($itemPricing['error'] ?? '生图分项售价低于对应进货价，请调整售价');
            return [$itemPricing, []];
        }
        $meter = MarketUsageSettlementService::isActualUsageSku($sku)
            ? MarketGenerationMeter::tokenContract($sku) : MarketGenerationMeter::contract($sku);
        if ($meter['basis'] === 'megapixel') {
            if (!MarketGenerationPixelMeter::applies($meter)) throw new \InvalidArgumentException('该规格尚无可核验的像素报价');
            MarketGenerationPixelMeter::assertUnitSize($sku['usage_unit_size'] ?? null);
        }
        if (!in_array($meter['basis'], ['call', 'image', 'megapixel', 'token'], true)) {
            throw new \InvalidArgumentException('该图片模型计费数量规则尚未适配');
        }
        return [null, $meter];
    }

    private static function quoteMarket(array $market, int $quantity, array $billingOverride): array
    {
        $quantity = max(1, $quantity);
        self::assertImageQuantity($market, $quantity);
        $pricing = $market['image_item_pricing'] ?? null;
        $outputLimit = $market['image_item_facts']['output_limit'] ?? null;
        $billableQuantity = $pricing === null ? ($outputLimit ?? $quantity) : $quantity;
        $bounded=MarketGenerationMeter::boundedToken((array)($market['billing_meter']??[]));
        $deferredUsage = MarketUsageSettlementService::isActualUsageSku($market['sku'])&&!$bounded;
        $quote = [
            'billing_unit' => (string)$market['sku']['usage_unit'],
            'billing_unit_size' => MarketUsageSettlementService::unitSize($market['sku']),
            'quantity' => $deferredUsage ? 0 : $quantity,
            'tenant_unit_points' => self::points((float)$market['sku']['sale_points']),
            'user_unit_points' => self::points((float)$market['tenant_price']),
            'tenant_cost_points' => $deferredUsage ? 0 : MarketGenerationImageBilling::price((float)$market['sku']['sale_points'], $billableQuantity, self::snapshot($market)),
            'user_charge_points' => $deferredUsage ? 0 : MarketGenerationImageBilling::price((float)$market['tenant_price'], $billableQuantity, self::snapshot($market)),
            'settlement_mode' => $deferredUsage || self::requiresMeterReceipt(self::snapshot($market)) ? 'actual_usage' : 'reserved',
            'price_source' => 'power_market_sku',
            'market_product_id' => (int)$market['product']['id'],
            'market_sku_id' => (int)$market['sku']['id'],
            'market_snapshot' => self::snapshot($market),
        ] + MarketGenerationMeter::priceDisplayFields($market['sku']);
        if($bounded)$quote['billing_quantity']=$market['billing_meter']['maximum_quantity'];
        if ($pricing !== null) {
            $facts = $market['image_item_facts'];
            $reservedOutput = $facts['output_limit'] ?? $quantity;
            $pricing = self::imageUserRates($pricing, $facts, $billingOverride, $reservedOutput, !empty($market['_tenant_admin_consumption']));
            [$cost, $user] = MarketImageItemBilling::amounts($pricing, $facts, $reservedOutput);
            $quote['quantity'] = $quantity;
            $quote['tenant_cost_points'] = $cost;
            $quote['user_charge_points'] = $user;
            $quote['tenant_unit_points'] = (float)($pricing['items']['base']['platform'] ?? 0);
            $quote['user_unit_points'] = (float)($pricing['items']['base']['tenant'] ?? 0);
            $quote['settlement_mode'] = $pricing['mode'] === 'token_items' ? 'actual_usage' : 'reserved';
            $quote['billing_details'] = MarketImageItemBilling::details($pricing, $facts, $reservedOutput);
            if (isset($facts['output_limit'])) $quote['billing_details']['output_limit'] = $reservedOutput;
            return $quote;
        }
        $quote = self::applyBillingOverride($quote, $billingOverride);
        $meter = $market['billing_meter'] ?? [];
        if (($meter['basis'] ?? '') === 'image' || (!$meter && in_array($quote['billing_unit'], ['image','per_image'], true))) {
            $context = $market['meter_context'] ?? [];
            $rate = (float)$quote['user_unit_points'];
            $inputCount = (int)($context['reference_images'] ?? 0);
            $free = (int)($meter['free_images'] ?? 0);
            $items = [['code'=>'output_images','label'=>'输出图片','unit'=>'张输出图','quantity'=>$billableQuantity,
                'unit_points'=>$rate, 'points'=>round($billableQuantity*$rate/$quote['billing_unit_size'],6)]];
            if (!empty($meter['image_denominator'])) {
                $inputRate = $rate * $meter['image_numerator'] / $meter['image_denominator'] / $quote['billing_unit_size'];
                $paid = max(0,$inputCount-$free);
                $items[] = ['code'=>'input_images','label'=>'输入图片','unit'=>'张输入图','quantity'=>$paid,'unit_points'=>$inputRate,'points'=>round($paid*$inputRate,6)];
            }
            $quote['billing_details'] = ['mode'=>'image_count','input_count'=>$inputCount,'included'=>$free,'items'=>$items,
                'round_up'=>!empty($meter['round_up']) && $billingOverride===[]];
            if ($outputLimit !== null) $quote['billing_details']['output_limit'] = $outputLimit;
        }
        return $quote;
    }

    private static function imageUserRates(array $pricing, array $facts, array $override, int $quantity, bool $admin): array
    {
        if ($admin) {
            foreach ($pricing['items'] as &$item) $item['tenant'] = '0.000000';
            unset($item);
        } elseif ($pricing['mode'] === 'image_count') {
            $unit = $override['user_unit_price'] ?? null;
            if (isset($override['user_charge_points'])) {
                $inputFee = max(0, ($facts['input_count'] ?? 0) - $pricing['included'])*(float)$pricing['items']['input_images']['tenant'];
                $unit = ((float)$override['user_charge_points'] - $inputFee) / ($pricing['basis']==='call'?1:max(1,$quantity));
                if ($unit < -0.000001) throw new Exception('应用报价未包含输入图片费用，请刷新报价');
                $unit = max(0, $unit);
            }
            if ($unit !== null) $pricing['items']['base']['tenant'] = MarketPricePolicy::amount($unit);
        }
        return $pricing;
    }

    /** @return array{app_task_id:int,consumption_id:int,consume_no:string,market_snapshot:array<string,mixed>} */
    public static function reserve(
        int $tenantId,
        int $userId,
        string $action,
        string $businessTaskId,
        array $selection,
        array $request,
        int $quantity = 1,
        string $appCode = self::APP_CODE,
        string $businessTable = 'aigc_short_drama_generation_task',
        array $billingOverride = [],
        bool $tenantAdminConsumption = false
    ): array {
        CanvasImagePromptSubmissionGuard::assertPrepared($appCode, $selection);
        // Business apps resolve owned material IDs into URLs after choosing a
        // model. Admission must select the SKU using those exact prepared
        // materials, just as quote and submission do. Keep routing authority
        // in selection; never replace it from an arbitrary request field.
        $materialSelection = array_replace($selection, array_intersect_key($request, array_flip([
            'reference_assets', 'reference_images', 'generation_method', 'generation_type', 'material_mode',
        ])));
        $market = self::tenantAdminMarket(self::resolve($tenantId, $materialSelection, $appCode), $tenantId, $userId, $tenantAdminConsumption);
        if ($tenantAdminConsumption && $billingOverride !== []) throw new Exception('租户后台调用不能覆盖用户售价');
        if (MarketPriceRuleService::followsApps($tenantId)) unset($billingOverride['user_unit_price'], $billingOverride['user_charge_points']);
        $quantity = max(1, $quantity);
        \app\common\service\open_platform\OpenImagePricing::assertQuantity($tenantId, $quantity);
        self::assertImageQuantity($market, $quantity);
        $market = self::meterMarket($market, $request, false, $tenantId, $quantity, $appCode);
        $bounded=MarketGenerationMeter::boundedToken((array)($market['billing_meter']??[]));
        $deferredUsage = MarketUsageSettlementService::isActualUsageSku($market['sku'])&&!$bounded;
        if (isset($market['image_item_pricing'], $billingOverride['tenant_cost_points'])) {
            $facts = $market['image_item_facts'];
            [$expectedCost] = MarketImageItemBilling::amounts($market['image_item_pricing'], $facts, $facts['output_limit'] ?? $quantity);
            if (abs((float)$billingOverride['tenant_cost_points'] - $expectedCost) > 0.000001) throw new Exception('应用报价已更新，请重新报价');
        }
        if (($deferredUsage||$bounded) && $billingOverride !== []) {
            throw new Exception('按应用售价结算暂不支持按实际用量计费的图片 SKU');
        }
        $quote = self::quoteMarket($market, $quantity, $billingOverride);
        $tenantCost = (float)$quote['tenant_cost_points'];
        $userPrice = (float)$quote['user_charge_points'];
        if (!$deferredUsage) PointService::assertCanConsumeAmounts($tenantId, $userId, $tenantCost, $userPrice);

        return Db::transaction(function () use ($tenantId, $userId, $appCode, $action, $businessTable, $businessTaskId, $request, $quantity, $market, $tenantCost, $userPrice, $deferredUsage, $billingOverride,$bounded) {
            $now = time();
            $appTask = AiAppTask::create([
                'task_no' => self::no('AT'), 'tenant_id' => $tenantId, 'user_id' => $userId,
                'app_code' => $appCode, 'action_code' => $action,
                'business_table' => $businessTable, 'business_id' => (int)$businessTaskId, 'parent_task_id' => 0,
                'status' => 'running', 'progress' => 10,
                'request_summary' => self::requestSummary($request), 'result_summary' => [],
                'estimated_tenant_cost' => $tenantCost, 'estimated_user_price' => $userPrice,
                'actual_tenant_cost' => 0, 'actual_user_price' => 0,
                'idempotency_key' => sha1($tenantId . '|' . $businessTaskId . '|image|' . microtime(true)),
                'create_time' => $now, 'update_time' => $now, 'finish_time' => 0,
            ]);
            $consumeNo = self::no('C');
            $consumption = AiConsumptionLog::create([
                'consume_no' => $consumeNo, 'app_task_id' => (int)$appTask['id'], 'tenant_id' => $tenantId, 'user_id' => $userId,
                'app_code' => $appCode, 'action_code' => $action, 'resource_type' => 'model',
                'product_id' => (int)$market['product']['id'], 'sku_id' => (int)$market['sku']['id'],
                'model_code' => (string)$market['product']['upstream_model_code'], 'api_code' => (string)$market['product']['upstream_channel_code'],
                'protocol' => 'image_generate', 'provider' => 'power_market', 'upstream_request_id' => '', 'upstream_task_id' => '',
                'quantity' => $bounded?$market['billing_meter']['maximum_quantity']:($deferredUsage ? 0 : $quantity), 'usage_unit' => (string)$market['sku']['usage_unit'], 'usage_snapshot' => ['settlement_basis' => $deferredUsage ? 'awaiting_actual_usage' : 'submit_snapshot'],
                'price_snapshot' => self::snapshotWithBillingOverride($market, $billingOverride, $quantity), 'request_summary' => self::requestSummary($request), 'response_summary' => [],
                'run_status' => 'reserved', 'billing_status' => $deferredUsage ? 'pending_usage' : 'reserved',
                'reserved_tenant_cost' => $tenantCost, 'reserved_user_price' => $userPrice,
                'actual_tenant_cost' => 0, 'actual_user_price' => 0,
                'tenant_point_sn' => $consumeNo . '-reserve', 'user_point_sn' => $consumeNo . '-reserve',
                'error_code' => '', 'error_message' => '', 'refresh_requested_at' => 0,
                'create_time' => $now, 'update_time' => $now, 'finish_time' => 0,
            ]);
            if (!$deferredUsage) PointService::reserveBusinessAmountsInCurrentTransaction($tenantId, $userId, $tenantCost, $userPrice, $consumeNo . '-reserve', self::taskLabel($appCode) . '预占', self::extra($appTask, $consumption, 'reserved'));
            self::event((int)$consumption['id'], 'reserve', 'success', ['quantity' => $quantity, 'settlement_mode' => $deferredUsage ? 'actual_usage' : 'reserved']);
            return ['app_task_id' => (int)$appTask['id'], 'consumption_id' => (int)$consumption['id'], 'consume_no' => $consumeNo, 'market_snapshot' => self::requiresMeterReceipt(self::snapshot($market)) ? (array)$consumption['price_snapshot'] : self::snapshot($market)];
        });
    }

    /** @return array<string,mixed> */
    public static function submit(int $consumptionId, array $request, bool $tenantAdminConsumption = false, ?array $frozenNative = null): array
    {
        $context = self::context($consumptionId, false);
        if ($context === null) {
            throw new Exception('市场图片消耗记录不存在');
        }
        $consumption = $context['consumption'];
        if ($tenantAdminConsumption && ((int)$consumption['user_id'] !== 0 || (string)$consumption['app_code'] !== 'system_default'
            || (string)$context['app_task']['business_table'] !== 'decorate_agent_image_slot' || (float)($consumption['price_snapshot']['tenant_price'] ?? -1) !== 0.0)) throw new Exception('租户后台图片调用身份无效');
        if ((string)$consumption['run_status'] !== 'reserved') {
            return self::responseFromConsumption($consumption->toArray());
        }
        $microSubmission=MarketVideoSubmissionService::applies($consumption->toArray());
        $price = (array)$consumption['price_snapshot'];
        $plan=null;$submitUrl=null;
        try {
            if(MarketUsageSettlementService::isActualUsageSku($price)){
                $meter=(array)($price['billing_meter']??[]);
                if(!MarketGenerationMeter::boundedToken($meter))throw new Exception('该图片模型缺少提交前的 Token 费用上限，暂不能提交');
                if($consumption['billing_status']!=='reserved'
                    ||(float)$consumption['reserved_tenant_cost']+0.000001<MarketGenerationMeter::price((float)$price['platform_price'],$meter['maximum_quantity'],$price)
                    ||(float)$consumption['reserved_user_price']+0.000001<MarketGenerationMeter::price((float)$price['tenant_price'],$meter['maximum_quantity'],$price))throw new Exception('Token 预占未覆盖冻结费用上限，禁止提交');
            }
            $payload = $frozenNative === null
                ? self::prepareRequest($price, $request, (int)$consumption['tenant_id'])->nativeInput
                : self::applyImageConstraints($price, $frozenNative);
            if (isset($price['image_item_pricing']) && MarketImageItemBilling::facts($price['image_item_pricing'], $payload) !== $price['image_item_facts']) {
                throw new Exception('参考素材或输出格式已更新，请重新估价');
            }
            if(self::requiresMeterReceipt($price)){$plan=MarketGenerationAdapterRegistry::transport($price,'submit');$submitUrl=self::origin().$plan['path'];}
        } catch (\Throwable $e) {
            \app\common\service\open_platform\OpenCallContext::rethrowLostAuthority($e);
            // Preparation failed before outbound I/O; release the reservation
            // through the existing idempotent refund path.
            self::fail($consumptionId, $e->getMessage(), 'request_invalid');
            throw $e;
        }
        if (!self::claimSubmission($consumptionId, $price, $tenantAdminConsumption, $microSubmission)) {
            return self::responseFromConsumption(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
        }
        $started = microtime(true);
        $taskId = '';
        $requestId = '';
        $images = [];
        $upstreamAccepted = false;
        \app\common\service\open_platform\OpenSubmission::start($consumptionId);
        try {
            $plan = $plan??MarketGenerationAdapterRegistry::transport($price, 'submit');
            $submission = self::submitWithTransientRetry($consumptionId, $submitUrl??(self::origin() . $plan['path']), $payload, $tenantAdminConsumption||$microSubmission,$microSubmission);
            $response = $submission['response'];
            $upstreamAccepted = true;
            $submitAttempts = $submission['attempts'];
            $taskId = self::taskId($response);
            $requestId = self::requestId($response);
            self::retainMeterReceipt($consumptionId,$response,$taskId,$requestId);
            if(self::usesTokenReceipt($price)&&in_array(self::status($response),['failed','error','canceled','cancelled'],true)){
                self::fail($consumptionId,self::error($response),'upstream_failed');return self::responseFromConsumption(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
            }
            if($microSubmission)MarketVideoSubmissionService::capture($consumptionId,$response,$taskId,self::requestId($response));
            if ($tenantAdminConsumption) {
                $requestId = self::requestId($response);
                AiConsumptionLog::where('id', $consumptionId)->update(['run_status' => 'running', 'upstream_task_id' => $taskId, 'upstream_request_id' => $requestId, 'update_time' => time()]);
            }
            $images = self::images($response, (int)$consumption['tenant_id'], (int)$consumption['user_id'], (array)$consumption['price_snapshot']);
            $requestId = self::requestId($response);
            if ($taskId === '' && $images === []) {
                throw new Exception('图片模型未返回任务 ID 或结果');
            }
            // The supplier accepted the request before local image persistence.
            // Any later local error must not release the reservation.
            Db::transaction(function () use ($consumptionId, $taskId, $images, $requestId, $response, $started, $submitAttempts) {
                $ctx = self::context($consumptionId, true); if ($ctx === null) return;
                $c = $ctx['consumption'];
                if (!in_array((string)$c['billing_status'], ['reserved', 'pending_usage'], true)) return;
                $status = $images === [] ? 'running' : 'success';
                $c->save(['run_status' => $status, 'upstream_task_id' => $taskId, 'upstream_request_id' => $requestId, 'response_summary' => array_replace((array)$c['response_summary'], ['image_count' => count($images), 'submit_attempts' => $submitAttempts, 'images'=>$images]), 'update_time' => time()]);
                self::event((int)$c['id'], 'submit', 'success', ['upstream_task_id' => $taskId, 'image_count' => count($images), 'submit_attempts' => $submitAttempts], (int)round((microtime(true) - $started) * 1000));
            });
            if ($images !== []) {
                self::retainReadyImages($consumptionId,$images);
                self::settle($consumptionId, $images, $requestId, $taskId, $response);
                if(self::usesTokenReceipt($price)){
                    $current=AiConsumptionLog::findOrEmpty($consumptionId)->toArray();self::enqueueResultJob($consumptionId,($current['billing_status']??'')==='settled');return self::responseFromConsumption($current);
                }
                self::enqueueResultJob($consumptionId, true);
            } else {
                self::enqueueResultJob($consumptionId);
            }
            if (isset($price['image_item_pricing'])) return self::responseFromConsumption(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
            return ['status' => $images === [] ? 'running' : 'success', 'provider_task_id' => $taskId, 'provider_request_id' => $requestId, 'images' => $images];
        } catch (\Throwable $e) {
            \app\common\service\open_platform\OpenCallContext::rethrowLostAuthority($e);
            if($microSubmission&&self::holdMicroSubmissionError($consumptionId,$e))return self::responseFromConsumption(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
            if (!$microSubmission && self::deferUnacceptedSubmit($consumptionId, $request, $e, $tenantAdminConsumption, $payload)) return self::responseFromConsumption(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
            if ($upstreamAccepted) {
                self::recordAcceptedSubmissionFailure($consumptionId, $taskId, $requestId, $e);
                return ['status' => 'running', 'provider_task_id' => $taskId, 'provider_request_id' => $requestId, 'images' => []];
            }
            if ($e instanceof MarketImageProviderRequestException && $e->wasAccepted()) {
                $receipt = $e->receipt();
                $receipt = (is_array($receipt['data'] ?? null) ? $receipt['data'] : []) + $receipt;
                self::retainMeterReceipt($consumptionId, $receipt, self::taskId($receipt), self::requestId($receipt));
                self::recordAcceptedSubmissionFailure($consumptionId, self::taskId($receipt), self::requestId($receipt), $e);
                if (self::requiresMeterReceipt($price)) MarketBoundedImageSubmission::holdUnknown($consumptionId);
                return self::responseFromConsumption(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
            }
            if (!($e instanceof MarketImageProviderRequestException)) {
                // Unknown acceptance retains the original reservation and cannot be replayed.
                $held = true;
                if (self::requiresMeterReceipt($price)) $held = MarketBoundedImageSubmission::holdUnknown($consumptionId);
                else AiConsumptionLog::where('id', $consumptionId)->whereIn('billing_status', ['reserved', 'pending_usage'])->update([
                    'run_status' => 'pending_confirmation', 'error_code' => 'pending_confirmation',
                    'error_message' => '图片服务受理状态待核对，禁止自动重试', 'finish_time' => 0, 'update_time' => time(),
                ]);
                if($held){self::event($consumptionId, 'submit_unknown', 'pending_confirmation', []);return self::responseFromConsumption(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());}
            }
            if (\app\common\service\open_platform\OpenSubmission::holdUnknown($consumptionId)) return self::responseFromConsumption(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
            self::fail($consumptionId, $e->getMessage(), 'submit_failed');
            throw $e instanceof Exception ? $e : new Exception('图片模型提交失败');
        }
    }

    private static function claimSubmission(int $id, array $price, bool $admin, bool $micro): bool
    {
        if ($micro) return MarketVideoSubmissionService::begin($id);
        if (!$admin && self::requiresMeterReceipt($price)) return MarketBoundedImageSubmission::begin($id);
        // Exactly one durable claim precedes provider I/O, including ordinary image tasks.
        return (bool)AiConsumptionLog::where('id', $id)->where('run_status', 'reserved')->update([
            'run_status' => 'submitting', 'update_time' => time(),
        ]);
    }

    /**
     * Retries only a response that explicitly proves no provider task was
     * accepted (429/5xx or a documented temporary-capacity response). The
     * immutable consumption number remains the local receipt identity; retries are allowed only after proven non-acceptance.
     *
     * @return array{response:array<string,mixed>,attempts:int}
     */
    private static function submitWithTransientRetry(int $consumptionId, string $url, array $payload, bool $singleAttempt = false,bool $durableSubmission = false): array
    {
        $attempt = 0;
        while ($attempt < self::SUBMIT_MAX_ATTEMPTS) {
            $attempt++;
            try {
                return ['response' => $durableSubmission?self::request('POST',$url,$payload):self::requestInSubmitLane($url, $payload), 'attempts' => $attempt];
            } catch (MarketImageProviderRequestException $e) {
                MarketProviderReceipt::record($consumptionId,(int)$e->getCode(),$e->receipt());
                if (\app\common\service\open_platform\OpenCallContext::id() !== '') throw $e;
                if (!self::shouldRetrySubmit($e, $attempt, $singleAttempt)) {
                    throw $e;
                }
                $delay = self::submitRetryDelayMs($attempt);
                self::recordSubmitRetry($consumptionId, $attempt, $delay, $e);
                usleep($delay * 1000);
            }
        }
        throw new Exception('图片模型提交失败');
    }

    /** Only a proven non-acceptance may return to the submission queue. */
    private static function deferUnacceptedSubmit(int $id, array $request, \Throwable $error, bool $admin, ?array $native = null): bool
    {
        if (!$error instanceof MarketImageProviderRequestException || $error->wasAccepted() || !$error->isRetryable()) return false;
        return Db::transaction(static function () use ($id,$request,$error,$admin,$native): bool {
            $ctx=self::context($id,true);if (!$ctx) return false;$c=$ctx['consumption'];
            if (!in_array($c['billing_status'],['reserved','pending_usage'],true) || $c['upstream_task_id'] || $c['upstream_request_id']) return false;
            if (!in_array($c['run_status'],['reserved','submitting','retrying_submit'],true)) return false;
            $job=\app\common\model\ai\AiTaskJob::where(['consumption_id'=>$id,'job_type'=>AiTaskJobService::TYPE_IMAGE_SUBMIT_RETRY])->lock(true)->find();
            $identity=['consumption_id'=>$id,'consume_no'=>(string)$c['consume_no'],'tenant_id'=>(int)$c['tenant_id'],'user_id'=>(int)$c['user_id']];
            if ($job) {
                $saved=json_decode(\app\common\service\open_platform\OpenVault::open($job['payload']['sealed']),true,512,JSON_THROW_ON_ERROR);
                if ($saved['request']!==$request || array_intersect_key($saved,$identity)!==$identity) throw new \RuntimeException('图片重试输入与原请求不一致');
            } else {
                $sealed=\app\common\service\open_platform\OpenVault::seal(json_encode($identity+['request'=>$request,'native'=>$native,'admin'=>$admin],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR));
                AiTaskJobService::enqueue(AiTaskJobService::TYPE_IMAGE_SUBMIT_RETRY,$id,0,['sealed'=>$sealed]);
            }
            $c->save(['run_status'=>'retrying_submit','error_code'=>'submit_retrying','error_message'=>'模型暂忙，原请求已排队继续','update_time'=>time()]);
            self::event($id,'submit_deferred','pending',['provider_http_status'=>(int)$error->getCode()]);
            return true;
        });
    }

    /** Worker continuation never creates another reservation or new paid identity. */
    public static function resumeDeferredSubmit(int $id,array $payload): bool
    {
        $saved=json_decode(\app\common\service\open_platform\OpenVault::open((string)($payload['sealed']??'')),true,512,JSON_THROW_ON_ERROR);
        $claimed=Db::transaction(static function () use ($id,$saved): bool {
            $ctx=self::context($id,true);if(!$ctx)return false;$c=$ctx['consumption'];
            foreach(['consumption_id'=>$id,'consume_no'=>(string)$c['consume_no'],'tenant_id'=>(int)$c['tenant_id'],'user_id'=>(int)$c['user_id']]as$key=>$expected)if(($saved[$key]??null)!==$expected)throw new \RuntimeException('图片重试任务归属不匹配');
            if($c['run_status']!=='retrying_submit'||!in_array($c['billing_status'],['reserved','pending_usage'],true)||$c['upstream_task_id']||$c['upstream_request_id'])return false;
            $c->save(['run_status'=>'reserved','update_time'=>time()]);return true;
        });
        if($claimed)self::submit($id,(array)$saved['request'],(bool)$saved['admin'],$saved['native']??null);
        $c=AiConsumptionLog::findOrEmpty($id);
        return $c->isEmpty() || $c['run_status']!=='retrying_submit';
    }

    private static function holdMicroSubmissionError(int $id,\Throwable $error): bool
    {
        if($error instanceof MarketImageProviderRequestException&&$error->wasAccepted()){
            $receipt=$error->receipt();$nested=is_array($receipt['data']??null)?$receipt['data']:[];$receipt=$nested+$receipt;
            MarketVideoSubmissionService::capture($id,$receipt?:['accepted'=>true],self::taskId($receipt),self::requestId($receipt));
        }
        return MarketVideoSubmissionService::hold($id,$error->getMessage());
    }

    private static function submitRetryDelayMs(int $attempt): int
    {
        return (int)(self::SUBMIT_RETRY_DELAYS_MS[max(0, min(count(self::SUBMIT_RETRY_DELAYS_MS) - 1, $attempt - 1))] ?? 1800);
    }

    private static function shouldRetrySubmit(MarketImageProviderRequestException $error, int $attempt, bool $singleAttempt): bool
    {
        return !$singleAttempt && !$error->wasAccepted() && $error->isRetryable() && $attempt < self::SUBMIT_MAX_ATTEMPTS;
    }

    private static function recordSubmitRetry(int $consumptionId, int $attempt, int $delayMs, \Throwable $e): void
    {
        try {
            AiConsumptionLog::where('id', $consumptionId)->whereIn('run_status', ['reserved','submitting'])->update([
                'response_summary' => ['submit_attempts' => $attempt, 'submit_retrying' => true],
                'error_code' => 'submit_retrying',
                'error_message' => mb_substr($e->getMessage(), 0, 1000),
                'update_time' => time(),
            ]);
            self::event($consumptionId, 'submit_retry', 'retrying', [
                'attempt' => $attempt,
                'delay_ms' => $delayMs,
                'provider_http_status' => (int)$e->getCode(),
            ]);
        } catch (\Throwable $e) {
            \app\common\service\open_platform\OpenCallContext::rethrowLostAuthority($e);
            // Audit failures must not turn a safe supplier retry into a user failure.
        }
    }

    /**
     * One market model must not be hit by a burst from several batch pages at
     * once. This is intentionally shared by every caller of this runtime, not
     * just the short-drama UI. It never holds an application row lock while the
     * provider request is in flight.
     */
    private static function requestInSubmitLane(string $url, array $payload): array
    {
        $lane = 'market-image-submit:' . substr(sha1($url . '|' . (string)($payload['channel'] ?? '') . '|' . (string)($payload['model'] ?? '')), 0, 32);
        $row = Db::query('SELECT GET_LOCK(?, ?) AS acquired', [$lane, self::SUBMIT_LANE_WAIT_SECONDS]);
        if (!(int)($row[0]['acquired'] ?? 0)) {
            throw new MarketImageProviderRequestException('图片模型当前请求较多，请稍后重试', true, 429, false);
        }
        $cooldownKey = 'aigc:' . $lane;
        $connectionLost = false;
        try {
            try {
                $nextAt = (float)Cache::get($cooldownKey, 0);
                $waitMs = (int)ceil(($nextAt - microtime(true)) * 1000);
                if ($waitMs > 0) {
                    usleep($waitMs * 1000);
                }
            } catch (\Throwable $e) {
                \app\common\service\open_platform\OpenCallContext::rethrowLostAuthority($e);
                // The advisory lock still serializes submits when cache is unavailable.
            }
            return self::request('POST', $url, $payload);
        } catch (\Throwable $error) {
            $connectionLost = \app\common\service\open_platform\OpenRecovery::connectionLost($error);
            throw $error;
        } finally {
            try {
                Cache::set($cooldownKey, microtime(true) + (self::SUBMIT_LANE_INTERVAL_MS / 1000), 5);
            } catch (\Throwable $e) {
                \app\common\service\open_platform\OpenCallContext::rethrowLostAuthority($e);
                // A transient cache outage must not break a paid task submit.
            }
            try {
                // A dead connection owns no reusable lane. Retire without another SQL call.
                if (!$connectionLost) Db::query('SELECT RELEASE_LOCK(?)', [$lane]);
            } catch (\Throwable $e) {
                \app\common\service\open_platform\OpenCallContext::rethrowLostAuthority($e);
                Log::warning('Market image submit lane release failed: ' . $e->getMessage());
            }
        }
    }

    /**
     * Restores a task that was submitted to the supplier but was incorrectly
     * refunded by an old local post-submit failure path. This is intentionally
     * narrow: genuine supplier failures and user cancellations stay terminal.
     *
     * @return array{recovered:bool,status:string,provider_task_id:string,provider_request_id:string,billing_status:string}
     */
    public static function recoverAcceptedSubmission(int $consumptionId): array
    {
        $result = Db::transaction(function () use ($consumptionId): array {
            $ctx = self::context($consumptionId, true);
            if ($ctx === null) {
                return ['recovered' => false, 'status' => 'failed', 'provider_task_id' => '', 'provider_request_id' => '', 'billing_status' => ''];
            }
            $consumption = $ctx['consumption'];
            $task = $ctx['app_task'];
            $providerTaskId = trim((string)$consumption['upstream_task_id']);
            $errorCode = trim((string)$consumption['error_code']);
            if ($providerTaskId === ''
                || (string)$consumption['run_status'] !== 'failed'
                || (string)$consumption['billing_status'] !== 'refunded'
                || !in_array($errorCode, ['submit_failed', 'short_drama_image_failed'], true)) {
                return [
                    'recovered' => false,
                    'status' => (string)$consumption['run_status'],
                    'provider_task_id' => $providerTaskId,
                    'provider_request_id' => (string)$consumption['upstream_request_id'],
                    'billing_status' => (string)$consumption['billing_status'],
                ];
            }

            $snapshot = (array)$consumption['price_snapshot'];
            $deferredUsage = MarketUsageSettlementService::isActualUsageSku($snapshot)&&!MarketGenerationMeter::boundedToken((array)($snapshot['billing_meter']??[]));
            $billingStatus = $deferredUsage ? 'pending_usage' : 'reserved';
            $reservationSn = (string)$consumption['consume_no'] . '-recovery-reserve';
            if (!$deferredUsage && ((float)$consumption['reserved_tenant_cost'] > 0 || (float)$consumption['reserved_user_price'] > 0)) {
                PointService::reserveBusinessAmountsInCurrentTransaction(
                    (int)$consumption['tenant_id'],
                    (int)$consumption['user_id'],
                    (float)$consumption['reserved_tenant_cost'],
                    (float)$consumption['reserved_user_price'],
                    $reservationSn,
                    self::taskLabel((string)$task['app_code']) . '提交恢复预占',
                    self::extra($task, $consumption, 'recovered')
                );
            }
            $now = time();
            $consumption->save([
                'run_status' => 'running',
                'billing_status' => $billingStatus,
                'tenant_point_sn' => $reservationSn,
                'user_point_sn' => $reservationSn,
                'error_code' => '',
                'error_message' => '',
                'finish_time' => 0,
                'update_time' => $now,
            ]);
            $task->save([
                'status' => 'running',
                'progress' => max(1, (int)$task['progress']),
                'result_summary' => ['message' => '已恢复已提交的图片模型任务'],
                'finish_time' => 0,
                'update_time' => $now,
            ]);
            return [
                'recovered' => true,
                'status' => 'running',
                'provider_task_id' => $providerTaskId,
                'provider_request_id' => (string)$consumption['upstream_request_id'],
                'billing_status' => $billingStatus,
            ];
        });

        if (!empty($result['recovered'])) {
            AiTaskLifecycleEventService::record($consumptionId, 'submission_recovered', 'running', [
                'upstream_task_id' => (string)$result['provider_task_id'],
            ]);
            self::enqueueResultJob($consumptionId);
        }
        return $result;
    }

    /** @return array<string,mixed> */
    public static function refresh(int $consumptionId): array
    {
        $context = self::context($consumptionId, false);
        if ($context === null) throw new Exception('市场图片消耗记录不存在');
        $c = $context['consumption'];
        if (!in_array((string)$c['billing_status'], ['reserved', 'pending_usage'], true)) return self::responseFromConsumption($c->toArray());
        $boundedToken=self::usesTokenReceipt((array)$c['price_snapshot']);
        if(self::requiresMeterReceipt((array)$c['price_snapshot'])){
            $summary=(array)$c['response_summary'];$receipt=(array)($summary[$boundedToken?'token_meter_receipt':'pixel_meter_receipt']??[]);
            // A completed immediate result has no supplier task to query. Retry
            // local persistence/settlement from its durable receipt only.
            if(!empty($summary['images']) || (trim((string)$c['upstream_task_id'])===''&&$receipt)){
                try{
                    $images=(array)($summary['images']??[]);
                    if(($boundedToken||!$images)&&in_array(self::status($receipt),['failed','error','canceled','cancelled'],true)){
                        self::fail($consumptionId,self::error($receipt),'upstream_failed');
                        return self::responseFromConsumption(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
                    }
                    if(!$images)$images=self::images($receipt,(int)$c['tenant_id'],(int)$c['user_id'],(array)$c['price_snapshot']);
                    if($images){self::retainReadyImages($consumptionId,$images);self::settle($consumptionId,$images,(string)$c['upstream_request_id'],(string)$c['upstream_task_id'],$receipt);}
                }catch(\Throwable $e){self::recordRefreshError($consumptionId,(string)$c['upstream_task_id'],$e);}
                $current=AiConsumptionLog::findOrEmpty($consumptionId)->toArray();
                if(!$boundedToken||trim((string)$c['upstream_task_id'])===''||in_array($current['billing_status'],['settled','refunded'],true))return self::responseFromConsumption($current);
            }
        }
        if(MarketVideoSubmissionService::pending($c->toArray()))return self::responseFromConsumption($c->toArray());
        if(MarketVideoSubmissionService::applies($c->toArray())&&!$boundedToken){
            $summary=(array)$c['response_summary'];$receipt=MarketVideoSubmissionService::receipt($c->toArray());
            try{
                $images=(array)($summary['images']??[]);
                if(!$images&&$receipt)$images=self::images($receipt,(int)$c['tenant_id'],(int)$c['user_id'],(array)$c['price_snapshot']);
                if($images){self::retainReadyImages($consumptionId,$images);self::settle($consumptionId,$images,(string)$c['upstream_request_id'],(string)$c['upstream_task_id'],$receipt??[]);self::enqueueResultJob($consumptionId,true);return self::responseFromConsumption(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());}
            }catch(\Throwable $e){self::recordRefreshError($consumptionId,(string)$c['upstream_task_id'],$e);return self::responseFromConsumption(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());}
        }
        $taskId = trim((string)$c['upstream_task_id']);
        if ($taskId === '') {
            return self::responseFromConsumption($c->toArray());
        }
        try {
            $plan = MarketGenerationAdapterRegistry::transport((array)$c['price_snapshot'], 'query', $taskId);
            $response = self::request($plan['method'], self::origin() . $plan['path'], $plan['payload']);
            self::retainMeterReceipt($consumptionId,$response,$taskId,self::requestId($response));
            $status = self::status($response); if(MarketVideoSubmissionService::applies($c->toArray())&&!in_array($status,['failed','error','canceled','cancelled'],true))MarketVideoSubmissionService::capture($consumptionId,$response,$taskId,self::requestId($response));
            if($boundedToken&&in_array($status,['failed','error','canceled','cancelled'],true)){self::fail($consumptionId,self::error($response),'upstream_failed');return self::failureResponse($taskId,self::error($response));}
            $images = self::images($response, (int)$c['tenant_id'], (int)$c['user_id'], (array)$c['price_snapshot']);
            if(!$images&&$boundedToken)$images=(array)(((array)$c['response_summary'])['images']??[]);
            if ($images !== []) { self::retainReadyImages($consumptionId,$images);self::settle($consumptionId, $images, self::requestId($response), $taskId, $response); if(MarketVideoSubmissionService::applies($c->toArray()))self::enqueueResultJob($consumptionId,true); return $boundedToken?self::responseFromConsumption(AiConsumptionLog::findOrEmpty($consumptionId)->toArray()):['status' => 'success', 'provider_task_id' => $taskId, 'images' => $images]; }
            if (in_array($status, ['failed', 'error', 'canceled', 'cancelled'], true)) {
                $message = self::error($response);
                self::fail($consumptionId, $message, 'upstream_failed');
                return self::failureResponse($taskId, $message);
            }
            if (AiTaskLifecycleEventService::isTerminalSuccess($status)) {
                if($boundedToken)return self::responseFromConsumption(AiConsumptionLog::findOrEmpty($consumptionId)->toArray());
                if (AiTaskLifecycleEventService::terminalResultMissing($consumptionId, $status, $taskId)) {
                    $message = '上游图片任务已完成，但未返回可用结果文件';
                    self::fail($consumptionId, $message, 'upstream_result_missing');
                    return self::failureResponse($taskId, $message);
                }
                return ['status' => 'running', 'provider_task_id' => $taskId, 'images' => []];
            }
            self::event($consumptionId, 'poll', 'running', ['upstream_task_id' => $taskId, 'upstream_status' => $status]);
            return ['status' => 'running', 'provider_task_id' => $taskId, 'images' => []];
        } catch (\Throwable $e) {
            \app\common\service\open_platform\OpenCallContext::rethrowLostAuthority($e);
            self::recordRefreshError($consumptionId, $taskId, $e);
            return ['status' => 'running', 'provider_task_id' => $taskId, 'images' => []];
        }
    }

    public static function fail(int $consumptionId, string $message, string $code = 'failed'): void
    {
        Db::transaction(function () use ($consumptionId, $message, $code) {
            $ctx = self::context($consumptionId, true); if ($ctx === null) return;
            $c = $ctx['consumption']; $task = $ctx['app_task'];
            if (in_array((string)$c['billing_status'], ['settled', 'refunded'], true)) return;
            if($code==='request_invalid'&&self::requiresMeterReceipt((array)$c['price_snapshot'])&&(string)$c['run_status']!=='reserved')return;
            if ((float)$c['reserved_tenant_cost'] > 0 || (float)$c['reserved_user_price'] > 0) PointService::releaseReservedBusinessAmountsInCurrentTransaction((int)$c['tenant_id'], (int)$c['user_id'], (float)$c['reserved_tenant_cost'], (float)$c['reserved_user_price'], self::reservationReleaseSn($c), '短剧图片模型失败退回', self::extra($task, $c, 'refunded'));
            $now = time(); $c->save(['run_status' => 'failed', 'billing_status' => 'refunded', 'error_code' => $code, 'error_message' => mb_substr($message, 0, 1000), 'finish_time' => $now, 'update_time' => $now]);
            $task->save(['status' => 'failed', 'progress' => 100, 'result_summary' => ['error' => mb_substr($message, 0, 500)], 'finish_time' => $now, 'update_time' => $now]);
            self::event((int)$c['id'], 'refund', 'success', ['reason' => $message]);
        });
    }

    /**
     * A submitted supplier task can still incur cost after a client disconnects,
     * so only a reservation that has not been submitted can be canceled.
     */
    public static function cancel(int $consumptionId): void
    {
        $context = self::context($consumptionId, false);
        if ($context === null) {
            throw new Exception('市场图片消耗记录不存在');
        }
        $consumption = $context['consumption'];
        if (!in_array((string)$consumption['billing_status'], ['reserved', 'pending_usage'], true)) {
            return;
        }
        if ((string)$consumption['run_status'] !== 'reserved') {
            throw new Exception('图片任务已提交至模型服务，无法取消');
        }
        Db::transaction(function () use ($consumptionId) {
            $ctx = self::context($consumptionId, true);
            if ($ctx === null) {
                return;
            }
            $consumption = $ctx['consumption'];
            $task = $ctx['app_task'];
            if (!in_array((string)$consumption['billing_status'], ['reserved', 'pending_usage'], true) || (string)$consumption['run_status'] !== 'reserved') {
                return;
            }
            if ((float)$consumption['reserved_tenant_cost'] > 0 || (float)$consumption['reserved_user_price'] > 0) PointService::releaseReservedBusinessAmountsInCurrentTransaction(
                (int)$consumption['tenant_id'],
                (int)$consumption['user_id'],
                (float)$consumption['reserved_tenant_cost'],
                (float)$consumption['reserved_user_price'],
                (string)$consumption['consume_no'] . '-release',
                '短剧图片模型取消退回',
                self::extra($task, $consumption, 'refunded')
            );
            $now = time();
            $consumption->save(['run_status' => 'canceled', 'billing_status' => 'refunded', 'error_code' => 'canceled', 'error_message' => '用户取消任务', 'finish_time' => $now, 'update_time' => $now]);
            $task->save(['status' => 'canceled', 'progress' => 100, 'result_summary' => ['error' => '用户取消任务'], 'finish_time' => $now, 'update_time' => $now]);
            self::event((int)$consumption['id'], 'cancel', 'success', []);
        });
    }

    public static function linkBusinessTask(int $appTaskId, int $businessId): void
    {
        if ($appTaskId > 0 && $businessId > 0) {
            AiAppTask::where('id', $appTaskId)->update([
                'business_id' => $businessId,
                'update_time' => time(),
            ]);
        }
    }

    /** A consuming app may set its sale price but never lower market cost. */
    private static function applyBillingOverride(array $quote, array $billingOverride): array
    {
        if ($billingOverride === []) {
            return $quote;
        }
        if(MarketGenerationMeter::boundedToken((array)($quote['market_snapshot']['billing_meter']??[])))throw new Exception('按应用售价结算暂不支持按实际用量计费的图片 SKU');
        if (array_key_exists('tenant_unit_cost', $billingOverride)
            && abs((float)$billingOverride['tenant_unit_cost'] - (float)$quote['tenant_unit_points']) > 0.000001) {
            throw new Exception('应用不能覆盖算力市场平台成本');
        }
        if (array_key_exists('tenant_cost_points', $billingOverride) && abs((float)$billingOverride['tenant_cost_points'] - (float)$quote['tenant_cost_points']) > 0.000001) throw new Exception('应用不能覆盖算力市场平台成本');
        if (array_key_exists('user_charge_points', $billingOverride)) $billingOverride['user_unit_price'] = (float)$billingOverride['user_charge_points'] / max(1, (int)$quote['quantity']);
        if (array_key_exists('user_unit_price', $billingOverride)) {
            $unit = self::points((float)$billingOverride['user_unit_price']);
            $quote['user_unit_points'] = $unit;
            $quote['user_charge_points'] = self::points($unit * max(1, (int)$quote['quantity']));
        }
        return $quote;
    }

    private static function snapshotWithBillingOverride(array $market, array $billingOverride, int $quantity = 1): array
    {
        $snapshot = self::snapshot($market);
        if (isset($snapshot['image_item_pricing'])) {
            $snapshot['image_item_override'] = array_intersect_key($billingOverride, array_flip(['user_unit_price','user_charge_points']));
            $snapshot['image_item_admin'] = !empty($market['_tenant_admin_consumption']);
            $snapshot['requested_image_quantity'] = $quantity;
        }
        if (MarketGenerationPixelMeter::applies((array)($snapshot['billing_meter']??[]))) $snapshot['reserved_image_quantity']=$quantity;
        if (MarketGenerationMeter::boundedToken((array)($snapshot['billing_meter']??[]))) $snapshot['requested_image_quantity']=$quantity;
        if (!empty($market['_tenant_admin_consumption'])) $snapshot['_tenant_admin_image_quantity'] = max(1, $quantity);
        if (array_key_exists('user_charge_points', $billingOverride)) $billingOverride['user_unit_price'] = (float)$billingOverride['user_charge_points'] / max(1, $quantity);
        if (array_key_exists('user_unit_price', $billingOverride)) {
            $snapshot['fixed_user_unit_price'] = self::points((float)$billingOverride['user_unit_price']);
            $snapshot['app_sale_price_override'] = true;
        }
        return $snapshot;
    }

    private static function settle(int $consumptionId, array $images, string $requestId, string $taskId, array $response): void
    {
        Db::transaction(function () use ($consumptionId, $images, $requestId, $taskId, $response) {
            $ctx = self::context($consumptionId, true); if ($ctx === null) return;
            $c = $ctx['consumption']; $task = $ctx['app_task'];
            if (!in_array((string)$c['billing_status'], ['reserved', 'pending_usage'], true)) return;
            $quantity = max(1, count($images)); $snapshot = (array)$c['price_snapshot'];
            $bounded=MarketGenerationMeter::boundedToken((array)($snapshot['billing_meter']??[]));
            $deferredUsage = MarketUsageSettlementService::isActualUsageSku($snapshot)&&!$bounded;
            $actualUsage = $bounded?MarketUsageSettlementService::boundedTokenUsage($response,$snapshot['billing_meter']):MarketUsageSettlementService::tokenUsage($response);
            $itemPricing = $snapshot['image_item_pricing'] ?? null;
            $itemFacts = $snapshot['image_item_facts'] ?? [];
            if (isset($itemFacts['output_limit']) && $quantity > $itemFacts['output_limit']) {
                throw new Exception('实际出图数量超过已预占的计费数量');
            }
            $itemToken = MarketImageItemBilling::isToken($snapshot);
            $itemReceipt = $itemToken ? MarketImageItemBilling::receipt($itemPricing, $response, $itemFacts) : null;
            if(($bounded&&$actualUsage<=0)||($itemToken&&$itemReceipt===null)){
                $c->save(['run_status'=>'running','billing_status'=>'reserved','upstream_request_id'=>$requestId?:(string)$c['upstream_request_id'],'upstream_task_id'=>$taskId?:(string)$c['upstream_task_id'],
                    'usage_snapshot'=>['settlement_basis'=>$itemToken?'awaiting_image_token_items':'awaiting_bounded_token_usage','image_count'=>$quantity],
                    'response_summary'=>array_replace((array)$c['response_summary'],['images'=>$images,'image_count'=>$quantity,'token_meter_receipt'=>$response]),'finish_time'=>0,'update_time'=>time()]);
                $task->save(['status'=>'running','progress'=>90,'finish_time'=>0,'update_time'=>time()]);self::event((int)$c['id'],'await_usage','pending',['image_count'=>$quantity]);return;
            }
            if ($deferredUsage && $actualUsage <= 0) {
                $now = time();
                $c->save(['run_status' => 'success', 'billing_status' => 'pending_usage', 'upstream_request_id' => $requestId ?: (string)$c['upstream_request_id'], 'upstream_task_id' => $taskId ?: (string)$c['upstream_task_id'], 'usage_snapshot' => ['settlement_basis' => 'awaiting_actual_usage'], 'response_summary' => array_replace((array)$c['response_summary'], ['image_count' => $quantity, 'images' => $images]), 'finish_time' => $now, 'update_time' => $now]);
                $task->save(['status' => 'success', 'progress' => 100, 'finish_time' => $now, 'update_time' => $now]);
                self::event((int)$c['id'], 'await_usage', 'pending', ['image_count' => $quantity]);
                return;
            }
            $pixelMeter=(array)($snapshot['billing_meter']??[]);
            $pixels=MarketGenerationPixelMeter::applies($pixelMeter);
            $billedQuantity = $pixels ? MarketGenerationPixelMeter::measured($pixelMeter,$images,(int)($snapshot['reserved_image_quantity']??0)) : (($deferredUsage||$bounded) ? $actualUsage : $quantity);
            $details = [];
            if ($itemPricing !== null) {
                $reservedOutput = (int)($itemFacts['output_limit'] ?? $snapshot['requested_image_quantity'] ?? $quantity);
                if (($itemPricing['basis'] ?? '') === 'image' && $quantity > $reservedOutput) {
                    throw new Exception('实际出图数量超过已预占的计费数量');
                }
                $itemPricing = self::imageUserRates($itemPricing, $itemFacts, $snapshot['image_item_override'] ?? [], $reservedOutput, !empty($snapshot['image_item_admin']));
                [$tenant, $user] = MarketImageItemBilling::amounts($itemPricing, $itemFacts, $quantity, $itemToken?$response:null);
                $details = MarketImageItemBilling::details($itemPricing, $itemFacts, $quantity, $itemReceipt);
                if ($itemReceipt !== null) {
                    $snapshot['settled_supplier_points'] = (float)$response['token_billing']['actual_points'];
                    $c->setAttr('price_snapshot', $snapshot);
                }
            } else {
                [$tenant, $user] = self::settlementAmounts($snapshot, $quantity, $billedQuantity, $deferredUsage);
            }
            if ($deferredUsage) { PointService::assertCanConsumeAmounts((int)$c['tenant_id'], (int)$c['user_id'], $tenant, $user); PointService::consumeBusinessAmountsInCurrentTransaction((int)$c['tenant_id'], (int)$c['user_id'], $tenant, $user, (string)$c['consume_no'], self::taskLabel((string)$task['app_code']) . '实际用量结算', self::extra($task, $c, 'settled')); } else PointService::settleReservedBusinessAmountsInCurrentTransaction((int)$c['tenant_id'], (int)$c['user_id'], (float)$c['reserved_tenant_cost'], (float)$c['reserved_user_price'], $tenant, $user, (string)$c['consume_no'], self::taskLabel((string)$task['app_code']) . '结算', self::extra($task, $c, 'settled'));
            $now = time(); $c->save(['run_status' => 'success', 'billing_status' => 'settled', 'upstream_request_id' => $requestId ?: (string)$c['upstream_request_id'], 'upstream_task_id' => $taskId ?: (string)$c['upstream_task_id'], 'quantity' => $billedQuantity, 'usage_snapshot' => ['image_count' => $quantity, 'actual_token_usage' => ($deferredUsage||$bounded) ? $actualUsage : 0]+($pixels?['actual_megapixels'=>$billedQuantity,'settlement_basis'=>'measured_output_pixels']:[])+($bounded?['settlement_basis'=>'actual_token_usage']:[])+($details?['billing_details'=>$details,'settlement_basis'=>$itemToken?'image_token_items':'image_count_items']:[]), 'response_summary' => array_replace((array)$c['response_summary'], ['image_count' => $quantity, 'images' => $images]), 'actual_tenant_cost' => $tenant, 'actual_user_price' => $user, 'tenant_point_sn' => $deferredUsage ? (string)$c['consume_no'] : (string)$c['consume_no'] . '-reserve', 'user_point_sn' => $deferredUsage ? (string)$c['consume_no'] : (string)$c['consume_no'] . '-reserve', 'error_code' => '', 'error_message' => '', 'refresh_requested_at' => 0, 'finish_time' => $now, 'update_time' => $now]);
            $task->save(['status' => 'success', 'progress' => 100, 'actual_tenant_cost' => $tenant, 'actual_user_price' => $user, 'finish_time' => $now, 'update_time' => $now]);
            self::event((int)$c['id'], 'settle', 'success', ['image_count' => $quantity]);
        });
    }

    /** Server-only opt-in: persisted zero retail also governs delayed usage settlement. */
    private static function tenantAdminMarket(array $market, int $tenantId, int $userId, bool $tenantAdminConsumption): array
    {
        if (!$tenantAdminConsumption) return $market;
        if ($tenantId <= 0 || $userId !== 0) throw new Exception('租户后台调用身份无效');
        $market['tenant_price'] = 0;
        $market['_tenant_admin_consumption'] = true;
        return $market;
    }

    private static function settlementAmounts(array $snapshot, int $quantity, float $billedQuantity, bool $deferredUsage): array
    {
        return MarketGenerationImageBilling::amounts($snapshot, $quantity, $billedQuantity, $deferredUsage);
    }

    /** @return array{product:array<string,mixed>,sku:array<string,mixed>,tenant_price:float} */
    private static function resolve(int $tenantId, array $selection, string $appCode = ''): array
    {
        $frozen = \app\common\service\open_platform\OpenImagePricing::market($tenantId, $selection, 'model');
        if ($frozen !== null) return $frozen;
        $products = $appCode === MarketLayerDecomposition::APP
            ? MarketLayerDecomposition::products()
            : PowerMarketProduct::where(['resource_type' => 'model', 'model_type' => 'image', 'status' => 1]);
        $productId = self::productId($selection);
        $skuId = self::skuId($selection);
        if ($skuId > 0) {
            $sku = PowerMarketSku::where(['id' => $skuId, 'status' => 1, 'sale_status' => 1])->findOrEmpty();
            if ($sku->isEmpty()) throw new Exception('所选图片模型规格已下架');
            if ($productId > 0 && $productId !== (int)$sku['product_id']) {
                throw new Exception('所选图片规格与当前模型不一致，请重新选择规格');
            }
            $product = $products->where('id', (int)$sku['product_id'])->findOrEmpty();
            if ($product->isEmpty()) throw new Exception('所选图片模型已下架');
            $productData = $product->toArray();
            TenantModelPolicyService::assertAllowedForTenant($tenantId, $productData);
            if (IdeogramV3Generation::matches((string)$productData['upstream_model_code'])) {
                $locked = self::arrayValue($sku['locked_params'] ?? []);
                if (isset($locked['generation_type']) && !in_array($locked['generation_type'], IdeogramV3Generation::MODES, true)) {
                    throw new Exception(IdeogramV3Generation::EDIT_ERROR);
                }
            }
            if (($productData['upstream_model_code'] ?? '') === 'ideogram-character') {
                $locked = self::arrayValue($sku['locked_params'] ?? []);
                if (isset($locked['generation_type']) && !in_array($locked['generation_type'], IdeogramCharacterGeneration::MODES, true)) {
                    throw new Exception(IdeogramCharacterGeneration::EDIT_ERROR);
                }
            }
            $market = self::marketRow($tenantId, $productData, $sku->toArray());
            try {
                self::assertSkuMatchesSelection($market, $selection);
            } catch (Exception $e) {
                // Canvas keeps the selected SKU on a node. When a user changes
                // resolution or ratio, re-resolve that node instead of silently
                // submitting the old locked specification.
                if (!in_array($e->getMessage(), ['所选图片 SKU 不支持当前分辨率', '所选图片 SKU 不支持当前比例', '所选图片 SKU 不支持当前参数'], true)) {
                    throw $e;
                }
                return self::resolveProduct($tenantId, $productData, self::withoutSku($selection));
            }
            return $market;
        }

        if ($productId <= 0) throw new Exception('请选择算力市场图片模型');
        $product = $products->where('id', $productId)->findOrEmpty();
        if ($product->isEmpty()) throw new Exception('所选图片模型已下架');
        $productData = $product->toArray();
        TenantModelPolicyService::assertAllowedForTenant($tenantId, $productData);
        return self::resolveProduct($tenantId, $productData, $selection);
    }

    /** @return array{product:array<string,mixed>,sku:array<string,mixed>,tenant_price:float} */
    private static function resolveProduct(int $tenantId, array $product, array $selection): array
    {
        return MarketCatalogReadScope::run(static fn(): array => self::selectProductSku($tenantId, $product, $selection));
    }

    private static function selectProductSku(int $tenantId, array $product, array $selection): array
    {
        $metadata = self::metadata($product);
        $selection = MarketOwnedPlatformFlatSourceRules::normalizeMetadataRequest($metadata, $selection);
        $quality = self::selectionQuality($selection);
        $ratio = self::normalizedRatio(self::firstValue($selection, ['ratio', 'aspect_ratio', 'size']));
        $productId = (int)$product['id'];
        $skus = MarketCatalogSkuReader::forProducts($tenantId, [$productId])[$productId]['available'] ?? [];
        $nativeMode = $skus === [] ? '' : (MarketGenerationMaterials::select($metadata, $selection)['native_mode'] ?? '');
        $pricingError = null;
        foreach ($skus as $market) {
            $sku = (array)$market['sku'];
            $locked = self::arrayValue($sku['locked_params'] ?? []);
            if (!empty($locked['generation_type']) && $nativeMode !== '' && $locked['generation_type'] !== $nativeMode) continue;
            if (!self::pricedParametersMatch($locked, $selection)) continue;
            $choices = self::skuQualityChoices($sku, $metadata, $product);
            if ($quality !== '' && $choices !== [] && !in_array(strtolower($quality), $choices, true)) continue;
            $supportedRatios = self::ratioOptions($locked, $metadata, (string)($product['upstream_model_code'] ?? ''));
            if ($ratio !== '' && $supportedRatios !== [] && !in_array($ratio, $supportedRatios, true)) continue;
            try {
                self::pricingContracts($sku, $tenantId);
            } catch (\InvalidArgumentException $error) {
                $pricingError ??= $error;
                continue;
            }
            return self::marketRow($tenantId, $product, $sku);
        }
        throw $pricingError ?? new Exception($quality === '' ? '所选图片模型暂无可用规格' : '所选图片模型不支持 ' . $quality . ' 分辨率');
    }

    private static function itemizedOutputOptions(array $metadata, array $skus): array
    {
        $kinds = array_column($skus, 'billing_details');
        $hasOutputRate = false;
        foreach ($kinds as $kind) {
            if (isset($kind['items'][0]) && $kind['items'][0]['unit'] === '张输出图') $hasOutputRate = true;
        }
        $field = MarketGenerationSchema::properties(self::arrayValue($metadata['params_schema'] ?? []))['count'] ?? [];
        if (!$hasOutputRate || ($field['type'] ?? '') !== 'integer') return [1];
        $options = array_values(array_filter([1,2,3,4], static fn($n) => isset($field['enum'])
            ? in_array($n, $field['enum'], true)
            : $n >= ($field['minimum'] ?? 1) && $n <= ($field['maximum'] ?? 1)));
        return $options ?: [1];
    }

    private static function assertImageQuantity(array $market, int $quantity): void
    {
        if ($quantity <= 1) {
            return;
        }
        $metadata = self::metadata($market['product']);
        $schema = MarketGenerationSchema::properties(self::arrayValue($metadata['params_schema'] ?? []));
        $nDescription = (string)($schema['n']['description'] ?? '');
        $singleImage = MarketGenerationAdapterRegistry::modelProtocol('image', [
                'model_code'=>$market['product']['upstream_model_code'] ?? '', 'market_metadata'=>$metadata,
                'locked_params'=>self::arrayValue($market['sku']['locked_params'] ?? []),
            ]) === 'qwen_image_v1'
            || preg_match('/(?:仅支持|固定为|only supports|fixed to)\s*1\b/ui', $nDescription) === 1;
        if ($singleImage) {
            throw new Exception('当前图片模型每次任务仅支持生成 1 张图片');
        }
    }

    /** @param array{product:array<string,mixed>,sku:array<string,mixed>,tenant_price:float} $market */
    private static function assertSkuMatchesSelection(array $market, array $selection): void
    {
        $selection=MarketOwnedPlatformFlatSourceRules::normalizeMetadataRequest(self::metadata($market['product']),$selection);
        $locked = self::arrayValue($market['sku']['locked_params'] ?? []);
        $requestedQuality = self::selectionQuality($selection);
        $lockedQuality = self::skuQuality($market['sku'], $locked, self::metadata($market['product']));
        if (!self::pricedParametersMatch($locked, $selection)) throw new Exception('所选图片 SKU 不支持当前参数');
        $choices = self::skuQualityChoices($market['sku'], self::metadata($market['product']), $market['product']);
        $nativeMode = MarketGenerationMaterials::select(self::metadata($market['product']), $selection)['native_mode'] ?? '';
        if (!empty($locked['generation_type']) && $nativeMode !== '' && $locked['generation_type'] !== $nativeMode) throw new Exception('所选图片 SKU 不支持当前分辨率');
        if ($requestedQuality !== '' && $choices !== [] && !in_array(strtolower($requestedQuality), $choices, true)) {
            throw new Exception('所选图片 SKU 不支持当前分辨率');
        }
        $ratio = self::normalizedRatio(self::firstValue($selection, ['ratio', 'aspect_ratio', 'size']));
        $supportedRatios = self::ratioOptions($locked, self::metadata($market['product']), (string)($market['product']['upstream_model_code'] ?? ''));
        if ($ratio !== '' && $supportedRatios !== [] && !in_array($ratio, $supportedRatios, true)) {
            throw new Exception('所选图片 SKU 不支持当前比例');
        }
    }

    private static function withoutSku(array $selection): array
    {
        unset($selection['market_sku_id'], $selection['sku_id'], $selection['image_sku_id']);
        if (isset($selection['params'])) {
            $selection['params'] = self::arrayValue($selection['params']);
            unset($selection['params']['market_sku_id'], $selection['params']['sku_id'], $selection['params']['image_sku_id']);
        }
        return $selection;
    }

    private static function payload(array $snapshot, array $request, string $idempotencyKey, int $tenantId = 0, bool $deferMissingPrompt = false): array
    {
        $request=MarketImageReferenceUrlService::normalizeRequest($request,$tenantId);
        if (MarketGenerationMaterials::modes(self::metadata($snapshot)) !== []
            && (MarketGenerationAdapterRegistry::modelProtocol('image',$snapshot)==='native_v1'||MarketOwnedPlatformFlatSourceRules::applies($snapshot))) {
            $body=MarketOwnedPlatformFlatSourceRules::applies($snapshot)?MarketOwnedPlatformFlatSourceRules::payload($snapshot,$request,$deferMissingPrompt)
                :MarketGenerationRequest::payload($snapshot, $request, $deferMissingPrompt);
            return array_merge(self::marketContext($snapshot), $body, ['model'=>(string)$snapshot['model_code'], 'channel'=>(string)($snapshot['channel_code'] ?? ''), 'idempotency_key'=>$idempotencyKey]);
        }
        $locked = self::arrayValue($snapshot['locked_params'] ?? []);
        $providerParams = (array)($request['provider_params'] ?? []);
        $defaultParams = self::arrayValue($snapshot['default_params'] ?? self::metadata($snapshot)['default_params'] ?? []);
        $schema = self::arrayValue(self::metadata($snapshot)['params_schema'] ?? []);
        $params = array_merge($defaultParams, $locked, $providerParams);
        $ratio = self::normalizedRatio(self::firstValue($locked, ['aspect_ratio', 'ratio']))
            ?: self::normalizedRatio(self::firstValue($request, ['ratio', 'aspect_ratio']))
            ?: self::normalizedRatio(self::firstValue($providerParams, ['aspect_ratio', 'ratio']))
            ?: self::normalizedRatio(self::firstValue($defaultParams, ['aspect_ratio', 'ratio']));
        $requestedQuality = trim((string)($request['quality'] ?? ''));
        $requestedResolution = self::qualityFromText($requestedQuality) !== '' ? $requestedQuality : '';
        $renderQuality = self::firstValue($locked, ['quality'])
            ?: self::firstValue($providerParams, ['quality'])
            ?: self::firstValue($defaultParams, ['quality']);
        if ($renderQuality === '' && $requestedQuality !== '' && self::schemaAcceptsValue($schema, 'quality', $requestedQuality)) {
            $renderQuality = $requestedQuality;
        }
        $outputQuality = self::firstValue($locked, ['resolution', 'image_size'])
            ?: self::firstValue($providerParams, ['resolution', 'image_size'])
            ?: self::skuQuality($snapshot, $locked, self::metadata($snapshot))
            ?: $requestedResolution
            ?: self::firstValue($defaultParams, ['resolution', 'image_size'])
            ?: $requestedQuality;
        $imageSize = self::firstValue($locked, ['image_size', 'size', 'resolution'])
            ?: self::firstValue($providerParams, ['image_size', 'size', 'resolution'])
            ?: self::firstValue($request, ['size', 'image_size', 'resolution'])
            ?: $requestedResolution
            ?: self::firstValue($defaultParams, ['image_size', 'size', 'resolution'])
            ?: $outputQuality;
        foreach (['aspect_ratio', 'ratio', 'quality', 'resolution', 'image_size', 'size'] as $key) {
            unset($params[$key]);
        }
        // The reviewed structured declaration owns these fields. An incomplete
        // original flat declaration must not delete its entire parameters object.
        if(!MarketOwnedPlatformContractRules::applies($snapshot,'qwen_image_v1'))
            $params = self::providerParamsForFlatPayload($params, $schema);
        // URL aliases can represent separate input slots. Resolve each slot without collapsing multiplicity.
        $referenceImages = ($snapshot['image_reference_slot_revision'] ?? 0) === 1
            ? MarketImageReferenceUrlService::normalizeRequest(['reference_images' => (array)($request['reference_images'] ?? [])], $tenantId)['reference_images']
            : MarketImageReferenceUrlService::resolve((array)($request['reference_images'] ?? []), $tenantId);
        if (self::usesStructuredTaskPayload($snapshot)) {
            return MarketGenerationRequest::normalizeLegacyPayload($snapshot,
                self::structuredTaskPayload($snapshot, $request, $params, $referenceImages, $ratio, $outputQuality, $imageSize, $idempotencyKey),
                $request, $deferMissingPrompt);
        }
        $hasSchema = $schema !== [];
        $payload = array_filter(array_merge(self::marketContext($snapshot), [
            'idempotency_key' => $idempotencyKey,
        ]), static fn($v) => $v !== '' && $v !== [] && $v !== null);
        $payload['model'] = (string)$snapshot['model_code'];
        if (isset($snapshot['image_item_pricing']) && self::schemaDeclaresParameter($schema, 'count')) {
            $payload['count'] = max(1, (int)($request['quantity'] ?? 1));
        }
        if (!$hasSchema || self::schemaDeclaresParameter($schema, 'n')) {
            $payload['n'] = max(1, (int)($request['quantity'] ?? 1));
        }
        if (!$hasSchema || self::schemaDeclaresParameter($schema, 'prompt')) {
            $payload['prompt'] = (string)($request['prompt'] ?? '');
        }
        if (!$hasSchema || self::schemaDeclaresParameter($schema, 'negative_prompt')) {
            $payload['negative_prompt'] = (string)($request['negative_prompt'] ?? '');
        }
        $ratioField = self::schemaParameterName($schema, ['aspect_ratio', 'ratio'], $hasSchema ? '' : 'aspect_ratio');
        if ($ratioField !== '') {
            $payload[$ratioField] = $ratio;
        }
        if ($hasSchema) {
            if (self::schemaDeclaresParameter($schema, 'resolution') && $outputQuality !== '') {
                $payload['resolution'] = $outputQuality;
            }
            if (self::schemaDeclaresParameter($schema, 'image_size') && $imageSize !== '') {
                $payload['image_size'] = $imageSize;
            }
            if (self::schemaDeclaresParameter($schema, 'quality') && $renderQuality !== '' && self::schemaAcceptsValue($schema, 'quality', $renderQuality)) {
                $payload['quality'] = $renderQuality;
            }
        } else {
            $payload['resolution'] = $outputQuality;
            $payload['image_size'] = $imageSize;
        }
        $channel = trim((string)($snapshot['channel_code'] ?? ''));
        if ($channel !== '') {
            $payload['channel'] = $channel;
        }
        if ($referenceImages !== []) {
            // Market models do not share one reference-image parameter name.
            // Prefer the name declared by the synchronized model schema.
            $payload[self::referenceImageField($snapshot)] = $referenceImages;
        }
        return MarketGenerationRequest::normalizeLegacyPayload($snapshot,
            array_filter(array_merge($params, $payload), static fn($v) => $v !== '' && $v !== [] && $v !== null),
            $request, $deferMissingPrompt);
    }

    private static function providerParamsForFlatPayload(array $params, array $schema): array
    {
        $schema = self::arrayValue($schema['properties'] ?? $schema);
        foreach (['omit_resolution', 'task_query'] as $key) {
            unset($params[$key]);
        }
        foreach (array_keys($params) as $key) {
            if (is_string($key) && (str_starts_with($key, '_')
                || in_array($key, ['urls', 'image_urls', 'images', 'reference_images'], true)
                || ($schema !== [] && !array_key_exists($key, $schema)))) {
                unset($params[$key]);
            }
        }
        return $params;
    }

    private static function usesStructuredTaskPayload(array $snapshot): bool
    {
        return in_array(MarketGenerationAdapterRegistry::modelProtocol('image', $snapshot), ['qwen_image_v1','image_messages_v1'], true);
    }

    private static function structuredTaskPayload(
        array $snapshot,
        array $request,
        array $params,
        array $referenceImages,
        string $ratio,
        string $quality,
        string $imageSize,
        string $idempotencyKey
    ): array {
        $owned=MarketOwnedPlatformContractRules::applies($snapshot,'qwen_image_v1');
        $provider=(array)($request['provider_params']??[]);
        $nativeInput=$owned&&array_key_exists('input',$provider);
        if($owned){
            MarketOwnedPlatformContractRules::assertEnvelope($snapshot,$request);
            if(array_key_exists('n',(array)($provider['parameters']??[]))&&$provider['parameters']['n']!==1&&$provider['parameters']['n']!=='1')
                throw new Exception('当前图片模型每次任务仅支持生成 1 张图片');
        }
        if($nativeInput){
            if(!is_array($provider['input'])||!MarketOwnedPlatformContractRules::valid([
                'profile'=>'qwen_image_v1','source_revision'=>MarketOwnedPlatformContractRules::REVISION],
                ['input'=>$provider['input'],'parameters'=>$provider['parameters']??null]))
                throw new Exception('原生图片请求不符合已审核的消息与参数合同');
            if($referenceImages!==[]||MarketGenerationMaterials::assets($request)!==[])throw new Exception('请勿同时使用业务素材和原生参数提供同一请求的素材');
            $nativeText='';foreach($provider['input']['messages'][0]['content']as$item)if(array_key_exists('text',$item))$nativeText=$item['text'];
            if(trim((string)($request['prompt']??''))!==''&&trim((string)$request['prompt'])!==trim($nativeText))throw new Exception('请勿同时提供不同的文本来源');
        }
        $structuredInput = $nativeInput ? $provider['input'] : (self::isQwenImage($snapshot) ? [] : self::arrayValue($params['input'] ?? []));
        $structuredParameters = self::arrayValue($params['parameters'] ?? []);
        if (self::isQwenImage($snapshot)) {
            $structuredParameters = self::qwenDocumentedParameters($structuredParameters);
        }
        unset($params['input'], $params['parameters']);
        $params = self::providerParamsForStructuredPayload($params, $snapshot);

        $input = $nativeInput ? $structuredInput : array_replace_recursive([
            'messages' => MarketGenerationMaterialEncoding::imageMessages((string)($request['prompt'] ?? ''), $referenceImages)['messages'],
        ], $structuredInput);

        $parameters = array_merge($params, $structuredParameters);
        // Qwen 3.0 documents n=1 only. The reservation rejects a larger
        // quantity before billing; other structured models may use n>1.
        $parameters['n'] = self::isQwenImage($snapshot) ? 1 : max(1, (int)($request['quantity'] ?? 1));
        $size = self::structuredSize($snapshot, $request, $parameters, $ratio, $quality, $imageSize);
        if ($size !== '') {
            $parameters['size'] = $size;
        }
        $negativePrompt = trim((string)($request['negative_prompt'] ?? $parameters['negative_prompt'] ?? ''));
        if ($negativePrompt !== '') {
            $parameters['negative_prompt'] = $negativePrompt;
        }
        if ($referenceImages !== [] && (string)($parameters['prompt_extend_mode'] ?? '') === 'agent') {
            $revision=$snapshot['generation_validation_revision'] ?? (isset($snapshot['product_id'],$snapshot['sku_id'])?0:8);
            if (self::isQwenImage($snapshot) && $revision>=8) throw new Exception('当前模型的参考图编辑仅支持 direct 提示词优化模式');
            $parameters['prompt_extend_mode'] = 'direct';
        }

        // Qwen's structured task endpoint treats the generic sku_key as an
        // input-type selector. Keep the explicit market aliases for billing,
        // but do not send that provider-reserved alias in this contract.
        $marketContext = self::marketContext($snapshot);
        unset($marketContext['sku_key']);
        $payload = array_merge($marketContext, [
            'model' => (string)$snapshot['model_code'],
            'input' => $input,
            'parameters' => $parameters,
            'idempotency_key' => $idempotencyKey,
        ]);
        $channel = trim((string)($snapshot['channel_code'] ?? ''));
        if ($channel !== '') {
            $payload['channel'] = $channel;
        }
        $callback = trim((string)($request['callback_url'] ?? ($owned?($provider['callback_url']??''):'')));
        if ($callback !== '') {
            $payload['callback_url'] = $callback;
        }
        return self::filterEmptyPayload($payload);
    }

    private static function providerParamsForStructuredPayload(array $params, array $snapshot): array
    {
        foreach (['omit_resolution', 'resolution', 'image_size', 'aspect_ratio', 'ratio'] as $key) {
            unset($params[$key]);
        }
        foreach (array_keys($params) as $key) {
            if (is_string($key) && (str_starts_with($key, '_') || $key === 'task_query')) {
                unset($params[$key]);
            }
        }
        return self::isQwenImage($snapshot) ? self::qwenDocumentedParameters($params) : $params;
    }

    private static function qwenDocumentedParameters(array $params): array
    {
        return array_intersect_key($params, array_flip([
            'n', 'size', 'prompt_extend', 'prompt_extend_mode',
            'negative_prompt', 'seed', 'watermark',
        ]));
    }

    private static function isQwenImage(array $snapshot): bool
    {
        return MarketGenerationAdapterRegistry::modelProtocol('image', $snapshot) === 'qwen_image_v1';
    }

    /** Business callers supply dimensions; only the shared protocol adapter interprets them. */
    public static function withDimensionSelection(array $snapshot, array $request, array $selection): array
    {
        if (!self::isQwenImage($snapshot)) return $request;
        $selection = array_replace((array)($selection['params'] ?? []), $selection);
        foreach (['size', 'image_size', 'resolution'] as $key) {
            if (isset($selection[$key])) $request[$key] = $selection[$key];
        }
        $provider = (array)($selection['provider_params'] ?? []);
        $request['provider_params'] = array_intersect_key($provider, array_flip(['size', 'image_size', 'resolution']));
        if (isset($provider['parameters']['size'])) $request['provider_params']['parameters']['size'] = $provider['parameters']['size'];
        return $request;
    }

    /** Compatibility entry for existing integrations. */
    public static function qwenDimensionSummary(array $snapshot, array $request): array
    {
        return self::dimensionSummary($snapshot, $request);
    }

    /** Pure dimension preflight; adapters without a dimension transform return no summary. */
    public static function dimensionSummary(array $snapshot, array $request): array
    {
        if (!self::isQwenImage($snapshot)) {
            return [];
        }

        $request['reference_images'] = [];
        $payload = self::payload($snapshot, $request, '');

        return [
            'submitted_size' => (string)($payload['parameters']['size'] ?? ''),
            'requested_ratio' => self::firstValue($request, ['ratio', 'aspect_ratio']),
            'requested_quality' => self::firstValue($request, ['quality', 'resolution', 'image_size']),
        ];
    }

    private static function qwenSize(string $ratio, string $quality, string $explicitSize = ''): string
    {
        $target = self::ratioNumber($ratio);
        if ($ratio !== '' && ($target < 0.125 || $target > 8)) {
            throw new Exception('Qwen Image 图片比例须在 1:8 至 8:1 之间');
        }

        if ($explicitSize !== '') {
            if (preg_match('/^(\d+)\s*[*xX]\s*(\d+)$/', trim($explicitSize), $matches) !== 1) {
                throw new Exception('Qwen Image 图片尺寸须为宽*高');
            }
            $width = (int)$matches[1];
            $height = (int)$matches[2];
        } else {
            if (!in_array(strtolower($quality), ['1k', '2k'], true)) {
                throw new Exception('Qwen Image 请选择 1k 或 2k 图片规格');
            }
            $longSide = self::qualityLongSide($quality);
            $width = $target >= 1 ? $longSide : $longSide * $target;
            $height = $target >= 1 ? $longSide / $target : $longSide;
            $scale = max(1, sqrt((512 * 512) / ($width * $height)));
            $width = (int)($scale > 1 ? ceil($width * $scale) : round($width));
            $height = (int)($scale > 1 ? ceil($height * $scale) : round($height));
        }

        if ($width <= 0 || $height <= 0 || $width * $height < 512 * 512 || $width * $height > 2048 * 2048 || $width / $height < 0.125 || $width / $height > 8) {
            throw new Exception('Qwen Image 图片总像素须在 512*512 至 2048*2048 之间，比例须在 1:8 至 8:1 之间');
        }
        if ($target > 0 && min(abs($width - $height * $target), abs($height - $width / $target)) > 1) {
            throw new Exception('Qwen Image 图片尺寸与所选 ' . $ratio . ' 比例不一致');
        }

        return $width . '*' . $height;
    }

    private static function structuredSize(array $snapshot, array $request, array $parameters, string $ratio, string $quality, string $imageSize): string
    {
        if (self::isQwenImage($snapshot)) {
            $explicitSize = trim((string)($parameters['size'] ?? $request['size'] ?? ''));
            if ($explicitSize === '' && preg_match('/^\d+\s*[*xX]\s*\d+$/', trim($imageSize)) === 1) {
                $explicitSize = $imageSize;
            }
            if ($ratio !== '' || $explicitSize !== '') {
                return self::qwenSize($ratio, $quality, $explicitSize);
            }
        }

        foreach ([$parameters['size'] ?? '', $request['size'] ?? '', $imageSize] as $candidate) {
            $candidate = trim((string)$candidate);
            if (preg_match('/^\d+\s*[*xX]\s*\d+$/', $candidate) === 1) {
                return str_replace(['x', 'X', ' '], ['*', '*', ''], $candidate);
            }
        }
        $allowed = self::documentedSizeOptions($snapshot);
        if ($allowed !== []) {
            $qualityOptions = self::sizeOptionsForQuality($allowed, $quality);
            if ($qualityOptions !== []) {
                if ($ratio === '') {
                    return $qualityOptions[0];
                }
                if (!self::hasSizeRatio($qualityOptions, $ratio)) {
                    throw new Exception('当前图片规格不支持 ' . $ratio . ' 比例，请切换到该规格支持的比例');
                }
                $matched = self::sizeOptionForRatio($qualityOptions, $ratio);
            } else {
                $matched = self::sizeOptionForRatio($allowed, $ratio ?: '1:1', $quality);
            }
            if ($matched !== '') {
                return $matched;
            }
        }
        if ($quality !== '') {
            [$w, $h] = self::dimensionsForRatio($ratio ?: '1:1', self::qualityLongSide($quality));
            if ($w > 0 && $h > 0) {
                return $w . '*' . $h;
            }
        }
        return '';
    }

    /** @param array<int,string> $options @return array<int,string> */
    private static function sizeOptionsForQuality(array $options, string $quality): array
    {
        $quality = self::qualityFromText($quality);
        if ($quality === '') {
            return [];
        }
        return array_values(array_filter($options, static fn(string $option): bool => self::sizeQualityLabel($option) === $quality));
    }

    /** @param array<int,string> $options */
    private static function hasSizeRatio(array $options, string $ratio): bool
    {
        $target = self::ratioNumber($ratio);
        if ($target <= 0) {
            return false;
        }
        foreach ($options as $option) {
            if (preg_match('/^(\d+)\s*[*xX]\s*(\d+)$/', trim($option), $match) !== 1) {
                continue;
            }
            if (abs(((int)$match[1] / max(1, (int)$match[2])) - $target) < 0.000001) {
                return true;
            }
        }
        return false;
    }

    /** @return array<int,string> */
    private static function documentedSizeOptions(array $snapshot): array
    {
        $metadata = self::metadata($snapshot);
        $attributes = (array)($snapshot['pricing_attributes'] ?? $metadata['pricing_attributes'] ?? $metadata['pricing_v2']['attributes'] ?? []);
        foreach ($attributes as $attribute) {
            if (!is_array($attribute)) {
                continue;
            }
            $path = strtolower(trim((string)($attribute['param_path'] ?? $attribute['code'] ?? '')));
            if (!in_array($path, ['size', 'parameters.size'], true)) {
                continue;
            }
            $options = array_values(array_filter(array_map('strval', (array)($attribute['options'] ?? []))));
            if ($options !== []) {
                return $options;
            }
        }
        return [];
    }

    private static function sizeOptionForRatio(array $options, string $ratio, string $quality = ''): string
    {
        if ($ratio === '') {
            return '';
        }
        $target = self::ratioNumber($ratio);
        if ($target <= 0) {
            return '';
        }
        $best = '';
        $bestDelta = PHP_FLOAT_MAX;
        $bestLongDelta = PHP_INT_MAX;
        $targetLong = $quality !== '' ? self::qualityLongSide($quality) : 0;
        foreach ($options as $option) {
            if (preg_match('/^(\d+)\s*[*xX]\s*(\d+)$/', trim((string)$option), $match) !== 1) {
                continue;
            }
            $width = (int)$match[1];
            $height = (int)$match[2];
            $value = $width / max(1, $height);
            $delta = abs($value - $target);
            $longDelta = $targetLong > 0 ? abs(max($width, $height) - $targetLong) : 0;
            if ($delta < $bestDelta || (abs($delta - $bestDelta) < 0.000001 && $longDelta < $bestLongDelta)) {
                $best = str_replace(['x', 'X', ' '], ['*', '*', ''], (string)$option);
                $bestDelta = $delta;
                $bestLongDelta = $longDelta;
            }
        }
        return $best;
    }

    /** @return array{0:int,1:int} */
    private static function dimensionsForRatio(string $ratio, int $longSide): array
    {
        $value = self::ratioNumber($ratio);
        if ($value <= 0 || $longSide <= 0) {
            return [0, 0];
        }
        if ($value >= 1) {
            return [$longSide, max(512, (int)round($longSide / $value))];
        }
        return [max(512, (int)round($longSide * $value)), $longSide];
    }

    private static function ratioNumber(string $ratio): float
    {
        $ratio = trim($ratio);
        if ($ratio === '' || strtolower($ratio) === 'auto') {
            return 0.0;
        }
        if (preg_match('/^(\d+(?:\.\d+)?)\s*:\s*(\d+(?:\.\d+)?)$/', $ratio, $match) !== 1) {
            return 0.0;
        }
        return (float)$match[1] / max(0.000001, (float)$match[2]);
    }

    private static function qualityLongSide(string $quality): int
    {
        if (preg_match('/(\d+(?:\.\d+)?)\s*k/i', $quality, $match) === 1) {
            return max(512, (int)round((float)$match[1] * 1024));
        }
        return 1024;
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

    private static function referenceImageField(array $snapshot): string
    {
        $metadata = self::arrayValue($snapshot['market_metadata'] ?? []);
        if ($metadata === [] && (int)($snapshot['product_id'] ?? 0) > 0) {
            $product = PowerMarketProduct::where('id', (int)$snapshot['product_id'])->findOrEmpty();
            if (!$product->isEmpty()) {
                $metadata = self::metadata($product->toArray());
            }
        }
        $schema = self::arrayValue($metadata['params_schema'] ?? []);
        foreach (['urls', 'image_urls', 'images', 'reference_images'] as $field) {
            if (array_key_exists($field, $schema)) {
                return $field;
            }
        }
        return 'image_urls';
    }

    private static function schemaParameterName(array $schema, array $candidates, string $fallback): string
    {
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

    private static function schemaAcceptsValue(array $schema, string $parameter, string $value): bool
    {
        $definition = self::schemaParameterDefinition($schema, $parameter);
        if ($definition === []) {
            return true;
        }
        $options = $definition['enum'] ?? $definition['options'] ?? [];
        if (is_string($options)) {
            $decoded = json_decode($options, true);
            $options = is_array($decoded) ? $decoded : (is_scalar($decoded) ? [$decoded] : (preg_split('/\s*(?:\/|,|\|)\s*/', $options, -1, PREG_SPLIT_NO_EMPTY) ?: []));
        }
        if (!is_array($options) || $options === []) {
            return true;
        }
        foreach ($options as $option) {
            if (is_scalar($option) && strcasecmp(trim((string)$option), trim($value)) === 0) {
                return true;
            }
        }
        return false;
    }

    private static function schemaParameterDefinition(array $schema, string $parameter, int $depth = 0): array
    {
        if ($depth > 6) {
            return [];
        }
        foreach ($schema as $key => $definition) {
            if (is_string($key) && strcasecmp($key, $parameter) === 0) {
                return is_array($definition) ? $definition : [];
            }
            if (!is_array($definition)) {
                continue;
            }
            $nested = self::schemaParameterDefinition($definition, $parameter, $depth + 1);
            if ($nested !== []) {
                return $nested;
            }
        }
        return [];
    }

    private static function origin(): string
    {
        $source = UpdateSourceClient::getSource(); $base = trim((string)($source['active_base_url'] ?? $source['base_url'] ?? '')); $parts = parse_url($base); $host = (string)($parts['host'] ?? '');
        if ($host === '') throw new Exception('模型 API 暂不可用'); return (string)($parts['scheme'] ?? 'https') . '://' . $host . (isset($parts['port']) ? ':' . (int)$parts['port'] : '');
    }

    private static function request(string $method, string $url, array $payload = []): array
    {
        $source = UpdateSourceClient::getSource(); $key = trim((string)($source['active_api_key'] ?? $source['api_key'] ?? $source['license_key'] ?? '')); if ($key === '') throw new Exception('模型 API 暂不可用');
        $ch = curl_init(); $headers = ['Authorization: Bearer ' . $key, 'Accept: application/json', 'Content-Type: application/json'];
        curl_setopt_array($ch, [CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 120, CURLOPT_HTTPHEADER => $headers, CURLOPT_SSL_VERIFYPEER => UpdateSourceClient::sslVerify($source), CURLOPT_SSL_VERIFYHOST => UpdateSourceClient::sslVerify($source) ? 2 : 0]);
        if ($method === 'POST') { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)); }
        $body = curl_exec($ch); $errno = curl_errno($ch); $error = curl_error($ch); $http = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE); curl_close($ch);
        // A transport timeout is intentionally not retried here: the supplier
        // may have accepted the request after the connection was interrupted.
        if ($errno) throw new Exception('cURL error '.$errno.': '.($error ?: '图片模型网络请求失败')); $data = json_decode((string)$body, true); if (!is_array($data)) throw new Exception('图片模型响应格式错误');
        if ($http >= 400 || isset($data['error']) || (isset($data['code']) && (int)$data['code'] !== 1)) {
            if ($method === 'POST') \app\common\service\open_platform\OpenCallContext::providerFailure($http, (string)$body, self::taskId($data) !== '');
            throw new MarketImageProviderRequestException(self::error($data), self::isExplicitTransientProviderResponse($http, $data), $http, self::taskId($data) !== ''||self::taskId((array)($data['data']??[]))!=='', $data);
        }
        return is_array($data['data'] ?? null) ? $data['data'] : $data;
    }

    /** A retry must be based on an explicit provider rejection, never guesswork. */
    private static function isExplicitTransientProviderResponse(int $httpStatus, array $data): bool
    {
        if (in_array($httpStatus, [408, 425, 429, 500, 502, 503, 504], true)) {
            return true;
        }
        $raw = strtolower((string)json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        foreach (['rate_limit', 'rate limit', 'too_many_requests', 'throttl', 'temporar', 'overload', 'capacity', 'busy', '服务繁忙', '限流', '暂时无法处理'] as $needle) {
            if (str_contains($raw, $needle)) {
                return true;
            }
        }
        return false;
    }

    private static function recordRefreshError(int $consumptionId, string $taskId, \Throwable $e): void
    {
        $message = mb_substr($e->getMessage() ?: '图片任务查询失败', 0, 1000);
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
        } catch (\Throwable $e) {
            \app\common\service\open_platform\OpenCallContext::rethrowLostAuthority($e);
            // Diagnostics must not interrupt the next provider retry.
        }
    }

    /** @return array<int,array<string,mixed>> */
    private static function images(array $data, int $tenantId, int $userId, array $snapshot=[]): array
    {
        $pixelMeter=(array)($snapshot['billing_meter']??[]);
        if(MarketGenerationPixelMeter::applies($pixelMeter))
            return MarketPixelImageResult::persist($snapshot,$data,$tenantId,$userId,self::status($data),self::taskId($data));
        if(MarketGenerationMeter::boundedToken($pixelMeter)||MarketImageItemBilling::isToken($snapshot)){
            $svg = !empty($snapshot['image_item_facts']['author']);
            if(in_array(self::status($data),['failed','error','canceled','cancelled'],true))return [];
            $images=[];
            foreach(array_values(array_unique(AiTaskResultUrlService::collectImages($data)))as$url){
                $asset = $svg ? AigcImageAssetService::persistGeneratedSvg($url,$tenantId,$userId)
                    : AigcImageAssetService::persistGeneratedImage($url,$tenantId,$userId,true);
                if(empty($asset['stored'])||(!$svg&&((int)($asset['width']??0)<1||(int)($asset['height']??0)<1)))throw new Exception('生成图片尚未完成核验转存');
                $images[]=['image_uri'=>(string)$asset['uri'],'width'=>(int)($asset['width']??0),'height'=>(int)($asset['height']??0),
                    'storage_scope'=>(string)($asset['storage_scope']??'tenant'),'storage_engine'=>(string)($asset['storage_engine']??'local'),'storage_domain'=>(string)($asset['storage_domain']??'')];
            }
            return $images;
        }
        $urls = [];
        foreach ([
            $data['images'] ?? [],
            $data['image_urls'] ?? [],
            $data['data'] ?? [],
            $data['results'] ?? [],
            $data['result']['images'] ?? [],
            $data['result']['image_urls'] ?? [],
            $data['result']['results'] ?? [],
            $data['result']['data'] ?? [],
            $data['output'] ?? [],
            $data['output']['choices'] ?? [],
            $data['output']['images'] ?? [],
            $data['output']['image_urls'] ?? [],
            $data['output']['results'] ?? [],
        ] as $rows) {
            self::collectImageUrls($rows, $urls);
        }
        if ($urls === [] && ($snapshot['channel_code'] ?? '') === 'official'
            && MarketLayerDecomposition::profile((string)($snapshot['model_code'] ?? '')) !== null) {
            // Accept the supplier's resultUrls envelope when the gateway has not normalized it.
            foreach ([$data, $data['data'] ?? [], $data['result'] ?? []] as $envelope) {
                if (!is_array($envelope)) continue;
                $encoded = $envelope['resultJson'] ?? null;
                $decoded = is_string($encoded) ? json_decode($encoded, true) : null;
                self::collectImageUrls($envelope['resultUrls'] ?? $decoded['resultUrls'] ?? [], $urls);
            }
        }
        $result = [];
        $urls = array_values(array_unique($urls));
        $outputLimit = $snapshot['image_item_facts']['output_limit'] ?? null;
        if ($outputLimit !== null && count($urls) > $outputLimit) {
            throw new Exception('实际出图数量超过已预占的计费数量');
        }
        foreach ($urls as $url) {
            $stored = AigcImageAssetService::persistGeneratedImage($url, $tenantId, $userId, $outputLimit !== null);
            $result[] = [
                'image_uri' => (string)$stored['uri'],
                'width' => (int)($stored['width'] ?? 0),
                'height' => (int)($stored['height'] ?? 0),
                'storage_scope' => (string)($stored['storage_scope'] ?? 'tenant'),
                'storage_engine' => (string)($stored['storage_engine'] ?? 'local'),
                'storage_domain' => (string)($stored['storage_domain'] ?? ''),
            ];
        }
        return $result;
    }

    private static function collectImageUrls($value, array &$urls): void
    {
        if (is_string($value)) {
            if (preg_match('/^(https?:\/\/|data:image\/)/i', $value) === 1) {
                $urls[] = $value;
            }
            return;
        }
        if (!is_array($value)) {
            return;
        }
        foreach (['url', 'image_url', 'image', 'uri', 'src', 'origin_url', 'download_url'] as $key) {
            if (array_key_exists($key, $value)) {
                self::collectImageUrls($value[$key], $urls);
            }
        }
        foreach (['choices', 'content', 'message', 'result', 'results', 'images', 'image_urls', 'output', 'data'] as $key) {
            if (array_key_exists($key, $value)) {
                self::collectImageUrls($value[$key], $urls);
            }
        }
        foreach ($value as $key => $item) {
            if (!is_int($key)) {
                continue;
            }
            self::collectImageUrls($item, $urls);
        }
    }

    private static function taskId(array $data): string { foreach ([$data['task_id'] ?? null, $data['id'] ?? null, $data['task']['id'] ?? null, $data['output']['task_id'] ?? null, $data['output']['id'] ?? null] as $v) if (is_scalar($v) && (string)$v !== '') return (string)$v; return ''; }
    private static function requestId(array $data): string { return (string)($data['request_id'] ?? $data['id'] ?? $data['output']['request_id'] ?? $data['output']['id'] ?? ''); }
    private static function status(array $data): string { return strtolower((string)($data['status'] ?? $data['state'] ?? $data['task_status'] ?? $data['output']['status'] ?? $data['output']['task_status'] ?? '')); }
    private static function error(array $data): string
    {
        return UpstreamErrorMessageService::fromResponse($data);
    }
    private static function marketContext(array $snapshot): array { $skuKey = trim((string)($snapshot['sku_key'] ?? '')); $skuId = (int)($snapshot['sku_id'] ?? 0); return ['market_product_id' => (int)($snapshot['product_id'] ?? 0), 'market_sku_id' => $skuId, 'sku_id' => $skuId, 'market_sku_key' => $skuKey, 'sku_key' => $skuKey, 'pricing_sku_key' => $skuKey, 'price_source' => 'power_market_sku']; }
    private static function friendlyError(string $message): string { $message = trim($message); if ($message !== '' && str_contains($message, 'SKU') && str_contains($message, '定价') && str_contains($message, '未配置')) return '算力市场图片模型 SKU 定价未配置，请先同步/上架该 SKU 并确认上游价格后再生成'; return mb_substr($message !== '' ? $message : '图片模型调用失败', 0, 1000); }
    private static function marketRow(int $tenantId, array $product, array $sku): array { $tenant = TenantPowerMarketSkuPrice::where(['tenant_id' => $tenantId, 'sku_id' => (int)$sku['id']])->findOrEmpty(); if (!$tenant->isEmpty() && (int)$tenant['sale_status'] !== 1) throw new Exception('租户未上架该图片模型规格'); return ['product' => $product, 'reference_limit' => self::referenceLimit(self::metadata($product))] + MarketCatalogSkuReader::requirePriced($tenantId, $sku, $tenant->toArray()); }
    private static function skuId(array $selection): int { $value = $selection['market_sku_id'] ?? $selection['sku_id'] ?? $selection['model_id'] ?? $selection['channel'] ?? $selection['image_model_id'] ?? ''; if (is_string($value) && str_starts_with($value, 'market_image_model:')) return 0; return (int)(is_string($value) ? preg_replace('/^market_sku:/', '', $value) : $value); }
    private static function modelId(int $productId): string { return 'market_image_model:' . $productId; }
    private static function productId(array $selection): int
    {
        $productId = max(0, (int)($selection['market_product_id'] ?? 0));
        $nested = self::arrayValue($selection['params'] ?? []);
        foreach ([$selection['model_id'] ?? '', $selection['image_model_id'] ?? '', $selection['channel'] ?? '',
            $selection['channel_code'] ?? '', $nested['model_id'] ?? ''] as $candidate) {
            if (!is_string($candidate) || !preg_match('/^market_image_model:([0-9]+)$/D', $candidate, $match)) continue;
            $candidateId = (int)$match[1];
            if ($candidateId === 0) continue;
            if ($productId > 0 && $productId !== $candidateId) {
                throw new Exception('图片模型选择不一致，请重新选择模型');
            }
            $productId = $candidateId;
        }
        return $productId;
    }
    private static function selectionQuality(array $selection): string { $nested = self::arrayValue($selection['params'] ?? []); foreach (['quality', 'resolution', 'image_size', 'size'] as $key) { $value = trim((string)($selection[$key] ?? $nested[$key] ?? '')); if ($value !== '') return self::qualityFromText($value) ?: $value; } return ''; }
    private static function qualityLabel(string $quality): string { return preg_replace_callback('/(\\d+)k\\b/i', static fn(array $match): string => $match[1] . 'K', $quality) ?: $quality; }
    /** @return array<int,string> */
    private static function modelQualityOptions(array $product, array $meta): array
    {
        $schema = self::arrayValue($meta['params_schema'] ?? []);
        $schema = MarketGenerationSchema::properties($schema);
        $values = $meta['quality_options'] ?? $meta['resolution_options'] ?? null;
        if($values===null){
            $values=[];
            foreach(['resolution','image_size','quality']as$key){
                if($key==='image_size'&&MarketGenerationSchema::isAspectRatioDefinition($schema[$key]??[]))continue;
                $values=MarketGenerationSchema::choices($schema[$key]??[]);if($values!==[])break;
            }
        }
        if(MarketGenerationSchema::isAspectRatioDefinition(['enum'=>$values]))$values=[];
        if (is_string($values)) {
            $values = preg_split('/\s*\/\s*/', $values) ?: [];
        }
        $qualities = array_values(array_unique(array_filter(array_map(
            static fn($value): string => strtolower(trim((string)(is_array($value) ? ($value['value'] ?? $value['code'] ?? '') : $value))),
            (array)$values
        ))));
        if ($qualities !== []) {
            return $qualities;
        }
        $source = self::arrayValue($product['source_payload'] ?? []);
        $attributes = (array)($source['pricing_v2']['attributes'] ?? $meta['pricing_v2']['attributes'] ?? []);
        foreach ($attributes as $attribute) {
            if (!is_array($attribute)) {
                continue;
            }
            $path = strtolower(trim((string)($attribute['param_path'] ?? $attribute['code'] ?? '')));
            if (!in_array($path, ['size', 'parameters.size'], true)) {
                continue;
            }
            $sizeQualities = array_values(array_unique(array_filter(array_map(
                static fn($value): string => self::sizeQualityLabel((string)$value),
                (array)($attribute['options'] ?? [])
            ))));
            if ($sizeQualities !== []) {
                return $sizeQualities;
            }
        }
        return [];
    }

    private static function pricedParametersMatch(array $locked, array $selection): bool
    {
        foreach ((array)($selection['provider_params'] ?? []) as $key=>$value) {
            if (!array_key_exists($key,$locked) || str_starts_with($key,'_')) continue;
            if (is_array($value) || is_array($locked[$key])) { if ($value!==$locked[$key]) return false; }
            elseif (strcasecmp((string)$value,(string)$locked[$key])!==0) return false;
        }
        return true;
    }

    private static function skuQualityChoices(array $sku, array $meta, array $product): array
    {
        $locked = self::arrayValue($sku['locked_params'] ?? []);
        if (!empty($locked['_billing_resolution_tier'])) {
            return array_map('strtolower', MarketGenerationSchema::choices(['enum'=>$locked['_billing_resolution_tier']]));
        }
        $quality = self::skuQuality($sku, $locked, $meta);
        return $quality !== '' ? [$quality] : self::modelQualityOptions($product, $meta);
    }

    private static function skuQuality(array $sku, array $locked, array $meta = []): string
    {
        $quality = self::firstValue($locked, ['quality', 'resolution']);
        $schema=MarketGenerationSchema::properties(self::arrayValue($meta['params_schema']??[]));
        $ratioSize=preg_match('/^\d+:\d+$/D',(string)($locked['image_size']??''))||MarketGenerationSchema::isAspectRatioDefinition($schema['image_size']??[]);
        if($quality===''&&!$ratioSize)$quality=self::firstValue($locked,['image_size']);
        if ($quality !== '') {
            return strtolower($quality);
        }
        foreach ([
            $locked['size'] ?? '',
            $locked['_pricing_variant'] ?? '',
            $sku['sku_key'] ?? '',
            $sku['title'] ?? '',
        ] as $value) {
            $quality = self::qualityFromText((string)$value);
            if ($quality !== '') {
                return $quality;
            }
        }
        $source = self::arrayValue($sku['source_payload'] ?? []);
        foreach ([
            $source['locked_params']['size'] ?? '',
            $source['locked_params']['_pricing_variant'] ?? '',
            $source['sku_key'] ?? '',
            $source['title'] ?? '',
        ] as $value) {
            $quality = self::qualityFromText((string)$value);
            if ($quality !== '') {
                return $quality;
            }
        }
        return '';
    }

    private static function qualityFromText(string $value): string
    {
        $value = strtolower(trim($value));
        if ($value === '') {
            return '';
        }
        if (preg_match_all('/(\d+(?:\.\d+)?)\s*k\b/i', $value, $matches) > 0) {
            // A shared fixed-price title can list several supported resolutions.
            // It is not a lock on the first one; use the model schema instead.
            $qualities = array_values(array_unique(array_map(
                static fn(string $number): string => rtrim(rtrim($number, '0'), '.') . 'k',
                $matches[1]
            )));
            return count($qualities) === 1 ? $qualities[0] : '';
        }
        if (preg_match('/(\d+(?:\.\d+)?)\s*[x*]\s*(\d+(?:\.\d+)?)/i', $value, $match) === 1) {
            return self::sizeQualityLabel($match[1] . '*' . $match[2]);
        }
        return '';
    }

    private static function sizeQualityLabel(string $size): string
    {
        if (preg_match('/(\d+)\s*[*xX]\s*(\d+)/', $size, $match) !== 1) {
            return '';
        }
        $long = max((int)$match[1], (int)$match[2]);
        if ($long >= 1800) {
            return '2k';
        }
        if ($long >= 900) {
            return '1k';
        }
        return '';
    }

    private static function metadata(array $product): array
    {
        $direct = self::arrayValue($product['market_metadata'] ?? []);
        if ($direct !== []) {
            return MarketModelCapabilities::applyMetadata($product, MarketGenerationReviewedContract::attachProduct($product,MarketGenerationSourceIdentity::metadata($product,$direct),'image'));
        }
        $source = self::arrayValue($product['source_payload'] ?? []);
        $metadata = MarketModelCapabilities::applyMetadata($product, MarketGenerationReviewedContract::attachProduct($product,MarketGenerationSourceIdentity::metadata($product,self::arrayValue($source['market_metadata'] ?? [])),'image'));
        // Only new selections acquire this policy. An accepted task keeps its frozen metadata.
        if (IdeogramV3Generation::matches((string)($product['upstream_model_code'] ?? ''))) {
            $metadata['_ideogram_generate_remix'] = true;
        } elseif (($product['upstream_model_code'] ?? '') === 'ideogram-character') {
            $metadata['_ideogram_character_auto'] = true;
        }
        return $metadata;
    }
    private static function productDescription(array $product, array $metadata = []): string
    {
        foreach ([
            $product['description'] ?? '',
            $metadata['description'] ?? '',
            $metadata['model_description'] ?? '',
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
    private static function referenceLimit(array $meta): int { if (MarketGenerationMaterials::modes($meta) !== []) return MarketGenerationMaterials::limit($meta, 'image'); $capabilities = self::arrayValue($meta['capabilities'] ?? []); foreach (['max_reference_images','max_reference_image_count','reference_image_limit'] as $key) { if (isset($meta[$key])) return max(0, (int)$meta[$key]); if (isset($capabilities[$key])) return max(0, (int)$capabilities[$key]); } return 0; }
    private static function supportsReferenceImages(array $meta): bool { if (array_key_exists('supports_reference_images', $meta['_local_capability_overrides'] ?? [])) return $meta['_local_capability_overrides']['supports_reference_images']; $capabilities = self::arrayValue($meta['capabilities'] ?? []); if (!empty($meta['supports_reference_images']) || !empty($capabilities['supports_reference_images']) || self::referenceLimit($meta) > 0) return true; $schema = self::arrayValue($meta['params_schema'] ?? []); foreach (['urls', 'image_urls', 'images', 'reference_images'] as $field) if (array_key_exists($field, $schema)) return true; return false; }
    private static function firstValue(array $params, array $keys): string { foreach ($keys as $key) if (isset($params[$key]) && $params[$key] !== '') return (string)$params[$key]; return ''; }
    private static function qualityOptions(array $locked): array { $v = self::skuQuality([], $locked); return $v === '' ? [] : [$v]; }
    private static function resolutionOptions(array $locked): array { $v = self::firstValue($locked, ['quality','resolution','image_size']); return $v === '' ? [] : [['value' => $v, 'label' => $v, 'ratio_options' => self::ratioOptions($locked, [])]]; }
    private static function ratioOptions(array $locked, array $meta, string $modelCode = ''): array
    {
        $value = self::firstValue($locked, ['ratio','aspect_ratio']);
        if ($value !== '') return [$value];
        $schema = MarketGenerationSchema::properties(self::arrayValue($meta['params_schema'] ?? []));
        foreach(['image_size','size']as$field)
            if(MarketGenerationSchema::isAspectRatioDefinition($schema[$field]??[])&&!empty($locked[$field]))return [(string)$locked[$field]];
        $values = MarketGenerationSchema::choices(['enum'=>$meta['supported_ratios'] ?? $meta['ratios'] ?? []]);
        if ($values === []) foreach (['aspect_ratio','ratio','image_size','size'] as $field) {
            $choices = MarketGenerationSchema::choices($schema[$field] ?? []);
            if (in_array($field,['image_size','size'],true)&&!MarketGenerationSchema::isAspectRatioDefinition($schema[$field]??[])) $choices = array_values(array_filter($choices,static fn($v)=>preg_match('/^\d+:\d+$/D',(string)$v)));
            if ($choices !== []) { $values = $choices; break; }
        }
        if ($values === [] && self::isQwenImageModel($modelCode)) $values = self::QWEN_IMAGE_RATIOS;
        return array_values(array_map('strval', $values));
    }
    private static function isQwenImageModel(string $modelCode): bool { return in_array(strtolower(trim($modelCode)), ['qwen-image-3.0', 'qwen-image-3.0-pro'], true); }
    private static function normalizedRatio(string $ratio): string { $ratio = trim($ratio); return self::isPlaceholderRatio($ratio) ? '' : $ratio; }
    private static function isPlaceholderRatio(string $ratio): bool { return trim($ratio) === ''; }
    private static function snapshot(array $market): array { $product = $market['product']; $sku = $market['sku']; $source = self::arrayValue($product['source_payload'] ?? []); return ['generation_validation_revision'=>8, 'image_reference_slot_revision'=>1, 'media_meter_revision'=>1, 'billing_meter' => $market['billing_meter'] ?? null, 'meter_context' => $market['meter_context'] ?? [], 'image_item_pricing'=>$market['image_item_pricing'] ?? null, 'image_item_facts'=>$market['image_item_facts'] ?? [], 'product_id' => (int)$product['id'], 'sku_id' => (int)$sku['id'], 'sku_key' => (string)$sku['sku_key'], 'model_code' => (string)$product['upstream_model_code'], 'channel_code' => (string)$product['upstream_channel_code'], 'resource_type' => PowerMarketService::TYPE_MODEL, 'model_type' => 'image', 'market_metadata' => self::metadata($product), 'pricing_attributes' => array_values(array_filter((array)($source['pricing_v2']['attributes'] ?? []), 'is_array')), 'locked_params' => self::arrayValue($sku['locked_params'] ?? []), 'usage_unit' => (string)$sku['usage_unit'], 'usage_unit_size' => MarketUsageSettlementService::unitSize($sku), 'upstream_price' => (float)$sku['upstream_price'], 'platform_price' => (float)$sku['sale_points'], 'tenant_price' => (float)$market['tenant_price'], 'max_reference_images' => (int)($market['reference_limit'] ?? 0)]; }
    private static function requestSummary(array $request): array { return ['prompt_length' => mb_strlen((string)($request['prompt'] ?? '')), 'reference_image_count' => count((array)($request['reference_images'] ?? [])), 'ratio' => self::firstValue($request, ['ratio', 'aspect_ratio']), 'quality' => (string)($request['quality'] ?? '')]; }
    private static function assertReferenceImagesAllowed(array $market, array $request, bool $deferMissingPrompt = false): void { if (MarketGenerationMaterials::modes(self::metadata($market['product'])) !== []) { self::payload(self::snapshot($market), $request, 'admission', 0, $deferMissingPrompt); return; } $count = count(array_filter((array)($request['reference_images'] ?? []))); if ($count <= 0) return; $meta = self::metadata($market['product']); $limit = (int)($market['reference_limit'] ?? 0); if (!self::supportsReferenceImages($meta)) throw new Exception('所选图片模型不支持参考图'); if ($limit > 0 && $count > $limit) throw new Exception('所选图片模型最多支持 ' . $limit . ' 张参考图'); }
    private static function context(int $consumptionId, bool $lock): ?array { $q = AiConsumptionLog::where('id', $consumptionId); if ($lock) $q->lock(true); $c = $q->findOrEmpty(); if ($c->isEmpty()) return null; $tq = AiAppTask::where('id', (int)$c['app_task_id']); if ($lock) $tq->lock(true); $t = $tq->findOrEmpty(); return $t->isEmpty() ? null : ['consumption' => $c, 'app_task' => $t]; }
    private static function responseFromConsumption(array $c): array
    {
        $summary = self::arrayValue($c['response_summary'] ?? []);
        $pendingMeter=self::requiresMeterReceipt((array)($c['price_snapshot']??[])) || MarketVideoSubmissionService::applies($c);
        if($pendingMeter&&($c['billing_status']??'')!=='settled')$summary['images']=[];
        $response = [
            'status' => $pendingMeter&&!in_array($c['run_status'],['failed','canceled'],true)&&($c['billing_status']??'')!=='settled'?'running':(string)$c['run_status'],
            'provider_task_id' => (string)$c['upstream_task_id'],
            'provider_request_id' => (string)$c['upstream_request_id'],
            'images' => (array)($summary['images'] ?? []),
        ];
        $billingDetails = $c['usage_snapshot']['billing_details'] ?? null;
        if ($billingDetails !== null) $response['billing_details'] = $billingDetails;
        if (MarketImageItemBilling::isToken((array)($c['price_snapshot']??[])) && $response['status']==='running') {
            $response['billing_pending'] = ($c['usage_snapshot']['settlement_basis'] ?? '') === 'awaiting_image_token_items';
        }
        $message = trim((string)($c['error_message'] ?? ''));
        return $message !== '' ? array_merge($response, self::failureFields($message)) : $response;
    }
    private static function requiresMeterReceipt(array $snapshot): bool
    {
        $meter=(array)($snapshot['billing_meter']??[]);
        return MarketGenerationPixelMeter::applies($meter)||self::usesTokenReceipt($snapshot);
    }
    private static function usesTokenReceipt(array $snapshot): bool
    {
        return MarketImageItemBilling::isToken($snapshot)||MarketGenerationMeter::boundedToken((array)($snapshot['billing_meter']??[]));
    }
    private static function retainReadyImages(int $id,array $images): void
    {
        Db::transaction(function()use($id,$images){$c=AiConsumptionLog::lock(true)->findOrEmpty($id);if($c->isEmpty()||(!MarketVideoSubmissionService::applies($c->toArray())&&!self::requiresMeterReceipt((array)($c['price_snapshot']??[]))))return;$summary=(array)$c['response_summary'];$summary['images']=$images;$c->save(['response_summary'=>$summary,'update_time'=>time()]);});
    }
    private static function retainMeterReceipt(int $id,array $receipt,string $taskId,string $requestId): void
    {
        Db::transaction(function()use($id,$receipt,$taskId,$requestId){
            $c=AiConsumptionLog::lock(true)->findOrEmpty($id);
            if($c->isEmpty()||!self::requiresMeterReceipt((array)($c['price_snapshot']??[]))||!in_array((string)$c['billing_status'],['reserved','pending_usage'],true))return;
            $summary=(array)$c['response_summary'];$summary[self::usesTokenReceipt((array)($c['price_snapshot']??[]))?'token_meter_receipt':'pixel_meter_receipt']=$receipt;
            $c->save(['run_status'=>'running','response_summary'=>$summary,'upstream_task_id'=>$taskId?:$c['upstream_task_id'],'upstream_request_id'=>$requestId?:$c['upstream_request_id'],'update_time'=>time()]);
        });
    }
    private static function failureResponse(string $taskId, string $message): array { return array_merge(['status' => 'failed', 'provider_task_id' => $taskId, 'images' => []], self::failureFields($message)); }
    private static function failureFields(string $message): array { return ['error' => $message, 'error_msg' => $message, 'errorDetails' => $message]; }
    /**
     * Queue delivery is recoverable: the durable consumption record already
     * contains the upstream task ID and can be polled again after a worker or
     * request restart. Do not let a queue transaction turn a submitted task
     * into a refunded supplier failure.
     */
    private static function enqueueResultJob(int $consumptionId, bool $processResult = false): void
    {
        // The micro stage owns provider polling. Completed local images still
        // need the common result job to register their canonical asset receipt.
        $micro=AiConsumptionLog::findOrEmpty($consumptionId);
        if(!$micro->isEmpty()&&MarketVideoSubmissionService::applies($micro->toArray())
            && (!$processResult || $micro['run_status']!=='success' || $micro['billing_status']!=='settled'))return;
        try {
            if ($processResult) {
                AiTaskJobService::enqueueProcessResult($consumptionId);
                return;
            }
            AiTaskJobService::enqueueQueryResult($consumptionId);
        } catch (\Throwable $e) {
            \app\common\service\open_platform\OpenCallContext::rethrowLostAuthority($e);
            AiTaskLifecycleEventService::record($consumptionId, 'job_enqueue_failed', 'pending', [
                'job_type' => $processResult ? AiTaskJobService::TYPE_PROCESS_RESULT : AiTaskJobService::TYPE_QUERY_RESULT,
                'reason' => mb_substr($e->getMessage(), 0, 300),
            ]);
            Log::warning('Market image result queue enqueue failed: consumption=' . $consumptionId . ' error=' . $e->getMessage());
        }
    }

    /** Keep an accepted supplier task active even if a local after-submit step fails. */
    private static function recordAcceptedSubmissionFailure(int $consumptionId, string $taskId, string $requestId, \Throwable $e): void
    {
        try {
            $now = time();
            AiConsumptionLog::where('id', $consumptionId)->whereIn('billing_status', ['reserved', 'pending_usage'])->update([
                'run_status' => 'running',
                'upstream_task_id' => $taskId,
                'upstream_request_id' => $requestId,
                'error_code' => '',
                'error_message' => '',
                'finish_time' => 0,
                'update_time' => $now,
            ]);
            AiTaskLifecycleEventService::record($consumptionId, 'post_submit_local_error', 'pending', [
                'upstream_task_id' => $taskId,
                'reason' => mb_substr($e->getMessage(), 0, 300),
            ]);
            self::enqueueResultJob($consumptionId);
        } catch (\Throwable $recoveryError) {
            \app\common\service\open_platform\OpenCallContext::rethrowLostAuthority($recoveryError);
            Log::warning('Market image accepted submission recovery failed: consumption=' . $consumptionId . ' error=' . $recoveryError->getMessage());
        }
    }

    /**
     * Failed legacy submissions may be restored with a distinct reservation.
     * Release the actual reservation source instead of reusing the original
     * release idempotency key, which was already consumed by the old refund.
     */
    private static function reservationReleaseSn(AiConsumptionLog $consumption): string
    {
        $reservationSn = trim((string)($consumption['tenant_point_sn'] ?: $consumption['user_point_sn'] ?: ''));
        if ($reservationSn !== '' && str_ends_with($reservationSn, '-reserve')) {
            return substr($reservationSn, 0, -strlen('-reserve')) . '-release';
        }
        return (string)$consumption['consume_no'] . '-release';
    }

    private static function event(int $id, string $type, string $status, array $summary, int $elapsed = 0): void { AiConsumptionEvent::create(['consumption_id' => $id, 'event_type' => $type, 'event_status' => $status, 'attempt_no' => 1, 'payload_summary' => $summary, 'payload_ciphertext' => '', 'http_status' => 0, 'elapsed_ms' => $elapsed, 'create_time' => time()]); }
    private static function extra(AiAppTask $task, AiConsumptionLog $consumption, string $stage): array { return ['app_code' => (string)($task['app_code'] ?? self::APP_CODE), 'app_task_id' => (int)$task['id'], 'app_task_no' => (string)$task['task_no'], 'consumption_id' => (int)$consumption['id'], 'consume_no' => (string)$consumption['consume_no'], 'billing_stage' => $stage]; }
    private static function taskLabel(string $appCode): string { return $appCode === 'aigc_hairstyle' ? 'AI换发型' : '算力市场图片模型'; }
    private static function arrayValue($value): array { if (is_array($value)) return $value; if (is_string($value) && $value !== '') { $decoded = json_decode($value, true); return is_array($decoded) ? $decoded : []; } return []; }
    private static function points(float $value): float { return round(max(0, $value), 6); }
    private static function no(string $prefix): string { return $prefix . date('YmdHis') . strtoupper(bin2hex(random_bytes(5))); }
}
