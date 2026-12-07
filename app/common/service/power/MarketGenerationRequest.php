<?php
namespace app\common\service\power;

use InvalidArgumentException;

/** Builds only declared business fields; credentials and task transport stay with the runtime. */
final class MarketGenerationRequest
{
    public static function metadata(array $snapshot): array
    {
        $metadata = MarketGenerationSchema::array($snapshot['market_metadata'] ?? []);
        if (!isset($metadata['params_schema'])) $metadata['params_schema'] = MarketGenerationSchema::array($snapshot['params_schema'] ?? []);
        return $metadata;
    }

    public static function parameterSignature(array $request): string
    {
        // Existing task matching owns these dimensions. Capture every other control, including future schema fields.
        foreach (['prompt','reference_images','reference_assets','ratio','aspect_ratio','duration','seconds','video_duration','quality','resolution','channel','channel_code','model','model_id','market_product_id','market_sku_id','sku_id','resource_type','quantity','idempotency_key','generation_parameters_signature'] as $key) unset($request[$key]);
        $sort=static function ($value) use (&$sort) { if (!is_array($value)) return $value; foreach ($value as &$child) $child=$sort($child);unset($child);if(!array_is_list($value))ksort($value);return $value; };
        return hash('sha256',json_encode($sort($request),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
    }

    public static function allowsEmptyPrompt(array $snapshot, array $request): bool
    {
        $metadata=self::metadata($snapshot);
        if (MarketGenerationNativeContract::modes($metadata)===[]) return false;
        $mode=MarketGenerationMaterials::select($metadata,$request);
        $schema=MarketGenerationNativeContract::schema($metadata,(string)($mode['native_mode']??''));
        $schema=MarketGenerationSchema::branch($schema,array_replace((array)($request['provider_params']??[]),MarketGenerationMaterials::serialize($metadata,$request,$schema)));
        foreach (['prompt','content'] as $field) if (in_array($field,(array)($schema['required']??[]),true) || !empty($schema['properties'][$field]['required'])) return false;
        return true; // Admission still validates the complete exact-mode schema and materials.
    }

    public static function payload(array $snapshot, array $request, bool $deferMissingPrompt = false): array
    {
        $metadata = self::metadata($snapshot);
        if (!empty($metadata['_ideogram_character_auto'])) $request = IdeogramCharacterGeneration::normalizeRequest($request);
        $mode = MarketGenerationMaterials::select($metadata, $request);
        $schema = MarketGenerationNativeContract::schema($metadata, (string)($mode['native_mode'] ?? '')) ?: MarketGenerationSchema::array($metadata['params_schema'] ?? []);
        if (isset($schema['properties']) && isset($metadata['params_schema']['generation_type'])) $schema['properties']['generation_type'] = $metadata['params_schema']['generation_type'];
        $properties = MarketGenerationSchema::properties($schema);
        $locked = MarketGenerationSchema::array($snapshot['locked_params'] ?? []);
        $params = array_replace(MarketGenerationSchema::array($metadata['default_params'] ?? []), MarketGenerationSchema::array($request['provider_params'] ?? []));
        foreach ($properties as $field => $_) if (array_key_exists($field, $request) && !in_array($field, ['quality','resolution'], true)) $params[$field] = $request[$field];
        foreach (['prompt','content'] as $field) if (isset($properties[$field]) && isset($request['prompt'])) $params[$field] = $request['prompt'];
        $ratio = $request['ratio'] ?? $request['aspect_ratio'] ?? null;
        if ($ratio !== null && $ratio !== '') foreach (['aspect_ratio','ratio','image_size','size'] as $field) {
            if (!isset($properties[$field])) continue;
            if (in_array($field,['image_size','size'],true) && !in_array($ratio, MarketGenerationSchema::choices($properties[$field]), true)) continue;
            $params[$field] = $ratio; break;
        }
        $resolution = $request['resolution'] ?? $request['quality'] ?? null;
        if ($resolution !== null && $resolution !== '') {
            if (!is_scalar($resolution)) throw new InvalidArgumentException('分辨率或质量格式不正确');
            $mapped = false;
            foreach (['resolution','image_size','quality','size'] as $field) {
                if (!isset($properties[$field])) continue;
                if(in_array($field,['image_size','size'],true)&&MarketGenerationSchema::isAspectRatioDefinition($properties[$field])){
                    if(in_array((string)$resolution,MarketGenerationSchema::choices($properties[$field]),true)&&(string)$resolution!==(string)$ratio)
                        throw new InvalidArgumentException('图片尺寸使用宽高比，请移除冲突的分辨率选择');
                    continue;
                }
                $choices = MarketGenerationSchema::choices($properties[$field]);
                if ($choices !== [] && !in_array(strtolower((string)$resolution), array_map(static fn($v)=>strtolower((string)$v),$choices), true)) continue;
                $params[$field] = $resolution; $mapped = true; break;
            }
            // A supplied output dimension must not silently disappear and
            // leave the supplier to choose a differently priced default.
            $ratioSizeFields=array_filter(array_intersect_key($properties,array_flip(['image_size','size'])),static fn($definition)=>MarketGenerationSchema::isAspectRatioDefinition($definition));
            if(!$mapped&&$ratioSizeFields!==[]&&(string)$resolution!==(string)$ratio)
                throw new InvalidArgumentException('所选模型不支持当前分辨率或质量');
            $dimensionFields = array_intersect_key($properties, array_flip(['resolution','image_size','size']));
            $dimensionFields=array_diff_key($dimensionFields,$ratioSizeFields);
            if (!$mapped && $dimensionFields !== [] && array_intersect_key($locked, $dimensionFields) === []) {
                throw new InvalidArgumentException('所选模型不支持当前分辨率或质量');
            }
        }
        foreach (['duration','seconds','video_duration'] as $field) if (isset($properties[$field]) && array_key_exists('duration', $request)) { $params[$field] = $request['duration']; break; }
        foreach (['n', 'num_images'] as $field) if (isset($properties[$field])) $params[$field] = max(1, (int)($request['quantity'] ?? $request[$field] ?? $params[$field] ?? 1));
        $material = MarketGenerationMaterials::serialize($metadata, $request, $schema);
        $mode = MarketGenerationMaterials::select($metadata, $request);
        // Remove defaults from other material modes rather than accidentally submitting their example inputs.
        foreach (MarketGenerationMaterials::modes($metadata) as $other) foreach ($other['fields'] as $field) {
            if (!array_key_exists($field['field'], (array)($request['provider_params'] ?? []))) unset($params[$field['field']]);
        }
        $params = array_replace($params, $material);
        foreach ($locked as $key=>$value) {
            if (!isset($properties[$key]) || str_starts_with($key, '_')) continue;
            if ($key === 'generation_type' && isset($material[$key]) && $value !== $material[$key]) throw new InvalidArgumentException('当前 SKU 不支持所选生成方式');
            $params[$key] = $value;
        }
        $native = (string)($mode['native_mode'] ?? '');
        $params = MarketGenerationCreatorMaterials::complete($metadata,$mode??[],$params);
        $params = MarketGenerationMaterials::compileReferencePrompt($metadata,$mode??[],$request,$params);
        $originalSchema = $schema;
        $schema = MarketGenerationSchema::branch($schema, $params);
        $params = MarketGenerationSchema::normalize($schema, $params, $native);
        MarketGenerationMaterials::validate($metadata, $request, $params);
        // Only a business-owned preliminary estimate may defer a prompt that
        // has not been created yet. An explicitly supplied empty prompt is
        // still invalid, as are all other fields and material combinations.
        $providerParams = (array)($request['provider_params'] ?? []);
        $deferred = $deferMissingPrompt
            && !array_key_exists('prompt', $request) && !array_key_exists('content', $request)
            && !array_key_exists('prompt', $providerParams) && !array_key_exists('content', $providerParams)
            && !isset($params['prompt']) && !isset($params['content']) ? ['prompt', 'content'] : [];
        MarketGenerationSchema::validate($schema, $params, $native, '', $deferred);
        MarketGenerationSchema::validate($originalSchema, $params, $native, '', $deferred);
        MarketGenerationRules::validate(MarketGenerationNativeContract::rules($metadata, $native), $params);
        return $params;
    }

    /**
     * Validate fields actually declared by legacy adapters without inventing a
     * native contract. Opaque structured objects retain the adapter's content;
     * examples are documentation, never defaults or validation schemas.
     */
    public static function normalizeLegacyPayload(array $snapshot, array $payload, array $request, bool $deferMissingPrompt = false): array
    {
        $schema = MarketGenerationSchema::array(self::metadata($snapshot)['params_schema'] ?? []);
        if ($schema === []) return $payload;
        $properties = MarketGenerationSchema::properties($schema);
        foreach ($properties as $name => &$definition) {
            if (in_array($definition['required'] ?? null, [1, '1'], true)) $definition['required'] = true;
        }
        unset($definition);
        if (isset($schema['properties'])) $schema['properties'] = $properties;
        else $schema = array_replace($schema, $properties);
        // Legacy encoders may convert an integer duration for transport. Check
        // the supplied value too, so a fraction cannot silently be truncated.
        if (array_key_exists('duration', $request) && isset($properties['duration'])) {
            $duration = MarketGenerationSchema::normalize(['duration'=>$properties['duration']], ['duration'=>$request['duration']], '', false);
            MarketGenerationSchema::validate(['duration'=>$properties['duration']], $duration);
        }
        $values = array_intersect_key($payload, $properties);
        foreach ($properties as $name => $definition) {
            if (!array_key_exists($name, $values)) continue;
            // An object documented only with an example has no child contract.
            // Normalizing it as an empty schema would erase the real input.
            if (($definition['type'] ?? '') === 'object' && !isset($definition['properties'])) continue;
            $values[$name] = MarketGenerationSchema::normalize([$name => $definition], [$name => $values[$name]], '', false)[$name] ?? $values[$name];
        }
        $provider = (array)($request['provider_params'] ?? []);
        $deferred = $deferMissingPrompt
            && !array_key_exists('prompt', $request) && !array_key_exists('content', $request)
            && !array_key_exists('prompt', $provider) && !array_key_exists('content', $provider) ? ['prompt', 'content'] : [];
        // Routing/SKU fields belong to the transport envelope, not this schema.
        // Validate explicit platform children after encoding, without normalizing
        // their newly discovered objects or dropping undocumented open fields.
        MarketGenerationSchema::validate(MarketGenerationDeclarationSchema::expand($schema), $values, '', '', $deferred);
        return array_replace($payload, $values);
    }
}
