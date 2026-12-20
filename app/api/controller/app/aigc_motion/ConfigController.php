<?php
declare(strict_types=1);

namespace app\api\controller\app\aigc_motion;

use app\common\service\app\aigc_motion\AigcMotionService;
use app\common\service\app\aigc_motion\MotionConfigService;
use app\common\service\app\aigc_motion\MotionMediaPipelineService;
use app\common\service\app\aigc_motion\MotionSpec;
use app\common\service\power\MarketImageModelRuntimeService;
use app\common\service\power\MarketTextModelRuntimeService;

final class ConfigController extends MotionEndpoint
{
    public function index()
    {
        return $this->handle('GET', static function (int $tenantId, int $userId, array $params): array {
            $category = trim((string)($params['category'] ?? ''));
            $models = [];
            try {
                $models = MarketTextModelRuntimeService::textOptions($tenantId);
            } catch (\Throwable) {
                $models = [];
            }
            $imageModels = [];
            try {
                $rawImgs = MarketImageModelRuntimeService::options($tenantId);
                foreach (array_slice($rawImgs, 0, 24) as $m) {
                    $id = (string)($m['id'] ?? $m['model_id'] ?? '');
                    if ($id === '') {
                        continue;
                    }
                    $price = (float)($m['tenant_unit_price']
                        ?? $m['skus'][0]['tenant_unit_price']
                        ?? $m['user_charge_points']
                        ?? $m['platform_unit_cost']
                        ?? $m['skus'][0]['platform_unit_cost']
                        ?? $m['points']
                        ?? $m['price']
                        ?? 0);
                    $imageModels[] = [
                        'id' => $id,
                        'code' => (string)($m['model_code'] ?? $m['code'] ?? $id),
                        'name' => (string)($m['name'] ?? $m['title'] ?? $m['model_name'] ?? $id),
                        'points' => round($price, 2),
                    ];
                }
            } catch (\Throwable) {
                $imageModels = [];
            }
            $voices = [];
            try {
                $voices = MotionMediaPipelineService::listVoices();
            } catch (\Throwable) {
                $voices = [];
            }
            $tenantCfg = MotionConfigService::getTenantConfig($tenantId);
            $ttsRate = MotionConfigService::getTtsMarketRate($tenantId);
            return [
                'specs' => [
                    'aspect_ratios' => MotionSpec::ASPECT_RATIOS,
                    'resolutions' => $tenantCfg['enabled_resolutions'],
                    'all_resolutions' => MotionSpec::RESOLUTIONS,
                    'fps_options' => MotionSpec::ALLOWED_FPS,
                    'max_duration_ms' => (int)$tenantCfg['max_duration_sec'] * 1000,
                    'max_duration_sec' => (int)$tenantCfg['max_duration_sec'],
                    'duration_options' => $tenantCfg['duration_options'],
                    'default_duration_sec' => (int)$tenantCfg['default_duration_sec'],
                    'default_resolution' => (string)$tenantCfg['default_resolution'],
                    'default_aspect_ratio' => (string)$tenantCfg['default_aspect_ratio'],
                    'max_images_per_run' => (int)$tenantCfg['max_images_per_run'],
                ],
                'billing' => [
                    'enabled' => (bool)$tenantCfg['billing_enabled'],
                    'mode' => 'per_second',
                    'points_per_sec' => $tenantCfg['points_per_sec'],
                    'tts_rate_label' => (string)$ttsRate['rate_label'],
                    'unit_label' => (string)$tenantCfg['unit_label'],
                ],
                'skills' => AigcMotionService::availableSkills($tenantId, $category),
                'models' => $models,
                'image_models' => $imageModels,
                'voices' => $voices,
            ];
        });
    }
}
