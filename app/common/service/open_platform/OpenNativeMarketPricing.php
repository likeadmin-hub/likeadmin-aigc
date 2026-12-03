<?php
namespace app\common\service\open_platform;

use app\common\service\power\{MarketImageModelRuntimeService as Images, MarketVideoRuntimeService as Videos, MarketUsageSettlementService as Usage, MarketGenerationMeter as Meter, MarketGenerationPixelMeter as Pixel, MarketNanoBananaAppRuntimeService as Nano, MarketFullVideoBilling as Full, MarketGenerationApplicationProtocol as AppProtocol, MarketGenerationSchema};

/** Pricing-only projection. Never returns a replacement transport payload. */
final class OpenNativeMarketPricing
{
    public const ADAPTER = 'native_media_v1';

    public static function supports(array $product): bool
    {
        return ($product['resource_type'] ?? '') === 'model'
            && in_array($product['model_type'] ?? '', ['image', 'video'], true)
            || ($product['resource_type'] ?? '') === 'app_api' && (Videos::isSupportedAppProduct($product)||self::isNano($product));
    }

    public static function isNano(array $product): bool
    {
        return ($product['resource_type']??'')==='app_api'&&($product['model_type']??'')==='image'&&($product['upstream_app_code']??'')==='nano_banana'&&($product['upstream_api_code']??'')==='submit';
    }

