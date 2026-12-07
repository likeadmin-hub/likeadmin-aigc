<?php

namespace app\common\service\app\aigc_image;

use app\common\service\power\IdeogramCharacterGeneration;
use app\common\service\power\IdeogramV3Generation;
use app\common\model\app\aigc_image\AigcImageChannel;
use app\common\model\app\aigc_image\AigcImageChannelSpec;
use app\common\service\app\ChannelSpecPricingSchemaService;
use app\common\service\power\MarketImageModelRuntimeService;
use app\common\service\power\MarketGenerationCatalogService;
use app\common\service\power\MarketHealth;
use Exception;
use think\facade\Db;

class AigcImageChannelService
{
    public const QUANTITY_OPTIONS = [1, 2, 3, 4];
    public const DEFAULT_REFERENCE_LIMIT = 4;
    private const GPT_IMAGE_2_PRO_RATIOS = ['auto', '1:1', '3:2', '2:3', '4:3', '3:4', '5:4', '4:5', '16:9', '9:16', '2:1', '1:2', '3:1', '1:3', '21:9', '9:21'];
    private const GPT_IMAGE_2_FAST_RATIOS = ['1:1', '3:2', '2:3', '4:3', '3:4', '5:4', '4:5', '16:9', '9:16', '2:1', '1:2', '3:1', '1:3', '21:9', '9:21'];

    public static function userConfig(int $tenantId): array
    {
        return \app\common\service\power\MarketCatalogReadScope::run(static fn(): array => self::readUserConfig($tenantId));
    }

    private static function readUserConfig(int $tenantId): array
    {
        $channels = self::normalizeUserChannels(self::effectiveChannels($tenantId, true));
        $defaults = self::defaults($channels);
        $catalog = MarketGenerationCatalogService::options($tenantId, 'image');
        return [
            'channels' => MarketHealth::attachOptions(self::sanitizeChannels($channels, false)),
            'models' => $catalog['models'],
            'applications' => $catalog['applications'],
            'unavailable_applications' => $catalog['unavailable_applications'],
            'generation_type' => 'image',
            'defaults' => $defaults,
            'quantity_options' => self::quantityOptions($channels),
            'max_reference_images' => self::maxReferenceImages($channels),
        ];
    }

    public static function normalizeRuntimeChannelCode(string $code): string
    {
        $code = trim($code);
        if (preg_match('~^market_nano_banana:[0-9]+:[A-Za-z0-9+/]+={0,2}$~', $code)) return $code;
        $code = preg_replace('/[^a-zA-Z0-9_:\-]/', '', $code) ?: '';
        if (preg_match('/^market_image_model(\d+)$/', $code, $matches) === 1) {
            return 'market_image_model:' . $matches[1];
        }
        return $code;
    }

    public static function alignConfigSelection(array $config, array $optionConfig): array
    {
        $config['channel'] = self::normalizeRuntimeChannelCode((string)($config['channel'] ?? ''));
        $config['quality'] = trim((string)($config['quality'] ?? ''));
        $config['ratio'] = trim((string)($config['ratio'] ?? ''));

        $channels = array_values(array_filter(
            (array)($optionConfig['channels'] ?? []),
            static fn($channel): bool => is_array($channel)
                && trim((string)($channel['code'] ?? '')) !== ''
        ));
        if ($channels === []) {
            return $config;
        }

        $channel = self::findSelectionOption(
            $channels,
            $config['channel'],
            static fn(array $item): string => self::normalizeRuntimeChannelCode((string)($item['code'] ?? ''))
        );
        if ($channel === null) {
            $channel = self::findSelectionOption(
                $channels,
                self::normalizeRuntimeChannelCode((string)($optionConfig['defaults']['channel'] ?? '')),
                static fn(array $item): string => self::normalizeRuntimeChannelCode((string)($item['code'] ?? ''))
            );
        }
        $channel ??= $channels[0];
        $config['channel'] = (string)($channel['code'] ?? '');

        $qualities = array_values(array_filter(
            (array)($channel['qualities'] ?? []),
            static fn($quality): bool => is_array($quality)
        ));
        $quality = self::findSelectionOption(
            $qualities,
            $config['quality'],
            static fn(array $item): string => (string)($item['value'] ?? '')
        );
        if ($quality === null) {
            $quality = self::findSelectionOption(
                $qualities,
                (string)($optionConfig['defaults']['quality'] ?? ''),
                static fn(array $item): string => (string)($item['value'] ?? '')
            );
        }
        $quality ??= $qualities[0] ?? [];
        $config['quality'] = (string)($quality['value'] ?? '');

        $ratios = array_values(array_filter(
            (array)($quality['ratios'] ?? []),
            static fn($ratio): bool => is_array($ratio)
        ));
        $ratioValue = static fn(array $item): string => (string)($item['ratio'] ?? $item['value'] ?? '');
        $ratio = self::findSelectionOption($ratios, $config['ratio'], $ratioValue);
        if ($ratio === null) {
            $ratio = self::findSelectionOption(
                $ratios,
                (string)($optionConfig['defaults']['ratio'] ?? ''),
                $ratioValue
            );
        }
        $ratio ??= $ratios[0] ?? [];
        $config['ratio'] = $ratioValue($ratio);
        return $config;
    }

    public static function alignConfigDefaults(array $data, array $optionConfig): array
    {
        $config = is_array($data['config_json'] ?? null) ? $data['config_json'] : [];
        foreach (['channel', 'quality', 'ratio'] as $field) {
            $defaultField = 'default_' . $field;
            if (trim((string)($data[$defaultField] ?? '')) !== '') {
                $config[$field] = $data[$defaultField];
            }
        }
        $data['config_json'] = self::alignConfigSelection($config, $optionConfig);
        $data['default_channel'] = $data['config_json']['channel'];
        $data['default_quality'] = $data['config_json']['quality'];
        $data['default_ratio'] = $data['config_json']['ratio'];
        return $data;
    }

