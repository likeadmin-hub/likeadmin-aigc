<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use app\common\service\app\aigc_image\AigcImageService;
use app\common\service\power\MarketTextModelRuntimeService;

final class DetailSettings
{
    public const LANGUAGES = ['zh-CN', 'en'];
    public const MAX_SECTIONS = 10;
    public const MAX_IMAGES = 5;
    public const EXPORT_FORMATS = ['png', 'zip', 'amazon', 'screens'];

    public static function options(?int $tenant = null): array
    {
        $options = [
            'template' => DetailPlan::TEMPLATE,
            'output_profile_code' => DetailPlan::OUTPUT,
            'languages' => self::LANGUAGES,
            'max_sections' => self::MAX_SECTIONS,
            'max_images' => self::MAX_IMAGES,
            'export_formats' => self::EXPORT_FORMATS,
            'creation_form' => DetailCreationForm::schema(),
            ...$tenant !== null ? ['generated_image_limits' => self::modelImageLimits($tenant)] : [],
        ];
        if ($tenant === null) {
            return $options;
        }
        $config = DetailMarketConfig::effective($tenant);
        if (!$config['enabled']) {
            return $options;
        }
        $ratios = [];
        $missingModel = $config['planning_model'] === '' || $config['background_model'] === '';
        if (!$missingModel) {
            try {
                $ratios = DetailPanelMarket::availableRatios($tenant, $config);
            } catch (DetailError) {
                // A saved resolution can become unavailable when the market catalog changes.
            }
        }
        $form = &$options['creation_form'];
        $form['options']['aspect_ratio'] = array_values(array_filter(
            $form['options']['aspect_ratio'], static fn(array $option): bool => in_array($option['value'], $ratios, true)
        ));
        if (!in_array($form['defaults']['aspect_ratio'], $ratios, true)) {
            $form['defaults']['aspect_ratio'] = $ratios[0] ?? '';
        }
        if ($ratios === []) {
            $options['panel_generation_error'] = $missingModel
                ? '请联系管理员配置 A+ 视觉策划和分屏生图模型。'
                : '当前分屏生图分辨率暂无可用的画面比例，请联系管理员。';
        }
        return $options;
    }

    public static function modelImageLimits(int $tenant): array
    {
        $limits = ['product_images' => self::MAX_IMAGES, 'vision_images' => 0];
        $settings = DetailMarketConfig::effective($tenant);
        if (!$settings['enabled']) {
            return $limits;
        }
        if ($settings['background_model'] !== '') {
            $models = array_column(AigcImageService::marketModelOptions($tenant), null, 'id');
            $imageLimit = (int)($models[$settings['background_model']]['max_reference_images'] ?? 0);
            if ($imageLimit > 0) {
                $limits['product_images'] = $imageLimit;
            }
        }
        if ($settings['planning_model'] !== '') {
            try {
                $model = MarketTextModelRuntimeService::resolveModel($tenant, $settings['planning_model'], true);
                $limits['vision_images'] = max(0, (int)($model['capabilities']['max_reference_images'] ?? 0));
            } catch (\Exception) {
                // Leave original composition available while the configured model is unavailable.
            }
        }
        return $limits;
    }
}