    /** Identity is supplied by the bound contract, never by a pricing override in the body. */
    public static function bind(array $product, array $raw, int $skuId, array $sku = []): array
    {
        if ($skuId <= 0) throw new OpenException('pricing_unavailable', '该商品尚未接入原生价格映射', 503);
        // The pure Full binder verifies its exact reviewed source declaration.
        // Live catalogue category/query availability remains enforced by the actual admission resolver below.
        if(self::isFull($product)){
            if((isset($product['status'])&&(int)$product['status']!==1)
                ||(isset($sku['id'])&&(int)$sku['id']!==$skuId))throw new OpenException('invalid_sku','Full Video 商品或规格身份不一致');
            $source=MarketGenerationSchema::array($product['source_payload']??[]);
            $snapshot=AppProtocol::bindNewSnapshot(['resource_type'=>'app_api','app_code'=>'full_video','api_code'=>'submit',
                'sku_id'=>$skuId,'locked_params'=>self::object($sku['locked_params']??[]),'usage_unit'=>$sku['usage_unit']??'',
                'usage_unit_size'=>$sku['usage_unit_size']??null,
                'market_metadata'=>MarketGenerationSchema::array($source['market_metadata']??[])]);
            if(isset($raw['channel'])&&$raw['channel']!=='')throw new OpenException('invalid_sku','Full Video 原生请求不能覆盖路由渠道');
            try{$projection=Full::inspectNativeForAdmission($snapshot,$raw);}catch(\Exception $error){throw new OpenException('invalid_request',$error->getMessage());}
            return ['kind'=>'video','selection'=>['market_product_id'=>(int)$product['id'],'market_sku_id'=>$skuId,
                'resource_type'=>'app_api','quality'=>$projection['context']['resolution'],'duration'=>$projection['context']['request_duration'],'quantity'=>1]];
        }
        if (!self::supports($product)) throw new OpenException('pricing_unavailable', '该商品尚未接入原生价格映射', 503);
        $isImage = ($product['model_type'] ?? '') === 'image';
        $imageMeter = OpenNativeImageItems::binding($product, $sku);
        $selection = ['market_product_id' => (int)$product['id'], 'market_sku_id' => $skuId, 'resource_type' => $product['resource_type']];
        $prompt=self::alias($raw,['prompt'],false,true);
        if($prompt!==null){
            if(!is_string($prompt))throw new OpenException('invalid_request','提示词必须为字符串');
            $selection['prompt']=$prompt;
        }
        $locked = self::object($sku['locked_params'] ?? []);
        $app = $product['resource_type'] === 'app_api' ? ($product['upstream_app_code'] ?? '') : '';
        foreach (['model' => 'upstream_model_code', 'channel' => 'upstream_channel_code'] as $name => $column) {
            $value = self::alias($raw, [$name]);
            $expected = $name === 'model' && $product['resource_type'] === 'app_api' ? ($locked['model'] ?? $product[$column] ?? '') : ($product[$column] ?? '');
            if ($name === 'model' && $value !== null && $expected === ''
                && $app === 'happy_horse') {
                if (!is_string($value)) throw new OpenException('invalid_sku', '模型与所选商品不一致');
                $selection['open_platform_native_model'] = $value;
                continue;
            }
            if ($value !== null && (string)$value !== (string)$expected) throw new OpenException('invalid_sku', '模型或渠道与所选商品不一致');
        }
        // These fields can be independent wire dimensions (quality=high, resolution=2k).
        // Project only the dimension which the native SKU uses for its price selector.
        $dimensions = [];
        foreach (['quality', 'resolution', 'image_size'] as $name) {
            $value = self::alias($raw, [$name]);
            if ($value !== null) $dimensions[$name] = $value;
            if ($value !== null && isset($locked[$name]) && strcasecmp($value, (string)$locked[$name]) !== 0) throw new OpenException('invalid_sku', '参数与所选 SKU 的锁定规格不一致');
        }
        $priority = $isImage ? ['quality','resolution','image_size'] : ['resolution','quality','image_size'];
        foreach ($priority as $name) if (isset($locked[$name]) && (string)$locked[$name] !== '') { $selection['quality'] = (string)$locked[$name]; break; }
        if (!isset($selection['quality'])) {
            // Itemized image Token requests can declare render quality (medium) alongside resolution (1K).
            $dimensionsByPriority = ($imageMeter['mode'] ?? '') === 'token_items'
                ? ['resolution','image_size','quality'] : $priority;
            foreach ($dimensionsByPriority as $name) {
                if (!isset($dimensions[$name])) continue;
                $selection['quality'] = $dimensions[$name];
                break;
            }
        }
        foreach (['ratio' => ['ratio', 'aspect_ratio'], 'duration' => ['duration', 'seconds', 'video_duration']] as $name => $aliases) {
            $value = self::alias($raw, $aliases, $name === 'duration');
            if ($value !== null) $selection[$name] = $value;
        }
        $size = self::alias($raw, ['size']);
        if ($size !== null) {
            if (preg_match('/^\d+\s*:\s*\d+$/D', (string)$size)) {
                if (isset($selection['ratio']) && str_replace(' ', '', (string)$selection['ratio']) !== str_replace(' ', '', (string)$size)) throw new OpenException('invalid_request', '图片尺寸与比例参数冲突');
                $selection['ratio'] = $size;
            } else $selection['size'] = $size;
        }
        $quantityAliases = ['n','num_images','quantity'];
        if (($imageMeter['basis'] ?? '')==='image') $quantityAliases[]='count';
        $quantity = self::alias($raw, $quantityAliases, true) ?? 1;
        if ($quantity < 1) throw new OpenException('invalid_request', '图片数量须为正整数');
        $selection['quantity'] = $quantity;
        if(self::isNano($product))$selection['model_id']='market_nano_banana:'.$product['id'].':'.base64_encode((string)($locked['model']??''));
        $references=self::alias($raw,['reference_images','image_urls','images','urls'],false,true);
        if($references!==null)$selection['reference_images']=$references;
        foreach (['video_urls', 'audio_urls', 'reference_assets', 'first_frame_image', 'last_frame_image', 'generation_method', 'generationMethod'] as $name) {
            $value = self::alias($raw, [$name], false, true);
            if ($value !== null) $selection[$name] = $value;
        }
        if ($app === 'wan' && array_key_exists('image_with_roles', $raw)) {
            if (!is_array($raw['image_with_roles']) || !array_is_list($raw['image_with_roles'])
                || isset($selection['reference_images']) || isset($selection['reference_assets'])) {
                throw new OpenException('invalid_request', '请使用单一的参考图片列表');
            }
            foreach ($raw['image_with_roles'] as $item) {
                $entry = (array)$item;
                $role = match ($entry['role'] ?? 'reference_image') {
                    'reference_image'=>'reference_image', 'first_frame'=>'first_frame_image',
                    'last_frame'=>'last_frame_image', default=>'',
                };
                if ($role === '' || !is_string($entry['url'] ?? null) || trim($entry['url']) === '') {
                    throw new OpenException('invalid_request', '图片需要有效地址和支持的参考角色');
                }
                $selection['reference_assets'][] = ['type'=>'image','role'=>$role,'url'=>$entry['url']];
            }
        }
        if (($selection['open_platform_native_model'] ?? '') === 'happyhorse-1.1-r2v'
            && empty($selection['generation_method']) && empty($selection['generationMethod'])) {
            $selection['generation_method'] = 'image_reference';
        }
        // Structured task inputs carry typed references inside messages.
        $input = self::object($raw['input'] ?? []);
        $images = [];
        $structuredMedia = ['video_urls' => [], 'audio_urls' => []];
        foreach (is_array($input['messages'] ?? null) ? $input['messages'] : [] as $message) foreach (is_array(self::object($message)['content'] ?? null) ? self::object($message)['content'] : [] as $part) {
            $part = self::object($part);
            if (isset($part['image'])) $images[] = $part['image'];
            foreach (['video' => 'video_urls', 'audio' => 'audio_urls'] as $field => $target) if (isset($part[$field])) $structuredMedia[$target][] = $part[$field];
        }
        if ($images) {
            if (isset($selection['reference_images']) && OpenPolicy::fingerprint(['v' => $selection['reference_images']]) !== OpenPolicy::fingerprint(['v' => $images])) throw new OpenException('invalid_request', '参考图参数冲突');
            $selection['reference_images'] = $images;
        }
        foreach ($structuredMedia as $target => $values) if ($values) {
            if (isset($selection[$target]) && OpenPolicy::fingerprint(['v' => $selection[$target]]) !== OpenPolicy::fingerprint(['v' => $values])) throw new OpenException('invalid_request', '结构化素材参数冲突');
            $selection[$target] = $values;
        }
        // Pricing must see the same native fields as transport (including reference-image
        // surcharges and conditional generation modes). The runtime filters by its schema.
        $selection['provider_params'] = array_replace($raw, self::object($raw['input'] ?? []), self::object($raw['params'] ?? []), self::object($raw['parameters'] ?? []));
        if(self::isNano($product)){
            foreach(['input','params','parameters']as$key)if(!empty($raw[$key]))throw new OpenException('native_request_mapping_required','Nano 原生计量暂只支持已审核的顶层请求结构',503);
            $action=self::alias($raw,['action']);$expected=empty($selection['reference_images'])?'generate':'edit';
            if($action!==null&&$action!==$expected)throw new OpenException('invalid_request','Nano 操作与图片素材不一致');
            $metadata=\app\common\service\power\MarketGenerationSchema::array(\app\common\service\power\MarketGenerationSchema::array($product['source_payload']??[])['market_metadata']??[]);
            $allowed=array_flip(array_column(\app\common\service\power\MarketGenerationParameters::definitions($metadata,'image'),'key'));
            $selection['provider_params']=array_intersect_key($raw,$allowed);
        }
        return ['kind' => $isImage ? 'image' : 'video', 'selection' => $selection];
    }