    private static function findSelectionOption(array $options, string $requested, callable $value): ?array
    {
        if ($requested === '') {
            return null;
        }
        foreach ($options as $option) {
            if ($value($option) === $requested) {
                return $option;
            }
        }
        return null;
    }

    private static function normalizeUserChannels(array $channels): array
    {
        foreach ($channels as &$channel) {
            foreach ($channel['qualities'] as &$quality) {
                $seen = [];
                $quality['ratios'] = array_values(array_filter($quality['ratios'], static function (array $ratio) use (&$seen): bool {
                    $value = (string)($ratio['value'] ?? $ratio['ratio'] ?? '');
                    if (isset($seen[$value])) return false;
                    $seen[$value] = true;
                    return true;
                }));
            }
            unset($quality);
        }
        unset($channel);
        // Keep the first choice, matching resolveSelection, while retaining every
        // SKU in specs for runtime pricing and tenant administration.
        $codes = array_map(static fn($channel): string => is_array($channel) ? (string)($channel['code'] ?? '') : '', $channels);
        if (!in_array('gpt_image_2', $codes, true)) {
            return array_values($channels);
        }

        $legacyCodes = ['gpt_image_2_pro', 'gpt_image_2_fast', 'images2_pro', 'images2_fast'];
        return array_values(array_filter($channels, static function ($channel) use ($legacyCodes): bool {
            if (!is_array($channel)) {
                return false;
            }
            return !in_array((string)($channel['code'] ?? ''), $legacyCodes, true);
        }));
    }

    public static function estimate(int $tenantId, array $params): array
    {
        $resolved = self::resolveSelection($tenantId, $params);
        $quantity = self::normalizeQuantity($params['quantity'] ?? 1);
        self::assertChannelQuantity($resolved['channel'], $quantity);
        $tenantCost = self::formatPoints((float)$resolved['spec']['platform_unit_cost'] * $quantity);
        $userCharge = self::formatPoints((float)$resolved['spec']['tenant_unit_price'] * $quantity);
        return [
            'channel' => $resolved['channel']['code'],
            'channel_name' => $resolved['channel']['name'],
            'quality' => $resolved['spec']['quality'],
            'quality_label' => $resolved['spec']['quality_label'],
            'ratio' => $resolved['spec']['ratio'],
            'width' => (int)$resolved['spec']['width'],
            'height' => (int)$resolved['spec']['height'],
            'quantity' => $quantity,
            'platform_unit_cost' => self::formatPoints((float)$resolved['spec']['platform_unit_cost']),
            'tenant_unit_price' => self::formatPoints((float)$resolved['spec']['tenant_unit_price']),
            'tenant_cost_points' => $tenantCost,
            'user_charge_points' => $userCharge,
        ];
    }

    public static function resolveSelection(int $tenantId, array $params): array
    {
        return self::resolveFromChannels(self::effectiveChannels($tenantId, true),$params);
    }

    /** Resolve only within a trusted catalogue; live availability is read by the caller. */
    private static function resolveFromChannels(array $channels,array $params): array
    {
        if (empty($channels)) {
            throw new Exception('暂无可用生图通道');
        }
        $defaults = self::defaults($channels);
        $channelCode = self::normalizeRuntimeChannelCode((string)($params['channel'] ?? ''))
            ?: self::normalizeRuntimeChannelCode((string)$defaults['channel']);
        $quality = array_key_exists('quality', $params)
            ? trim((string)$params['quality'])
            : '';
        $ratio = array_key_exists('ratio', $params)
            ? trim((string)$params['ratio'])
            : '';
        if ($ratio === 'default') {
            $ratio = '';
        }
        $variant = strtolower(trim((string)($params['variant'] ?? '')));

        foreach ($channels as $channel) {
            if ($channel['code'] !== $channelCode) {
                continue;
            }
            $automaticMode = null;
            $code = (string)($channel['model_code'] ?? '');
            if (IdeogramV3Generation::matches($code) || $code === 'ideogram-character') {
                $automaticMode = $code === 'ideogram-character'
                    ? IdeogramCharacterGeneration::modeForInputs($params) : IdeogramV3Generation::modeForInputs($params);
                $requestedSku = (int)($params['market_sku_id'] ?? $params['sku_id'] ?? 0);
                if ($requestedSku > 0 && !in_array($requestedSku, array_column($channel['skus'], 'market_sku_id'), true)) {
                    throw new Exception('当前模型不支持所选规格，请重新选择');
                }
            }
            $channelQualities = array_column($channel['qualities'], 'value');
            // Native business fields can own the priced dimension (for example size=1K
            // or quality=medium). Match only actual sellable values so legacy rendering
            // quality does not replace an independent resolution dimension.
            $providerParams = is_array($params['provider_params'] ?? null) ? $params['provider_params'] : [];
            foreach (['resolution','image_size','size','quality'] as $dimension) {
                $candidate = $providerParams[$dimension] ?? null;
                if (!is_scalar($candidate)) continue;
                foreach ($channelQualities as $allowed) {
                    if (strcasecmp((string)$candidate, (string)$allowed) === 0) { $quality = (string)$allowed; break 2; }
                }
            }
            if ($channelQualities === [''] || $quality === '') $quality = (string)($channelQualities[0] ?? '');
            foreach ($channel['qualities'] as $qualityItem) {
                if ($variant !== '' && strtolower(trim((string)($qualityItem['variant'] ?? ''))) !== $variant) {
                    continue;
                }
                if (strcasecmp((string)$qualityItem['value'], $quality) !== 0) {
                    continue;
                }
                if (array_column($qualityItem['ratios'] ?? [], 'value') === ['']) $ratio = '';
                if ($ratio === '') {
                    $ratio = self::firstUsableRatio($qualityItem['ratios'] ?? []);
                }
                $ratioRows=$qualityItem['ratios'];
                $requestedSku=(int)($params['market_sku_id']??$params['sku_id']??0);
                if($requestedSku>0)$ratioRows=array_merge(
                    array_values(array_filter($ratioRows,static fn($row)=>(int)($row['market_sku_id']??0)===$requestedSku)),
                    array_values(array_filter($ratioRows,static fn($row)=>(int)($row['market_sku_id']??0)!==$requestedSku)));
                foreach ($ratioRows as $ratioItem) {
                    if (
                        $ratioItem['value'] === $ratio
                        && ($automaticMode === null || ($ratioItem['provider_params_json']['generation_type'] ?? $automaticMode) === $automaticMode)
                        && ($variant === '' || strtolower(trim((string)($ratioItem['variant'] ?? ''))) === $variant)
                    ) {
                        return [
                            'channel' => $channel,
                            'spec' => $ratioItem,
                        ];
                    }
                }
                throw new Exception('当前分辨率不支持所选比例');
            }
            throw new Exception('当前通道不支持所选分辨率');
        }
        throw new Exception('生图通道不可用');
    }

