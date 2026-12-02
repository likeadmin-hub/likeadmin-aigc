<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use app\common\service\ai\StudioMediaInputService;
use app\common\service\open_platform\{OpenException, OpenSafeHttp};
use app\common\service\storage\ManagedStorageReader;

final class ProjectAssets
{
    private const MAX_BYTES = 10 * 1024 * 1024;
    private const LOAD_BUDGET_SECONDS = 75;

    public static function snapshot(int $tenant, int $user, mixed $images, int $max = DetailSettings::MAX_IMAGES, bool $optional = false): array
    {
        if ($optional && $images === []) {
            return [];
        }
        if (!is_array($images) || !array_is_list($images) || count($images) < 1 || count($images) > $max) {
            $message = $optional ? "品牌 Logo 最多上传 {$max} 张"
                : ($max > 0 ? "请提供 1 至 {$max} 张商品图片" : '当前模型没有剩余商品图片名额，请减少品牌 Logo');
            throw new DetailError('INPUT_INVALID', $message);
        }
        $refs = array_map(static function ($image): array {
            if (!is_array($image) || !is_string($image['uri'] ?? null) || strlen($image['uri']) > 2048) {
                throw new DetailError('INPUT_INVALID', '商品素材引用无效');
            }
            return ['uri' => $image['uri']];
        }, $images);
        try {
            $owned = StudioMediaInputService::validateImages($tenant, $user, $refs, $max);
            $deadline = microtime(true) + self::LOAD_BUDGET_SECONDS;
            return array_map(static function (array $asset) use ($deadline): array {
                $bytes = self::bytes($asset, $deadline);
                $info = @getimagesizefromstring($bytes);
                if (!$info || !in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)
                    || $info[0] * $info[1] > 24_000_000) {
                    throw new DetailError('INPUT_INVALID', '请选择不超过 2400 万像素的 JPEG、PNG 或 WebP 图片');
                }
                $identity = array_intersect_key($asset, array_flip([
                    'uri', 'file_id', 'tenant_id', 'user_id', 'storage_scope', 'storage_engine', 'storage_domain',
                ]));
                return $identity + ['sha256' => hash('sha256', $bytes), 'width' => $info[0], 'height' => $info[1]];
            }, $owned);
        } catch (DetailError $error) {
            throw $error;
        } catch (\RuntimeException $error) {
            throw new DetailError('ASSET_FORBIDDEN', '商品素材不可用，请重新选择本人上传的图片');
        }
    }

    public static function visionInputs(array $assets): array
    {
        $deadline = microtime(true) + self::LOAD_BUDGET_SECONDS;
        return array_map(static function (array $asset) use ($deadline): string {
            $bytes = self::verifiedBytes($asset, $deadline);
            $mime = getimagesizefromstring($bytes)['mime'];
            return 'data:' . $mime . ';base64,' . base64_encode($bytes);
        }, $assets);
    }

    public static function verifiedBytes(array $asset, ?float $deadline = null): string
    {
        $bytes = self::bytes($asset, $deadline ?? (microtime(true) + self::LOAD_BUDGET_SECONDS));
        if (!hash_equals($asset['sha256'], hash('sha256', $bytes))) {
            throw new DetailError('ASSET_FORBIDDEN', '确认后的商品素材发生变化');
        }
        return $bytes;
    }

    public static function filename(int $slot): string
    {
        return 'product-' . ($slot + 1) . '.img';
    }

    public static function orderedSlots(array $assets): array
    {
        // Local layout fallback is independent of upload order. Persisted slots still identify original files.
        $identities = array_map(static fn(array $asset): string => $asset['sha256'] ?? $asset['uri'] ?? '', $assets);
        asort($identities, SORT_STRING);
        return array_keys($identities);
    }

    public static function stage(array $assets, string $directory, string $kind = 'product'): void
    {
        $deadline = microtime(true) + self::LOAD_BUDGET_SECONDS;
        foreach ($assets as $slot => $asset) {
            $bytes = self::verifiedBytes($asset, $deadline);
            if (file_put_contents($directory . '/' . ($kind === 'logo' ? 'logo-' . ($slot + 1) . '.img' : self::filename($slot)), $bytes) !== strlen($bytes)) {
                throw new DetailError('ASSET_TRANSFER_FAILED', '无法准备商品素材');
            }
        }
    }

    private static function bytes(array $owned, float $deadline): string
    {
        // Revalidate the stored owner, file ID, and storage metadata before reading.
        [$input] = StudioMediaInputService::visionInputs([$owned]);
        if (str_starts_with($input, 'data:image/')) {
            $comma = strpos($input, ',');
            $bytes = $comma === false ? false : base64_decode(substr($input, $comma + 1), true);
        } else {
            $bytes = self::downloadCloud($input, $owned, $deadline);
        }
        if (!is_string($bytes) || $bytes === '' || strlen($bytes) > self::MAX_BYTES) {
            throw new DetailError('ASSET_TRANSFER_FAILED', '商品素材读取失败或超过 10 MB');
        }
        return $bytes;
    }

    private static function downloadCloud(string $url, array $owned, float $deadline): string
    {
        $remaining = (int)($deadline - microtime(true));
        if (($owned['storage_engine'] ?? '') === 'qcloud' && $remaining >= 1) {
            try {
                // The COS hostname can resolve to a link-local endpoint on Tencent Cloud.
                return ManagedStorageReader::read($owned, (int)$owned['tenant_id'], self::MAX_BYTES, min(12, $remaining));
            } catch (\Exception) {
                // Older receipts and read-restricted bucket credentials may still have a valid public URL.
            }
        }
        return self::download($url, $deadline);
    }

    private static function download(string $url, float $deadline): string
    {
        $backoff = [0, 200000, 500000];
        foreach ($backoff as $pause) {
            $remaining = $deadline - microtime(true) - $pause / 1000000;
            if ($remaining < 1) {
                break;
            }
            if ($pause) {
                usleep($pause);
            }
            try {
                return OpenSafeHttp::get($url, self::MAX_BYTES, min(12, (int)$remaining))['body'];
            } catch (OpenException $error) {
                $transient = $error->errorType === 'asset_fetch_failed'
                    && ($error->getMessage() === '素材连接失败'
                        || preg_match('/HTTP (429|500|502|503|504)$/D', $error->getMessage()));
                if (!$transient) {
                    throw new DetailError('ASSET_TRANSFER_FAILED', '商品图无法读取，请确认素材仍可用');
                }
            }
        }
        throw new DetailError('ASSET_TRANSFER_FAILED', '商品图暂时连接失败，请稍后重新创作');
    }
}
