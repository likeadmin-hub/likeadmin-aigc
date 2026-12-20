<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_motion;

use app\common\model\Config as PlatformConfigModel;
use app\common\model\TenantConfig as TenantConfigModel;
use app\common\service\PointUnitService;
use think\facade\Config;
use think\facade\Db;

/**
 * Platform & tenant operational configuration, custom duration tiers,
 * per-second point billing, and render worker health check for aigc_motion.
 */
final class MotionConfigService
{
    public const CONFIG_TYPE = 'aigc_motion';
    public const CONFIG_NAME = 'settings';

    public const DEFAULT_DURATION_OPTIONS = [15, 30, 60, 180, 300];
    public const DEFAULT_POINTS_PER_SEC = [
        '1080p' => 2.0,
        '2k' => 4.0,
        '4k' => 6.0,
    ];
    public const DEFAULT_TTS_POINTS_PER_100_CHARS = 1.0;
    public const DEFAULT_MAX_IMAGES_PER_RUN = 3;

    /**
     * @return array<string, mixed>
     */
    public static function getPlatformConfig(): array
    {
        $row = PlatformConfigModel::where([
            'type' => self::CONFIG_TYPE,
            'name' => self::CONFIG_NAME,
        ])->find();
        $saved = is_string($row['value'] ?? null) ? json_decode((string)$row['value'], true) : [];
        if (!is_array($saved)) {
            $saved = [];
        }

        $maxSec = max(10, min(300, (int)($saved['max_duration_sec'] ?? 300)));
        $resolutions = self::normalizeResolutions($saved['enabled_resolutions'] ?? MotionSpec::RESOLUTIONS);
        $durations = self::normalizeDurationOptions($saved['default_duration_options'] ?? self::DEFAULT_DURATION_OPTIONS, $maxSec);
        $pricing = self::normalizePointsPerSec($saved['default_points_per_sec'] ?? self::DEFAULT_POINTS_PER_SEC);

        return [
            'max_duration_sec' => $maxSec,
            'enabled_resolutions' => $resolutions,
            'default_duration_options' => $durations,
            'default_points_per_sec' => $pricing,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function savePlatformConfig(array $input): array
    {
        $current = self::getPlatformConfig();
        $maxSec = max(10, min(300, (int)($input['max_duration_sec'] ?? $current['max_duration_sec'])));
        $resolutions = self::normalizeResolutions($input['enabled_resolutions'] ?? $current['enabled_resolutions']);
        $durations = self::normalizeDurationOptions($input['default_duration_options'] ?? $current['default_duration_options'], $maxSec);
        $pricing = self::normalizePointsPerSec($input['default_points_per_sec'] ?? $current['default_points_per_sec']);

        $payload = [
            'max_duration_sec' => $maxSec,
            'enabled_resolutions' => $resolutions,
            'default_duration_options' => $durations,
            'default_points_per_sec' => $pricing,
        ];
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $existing = PlatformConfigModel::where([
            'type' => self::CONFIG_TYPE,
            'name' => self::CONFIG_NAME,
        ])->find();
        if ($existing) {
            $existing->value = $encoded;
            $existing->save();
        } else {
            PlatformConfigModel::create([
                'type' => self::CONFIG_TYPE,
                'name' => self::CONFIG_NAME,
                'value' => $encoded,
            ]);
        }
        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    public static function getTenantConfig(int $tenantId): array
    {
        $platform = self::getPlatformConfig();
        $saved = [];
        if ($tenantId > 0) {
            $row = TenantConfigModel::where([
                'tenant_id' => $tenantId,
                'type' => self::CONFIG_TYPE,
                'name' => self::CONFIG_NAME,
            ])->find();
            if ($row && is_string($row['value'] ?? null)) {
                $decoded = json_decode((string)$row['value'], true);
                if (is_array($decoded)) {
                    $saved = $decoded;
                }
            }
        }

        $maxSec = (int)$platform['max_duration_sec'];
        $platformRes = $platform['enabled_resolutions'];
        $tenantRes = self::normalizeResolutions($saved['enabled_resolutions'] ?? $platformRes);
        $enabledRes = array_values(array_intersect($tenantRes, $platformRes));
        if (empty($enabledRes)) {
            $enabledRes = $platformRes;
        }

        $durations = self::normalizeDurationOptions(
            $saved['duration_options'] ?? $platform['default_duration_options'],
            $maxSec
        );
        $defaultDur = (int)($saved['default_duration_sec'] ?? ($durations[0] ?? 30));
        if (!in_array($defaultDur, $durations, true)) {
            $defaultDur = $durations[0] ?? min(30, $maxSec);
        }

        $defaultRes = strtolower(trim((string)($saved['default_resolution'] ?? $enabledRes[0])));
        if (!in_array($defaultRes, $enabledRes, true)) {
            $defaultRes = $enabledRes[0];
        }

        $defaultRatio = trim((string)($saved['default_aspect_ratio'] ?? '16:9'));
        if (!in_array($defaultRatio, MotionSpec::ASPECT_RATIOS, true)) {
            $defaultRatio = '16:9';
        }

        $billingEnabled = array_key_exists('billing_enabled', $saved) ? (bool)$saved['billing_enabled'] : true;
        $pointsPerSec = self::normalizePointsPerSec($saved['points_per_sec'] ?? $platform['default_points_per_sec']);
        $ttsPointsPer100 = round(max(0.0, min(1000.0, (float)($saved['tts_points_per_100_chars'] ?? self::DEFAULT_TTS_POINTS_PER_100_CHARS))), 2);
        $maxImagesPerRun = max(0, min(6, (int)($saved['max_images_per_run'] ?? self::DEFAULT_MAX_IMAGES_PER_RUN)));

        $unitLabel = '积分';
        try {
            if ($tenantId > 0 && method_exists(PointUnitService::class, 'label')) {
                $lbl = trim((string)PointUnitService::label($tenantId));
                if ($lbl !== '') {
                    $unitLabel = $lbl;
                }
            }
        } catch (\Throwable) {
            // Keep default label
        }

        return [
            'billing_enabled' => $billingEnabled,
            'points_per_sec' => $pointsPerSec,
            'tts_points_per_100_chars' => $ttsPointsPer100,
            'max_images_per_run' => $maxImagesPerRun,
            'duration_options' => $durations,
            'default_duration_sec' => $defaultDur,
            'enabled_resolutions' => $enabledRes,
            'default_resolution' => $defaultRes,
            'default_aspect_ratio' => $defaultRatio,
            'max_duration_sec' => $maxSec,
            'platform_enabled_resolutions' => $platformRes,
            'unit_label' => $unitLabel,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public static function saveTenantConfig(int $tenantId, array $input): array
    {
        if ($tenantId <= 0) {
            throw new \InvalidArgumentException('无效的租户 ID。');
        }
        $platform = self::getPlatformConfig();
        $current = self::getTenantConfig($tenantId);
        $maxSec = (int)$platform['max_duration_sec'];
        $platformRes = $platform['enabled_resolutions'];

        $billingEnabled = array_key_exists('billing_enabled', $input)
            ? (bool)$input['billing_enabled']
            : (bool)$current['billing_enabled'];
        $pointsPerSec = self::normalizePointsPerSec($input['points_per_sec'] ?? $current['points_per_sec']);
        $durations = self::normalizeDurationOptions($input['duration_options'] ?? $current['duration_options'], $maxSec);
        $defaultDur = (int)($input['default_duration_sec'] ?? $current['default_duration_sec']);
        if (!in_array($defaultDur, $durations, true)) {
            $defaultDur = $durations[0];
        }

        $tenantRes = self::normalizeResolutions($input['enabled_resolutions'] ?? $current['enabled_resolutions']);
        $enabledRes = array_values(array_intersect($tenantRes, $platformRes));
        if (empty($enabledRes)) {
            $enabledRes = [$platformRes[0]];
        }
        $defaultRes = strtolower(trim((string)($input['default_resolution'] ?? $current['default_resolution'])));
        if (!in_array($defaultRes, $enabledRes, true)) {
            $defaultRes = $enabledRes[0];
        }

        $defaultRatio = trim((string)($input['default_aspect_ratio'] ?? $current['default_aspect_ratio']));
        if (!in_array($defaultRatio, MotionSpec::ASPECT_RATIOS, true)) {
            $defaultRatio = '16:9';
        }

        $payload = [
            'billing_enabled' => $billingEnabled,
            'points_per_sec' => $pointsPerSec,
            'tts_points_per_100_chars' => round(max(0.0, min(1000.0, (float)($input['tts_points_per_100_chars'] ?? $current['tts_points_per_100_chars']))), 2),
            'max_images_per_run' => max(0, min(6, (int)($input['max_images_per_run'] ?? $current['max_images_per_run']))),
            'duration_options' => $durations,
            'default_duration_sec' => $defaultDur,
            'enabled_resolutions' => $enabledRes,
            'default_resolution' => $defaultRes,
            'default_aspect_ratio' => $defaultRatio,
        ];
        $encoded = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $existing = TenantConfigModel::where([
            'tenant_id' => $tenantId,
            'type' => self::CONFIG_TYPE,
            'name' => self::CONFIG_NAME,
        ])->find();
        if ($existing) {
            $existing->value = $encoded;
            $existing->save();
        } else {
            TenantConfigModel::create([
                'tenant_id' => $tenantId,
                'type' => self::CONFIG_TYPE,
                'name' => self::CONFIG_NAME,
                'value' => $encoded,
            ]);
        }

        return self::getTenantConfig($tenantId);
    }

    /**
     * Quote export charge in points (per-second billing).
     *
     * @return array{billing_enabled:bool,resolution:string,seconds:int,unit_price:float,total_points:float,unit_label:string}
     */
    public static function quoteExportPoints(int $tenantId, string $resolution, int $durationMs): array
    {
        $cfg = self::getTenantConfig($tenantId);
        $resKey = strtolower(trim($resolution));
        if (!in_array($resKey, MotionSpec::RESOLUTIONS, true)) {
            $resKey = '1080p';
        }
        $seconds = max(1, (int)ceil(max(1000, $durationMs) / 1000));
        $unitPrice = (float)($cfg['points_per_sec'][$resKey] ?? 0);
        $enabled = !empty($cfg['billing_enabled']) && $unitPrice > 0;
        $total = $enabled ? round($seconds * $unitPrice, 2) : 0.0;

        return [
            'billing_enabled' => $enabled,
            'resolution' => $resKey,
            'seconds' => $seconds,
            'unit_price' => $unitPrice,
            'total_points' => $total,
            'unit_label' => (string)$cfg['unit_label'],
        ];
    }

    /**
     * Read real 算力商城 voice_tts/tts SKU pricing (no secondary markup in aigc_motion).
     *
     * @return array{unit_price:float,unit_size:float,rate_label:string,unit_label:string}
     */
    public static function getTtsMarketRate(int $tenantId): array
    {
        $cfg = self::getTenantConfig($tenantId);
        $unitLabel = (string)$cfg['unit_label'];
        $unitPrice = 0.0;
        $unitSize = 1000.0;
        try {
            $productId = (int)(Db::name('power_market_product')
                ->where('upstream_app_code', 'voice_tts')
                ->where('upstream_api_code', 'tts')
                ->where('status', 1)
                ->order('id asc')
                ->value('id') ?: 0);
            if ($productId > 0) {
                $sku = Db::name('power_market_sku')
                    ->where('product_id', $productId)
                    ->where('status', 1)
                    ->order('sort asc, id asc')
                    ->find();
                if ($sku) {
                    $unitSize = max(1.0, (float)($sku['usage_unit_size'] ?? 1000));
                    $unitPrice = max(0.0, (float)($sku['sale_points'] ?? $sku['upstream_price'] ?? 0));
                    // Respect tenant custom retail price in 算力商城 if configured
                    if ($tenantId > 0) {
                        try {
                            $tenantPrice = Db::name('tenant_power_market_sku')
                                ->where('tenant_id', $tenantId)
                                ->where('sku_id', (int)$sku['id'])
                                ->value('sale_points');
                            if ($tenantPrice !== null && (float)$tenantPrice >= 0) {
                                $unitPrice = (float)$tenantPrice;
                            }
                        } catch (\Throwable) {
                            // Table optional across versions
                        }
                    }
                }
            }
        } catch (\Throwable) {
            // Fallback gracefully
        }
        $priceStr = rtrim(rtrim(number_format($unitPrice, 2, '.', ''), '0'), '.');
        $sizeLabel = $unitSize == 1000.0 ? '千字' : ((int)$unitSize . '字');
        $rateLabel = $unitPrice > 0 ? "{$priceStr}{$unitLabel}/{$sizeLabel}" : '按量计费';
        return [
            'unit_price' => $unitPrice,
            'unit_size' => $unitSize,
            'rate_label' => $rateLabel,
            'unit_label' => $unitLabel,
        ];
    }

    /**
     * Quote TTS voiceover cost strictly from 算力商城 real SKU pricing (no secondary fee).
     *
     * @return array{billing_enabled:bool,chars:int,units:float,unit_price:float,total_points:float,unit_label:string,rate_label:string}
     */
    public static function quoteTtsPoints(int $tenantId, int $charCount): array
    {
        $rate = self::getTtsMarketRate($tenantId);
        $chars = max(1, $charCount);
        $units = $chars / max(1.0, $rate['unit_size']);
        $unitPrice = (float)$rate['unit_price'];
        $enabled = $unitPrice > 0;
        $total = $enabled ? max(0.01, round($units * $unitPrice, 2)) : 0.0;

        return [
            'billing_enabled' => $enabled,
            'chars' => $chars,
            'units' => round($units, 4),
            'unit_price' => $unitPrice,
            'total_points' => $total,
            'unit_label' => (string)$rate['unit_label'],
            'rate_label' => (string)$rate['rate_label'],
        ];
    }

    /**
     * Check live Render Worker health & queue backlog stats.
     *
     * @return array<string, mixed>
     */
    public static function checkWorkerHealth(): array
    {
        $defaultUrl = is_file('/.dockerenv') ? 'http://host.docker.internal:4190' : 'http://127.0.0.1:4190';
        $baseUrl = rtrim((string)Config::get('aigc_motion.worker_url', $defaultUrl), '/');
        if ($baseUrl === 'http://127.0.0.1:4190' && is_file('/.dockerenv')) {
            $baseUrl = 'http://host.docker.internal:4190';
        }

        $online = false;
        $engine = '';
        $workerError = '';
        $ch = curl_init($baseUrl . '/health');
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_TIMEOUT => 3,
            ]);
            $raw = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            curl_close($ch);
            if ($raw !== false && $code === 200) {
                $decoded = json_decode((string)$raw, true);
                if (is_array($decoded) && !empty($decoded['ok'])) {
                    $online = true;
                    $engine = (string)($decoded['engine'] ?? 'hyperframes-gsap');
                }
            } else {
                $workerError = $err !== '' ? $err : "HTTP {$code}";
            }
        }

        $renderPending = (int)Db::name('ai_task_job')->where('job_type', MotionRenderQueueService::JOB_TYPE)->where('status', 'pending')->count();
        $renderRunning = (int)Db::name('ai_task_job')->where('job_type', MotionRenderQueueService::JOB_TYPE)->where('status', 'running')->count();
        $renderFailed = (int)Db::name('ai_task_job')->where('job_type', MotionRenderQueueService::JOB_TYPE)->where('status', 'failed')->count();
        $agentRunning = (int)Db::name('ai_task_job')->where('job_type', MotionAgentRunService::JOB_TYPE)->where('status', 'running')->count();

        return [
            'online' => $online,
            'worker_url' => $baseUrl,
            'engine' => $engine,
            'error' => $workerError,
            'render_pending' => $renderPending,
            'render_running' => $renderRunning,
            'render_failed' => $renderFailed,
            'agent_running' => $agentRunning,
        ];
    }

    /**
     * @param mixed $raw
     * @return string[]
     */
    private static function normalizeResolutions($raw): array
    {
        $list = is_array($raw) ? $raw : MotionSpec::RESOLUTIONS;
        $out = [];
        foreach ($list as $r) {
            $k = strtolower(trim((string)$r));
            if (in_array($k, MotionSpec::RESOLUTIONS, true) && !in_array($k, $out, true)) {
                $out[] = $k;
            }
        }
        return !empty($out) ? $out : ['1080p'];
    }

    /**
     * @param mixed $raw
     * @return int[]
     */
    private static function normalizeDurationOptions($raw, int $maxSec): array
    {
        $list = is_array($raw) ? $raw : self::DEFAULT_DURATION_OPTIONS;
        $out = [];
        foreach ($list as $v) {
            $sec = (int)$v;
            if ($sec >= 5 && $sec <= $maxSec) {
                $out[$sec] = $sec;
            }
        }
        if (empty($out)) {
            $fallback = min(30, $maxSec);
            $out[$fallback] = $fallback;
        }
        ksort($out);
        return array_values(array_slice($out, 0, 12));
    }

    /**
     * @param mixed $raw
     * @return array{1080p:float,2k:float,4k:float}
     */
    private static function normalizePointsPerSec($raw): array
    {
        $in = is_array($raw) ? $raw : [];
        $out = [];
        foreach (MotionSpec::RESOLUTIONS as $res) {
            $val = isset($in[$res]) ? (float)$in[$res] : (float)(self::DEFAULT_POINTS_PER_SEC[$res] ?? 2.0);
            $out[$res] = round(max(0.0, min(10000.0, $val)), 2);
        }
        return $out;
    }
}