    public static function platformLists(): array
    {
        self::ensurePricingSchema();
        $channels = AigcImageChannel::where('tenant_id', 0)->order(['sort' => 'desc', 'id' => 'asc'])->select()->toArray();
        $specs = AigcImageChannelSpec::where('tenant_id', 0)->order(['sort' => 'desc', 'id' => 'asc'])->select()->toArray();
        $grouped = [];
        foreach ($specs as $spec) {
            $grouped[$spec['channel_code']][] = $spec;
        }
        foreach ($channels as &$channel) {
            $channel['config_json'] = self::maskSecretConfig($channel['config_json'] ?? []);
            $channel['specs'] = $grouped[$channel['code']] ?? [];
        }
        return $channels;
    }

    public static function savePlatform(array $params): void
    {
        if (isset($params['quality']) || isset($params['ratio']) || ($params['type'] ?? '') === 'spec') {
            self::savePlatformSpec($params);
            return;
        }
        $code = self::normalizeCode((string)($params['code'] ?? ''));
        $data = [
            'tenant_id' => 0,
            'code' => $code,
            'name' => trim((string)($params['name'] ?? '')),
            'provider' => trim((string)($params['provider'] ?? 'mock')) ?: 'mock',
            'model' => trim((string)($params['model'] ?? 'mock-image')) ?: 'mock-image',
            'max_reference_images' => max(0, (int)($params['max_reference_images'] ?? self::DEFAULT_REFERENCE_LIMIT)),
            'config_json' => self::normalizePlatformChannelConfig($params['config_json'] ?? [], AigcImageChannel::where(['tenant_id' => 0, 'code' => $code])->value('config_json') ?: []),
            'status' => (int)($params['status'] ?? 1),
            'sort' => (int)($params['sort'] ?? 0),
            'update_time' => time(),
        ];
        if ($data['name'] === '') {
            throw new Exception('请输入通道名称');
        }
        self::updateBuiltInRow(AigcImageChannel::class, ['tenant_id' => 0, 'code' => $code], $data, '内置通道不存在');
    }

    public static function savePlatformSpec(array $params): void
    {
        self::ensurePricingSchema();
        $channelCode = self::normalizeCode((string)($params['channel_code'] ?? $params['code'] ?? ''));
        self::assertPlatformChannel($channelCode);
        $quality = strtolower(trim((string)($params['quality'] ?? '')));
        $ratio = trim((string)($params['ratio'] ?? ''));
        if ($quality === '' || $ratio === '') {
            throw new Exception('请选择分辨率和比例');
        }
        $upstreamUnitCost = array_key_exists('upstream_unit_cost', $params)
            ? (float)$params['upstream_unit_cost']
            : (float)self::currentPlatformSpecValue($channelCode, $quality, $ratio, 'upstream_unit_cost', 0);
        if ($upstreamUnitCost < 0) {
            throw new Exception('上游成本不能小于0');
        }
        $data = [
            'tenant_id' => 0,
            'channel_code' => $channelCode,
            'quality' => $quality,
            'quality_label' => trim((string)($params['quality_label'] ?? strtoupper($quality))),
            'ratio' => $ratio,
            'width' => max(0, (int)($params['width'] ?? 0)),
            'height' => max(0, (int)($params['height'] ?? 0)),
            'upstream_unit_cost' => self::formatPoints($upstreamUnitCost),
            'platform_unit_cost' => self::formatPoints((float)($params['platform_unit_cost'] ?? 0)),
            'tenant_unit_price' => self::formatPoints((float)($params['tenant_unit_price'] ?? $params['platform_unit_cost'] ?? 0)),
            'upstream_cost_text' => trim((string)($params['upstream_cost_text'] ?? '')),
            'cost_source_url' => trim((string)($params['cost_source_url'] ?? '')),
            'provider_params_json' => self::normalizeJson($params['provider_params_json'] ?? []),
            'status' => (int)($params['status'] ?? 1),
            'sort' => (int)($params['sort'] ?? 0),
            'update_time' => time(),
        ];
        self::updateBuiltInRow(AigcImageChannelSpec::class, [
            'tenant_id' => 0,
            'channel_code' => $channelCode,
            'quality' => $quality,
            'ratio' => $ratio,
        ], $data, '内置规格不存在');
    }

    public static function batchSavePlatformSpecs(array $params): void
    {
        $specs = $params['specs'] ?? $params['items'] ?? [];
        if (!is_array($specs) || empty($specs)) {
            throw new Exception('请选择要保存的规格');
        }
        Db::transaction(function () use ($specs) {
            foreach ($specs as $spec) {
                if (!is_array($spec)) {
                    throw new Exception('规格参数格式错误');
                }
                self::updatePlatformSpecPatch($spec);
            }
        });
    }

    public static function deletePlatform(array $params): void
    {
        throw new Exception('内置通道和规格不允许删除');
    }

    public static function statusPlatform(array $params): void
    {
        $model = (($params['type'] ?? '') === 'spec') ? AigcImageChannelSpec::class : AigcImageChannel::class;
        $row = $model::where(['tenant_id' => 0, 'id' => (int)($params['id'] ?? 0)])->findOrEmpty();
        if ($row->isEmpty()) {
            throw new Exception('记录不存在');
        }
        $row->save([
            'status' => (int)($params['status'] ?? 1),
            'update_time' => time(),
        ]);
    }

