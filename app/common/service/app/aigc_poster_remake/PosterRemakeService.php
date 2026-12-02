<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_poster_remake;

use app\common\model\app\aigc_image\AigcImageTask;
use app\common\service\ai\StudioMediaInputService;
use app\common\service\app\AppAccessService;
use app\common\service\app\AppDisplayConfigService;
use app\common\service\app\aigc_image\AigcImageService;
use InvalidArgumentException;

final class PosterRemakeService
{
    public const APP = 'aigc_poster_remake';
    public const STYLE = 'poster_remake';
    private const SNAPSHOT = '_poster_remake';
    private const TEMPLATE = ['id' => 'pop_print', 'version' => 1, 'name' => '波普印刷拼贴', 'ratio' => '3:4'];
    private const PROMPT_VERSION = 1;
    private const IMAGE_LIMITS = [
        'max_mb' => 10, 'mimes' => ['image/jpeg', 'image/png', 'image/webp'],
        'min_pixels' => 196, 'max_pixels' => 36000000, 'max_ratio' => 16,
    ];
    private const RATIOS = ['1:1', '2:3', '3:4', '4:5', '4:3', '3:2', '16:9', '9:16'];

    public static function config(int $tenant): array
    {
        return [
            'display_config' => AppDisplayConfigService::detail($tenant, self::APP),
            'templates' => [self::TEMPLATE],
            'models' => self::models($tenant),
        ];
    }

    private static function models(int $tenant): array
    {
        $rows = [];
        foreach (AigcImageService::marketModelOptions($tenant) as $model) {
            if (empty($model['available']) || empty($model['supports_reference_images']) || (int)$model['max_reference_images'] < 1) {
                continue;
            }
            $specs = [];
            foreach ($model['skus'] as $sku) {
                foreach ($sku['quality_options'] as $quality) {
                    foreach (array_intersect(self::RATIOS, $sku['ratio_options']) as $ratio) {
                        $specs[] = ['sku_id' => (int)$sku['market_sku_id'], 'quality' => (string)$quality, 'ratio' => $ratio];
                    }
                }
            }
            if ($specs) {
                $rows[] = ['id' => (string)$model['id'], 'name' => (string)$model['name'], 'product_id' => (int)$model['market_product_id'],
                    'max_references' => (int)$model['max_reference_images'], 'specs' => $specs];
            }
        }
        return $rows;
    }

    public static function estimate(int $tenant, int $user, array $params): array
    {
        [$request, $snapshot] = self::prepare($tenant, $user, $params);
        return self::quote($tenant, $request, $snapshot);
    }

    public static function generate(int $tenant, int $user, array $params): array
    {
        if (AppAccessService::assertTenantCanUse($tenant, self::APP, $user) !== null) {
            throw new InvalidArgumentException('应用当前不可用');
        }
        $key = $params['batch_key'] ?? '';
        if (!is_string($key) || !preg_match('/^[a-zA-Z0-9_-]{16,120}$/D', $key)) {
            throw new InvalidArgumentException('提交标识无效，请重新提交');
        }
        if ($existing = AigcImageService::existingMarketSubmission($tenant, $user, ['batch_key' => $key], self::APP)) {
            return self::submission($existing);
        }
        [$request, $snapshot] = self::prepare($tenant, $user, $params);
        $quote = self::quote($tenant, $request, $snapshot);
        if (!is_string($params['quote_key'] ?? null) || !hash_equals($quote['quote_key'], $params['quote_key'])) {
            throw new InvalidArgumentException('预计点数已变化，请重新估价后确认');
        }
        $result = AigcImageService::generateMarketModelWithBillingOverride(
            $tenant, $user, $request + ['batch_key' => $key], [], self::APP, null, [self::SNAPSHOT => $snapshot]
        );
        return self::submission($result);
    }

    private static function submission(array $result): array
    {
        return ['task_id' => (int)$result['task_id'], 'status' => (string)($result['status'] ?? 'running')];
    }