    /** Published binding excludes prices, which are captured separately at admission. */
    public static function boundedTokenBinding(array $product,array $sku): ?array
    {
        if(!self::supports($product))return null;
        try{$meter=Meter::tokenContract($sku);}catch(\InvalidArgumentException){return null;}
        return ['version'=>2,'maximum_quantity'=>$meter['maximum_quantity'],'usage_path'=>$meter['usage_path'],
            'rounding_scale'=>$meter['rounding_scale'],'usage_unit'=>$sku['usage_unit'],'usage_unit_size'=>number_format((float)$sku['usage_unit_size'],6,'.','')];
    }

    public static function pixelBinding(array $product,array $sku): ?array
    {
        if(!self::supports($product)||($product['model_type']??'')!=='image')return null;
        try{$meter=Meter::contract($sku);Pixel::assertUnitSize($sku['usage_unit_size']??null);}catch(\InvalidArgumentException){return null;}
        if(!Pixel::applies($meter))return null;
        return ['version'=>3,'rounding_scale'=>$meter['rounding_scale'],'usage_unit'=>$sku['usage_unit'],'usage_unit_size'=>number_format((float)$sku['usage_unit_size'],6,'.','')]
            +array_intersect_key($meter,array_flip(['maximum_pixels_per_image','maximum_images','result_path','result_item_url']));
    }