    public static function tenantLists(int $tenantId): array
    {
        return self::sanitizeChannels(self::effectiveChannels($tenantId, false), true);
    }

    public static function saveTenant(int $tenantId, array $params): void
    {
        if (isset($params['quality']) || isset($params['ratio']) || ($params['type'] ?? '') === 'spec') {
            self::saveTenantSpec($tenantId, $params);
            return;
        }
        $code = self::normalizeCode((string)($params['code'] ?? ''));
        $platform = self::assertPlatformChannel($code);
        $data = [
            'tenant_id' => $tenantId,
            'code' => $code,
            'name' => trim((string)($params['name'] ?? $platform['name'])),
            'provider' => $platform['provider'],
            'model' => $platform['model'],
            'max_reference_images' => (int)$platform['max_reference_images'],
            'config_json' => [],
            'status' => (int)($params['status'] ?? 1),
            'sort' => (int)($params['sort'] ?? $platform['sort']),
            'update_time' => time(),
        ];
        self::saveRow(AigcImageChannel::class, ['tenant_id' => $tenantId, 'code' => $code], $data);
    }

    public static function saveTenantSpec(int $tenantId, array $params): void
    {
        $channelCode = self::normalizeCode((string)($params['channel_code'] ?? $params['code'] ?? ''));
        $quality = strtolower(trim((string)($params['quality'] ?? '')));
        $ratio = trim((string)($params['ratio'] ?? ''));
        $platform = AigcImageChannelSpec::where([
            'tenant_id' => 0,
            'channel_code' => $channelCode,
            'quality' => $quality,
            'ratio' => $ratio,
        ])->findOrEmpty();
        if ($platform->isEmpty()) {
            throw new Exception('平台未开放该规格');
        }
        $data = [
            'tenant_id' => $tenantId,
            'channel_code' => $channelCode,
            'quality' => $quality,
            'quality_label' => $platform['quality_label'],
            'ratio' => $ratio,
            'width' => (int)$platform['width'],
            'height' => (int)$platform['height'],
            'upstream_unit_cost' => (string)($platform['upstream_unit_cost'] ?? '0.00'),
            'platform_unit_cost' => (string)$platform['platform_unit_cost'],
            'tenant_unit_price' => self::formatPoints((float)($params['tenant_unit_price'] ?? $platform['tenant_unit_price'] ?? $platform['platform_unit_cost'])),
            'upstream_cost_text' => (string)($platform['upstream_cost_text'] ?? ''),
            'cost_source_url' => (string)($platform['cost_source_url'] ?? ''),
            'provider_params_json' => [],
            'status' => (int)($params['status'] ?? 1),
            'sort' => (int)($params['sort'] ?? $platform['sort']),
            'update_time' => time(),
        ];
        self::saveRow(AigcImageChannelSpec::class, [
            'tenant_id' => $tenantId,
            'channel_code' => $channelCode,
            'quality' => $quality,
            'ratio' => $ratio,
        ], $data);
    }

    public static function batchSaveTenantSpecs(int $tenantId, array $params): void
    {
        $specs = $params['specs'] ?? $params['items'] ?? [];
        if (!is_array($specs) || empty($specs)) {
            throw new Exception('请选择要保存的规格');
        }
        Db::transaction(function () use ($tenantId, $specs) {
            foreach ($specs as $spec) {
                if (!is_array($spec)) {
                    throw new Exception('规格参数格式错误');
                }
                $price = $spec['tenant_unit_price'] ?? null;
                if ($price !== null && (float)$price < 0) {
                    throw new Exception('用户售价不能小于0');
                }
                $payload = [
                    'type' => 'spec',
                    'channel_code' => $spec['channel_code'] ?? '',
                    'quality' => $spec['quality'] ?? '',
                    'ratio' => $spec['ratio'] ?? '',
                    'tenant_unit_price' => $price,
                    'status' => $spec['status'] ?? $spec['tenant_status'] ?? 1,
                ];
                if (array_key_exists('sort', $spec)) {
                    $payload['sort'] = $spec['sort'];
                }
                self::saveTenantSpec($tenantId, $payload);
            }
        });
    }

