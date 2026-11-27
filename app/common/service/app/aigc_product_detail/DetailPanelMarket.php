<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use app\common\service\app\aigc_image\AigcImageService;
use app\common\service\point\PointService;

final class DetailPanelMarket
{
    public const TEMPLATE = 'aplus_generated_v3';

    public static function quote(int $tenant, string $ratio, int $count): array
    {
        $settings = DetailMarketConfig::planning($tenant);
        $models = array_column(AigcImageService::marketModelOptions($tenant), null, 'id');
        $model = $models[$settings['background_model']] ?? [];
        if (empty($model['available']) || empty($model['supports_reference_images'])) {
            throw new DetailError('MODEL_UNAVAILABLE', '请管理员配置支持商品参考图的 A+ 分屏生图模型');
        }
        if (!in_array($ratio, $model['ratio_options'], true)) {
            throw new DetailError('MODEL_UNAVAILABLE', '当前分屏生图模型不支持此画面比例，请调整比例或联系管理员');
        }
        $params = [
            'model_id' => (string)$model['id'], 'quality' => (string)$model['default_quality'],
            'ratio' => $ratio, 'quantity' => 1,
        ];
        try {
            // Quote preparation validates the reference slot, without submitting or downloading the image.
            $estimate = AigcImageService::estimateMarketModel($tenant, $params + [
                'prompt' => 'E-commerce product detail panel',
                'reference_images' => ['https://example.invalid/aplus-reference.png'],
            ], [], Projects::APP);
        } catch (\Exception $error) {
            throw new DetailError('MODEL_UNAVAILABLE', '当前生图模型无法为带商品参考图的分屏报价');
        }
        if (str_contains(strtolower($estimate['billing_unit']), 'token') || !empty($estimate['bills_reference_images'])) {
            throw new DetailError('MODEL_UNAVAILABLE', '请配置支持固定单张报价的参考图生图规格');
        }
        $params['market_sku_id'] = (int)$estimate['market_sku_id'];
        return [
            'purpose' => 'panels', 'model_name' => $model['name'], 'params' => $params, 'count' => $count,
            'guidance' => $settings['panel_prompt'],
            'user_unit_points' => $estimate['user_charge_points'],
            'tenant_unit_points' => $estimate['tenant_cost_points'],
            'user_points' => round($estimate['user_charge_points'] * $count, 2),
            'tenant_points' => round($estimate['tenant_cost_points'] * $count, 2),
        ];
    }

    public static function directions(array $profile): array
    {
        return [
            'request' => $profile['creation'],
            'reference_product_count' => count($profile['assets']),
            'reference_logo_count' => count($profile['logos']),
            'panels' => array_map(static fn(array $screen): array => [
                'key' => $screen['key'], 'role' => $screen['composition'], 'modules' => array_column($screen['blocks'], 'module'),
                'authorized_copy' => self::visibleCopy($screen),
            ], DetailComposition::plan($profile)),
        ];
    }

    public static function validateDirections(array $profile, string $text): array
    {
        $plan = DetailMarket::responseObject($text);
        $style = DetailPlan::text($plan['style'] ?? null, 240);
        $sections = DetailComposition::plan($profile);
        $entries = $plan['panels'] ?? null;
        if (!is_array($entries) || !array_is_list($entries) || count($entries) !== count($sections)) {
            throw new DetailError('PLAN_INVALID', '视觉策划需要为每一屏返回一条提示词');
        }
        $prompts = [];
        $references = [];
        $expected = array_column($sections, null, 'key');
        foreach ($entries as $item) {
            $key = is_array($item) ? ($item['key'] ?? null) : null;
            if (!is_string($key) || !isset($expected[$key]) || isset($prompts[$key])) {
                throw new DetailError('PLAN_INVALID', '视觉策划的分屏标识无效、重复或缺失');
            }
            $prompts[$key] = DetailPlan::text($item['prompt'] ?? null, 480);
            if (array_key_exists('product_reference', $item)) {
                $reference = $item['product_reference'];
                if (!is_int($reference) || $reference < 1 || !isset($profile['assets'][$reference - 1])) {
                    throw new DetailError('PLAN_INVALID', '策划使用了无效的商品参考图编号');
                }
                $references[$key] = $reference - 1;
            }
        }
        foreach ($sections as &$section) {
            $section['direction'] = $prompts[$section['key']];
            $section['style'] = $style;
            if (isset($references[$section['key']])) {
                $section['photo']['file'] = ProjectAssets::filename($references[$section['key']]);
            }
        }
        unset($section);
        return ['facts' => [], 'sections' => $sections];
    }

    public static function submit(array $job, array $input, array $screen, callable $onCreated): int
    {
        $tenant = (int)$job['tenant_id'];
        $user = (int)$job['user_id'];
        $quote = $input['background_quote'];
        $params = $quote['params'] + ['batch_key' => 'detail-panel-' . $job['id'] . '-' . $screen['key']];
        $existing = AigcImageService::existingMarketSubmission($tenant, $user, $params, Projects::APP);
        if ($existing !== null) {
            return (int)$existing['task_id'];
        }
        $actual = self::quote($tenant, $quote['params']['ratio'], $quote['count']);
        if (!hash_equals(DetailMarket::identity($quote), DetailMarket::identity($actual))) {
            throw new DetailError('QUOTE_CHANGED', '分屏模型或报价已更新，请核对创作记录');
        }
        $slot = (int)substr($screen['photo']['file'], 8) - 1;
        $asset = $input['assets'][$slot] ?? null;
        if (!$asset) {
            throw new DetailError('ASSET_FORBIDDEN', '分屏缺少商品参考图');
        }
        $creation = $input['creation'];
        $params['reference_images'] = [$asset['uri']];
        $params['prompt'] = $quote['guidance']
            . "\n输出一张完整的电商详情页分屏，覆盖画面，不输出网页外框或多屏拼图。"
            . '保持参考商品的身份、结构、标志和颜色，产品为真实视觉主体。不得增加商品型号、认证、参数、功效或使用保证。'
            . '仅绘制下列授权可见文字，逐字准确，资料缺失时留空。禁止水印、额外品牌或装饰文字。'
            . "\n" . DetailPlan::encode([
                'target_market' => $creation['country'], 'platform' => $creation['target_platform'],
                'language' => $creation['language'], 'ratio' => $creation['aspect_ratio'],
                'module_labels' => array_column($screen['blocks'], 'label'),
                'consistent_style' => $screen['style'], 'visual_direction' => $screen['direction'],
                'authorized_visible_text' => self::visibleCopy($screen),
            ]);
        try {
            PointService::assertCanConsumeAmounts($tenant, $user, $quote['tenant_unit_points'], $quote['user_unit_points']);
        } catch (\RuntimeException $error) {
            throw new DetailError('INSUFFICIENT_POINTS', $error->getMessage());
        }
        $result = AigcImageService::generateMarketModelWithBillingOverride($tenant, $user, $params, [], Projects::APP, $onCreated);
        return (int)$result['task_id'];
    }

    private static function visibleCopy(array $screen): array
    {
        return array_values(array_unique([$screen['title'], ...array_column($screen['blocks'], 'label'),
            ...array_merge(...array_column($screen['blocks'], 'copy'))]));
    }
}