    private static function quote(int $tenant, array $request, array $snapshot): array
    {
        $quote = AigcImageService::estimateMarketModel($tenant, $request, [], self::APP);
        $key = hash('sha256', json_encode([
            $snapshot, $request['prompt'], $request['reference_images'], $request['market_sku_id'],
            $quote['price_source'], $quote['user_charge_points'], $quote['tenant_cost_points'],
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        return ['quote_key' => $key, 'user_charge_points' => $quote['user_charge_points']];
    }

    private static function prepare(int $tenant, int $user, array $params): array
    {
        $mode = $params['mode'] ?? '';
        if (!in_array($mode, ['reference', 'preset'], true)) {
            throw new InvalidArgumentException('请选择海报创作方式');
        }
        $template = $mode === 'preset' ? self::TEMPLATE : null;
        if ($template && (($params['template_id'] ?? '') !== $template['id'] || (int)($params['template_version'] ?? 0) !== $template['version'])) {
            throw new InvalidArgumentException('海报模板已更新，请重新选择');
        }
        $source = $mode === 'reference' ? self::text($params, 'reference_image', 1000) : '';
        $product = self::text($params, 'product_image', 1000);
        if ($product === '' || ($mode === 'reference' && $source === '')) {
            throw new InvalidArgumentException('请补齐海报和商品素材');
        }
        $input = $mode === 'reference' ? [$source, $product] : [$product];
        $modelId = self::text($params, 'model_id', 100);
        $sku = (int)($params['sku_id'] ?? 0);
        $quality = self::text($params, 'quality', 32);
        $ratio = self::text($params, 'ratio', 12);
        $model = array_column(self::models($tenant), null, 'id')[$modelId] ?? null;
        $spec = ['sku_id' => $sku, 'quality' => $quality, 'ratio' => $ratio];
        if (!$model || $model['max_references'] < count($input) || !in_array($spec, $model['specs'], true)
            || ($template && $ratio !== $template['ratio'])) {
            throw new InvalidArgumentException('当前模型或输出规格不可用，请重新选择');
        }

        $images = StudioMediaInputService::validateImages(
            $tenant, $user, array_map(static fn(string $uri): array => ['uri' => $uri], $input), count($input), self::IMAGE_LIMITS
        );
        $uris = array_column($images, 'uri');
        if (count(array_unique($uris)) !== count($uris)) {
            throw new InvalidArgumentException('参考海报和商品图须为不同素材');
        }
        $snapshot = [
            'mode' => $mode, 'template' => $template, 'title' => self::text($params, 'title', 40),
            'selling_points' => self::text($params, 'selling_points', 100),
            'model_id' => $modelId, 'sku_id' => $sku, 'quality' => $quality, 'ratio' => $ratio,
            'parent_task_id' => max(0, (int)($params['parent_task_id'] ?? 0)), 'prompt_version' => self::PROMPT_VERSION,
        ];
        $prompt = self::prompt($snapshot);
        if ($snapshot['parent_task_id']) {
            $parent = self::ownedTask($tenant, $user, $snapshot['parent_task_id']);
            $previous = (array)($parent['provider_params_json'][self::SNAPSHOT] ?? []);
            $comparable = array_diff_key($snapshot, ['parent_task_id' => true, 'prompt_version' => true]);
            if ($comparable !== array_intersect_key($previous, $comparable) || $uris !== (array)$parent['reference_images']) {
                throw new InvalidArgumentException('历史素材或规格已变化，请重新编辑');
            }
            $snapshot['prompt_version'] = (int)$previous['prompt_version'];
            $prompt = (string)$parent['prompt'];
        }
        return [[
            'style' => self::STYLE, 'model_id' => $modelId, 'market_product_id' => $model['product_id'],
            'market_sku_id' => $sku, 'quality' => $quality, 'ratio' => $ratio, 'quantity' => 1,
            'prompt' => $prompt, 'reference_images' => $uris,
        ], $snapshot];
    }

    private static function text(array $params, string $key, int $limit): string
    {
        $value = $params[$key] ?? '';
        if (!is_string($value) || mb_strlen($value) > $limit) {
            throw new InvalidArgumentException('输入内容格式或长度不正确');
        }
        return trim($value);
    }

    private static function prompt(array $snapshot): string
    {
        $instruction = $snapshot['mode'] === 'reference'
            ? '图1是参考海报，图2是新商品。只从图1继承构图、视觉层级、主色、留白和字体风格。用图2替换原商品。移除图1的品牌、文字、价格、日期和二维码。'
            : '图1是新商品。制作复古印刷拼贴海报，顶部粗体标题，中部保留商品原色与包装，背后用石榴红网点和奶油白纸纹，辅以两处错位的几何色块。';
        $copy = json_encode(['标题' => $snapshot['title'], '卖点' => $snapshot['selling_points']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        return '生成一张画幅为'.$snapshot['ratio'].'的商品广告海报。'.$instruction
            .'保留新商品轮廓、比例、包装与标识。只排版以下文案对象中非空的原文，空字段留白。勿编造价格、活动、功效或署名。文案对象：'.$copy;
    }

    public static function tasks(int $tenant, int $user, array $params): array
    {
        $search = array_intersect_key($params, array_flip(['page_no', 'page_size', 'status', 'user_keyword']));
        $data = AigcImageService::taskLists($tenant, $user, $search + ['style' => self::STYLE, 'page_no' => 1, 'page_size' => 20]);
        $data['lists'] = array_map(self::publicTask(...), $data['lists']);
        return $data;
    }

    public static function detail(int $tenant, int $user, int $id): array
    {
        self::ownedTask($tenant, $user, $id);
        return self::publicTask(AigcImageService::taskDetail($tenant, $id, $user));
    }

    private static function ownedTask(int $tenant, int $user, int $id): AigcImageTask
    {
        $query = AigcImageTask::where(['tenant_id' => $tenant, 'id' => $id, 'style' => self::STYLE, 'delete_time' => 0]);
        if ($user > 0) $query->where('user_id', $user);
        $task = $query->find();
        if (!$task || !is_array($task['provider_params_json'][self::SNAPSHOT] ?? null)) {
            throw new InvalidArgumentException('海报任务不存在');
        }
        return $task;
    }

    private static function publicTask(array $task): array
    {
        $data = array_intersect_key($task, array_flip([
            'id', 'user_id', 'user_nickname', 'status', 'create_time', 'reference_images', 'reference_image_urls',
            'user_charge_points', 'model_name', 'generation_task',
        ]));
        $data['inputs'] = (array)($task['provider_params_json'][self::SNAPSHOT] ?? []);
        $data['results'] = array_map(
            static fn(array $row): array => array_intersect_key($row, array_flip(['id', 'image_url', 'width', 'height'])),
            $task['results'] ?? []
        );
        return $data;
    }

    public static function deleteTask(int $tenant, int $user, int $id): void
    {
        $task = self::ownedTask($tenant, $user, $id);
        if (!in_array($task['status'], ['success', 'failed', 'canceled'], true)) {
            throw new InvalidArgumentException('任务处理中，请稍后再删除');
        }
        AigcImageService::deleteTask($tenant, $id, $user);
    }
}