    private static function effectiveChannels(int $tenantId, bool $onlyEnabled): array
    {
        self::ensurePricingSchema();
        if ($onlyEnabled) {
            return self::marketRuntimeChannels($tenantId);
        }
        $platformChannels = AigcImageChannel::where('tenant_id', 0)->order(['sort' => 'desc', 'id' => 'asc'])->select()->toArray();
        $tenantChannels = $tenantId > 0 ? AigcImageChannel::where('tenant_id', $tenantId)->select()->toArray() : [];
        $tenantChannelMap = array_column($tenantChannels, null, 'code');

        $platformSpecs = AigcImageChannelSpec::where('tenant_id', 0)->order(['sort' => 'desc', 'id' => 'asc'])->select()->toArray();
        $tenantSpecs = $tenantId > 0 ? AigcImageChannelSpec::where('tenant_id', $tenantId)->select()->toArray() : [];
        $tenantSpecMap = [];
        foreach ($tenantSpecs as $spec) {
            $tenantSpecMap[self::specKey($spec)] = $spec;
        }

        $specsByChannel = [];
        foreach ($platformSpecs as $spec) {
            $specsByChannel[$spec['channel_code']][] = $spec;
        }

        $channels = [];
        foreach ($platformChannels as $platformChannel) {
            $override = $tenantChannelMap[$platformChannel['code']] ?? [];
            $status = (int)$platformChannel['status'] === 1 && (int)($override['status'] ?? 1) === 1 ? 1 : 0;
            if ($onlyEnabled && !$status) {
                continue;
            }
            $channel = [
                'id' => (int)$platformChannel['id'],
                'tenant_override_id' => (int)($override['id'] ?? 0),
                'code' => $platformChannel['code'],
                'value' => $platformChannel['code'],
                'name' => $override['name'] ?? $platformChannel['name'],
                'label' => $override['name'] ?? $platformChannel['name'],
                'provider' => $platformChannel['provider'],
                'model' => $platformChannel['model'],
                'max_reference_images' => (int)$platformChannel['max_reference_images'],
                'status' => $status,
                'platform_status' => (int)$platformChannel['status'],
                'tenant_status' => (int)($override['status'] ?? 1),
                'sort' => (int)($override['sort'] ?? $platformChannel['sort']),
                'config_json' => $platformChannel['config_json'] ?? [],
                'quantity_options' => self::channelQuantityOptions($platformChannel),
                'qualities' => [],
                'specs' => [],
            ];
            $channel = self::normalizeRuntimeChannel($channel);
            $virtualRatioOptions = $onlyEnabled ? self::channelRatioOptions($platformChannel) : [];
            foreach ($specsByChannel[$platformChannel['code']] ?? [] as $platformSpec) {
                $tenantSpec = $tenantSpecMap[self::specKey($platformSpec)] ?? [];
                $specStatus = (int)$platformSpec['status'] === 1 && (int)($tenantSpec['status'] ?? 1) === 1 ? 1 : 0;
                if ($onlyEnabled && !$specStatus) {
                    continue;
                }
                $baseSpec = [
                    'id' => (int)$platformSpec['id'],
                    'tenant_override_id' => (int)($tenantSpec['id'] ?? 0),
                    'channel_code' => $platformSpec['channel_code'],
                    'quality' => $platformSpec['quality'],
                    'value' => $platformSpec['ratio'],
                    'label' => $platformSpec['ratio'],
                    'quality_label' => $platformSpec['quality_label'],
                    'ratio' => $platformSpec['ratio'],
                    'width' => (int)$platformSpec['width'],
                    'height' => (int)$platformSpec['height'],
                    'upstream_unit_cost' => self::formatPoints((float)($platformSpec['upstream_unit_cost'] ?? 0)),
                    'platform_unit_cost' => self::formatPoints((float)$platformSpec['platform_unit_cost']),
                    'tenant_unit_price' => self::formatPoints((float)($tenantSpec['tenant_unit_price'] ?? $platformSpec['tenant_unit_price'] ?? $platformSpec['platform_unit_cost'])),
                    'platform_gross_margin_points' => self::formatPoints((float)$platformSpec['platform_unit_cost'] - (float)($platformSpec['upstream_unit_cost'] ?? 0)),
                    'tenant_gross_margin_points' => self::formatPoints((float)($tenantSpec['tenant_unit_price'] ?? $platformSpec['tenant_unit_price'] ?? $platformSpec['platform_unit_cost']) - (float)$platformSpec['platform_unit_cost']),
                    'upstream_cost_text' => (string)($platformSpec['upstream_cost_text'] ?? ''),
                    'cost_source_url' => (string)($platformSpec['cost_source_url'] ?? ''),
                    'provider_params_json' => $platformSpec['provider_params_json'] ?? [],
                    'status' => $specStatus,
                    'platform_status' => (int)$platformSpec['status'],
                    'tenant_status' => (int)($tenantSpec['status'] ?? 1),
                    'sort' => (int)($tenantSpec['sort'] ?? $platformSpec['sort']),
                ];
                if (empty($virtualRatioOptions) && self::isPlaceholderRatio((string)$baseSpec['ratio'])) {
                    continue;
                }
                $ratioSpecs = empty($virtualRatioOptions) ? [$baseSpec] : self::expandVirtualRatioSpecs($baseSpec, $virtualRatioOptions);
                foreach ($ratioSpecs as $spec) {
                    $channel['specs'][] = $spec;
                    $qualityKey = $spec['quality'];
                    if (!isset($channel['qualities'][$qualityKey])) {
                        $channel['qualities'][$qualityKey] = [
                            'value' => $qualityKey,
                            'label' => $spec['quality_label'],
                            'ratios' => [],
                        ];
                    }
                    $channel['qualities'][$qualityKey]['ratios'][] = $spec;
                }
            }
            $channel['qualities'] = array_values($channel['qualities']);
            if (!$onlyEnabled || !empty($channel['qualities'])) {
                $channels[] = $channel;
            }
        }
        return $channels;
    }