    public static function capture(int $tenantId, array $product, array $raw, int $skuId, ?array $publishedRule=null): array
    {
        $user=(int)(request()->userId??0);if($user<=0)$user=(int)(request()->userInfo['user_id']??0);
        if($user<=0)throw new OpenException('permission_denied','原生价格映射需要已认证的素材归属',403);
        $materials=OpenMaterials::resolve($tenantId,$user,$raw);
        if(OpenPolicy::fingerprint($materials)!==OpenPolicy::fingerprint($raw))throw new OpenException('local_material_mapping_required','原协议透传请使用素材 URL；本地 file_id 尚未接入资源映射');
        $sku = \app\common\model\power\PowerMarketSku::where(['id'=>$skuId,'product_id'=>(int)$product['id'],'status'=>1,'sale_status'=>1])->find();
        if (!$sku) throw new OpenException('invalid_sku', '所选商品规格不可用');
        OpenSkuConsistency::assert($sku->toArray());
        $skuData = $sku->toArray();
        $pricing = $skuData['source_payload']['image_item_billing'] ?? null;
        $projection = $raw;
        if (is_array($pricing) && !isset($pricing['error'])) {
            $metadata = OpenStore::json($product['source_payload'] ?? [])['market_metadata'] ?? [];
            $projection = OpenNativeImageItems::business($raw, OpenNativeImageItems::defaults($pricing,$metadata));
            $projection = array_replace($projection, array_intersect_key($raw,['model'=>true,'channel'=>true]));
        }
        $bound = self::bind($product, $projection, $skuId, $skuData);
        if (OpenMoyinH3Request::supports($product)) {
            $bound['selection'] = OpenMoyinH3Request::applyPricingSelection($bound['selection'], $raw);
        }
        $appModel = $bound['selection']['open_platform_native_model'] ?? '';
        unset($bound['selection']['open_platform_native_model']);
        try {
            $captured = $bound['kind'] === 'image'
                ? (self::isNano($product)?Nano::openPlatformAdmissionQuote($tenantId,$bound['selection'],$bound['selection']['quantity']):Images::openPlatformAdmissionQuote($tenantId, $bound['selection'], $bound['selection']['quantity']))
                : (self::isFull($product)?Videos::openPlatformFullVideoAdmissionQuote($tenantId,$bound['selection'],$raw):Videos::openPlatformAdmissionQuote($tenantId, $bound['selection'], $user, $appModel));
        } catch (OpenException $e) { throw $e; }
        catch (\Exception $e) { throw new OpenException('invalid_sku', $e->getMessage()); }
        if ((int)$captured['market']['product']['id'] !== (int)$product['id'] || (int)$captured['market']['sku']['id'] !== $skuId) throw new OpenException('invalid_sku', '参数不能改选契约绑定的 SKU');
        if (isset($captured['quote']['market_snapshot']['image_item_pricing'])) {
            return OpenNativeImageItems::freeze($captured['quote'],$captured['market']['sku'],$raw,$publishedRule);
        }
        $meter=(array)($captured['quote']['market_snapshot']['billing_meter']??[]);
        $bounded=Meter::boundedToken($meter);$pixels=Pixel::applies($meter);
        if($bounded||$pixels){
            $binding=$bounded?self::boundedTokenBinding($product,$captured['market']['sku']):self::pixelBinding($product,$captured['market']['sku']);
            $maximum=$bounded?($binding['maximum_quantity']??0):Pixel::upperBound($meter,$meter['maximum_images']);
            $path=$bounded?($binding['usage_path']??''):($binding['result_path']??'');
            $quoteUnits=$captured['quote']['billing_quantity']??$captured['quote']['quantity'];
            if(!$binding||!$publishedRule||($publishedRule['basis']??null)!=='usage'
                ||(float)($publishedRule['max_units']??0)!==(float)$maximum||($publishedRule['usage_path']??null)!==$path
                ||!is_array($publishedRule['native_meter']??null)||OpenPolicy::fingerprint($publishedRule['native_meter'])!==OpenPolicy::fingerprint($binding)
                ||($bounded&&(float)$quoteUnits!==(float)$maximum))
                throw new OpenException('native_usage_boundary_required','原生计量合同缺失或已变化，请重新审核发布',503);
        }elseif (($captured['quote']['settlement_mode'] ?? '') !== 'reserved' || Usage::isActualUsageSku($captured['market']['sku'])) throw new OpenException('native_usage_boundary_required', '已有 Token SKU 按真实用量计费，当前透传执行尚需可信额度边界', 503);
        if ($bound['kind'] === 'image'&&!self::isNano($product)) {
            try { Images::qwenDimensionSummary($captured['quote']['market_snapshot'], $bound['selection']); }
            catch (\Exception $e) { throw new OpenException('invalid_request',$e->getMessage()); }
        }
        $quote = $captured['quote'];
        $units = $bounded?(float)$meter['maximum_quantity']:(($quote['market_snapshot']['billing_meter']['basis'] ?? '') === 'call' ? 1. : (float)$quote['quantity']);
        if($pixels){
            $quote['market_snapshot']['reserved_image_quantity']=self::isNano($product)?$meter['maximum_images']:$bound['selection']['quantity'];
            $units=Pixel::upperBound($meter,$quote['market_snapshot']['reserved_image_quantity']);
        }
        return ['user' => round((float)$quote['user_charge_points'], 2), 'tenant' => round((float)$quote['tenant_cost_points'], 2), 'snapshot' => [
            'native_media' => ['kind' => $bound['kind'], 'market_snapshot' => $quote['market_snapshot'], 'submitted_units' => $units,'submitted_images'=>$bound['selection']['quantity']],
            'rules' => [['sku_id' => $skuId, 'sku_key' => $captured['market']['sku']['sku_key'], 'basis' => 'native', 'units' => $units, 'max_units' => $units, 'unit_size' => $bound['kind'] === 'image'&&!$bounded&&!$pixels ? 1. : (float)$quote['billing_unit_size'], 'usage_unit' => $quote['billing_unit'], 'prices' => ['user' => (float)$quote['user_unit_points'], 'tenant' => (float)$quote['tenant_unit_points']]]],
        ]];
    }

