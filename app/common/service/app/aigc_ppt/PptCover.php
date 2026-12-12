<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use app\common\model\ai\AiConsumptionLog;
use app\common\service\open_platform\OpenSafeHttp;
use app\common\service\power\MarketImageModelRuntimeService as MarketImage;
use app\common\service\storage\ManagedStorageReader;
use InvalidArgumentException;
use RuntimeException;

final class PptCover
{
    public static function models(int $tenant): array
    {
        $models = [];
        foreach (MarketImage::options($tenant) as $row) {
            if (empty($row['skus'])) continue;
            $models[] = ['id' => (string)$row['id'], 'label' => (string)$row['name'], 'product_id' => (int)$row['market_product_id'],
                'supports_reference'=>!empty($row['supports_reference_images']),
                'ratio_options'=>(array)($row['ratio_options'] ?? []),
                'price_label'=>array_values(array_unique(array_map(static fn(array $sku): string =>
                    ($sku['settlement_mode'] ?? '') === 'actual_usage' ? 'metered' : (string)$sku['tenant_unit_price'].' / '.($sku['usage_unit_size'] ?? 1).' '.($sku['usage_unit'] ?? ''), $row['skus'])))];
        }
        return $models;
    }

    public static function selection(int $tenant, string $value): array
    {
        foreach (self::models($tenant) as $row) {
            if ($row['id'] === $value) return ['market_product_id' => $row['product_id'], 'supports_reference'=>$row['supports_reference']];
        }
        throw new InvalidArgumentException('市场中的默认配图商品不可用');
    }

    public static function resolve(array $project, callable $checkpoint, string $action = 'ppt_cover', ?callable $reserveSlot = null): ?array
    {
        if (!$project['image_model']) return [];
        $current = json_decode($project['cover'], true);
        if (!empty($current['uri'])) return $current;
        $tenant = (int)$project['tenant_id'];
        $user = (int)$project['user_id'];
        $id = (int)$project['id'];
        $imageTask = (int)$project['image_id'];
        $key = ($action === 'ppt_cover' ? 'ppt-cover-' : 'ppt-page-image-') . $id . '-' . (int)$project['attempt'];
        if (($project['image_slot'] ?? '') !== '') $key .= '-'.$project['image_slot'];
        $request = ['prompt' => $project['image_brief'] ?? PptPrompts::image($project['title']), 'quantity' => 1, 'idempotency_key' => $key];
        $ratio = (string)($project['image_ratio'] ?? '');
        if ($ratio !== '') $request['ratio'] = $ratio;
        if (!empty($project['reference_images'])) $request['reference_images'] = $project['reference_images'];
        if (!$imageTask) {
            $reserve = static function () use ($tenant,$user,$action,$key,$project,$request,$id,$checkpoint,$ratio): int {
                $selection = self::selection($tenant, $project['image_model']);
                unset($selection['supports_reference']);
                if ($ratio !== '') $selection['ratio'] = $ratio;
                $reserved = MarketImage::reserve($tenant, $user, $action, $key, $selection, $request, 1, PptStudio::CODE, PptStudio::TABLE);
                MarketImage::linkBusinessTask((int)$reserved['app_task_id'], $id);
                $imageTask = (int)$reserved['consumption_id'];
                $checkpoint(['phase' => 'cover_wait', 'image_id' => $imageTask]);
                return $imageTask;
            };
            $imageTask = $reserveSlot ? $reserveSlot($reserve) : $reserve();
            if (!$imageTask) return null;
        }
        $state = AiConsumptionLog::where(['id' => $imageTask, 'tenant_id' => $tenant, 'user_id' => $user])->value('run_status');
        if ($state === 'reserved') MarketImage::submit($imageTask, $request);
        $result = MarketImage::refresh($imageTask);
        if (in_array($result['status'] ?? '', ['failed', 'canceled', 'cancelled'], true)) {
            $checkpoint(['image_id' => 0]);
            throw new InvalidArgumentException('封面配图生成失败，请稍后重试');
        }
        if (($result['status'] ?? '') !== 'success') return null;
        $image = $result['images'][0] ?? [];
        if (empty($image['image_uri'])) {
            $checkpoint(['image_id' => 0]);
            throw new InvalidArgumentException('封面配图没有可用结果');
        }
        return [
            'uri' => (string)$image['image_uri'], 'storage_scope' => (string)($image['storage_scope'] ?? ''),
            'storage_engine' => (string)($image['storage_engine'] ?? ''), 'storage_domain' => (string)($image['storage_domain'] ?? ''),
        ];
    }

    public static function temporary(array $receipt, int $tenant): ?string
    {
        if (!$receipt) return null;
        $limit = 12 * 1024 * 1024;
        $uri = $receipt['uri'];
        if (preg_match('~^https?://~i', $uri)) {
            $data = OpenSafeHttp::get($uri, $limit, 20)['body'];
        } elseif ($receipt['storage_engine'] === 'local') {
            $root = realpath(public_path() . 'uploads');
            $path = realpath(public_path() . ltrim($uri, '/'));
            if (!$path || !$root || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || filesize($path) > $limit) throw new RuntimeException('封面素材无法读取');
            $data = file_get_contents($path);
        } else {
            $data = ManagedStorageReader::readCloud($receipt, $tenant, $limit, 20);
        }
        $dimensions = is_string($data) ? @getimagesizefromstring($data) : false;
        if (!$dimensions || $dimensions[0] * $dimensions[1] > 20000000) throw new RuntimeException('封面素材尺寸或格式不受支持');
        $image = @imagecreatefromstring($data);
        if (!$image) throw new RuntimeException('封面素材无法读取');
        $path = tempnam(sys_get_temp_dir(), 'aigc-ppt-cover-');
        imagesavealpha($image, true);
        if (!$path || !imagepng($image, $path) || !rename($path, $path . '.png')) {
            if ($path && is_file($path)) unlink($path);
            throw new RuntimeException('封面素材暂存失败');
        }
        return $path . '.png';
    }
}