    /**
     * Tenant-visible market SKUs become the image app's selectable channels.
     * The market owns availability and pricing; the image provider runtime owns
     * upstream submission and result polling.
     */
    private static function marketRuntimeChannels(int $tenantId): array
    {
        $channels = [];
        foreach (array_merge(MarketImageModelRuntimeService::options($tenantId), \app\common\service\power\MarketNanoBananaAppRuntimeService::options($tenantId)) as $model) {
            if (!self::isMarketRuntimeOptionVisible($model)) {
                continue;
            }
            $model = \app\common\service\power\MarketCreationParameters::describe($model, 'image');
            $modelCode = trim((string)($model['model_code'] ?? ''));
            $channelCode = trim((string)($model['id'] ?? ''));
            if ($modelCode === '' || $channelCode === '') {
                continue;
            }
            $channel = [
                'id' => 0,
                'tenant_override_id' => 0,
                'code' => $channelCode,
                'value' => $channelCode,
                'name' => (string)($model['name'] ?? $modelCode),
                'label' => (string)($model['name'] ?? $modelCode),
                'marketing_tags' => $model['marketing_tags'] ?? [],
                'channel_source' => (string)($model['channel_source'] ?? 'unknown'),
                'channel_source_label' => (string)($model['channel_source_label'] ?? '其他渠道'),
                'description' => (string)($model['description'] ?? ''),
                'display_icon' => (string)($model['display_icon'] ?? ''),
                'resource_type' => (string)($model['resource_type'] ?? 'model'),
                'model_type' => 'image',
                'category_code' => 'image',
                'category_name' => '图片生成',
                'market_product_id' => (int)($model['market_product_id'] ?? 0),
                'app_code' => (string)($model['app_code'] ?? ''),
                'api_code' => (string)($model['api_code'] ?? ''),
                'provider' => ($model['resource_type'] ?? 'model') === 'app_api' ? 'power_market_app_api' : 'power_market_model',
                'model' => $modelCode,
                'model_code' => $modelCode,
                'official_parameter_model' => $model['official_parameter_model'] ?? '',
                'max_reference_images' => (int)($model['max_reference_images'] ?? 0),
                'generation_parameters' => (array)($model['generation_parameters'] ?? []),
                'material_modes' => (array)($model['material_modes'] ?? []),
                'params_schema' => (array)($model['params_schema'] ?? []),
                'default_params' => (array)($model['default_params'] ?? []),
                'skus' => (array)($model['skus'] ?? []),
                'status' => (int)($model['status'] ?? 1),
                'available' => (bool)($model['available'] ?? ((int)($model['status'] ?? 1) === 1)),
                'enabled' => (bool)($model['enabled'] ?? ((int)($model['status'] ?? 1) === 1)),
                'unavailable_reason' => (string)($model['unavailable_reason'] ?? ''),
                'platform_status' => (int)($model['status'] ?? 1),
                'tenant_status' => (int)($model['status'] ?? 1),
                'sort' => (int)($model['sort'] ?? 0),
                'config_json' => [
                    'model' => $modelCode,
                    'resource_type' => (string)($model['resource_type'] ?? 'model'),
                    'model_type' => 'image',
                    'market_product_id' => (int)($model['market_product_id'] ?? 0),
                    'market_sku_id' => (int)($model['market_sku_id'] ?? 0),
                    'category_code' => 'image',
                    'upstream_channel' => (string)($model['upstream_channel_code'] ?? ''),
                    'quantity_options' => (array)($model['quantity_options'] ?? [1]),
                ],
                'quantity_options' => (array)($model['quantity_options'] ?? [1]),
                'qualities' => [],
                'specs' => [],
            ];
            foreach ((array)($model['skus'] ?? []) as $sku) {
                if (!is_array($sku)) {
                    continue;
                }
                $qualities = array_values(array_unique(array_filter(array_map('strval', (array)($sku['quality_options'] ?? [])))));
                if ($qualities === []) {
                    $qualities = [trim((string)($sku['quality'] ?? ''))];
                }
                $qualities = array_values(array_filter($qualities));
                if ($qualities === []) {
                    $qualities = array_values(array_filter(array_map('strval', (array)($model['quality_options'] ?? []))));
                }
                if ($qualities === []) {
                    $qualities = !empty($model['material_modes']) ? [''] : [trim((string)($model['default_quality'] ?? '1k')) ?: '1k'];
                }
                $ratios = array_values(array_unique(array_map('strval', (array)($sku['ratio_options'] ?? []))));
                if ($ratios === []) {
                    $ratios = array_values(array_unique(array_map('strval', (array)($model['ratio_options'] ?? []))));
                }
                if ($ratios === []) {
                    $ratios = !empty($model['material_modes']) ? [''] : [trim((string)($model['default_ratio'] ?? '1:1')) ?: '1:1'];
                }
                foreach ($qualities as $quality) {
                    foreach ($ratios as $ratio) {
                        $providerParams = self::normalizeJson($sku['locked_params'] ?? []);
                        if ($quality !== '') {
                            $qualityParameter = (string)($sku['quality_parameter'] ?? '');
                            if (!in_array($qualityParameter, ['quality', 'resolution', 'image_size'], true)) {
                                $qualityParameter = array_key_exists('image_size', $providerParams) ? 'image_size' : 'resolution';
                            }
                            $providerParams[$qualityParameter] = $quality;
                            if ($qualityParameter === 'image_size') {
                                $providerParams['omit_resolution'] = true;
                            }
                        }
                        if ($ratio !== '') {
                            $providerParams['aspect_ratio'] = $ratio;
                        }
                        $spec = [
                        'id' => 0,
                        'tenant_override_id' => 0,
                        'channel_code' => $channelCode,
                        'quality' => $quality,
                        'value' => $ratio,
                        'label' => $ratio,
                        'quality_label' => strtoupper($quality),
                        'ratio' => $ratio,
                        'width' => 0,
                        'height' => 0,
                        'market_product_id' => (int)($model['market_product_id'] ?? 0),
                        'market_sku_id' => (int)($sku['market_sku_id'] ?? 0),
                        'upstream_unit_cost' => self::formatPoints((float)($sku['upstream_unit_cost'] ?? 0)),
                        'platform_unit_cost' => self::formatPoints((float)($sku['platform_unit_cost'] ?? 0)),
                        'tenant_unit_price' => self::formatPoints((float)($sku['tenant_unit_price'] ?? 0)),
                        'platform_gross_margin_points' => 0.0,
                        'tenant_gross_margin_points' => 0.0,
                        'upstream_cost_text' => '',
                        'cost_source_url' => '',
                        'provider_params_json' => $providerParams,
                        'status' => 1,
                        'platform_status' => 1,
                        'tenant_status' => 1,
                        'sort' => (int)($sku['market_sku_id'] ?? 0),
                        ];
                        $channel['specs'][] = $spec;
                        if (!isset($channel['qualities'][$quality])) {
                            $channel['qualities'][$quality] = [
                            'value' => $quality,
                            // Older consumers read value || quality. Keep an empty
                            // dimension sentinel without losing its priced ratios.
                            'quality' => $quality,
                            'label' => (string)$spec['quality_label'],
                            'ratios' => [],
                            ];
                        }
                        $channel['qualities'][$quality]['ratios'][] = $spec;
                    }
                }
            }
            $channel['qualities'] = array_values($channel['qualities']);
            if ($channel['specs'] === []) {
                $channel['status'] = 0;
                $channel['available'] = false;
                $channel['enabled'] = false;
                $channel['unavailable_reason'] = $channel['unavailable_reason'] ?: '暂无可售 SKU';
            }
            $channels[] = $channel;
        }
        return \app\common\service\power\MarketModelSource::officialFirst($channels);
    }