    /** null means missing evidence, never a zero-price success. */
    public static function settledUnits(array $native, array $result, bool $failed, ?array $pixelEvidence=null): ?float
    {
        if ($failed) return 0.;
        $meter=(array)($native['market_snapshot']['billing_meter']??[]);
        if(Meter::boundedToken($meter)){
            try{$tokens=Usage::boundedTokenUsage($result,$meter);}
            catch(\InvalidArgumentException){throw new OpenException('usage_boundary_exceeded','Token 用量超过冻结合同上限，等待核对',502);}
            return $tokens>0?$tokens:null;
        }
        if(Pixel::applies($meter)){
            if(!$pixelEvidence)return null;
            if(($pixelEvidence['native_hash']??'')!==OpenPolicy::fingerprint($native)||($pixelEvidence['result_hash']??'')!==OpenPolicy::fingerprint($result))throw new OpenException('native_measurement_changed','像素测量与冻结快照或结果不一致',502);
            return Pixel::measured($meter,$pixelEvidence['images'],(int)($native['market_snapshot']['reserved_image_quantity']??0));
        }
        if ($native['kind'] === 'video') return Videos::openPlatformSettlementQuantity($native['market_snapshot'], $result);
        $slots = null; $identity = null;
        foreach (['', 'data.', 'result.', 'output.', 'data.result.', 'data.output.', 'data.result.output.'] as $prefix) foreach (['images', 'image_urls', 'results'] as $field) {
            $value = OpenSchema::get($result, $prefix . $field);
            if ($value === null) continue;
            if (!is_array($value) || !array_is_list($value)) return null;
            $candidate = self::imageSlots($value);
            if ($candidate === null) return null;
            // Compare normalized slots, not wrapper/metadata shapes. Equal
            // aliases are one result list; duplicate URLs remain separate slots.
            $fingerprint = OpenPolicy::fingerprint(['slots' => $candidate]);
            if ($identity !== null && $identity !== $fingerprint) return null;
            $identity = $fingerprint; $slots = $candidate;
        }
        $successful = $slots === null ? 0 : count(array_filter($slots, 'is_string'));
        return $successful > 0 ? (($native['market_snapshot']['billing_meter']['basis'] ?? '') === 'call' ? 1. : (float)$successful) : null;
    }

