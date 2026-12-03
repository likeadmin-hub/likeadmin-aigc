<?php
declare(strict_types=1);

namespace app\common\service\app;

use app\common\model\app\aigc_image\AigcImageTask;
use app\common\service\app\aigc_image\AigcImageService;
use InvalidArgumentException;

trait MarketImageToolTasks
{
    private static function templateOutputOptions(array $models): array
    {
        $options = [];
        foreach ($models as $model) {
            foreach ($model['specs'] as $spec) {
                $options[$spec['ratio']][$spec['quality']] = $spec['quality'];
            }
        }
        return array_map('array_values', $options);
    }

    private static function models(int $tenant): array
    {
        $rows = [];
        foreach (AigcImageService::marketModelOptions($tenant) as $model) {
            if (empty($model['available']) || empty($model['supports_reference_images']) || (int)$model['max_reference_images'] < self::MIN_REFERENCES) {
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
        $request = self::prepareDelivery($tenant, $request, $snapshot);
        $result = AigcImageService::generateMarketModelWithBillingOverride(
            $tenant, $user, $request + ['batch_key' => $key], [], self::APP, null, [self::SNAPSHOT => $snapshot]
        );
        return self::submission($result);
    }

    private static function prepareDelivery(int $tenant, array $request, array $snapshot): array
    {
        return $request;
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

    private static function text(array $params, string $key, int $limit): string
    {
        $value = $params[$key] ?? '';
        if (!is_string($value) || mb_strlen($value) > $limit) {
            throw new InvalidArgumentException('输入内容格式或长度不正确');
        }
        return trim($value);
    }

    public static function tasks(int $tenant, int $user, array $params, bool $includeUpstreamTaskId = false): array
    {
        $search = array_intersect_key($params, array_flip(['page_no', 'page_size', 'status', 'user_keyword']));
        $data = AigcImageService::taskLists($tenant, $user, $search + ['style' => self::STYLE, 'page_no' => 1, 'page_size' => 20]);
        $data['lists'] = self::publicTasks($tenant, $data['lists'], $includeUpstreamTaskId);
        return $data;
    }

    public static function detail(int $tenant, int $user, int $id, bool $includeUpstreamTaskId = false): array
    {
        self::ownedTask($tenant, $user, $id);
        return self::publicTasks($tenant, [AigcImageService::taskDetail($tenant, $id, $user)], $includeUpstreamTaskId)[0];
    }

    private static function ownedTask(int $tenant, int $user, int $id): AigcImageTask
    {
        $query = AigcImageTask::where(['tenant_id' => $tenant, 'id' => $id, 'style' => self::STYLE, 'delete_time' => 0]);
        if ($user > 0) $query->where('user_id', $user);
        $task = $query->find();
        if (!$task || !is_array($task['provider_params_json'][self::SNAPSHOT] ?? null)) {
            throw new InvalidArgumentException(self::TASK_NOT_FOUND);
        }
        return $task;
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
