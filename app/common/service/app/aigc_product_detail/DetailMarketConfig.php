<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use app\common\service\app\aigc_image\AigcImageService;
use app\common\service\power\MarketCatalogReadScope;
use app\common\service\power\MarketTextModelRuntimeService;
use think\facade\Db;

final class DetailMarketConfig
{
    private const TABLE = 'aigc_product_detail_creation_config';
    private const DEFAULTS = [
        'enabled' => false,
        'planning_model' => '',
        'planning_prompt' => '策划一组有统一叙事和视觉风格的电商详情页。以商品原始素材及已提供卖点为依据，用目标语言组织内容。',
        'background_model' => '',
        'panel_resolution' => 'auto',
        'background_prompt' => '创作适合该商品和目标市场的无字电商背景。保持品牌风格统一，并给商品原图和排版留出干净空间。',
        'panel_prompt' => '创作电商详情页，布光、色彩、构图与信息层级应符合品牌商品摄影。每屏有明确主题，完整呈现为可独立发布的设计。',
    ];

    public static function effective(int $tenant): array
    {
        return self::saved($tenant) ?? ($tenant > 0 ? self::saved(0) : null) ?? self::DEFAULTS;
    }

    public static function admin(int $tenant): array
    {
        return MarketCatalogReadScope::run(static fn(): array => [
            'generation_config' => self::effective($tenant),
            'vision_models' => array_map(self::modelChoice(...), MarketTextModelRuntimeService::mediaOptions($tenant)),
            'background_models' => array_values(array_map(static fn(array $model): array => self::modelChoice($model) + [
                'resolution_options' => DetailPanelMarket::resolutionOptions($tenant, $model),
            ], array_filter(
                AigcImageService::marketModelOptions($tenant),
                static fn(array $model): bool => !empty($model['available']) && !empty($model['supports_reference_images'])
            ))),
            'inheriting' => $tenant > 0 && self::saved($tenant) === null,
        ]);
    }

    public static function save(int $tenant, mixed $payload): void
    {
        if (!is_array($payload) || !is_bool($payload['enabled'] ?? null)) {
            throw new DetailError('INPUT_INVALID', '请选择生成配置状态');
        }
        $saved = ['enabled' => $payload['enabled']];
        foreach (['planning_model', 'background_model', 'planning_prompt', 'background_prompt', 'panel_prompt'] as $key) {
            $value = $payload[$key] ?? ($key === 'panel_prompt' ? self::DEFAULTS[$key] : null);
            $max = str_ends_with($key, '_model') ? 80 : 2400;
            if (!is_string($value) || !mb_check_encoding($value, 'UTF-8') || mb_strlen($value) > $max) {
                throw new DetailError('INPUT_INVALID', '模型或提示词配置无效');
            }
            $saved[$key] = trim($value);
        }
        $previous = self::effective($tenant);
        $resolution = array_key_exists('panel_resolution', $payload) ? $payload['panel_resolution']
            : ($saved['background_model'] === $previous['background_model'] ? $previous['panel_resolution'] : 'auto');
        if (!is_string($resolution) || !mb_check_encoding($resolution, 'UTF-8') || mb_strlen($resolution) > 80) {
            throw new DetailError('INPUT_INVALID', '生图分辨率配置无效');
        }
        $saved['panel_resolution'] = $saved['background_model'] === '' ? 'auto' : (strtolower(trim($resolution)) ?: 'auto');
        if ($saved['enabled'] && (($saved['planning_model'] === '' && $saved['background_model'] === '')
            || ($saved['planning_model'] !== '' && $saved['planning_prompt'] === '')
            || ($saved['background_model'] !== '' && $saved['panel_prompt'] === ''))) {
            throw new DetailError('INPUT_INVALID', '请至少选择一个模型，并填写启用阶段的提示词');
        }
        if ($saved['enabled']) {
            if ($saved['planning_model'] !== ''
                && !in_array($saved['planning_model'], array_map('strval', array_column(MarketTextModelRuntimeService::mediaOptions($tenant), 'id')), true)) {
                throw new DetailError('MODEL_UNAVAILABLE', '所选视觉策划模型不可用，请重新选择');
            }
            if ($saved['background_model'] !== '' && DetailPanelMarket::availableRatios($tenant, $saved) === []) {
                throw new DetailError('MODEL_UNAVAILABLE', '所选生图分辨率暂无可用的分屏规格，请重新选择');
            }
        }
        Db::execute(
            'INSERT INTO ' . Db::name(self::TABLE)->getTable()
            . ' (tenant_id, config_json, update_time) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE config_json=VALUES(config_json), update_time=VALUES(update_time)',
            [$tenant, DetailPlan::encode($saved), time()]
        );
    }

    public static function planning(int $tenant): array
    {
        $settings = self::effective($tenant);
        if (!$settings['enabled'] || $settings['planning_model'] === '') {
            throw new DetailError('MARKET_UNCONFIGURED', '请管理员在 A+ 创作配置中启用算力市场视觉策划模型');
        }
        return $settings;
    }

    private static function modelChoice(array $item): array
    {
        return ['id' => (string)$item['id'], 'name' => (string)$item['name']];
    }

    private static function saved(int $tenant): ?array
    {
        $json = Db::name(self::TABLE)->where('tenant_id', $tenant)->value('config_json');
        return is_string($json) && $json !== '' ? array_replace(self::DEFAULTS, DetailPlan::decode($json)) : null;
    }
}