    private static function isMarketRuntimeOptionVisible(array $model): bool
    {
        return (int)($model['status'] ?? (($model['enabled'] ?? true) === false || ($model['available'] ?? true) === false ? 0 : 1)) === 1
            && ($model['enabled'] ?? true) !== false
            && ($model['available'] ?? true) !== false
            && !empty($model['skus']);
    }

    private static function normalizeRuntimeChannel(array $channel): array
    {
        if ((string)($channel['code'] ?? '') !== 'gpt_image_2') {
            return $channel;
        }
        if ((string)($channel['provider'] ?? '') !== 'xhadmin' || (string)($channel['model'] ?? '') !== 'gpt-image-2') {
            return $channel;
        }

        $config = self::normalizeJson($channel['config_json'] ?? []);
        if (empty($config['upstream_channel'])) {
            $config['upstream_channel'] = 'OpenaiM';
        }
        if (empty($config['quantity_options']) || !is_array($config['quantity_options'])) {
            $config['quantity_options'] = [1];
        }

        $channel['provider'] = 'gpt_image_2_pro';
        $channel['model'] = 'gpt-image-2-pro';
        $channel['config_json'] = $config;
        $channel['quantity_options'] = self::channelQuantityOptions($channel);
        return $channel;
    }

    private static function updatePlatformSpecPatch(array $params): void
    {
        self::ensurePricingSchema();
        $channelCode = self::normalizeCode((string)($params['channel_code'] ?? $params['code'] ?? ''));
        self::assertPlatformChannel($channelCode);
        $quality = strtolower(trim((string)($params['quality'] ?? '')));
        $ratio = trim((string)($params['ratio'] ?? ''));
        if ($quality === '' || $ratio === '') {
            throw new Exception('请选择分辨率和比例');
        }
        $row = AigcImageChannelSpec::where([
            'tenant_id' => 0,
            'channel_code' => $channelCode,
            'quality' => $quality,
            'ratio' => $ratio,
        ])->findOrEmpty();
        if ($row->isEmpty()) {
            throw new Exception('内置规格不存在');
        }
        $data = ['update_time' => time()];
        if (array_key_exists('platform_unit_cost', $params)) {
            if ((float)$params['platform_unit_cost'] < 0) {
                throw new Exception('平台定价不能小于0');
            }
            $data['platform_unit_cost'] = self::formatPoints((float)$params['platform_unit_cost']);
        }
        if (array_key_exists('upstream_unit_cost', $params)) {
            if ((float)$params['upstream_unit_cost'] < 0) {
                throw new Exception('上游成本不能小于0');
            }
            $data['upstream_unit_cost'] = self::formatPoints((float)$params['upstream_unit_cost']);
        }
        if (array_key_exists('upstream_cost_text', $params)) {
            $data['upstream_cost_text'] = trim((string)$params['upstream_cost_text']);
        }
        if (array_key_exists('cost_source_url', $params)) {
            $data['cost_source_url'] = trim((string)$params['cost_source_url']);
        }
        if (array_key_exists('status', $params)) {
            $data['status'] = (int)$params['status'] === 1 ? 1 : 0;
        }
        if (array_key_exists('sort', $params)) {
            $data['sort'] = (int)$params['sort'];
        }
        if (count($data) === 1) {
            throw new Exception('没有可保存的规格内容');
        }
        $row->save($data);
    }

    private static function currentPlatformSpecValue(string $channelCode, string $quality, string $ratio, string $field, $default = null)
    {
        if ($channelCode === '' || $quality === '' || $ratio === '') {
            return $default;
        }
        $row = AigcImageChannelSpec::where([
            'tenant_id' => 0,
            'channel_code' => $channelCode,
            'quality' => $quality,
            'ratio' => $ratio,
        ])->findOrEmpty();
        if ($row->isEmpty()) {
            return $default;
        }
        return $row[$field] ?? $default;
    }

    private static function defaults(array $channels): array
    {
        $channel = $channels[0] ?? [];
        $quality = $channel['qualities'][0] ?? [];
        return [
            'channel' => $channel['code'] ?? '',
            'quality' => $quality['value'] ?? '',
            'ratio' => self::firstUsableRatio($quality['ratios'] ?? []),
            'quantity' => 1,
        ];
    }

    private static function normalizeRequestedRatio($ratio, string $default = ''): string
    {
        $ratio = trim((string)$ratio);
        if ($ratio === 'default') {
            return self::isPlaceholderRatio($default) ? '' : $default;
        }
        return $ratio !== '' ? $ratio : (self::isPlaceholderRatio($default) ? '' : $default);
    }

    private static function firstUsableRatio(array $ratios): string
    {
        foreach ($ratios as $ratio) {
            $value = trim((string)($ratio['value'] ?? $ratio['ratio'] ?? ''));
            if ($value !== '' && !self::isPlaceholderRatio($value)) {
                return $value;
            }
        }
        return '';
    }

    private static function isPlaceholderRatio(string $ratio): bool
    {
        return trim($ratio) === 'default';
    }

    private static function maxReferenceImages(array $channels): int
    {
        $max = self::DEFAULT_REFERENCE_LIMIT;
        foreach ($channels as $channel) {
            $max = min($max, max(0, (int)$channel['max_reference_images']));
        }
        return $max;
    }

    private static function quantityOptions(array $channels): array
    {
        $options = [];
        foreach ($channels as $channel) {
            $options = array_merge($options, $channel['quantity_options'] ?? self::channelQuantityOptions($channel));
        }
        $options = array_values(array_unique(array_map('intval', $options)));
        sort($options);
        return $options ?: self::QUANTITY_OPTIONS;
    }

    private static function channelQuantityOptions(array $channel): array
    {
        $config = self::normalizeJson($channel['config_json'] ?? []);
        if (!empty($config['quantity_options']) && is_array($config['quantity_options'])) {
            $options = array_values(array_filter(array_map('intval', $config['quantity_options'])));
            return $options ?: self::QUANTITY_OPTIONS;
        }
        if (in_array((string)($channel['provider'] ?? ''), ['xhadmin', 'xhadmin_gpt_image_2', 'gpt_image_2_openaim', 'gpt_image_2_pro', 'gpt_image_2_fast', 'gpt_image_2_5', 'gpt_image_2_5_flare', 'gpt_image_2_5_sunburst'], true)) {
            return [1];
        }
        return self::QUANTITY_OPTIONS;
    }