    /** Use the same immutable meter at admission and settlement, including failed-task refunds. */
    public static function settledPrice(float $unitPrice, float $units, array $native, bool $failed): float
    {
        if ($failed) return 0.;
        return \app\common\service\power\MarketGenerationMeter::price($unitPrice, $units, (array)$native['market_snapshot']);
    }

    private static function isFull(array $product): bool
    {
        return ($product['resource_type']??'')==='app_api'&&($product['upstream_app_code']??'')==='full_video'&&($product['upstream_api_code']??'')==='submit';
    }

    public static function assertPreparedTransport(array $snapshot,array $raw): void
    {
        $native = (array)($snapshot['native_media'] ?? []);
        OpenNativeImageItems::assertTransport($native,$raw);
        Full::assertNativeProjection((array)($native['market_snapshot']??[]),$raw);
    }

    /** Successful URL slots plus null markers for confirmed unavailable/non-image slots. */
    private static function imageSlots(array $items): ?array
    {
        $slots = [];
        foreach ($items as $item) {
            if ($item instanceof \stdClass) $item = (array)$item;
            if (is_array($item)) {
                if (array_key_exists('type', $item)) {
                    if (!is_string($item['type'])) return null;
                    $type = strtolower(trim($item['type']));
                    if (in_array($type, ['video', 'audio', 'text'], true)) { $slots[] = null; continue; }
                    if (!in_array($type, ['image', 'image_url'], true)) return null;
                }
                if (array_key_exists('transfer_status', $item)) {
                    if (!is_string($item['transfer_status'])) return null;
                    $transfer = strtolower(trim($item['transfer_status']));
                    if (in_array($transfer, ['failed', 'failure', 'error', 'hidden', 'cancelled', 'canceled'], true)) { $slots[] = null; continue; }
                    // Pending/unknown transfer evidence must remain recoverable,
                    // even if the provider supplied an original URL.
                    if (!in_array($transfer, ['success', 'succeeded', 'completed'], true)) return null;
                }
                $url = null;
                foreach (['url', 'image_url', 'image_uri', 'uri', 'image', 'src', 'origin_url', 'download_url'] as $key) if (isset($item[$key]) && is_string($item[$key]) && trim($item[$key]) !== '') { $url = $item[$key]; break; }
                $item = $url;
            }
            if (!is_string($item) || !preg_match('#^(?:https?://[^\s]+|data:image/[a-z0-9.+-]+;base64,[a-z0-9+/=]+|/?(?:uploads|resource)/[^\s]+)$#iD', trim($item))) return null;
            $slots[] = trim($item);
        }
        return $slots;
    }

    private static function object(mixed $value): array { return $value instanceof \stdClass ? (array)$value : (is_array($value) ? $value : []); }
    private static function alias(array $raw, array $names, bool $integer = false, bool $structured = false): mixed
    {
        $values = [];
        foreach ([$raw, self::object($raw['parameters'] ?? []), self::object($raw['params'] ?? [])] as $source) foreach ($names as $name) if (array_key_exists($name, $source)) {
            $value = $source[$name];
            if ($integer) {
                if (!(is_int($value) || is_string($value) && preg_match('/^[1-9]\d*$/D', $value)) || (int)$value < 1) throw new OpenException('invalid_request', '数量或时长必须为正整数');
                $value = (int)$value;
            } elseif (!$structured) {
                if (!is_string($value) || trim($value) === '') throw new OpenException('invalid_request', '价格维度须为非空字符串');
                $value = trim($value);
            }
            $values[] = $value;
        }
        if (!$values) return null;
        $first = OpenPolicy::fingerprint(['v' => $values[0]]);
        foreach ($values as $value) if (OpenPolicy::fingerprint(['v' => $value]) !== $first) throw new OpenException('invalid_request', '同义参数或嵌套参数冲突');
        return $values[0];
    }
}