    private static function channelRatioOptions(array $channel): array
    {
        $config = self::normalizeJson($channel['config_json'] ?? []);
        $configuredOptions = $config['ratio_options'] ?? [];
        if (empty($configuredOptions) || !is_array($configuredOptions)) {
            $configuredOptions = self::defaultRatioOptions($channel);
        }
        $options = [];
        foreach ($configuredOptions as $option) {
            $ratio = trim((string)$option);
            if ($ratio !== '' && !in_array($ratio, $options, true)) {
                $options[] = $ratio;
            }
        }
        return $options;
    }

    private static function defaultRatioOptions(array $channel): array
    {
        $code = (string)($channel['code'] ?? '');
        $provider = (string)($channel['provider'] ?? '');
        if (in_array($code, ['gpt_image_2_pro', 'images2_pro', 'gpt_image_2_5', 'gpt_image_2_5_flare', 'gpt_image_2_5_sunburst', 'gpt_image_25'], true) || in_array($provider, ['gpt_image_2_pro', 'xhadmin_gpt_image_2', 'gpt_image_2_openaim', 'gpt_image_2_5', 'gpt_image_2_5_flare', 'gpt_image_2_5_sunburst'], true)) {
            return self::GPT_IMAGE_2_PRO_RATIOS;
        }
        if (in_array($code, ['gpt_image_2_fast', 'images2_fast'], true) || $provider === 'gpt_image_2_fast') {
            return self::GPT_IMAGE_2_FAST_RATIOS;
        }
        return [];
    }

    private static function expandVirtualRatioSpecs(array $baseSpec, array $ratioOptions): array
    {
        $specs = [];
        foreach ($ratioOptions as $ratio) {
            $spec = $baseSpec;
            $params = self::normalizeJson($spec['provider_params_json'] ?? []);
            $params['aspect_ratio'] = $ratio;
            $spec['value'] = $ratio;
            $spec['label'] = $ratio;
            $spec['ratio'] = $ratio;
            $spec['provider_params_json'] = $params;
            $specs[] = $spec;
        }
        return $specs;
    }

    public static function normalizeQuantity($quantity): int
    {
        $quantity = (int)$quantity;
        if (!in_array($quantity, self::QUANTITY_OPTIONS, true)) {
            throw new Exception('生成数量不支持');
        }
        return $quantity;
    }

    public static function assertChannelQuantity(array $channel, int $quantity): void
    {
        $options = $channel['quantity_options'] ?? self::channelQuantityOptions($channel);
        if (!in_array($quantity, array_map('intval', $options), true)) {
            throw new Exception('当前通道不支持该生成数量');
        }
    }

    private static function assertPlatformChannel(string $code): array
    {
        $channel = AigcImageChannel::where(['tenant_id' => 0, 'code' => $code])->findOrEmpty();
        if ($channel->isEmpty()) {
            throw new Exception('平台通道不存在');
        }
        return $channel->toArray();
    }

    private static function normalizeCode(string $code): string
    {
        $code = strtolower(trim($code));
        if (!preg_match('/^[a-z][a-z0-9_]*$/', $code)) {
            throw new Exception('通道编码必须为小写字母、数字或下划线');
        }
        return $code;
    }

    private static function normalizeJson($value): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $decoded;
            }
        }
        return [];
    }

    private static function mergeMaskedJson($value, $origin): array
    {
        $data = self::normalizeJson($value);
        $origin = self::normalizeJson($origin);
        foreach ($data as $key => $item) {
            if (is_string($item) && str_contains($item, '*') && array_key_exists($key, $origin)) {
                $data[$key] = $origin[$key];
            }
        }
        return $data;
    }

    private static function normalizePlatformChannelConfig($value, $origin): array
    {
        $data = self::mergeMaskedJson($value, $origin);
        foreach (['api_key', 'token', 'secret_key', 'access_key'] as $key) {
            unset($data[$key]);
        }
        return $data;
    }

    private static function maskSecretConfig(array $config): array
    {
        foreach (['api_key', 'token', 'secret_key', 'access_key'] as $key) {
            if (!empty($config[$key]) && is_string($config[$key])) {
                $config[$key] = '******' . substr($config[$key], -4);
            }
        }
        return $config;
    }

    private static function sanitizeChannels(array $channels, bool $forTenantAdmin): array
    {
        foreach ($channels as &$channel) {
            unset($channel['config_json']);
            if (!$forTenantAdmin) {
                unset($channel['provider'], $channel['model']);
            }
            foreach ($channel['specs'] as &$spec) {
                unset($spec['provider_params_json']);
            }
            foreach ($channel['qualities'] as &$quality) {
                foreach ($quality['ratios'] as &$ratio) {
                    unset($ratio['provider_params_json']);
                }
            }
        }
        return $channels;
    }

    private static function saveRow(string $modelClass, array $where, array $data): void
    {
        $row = $modelClass::where($where)->findOrEmpty();
        if ($row->isEmpty()) {
            $data['create_time'] = time();
            $modelClass::create($data);
            return;
        }
        $row->save($data);
    }

    private static function updateBuiltInRow(string $modelClass, array $where, array $data, string $missingMessage): void
    {
        $row = $modelClass::where($where)->findOrEmpty();
        if ($row->isEmpty()) {
            throw new Exception($missingMessage);
        }
        $row->save($data);
    }

    private static function specKey(array $spec): string
    {
        return $spec['channel_code'] . '|' . $spec['quality'] . '|' . $spec['ratio'];
    }

    private static function ensurePricingSchema(): void
    {
        ChannelSpecPricingSchemaService::ensure('aigc_image_channel_spec');
    }

    private static function formatPoints(float $points): string
    {
        return number_format($points, 2, '.', '');
    }
}
