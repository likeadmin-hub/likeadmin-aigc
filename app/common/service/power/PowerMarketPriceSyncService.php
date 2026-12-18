<?php
declare(strict_types=1);

namespace app\common\service\power;

use app\common\model\Config;
use app\common\service\update\UpdateSourceClient;
use think\facade\Db;
use think\facade\Log;

/**
 * 算力市场上游价格定时自动同步服务。
 *
 * 状态直接持久化在平台级 la_config（不走依赖 request()->source 的 ConfigService），
 * 以便 CLI 守护进程在进程重启或代码发布后仍严格按 24 小时周期执行，并在上游临时失败时按 1 小时退避重试。
 */
final class PowerMarketPriceSyncService
{
    public const DEFAULT_INTERVAL_SECONDS = 86400;
    public const RETRY_BACKOFF_SECONDS = 3600;
    public const MIN_INTERVAL_SECONDS = 60;

    private const CONFIG_TYPE = 'power_market';
    private const CONFIG_NAME = 'auto_price_sync';
    private const AUDIT_SAMPLE_LIMIT = 20;

    /** @var null|callable():array */
    private $sourceReader;

    /** @var null|callable():array */
    private $syncer;

    /** @var null|callable():int */
    private $clock;

    /**
     * @param null|callable():array $sourceReader
     * @param null|callable():array $syncer
     * @param null|callable():int $clock
     */
    public function __construct(?callable $sourceReader = null, ?callable $syncer = null, ?callable $clock = null)
    {
        $this->sourceReader = $sourceReader;
        $this->syncer = $syncer;
        $this->clock = $clock;
    }

    public function run(bool $force = false, int $intervalSeconds = self::DEFAULT_INTERVAL_SECONDS): array
    {
        $intervalSeconds = max(self::MIN_INTERVAL_SECONDS, $intervalSeconds);
        $now = $this->now();
        $state = self::readState();

        $lastSuccessAt = (int)($state['last_success_at'] ?? 0);
        $nextSyncAt = (int)($state['next_sync_at'] ?? 0);
        $lastStatus = (string)($state['last_status'] ?? '');

        if (!$force) {
            if ($lastStatus === 'synced' && $lastSuccessAt > 0) {
                $dueAt = $nextSyncAt > 0
                    ? min($nextSyncAt, $lastSuccessAt + $intervalSeconds)
                    : ($lastSuccessAt + $intervalSeconds);
            } else {
                $dueAt = $nextSyncAt;
            }

            if ($dueAt > $now) {
                return [
                    'status' => 'not_due',
                    'synced' => false,
                    'last_success_at' => $lastSuccessAt,
                    'next_sync_at' => $dueAt,
                    'remaining_seconds' => $dueAt - $now,
                ];
            }
        }

        $source = $this->readSource();
        if (!self::isSourceConfigured($source)) {
            $nextState = array_merge($state, [
                'last_attempt_at' => $now,
                'last_status' => 'unconfigured',
                'last_error' => '',
                'next_sync_at' => 0,
            ]);
            self::writeState($nextState);
            return [
                'status' => 'unconfigured',
                'synced' => false,
                'message' => '未配置上游接口渠道，已跳过自动同步',
                'last_success_at' => $lastSuccessAt,
                'next_sync_at' => 0,
            ];
        }

        try {
            $summary = $this->executeSync();
            $audit = self::auditBelowCostManualPrices();
            $partial = !empty($summary['partial_success']);
            $products = (int)($summary['products'] ?? 0);

            if ($audit['invalid_platform_skus'] > 0 || $audit['invalid_tenant_skus'] > 0) {
                Log::warning('算力市场上游价格自动同步发现手动售价低于最新进货价（已自动拦截低价调用，请及时调整售价）', $audit);
            }

            if (!$partial) {
                $status = 'synced';
                $newLastSuccessAt = $now;
                $newNextSyncAt = $now + $intervalSeconds;
                $lastError = '';
                Log::info('算力市场上游价格每日自动同步完成', [
                    'products' => $products,
                    'skus' => (int)($summary['skus'] ?? 0),
                    'unavailable' => (int)($summary['unavailable'] ?? 0),
                    'retired' => (int)($summary['retired'] ?? 0),
                    'invalid_platform_skus' => $audit['invalid_platform_skus'],
                    'invalid_tenant_skus' => $audit['invalid_tenant_skus'],
                    'next_sync_at' => date('Y-m-d H:i:s', $newNextSyncAt),
                ]);
            } else {
                $status = $products > 0 ? 'partial_success' : 'failed';
                $newLastSuccessAt = $lastSuccessAt;
                $newNextSyncAt = $now + min($intervalSeconds, self::RETRY_BACKOFF_SECONDS);
                $lastError = self::summarizePartialError($summary);
                Log::warning('算力市场上游价格自动同步部分未完成，将在稍后重试', [
                    'status' => $status,
                    'products' => $products,
                    'skus' => (int)($summary['skus'] ?? 0),
                    'type_errors' => $summary['type_errors'] ?? [],
                    'failed_pricing_batches' => $summary['failed_pricing_batches'] ?? [],
                    'next_sync_at' => date('Y-m-d H:i:s', $newNextSyncAt),
                ]);
            }

            $compactSummary = [
                'products' => $products,
                'skus' => (int)($summary['skus'] ?? 0),
                'unavailable' => (int)($summary['unavailable'] ?? 0),
                'retired' => (int)($summary['retired'] ?? 0),
                'partial_success' => $partial,
                'synced_at' => (string)($summary['synced_at'] ?? date('Y-m-d H:i:s', $now)),
                'invalid_platform_skus' => $audit['invalid_platform_skus'],
                'invalid_tenant_skus' => $audit['invalid_tenant_skus'],
            ];

            self::writeState([
                'last_attempt_at' => $now,
                'last_success_at' => $newLastSuccessAt,
                'next_sync_at' => $newNextSyncAt,
                'last_status' => $status,
                'last_error' => $lastError,
                'last_summary' => $compactSummary,
            ]);

            return [
                'status' => $status,
                'synced' => $status !== 'failed',
                'last_attempt_at' => $now,
                'last_success_at' => $newLastSuccessAt,
                'next_sync_at' => $newNextSyncAt,
                'summary' => $compactSummary,
                'price_audit' => $audit,
            ];
        } catch (\Throwable $e) {
            $newNextSyncAt = $now + min($intervalSeconds, self::RETRY_BACKOFF_SECONDS);
            self::writeState(array_merge($state, [
                'last_attempt_at' => $now,
                'last_success_at' => $lastSuccessAt,
                'next_sync_at' => $newNextSyncAt,
                'last_status' => 'failed',
                'last_error' => $e->getMessage(),
            ]));
            Log::warning('算力市场上游价格自动同步异常: ' . $e->getMessage());

            return [
                'status' => 'failed',
                'synced' => false,
                'error' => $e->getMessage(),
                'last_attempt_at' => $now,
                'last_success_at' => $lastSuccessAt,
                'next_sync_at' => $newNextSyncAt,
            ];
        }
    }

    /**
     * 平台后台手动全量同步成功后同步刷新自动同步水位，避免短时间内重复触发全量同步。
     */
    public static function recordFullSync(
        array $summary,
        ?int $now = null,
        int $intervalSeconds = self::DEFAULT_INTERVAL_SECONDS
    ): void {
        if (!empty($summary['partial_success'])) {
            return;
        }
        $now ??= time();
        $intervalSeconds = max(self::MIN_INTERVAL_SECONDS, $intervalSeconds);
        try {
            $state = self::readState();
            $compactSummary = [
                'products' => (int)($summary['products'] ?? 0),
                'skus' => (int)($summary['skus'] ?? 0),
                'unavailable' => (int)($summary['unavailable'] ?? 0),
                'retired' => (int)($summary['retired'] ?? 0),
                'partial_success' => false,
                'synced_at' => (string)($summary['synced_at'] ?? date('Y-m-d H:i:s', $now)),
            ];
            self::writeState(array_merge($state, [
                'last_attempt_at' => $now,
                'last_success_at' => $now,
                'next_sync_at' => $now + $intervalSeconds,
                'last_status' => 'synced',
                'last_error' => '',
                'last_summary' => $compactSummary,
            ]));
        } catch (\Throwable) {
            // 兜底静默：不能影响无 la_config 表的纯单元测试或主同步返回。
        }
    }

    /**
     * 审计在库有效规格中，因上游涨价导致手动固定售价低于进货价的记录。
     */
    public static function auditBelowCostManualPrices(): array
    {
        $skus = Db::name('power_market_sku')->alias('s')
            ->join('power_market_product p', 'p.id = s.product_id')
            ->where('s.status', 1)
            ->where('p.status', 1)
            ->field('s.id,s.product_id,s.sku_key,s.title,s.upstream_price,s.usage_unit,s.usage_unit_size,s.sale_status,s.source_payload,p.name AS product_name,p.resource_type,p.upstream_model_code,p.upstream_app_code,p.upstream_api_code')
            ->order('s.id', 'asc')
            ->select()
            ->toArray();

        $platformRules = Db::name('power_market_price_rule')
            ->where('owner_id', 0)
            ->order('id', 'asc')
            ->select()
            ->toArray();

        $invalidPlatformCount = 0;
        $platformSamples = [];
        foreach ($skus as $sku) {
            $platformQuote = MarketPriceRuleService::platform($sku, $platformRules);
            $imagePrices = MarketImageItemBilling::prices($sku, 0, $platformRules);
            $tokenRates = MarketFileQaTokenPricing::display($sku, 0, $platformRules);

            $valid = !empty($platformQuote['valid'])
                && ($imagePrices === null || !empty($imagePrices['valid']))
                && ($tokenRates === null || !empty($tokenRates['valid']));

            if (!$valid) {
                $invalidPlatformCount++;
                if (count($platformSamples) < self::AUDIT_SAMPLE_LIMIT) {
                    $platformSamples[] = [
                        'sku_id' => (int)$sku['id'],
                        'product_id' => (int)$sku['product_id'],
                        'product_name' => (string)($sku['product_name'] ?? ''),
                        'title' => (string)($sku['title'] ?? ''),
                        'upstream_price' => (string)($platformQuote['base'] ?? $sku['upstream_price'] ?? '0'),
                        'configured_price' => (string)($platformQuote['price'] ?? '0'),
                    ];
                }
            }
        }

        $manualTenantIds = array_values(array_unique(array_map(
            'intval',
            Db::name('power_market_price_rule')
                ->where('owner_id', '>', 0)
                ->where('mode', 'manual')
                ->column('owner_id')
        )));

        $invalidTenantSkus = 0;
        $affectedTenantIds = [];
        if ($manualTenantIds !== []) {
            $saleSkus = array_values(array_filter($skus, static fn(array $sku): bool => (int)($sku['sale_status'] ?? 0) === 1));
            foreach ($manualTenantIds as $tenantId) {
                $tenantRules = Db::name('power_market_price_rule')
                    ->where('owner_id', $tenantId)
                    ->order('id', 'asc')
                    ->select()
                    ->toArray();
                $markup = TenantSupplyMarkup::settings($tenantId);
                $tenantHasInvalid = false;

                foreach ($saleSkus as $sku) {
                    $quote = MarketPriceRuleService::tenant($tenantId, $sku, null, $tenantRules, $platformRules, $markup);
                    $imagePrices = MarketImageItemBilling::prices($sku, $tenantId, $platformRules, $tenantRules, $markup);
                    $tokenRates = MarketFileQaTokenPricing::display($sku, $tenantId, $platformRules, $tenantRules, $markup);

                    $valid = !empty($quote['valid'])
                        && ($imagePrices === null || !empty($imagePrices['valid']))
                        && ($tokenRates === null || !empty($tokenRates['valid']));

                    if (!$valid) {
                        $invalidTenantSkus++;
                        $tenantHasInvalid = true;
                    }
                }
                if ($tenantHasInvalid) {
                    $affectedTenantIds[] = $tenantId;
                }
            }
        }

        return [
            'checked_skus' => count($skus),
            'invalid_platform_skus' => $invalidPlatformCount,
            'platform_samples' => $platformSamples,
            'invalid_tenant_skus' => $invalidTenantSkus,
            'affected_tenants' => count($affectedTenantIds),
        ];
    }

    public static function readState(): array
    {
        $raw = Config::where([
            'type' => self::CONFIG_TYPE,
            'name' => self::CONFIG_NAME,
        ])->value('value');

        if (!is_string($raw) || trim($raw) === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded) ? $decoded : [];
    }

    public static function writeState(array $state): void
    {
        $encoded = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $query = [
            'type' => self::CONFIG_TYPE,
            'name' => self::CONFIG_NAME,
        ];
        $row = Config::where($query)->findOrEmpty();
        if ($row->isEmpty()) {
            Config::create($query + ['value' => $encoded]);
            return;
        }
        $row->value = $encoded;
        $row->save();
    }

    private function now(): int
    {
        return $this->clock !== null ? (int)($this->clock)() : time();
    }

    private function readSource(): array
    {
        return $this->sourceReader !== null ? (array)($this->sourceReader)() : UpdateSourceClient::getSource();
    }

    private function executeSync(): array
    {
        return $this->syncer !== null
            ? (array)($this->syncer)()
            : PowerMarketService::syncFromUpstream(false, null, false, false);
    }

    private static function isSourceConfigured(array $source): bool
    {
        $baseUrl = trim((string)($source['active_base_url'] ?? $source['base_url'] ?? ''));
        $scheme = strtolower((string)parse_url($baseUrl, PHP_URL_SCHEME));
        $host = (string)parse_url($baseUrl, PHP_URL_HOST);
        $apiKey = trim((string)($source['active_api_key'] ?? $source['api_key'] ?? $source['license_key'] ?? ''));

        return in_array($scheme, ['http', 'https'], true) && $host !== '' && $apiKey !== '';
    }

    private static function summarizePartialError(array $summary): string
    {
        $parts = [];
        $typeErrors = is_array($summary['type_errors'] ?? null) ? $summary['type_errors'] : [];
        foreach ($typeErrors as $scope => $message) {
            $parts[] = $scope . ':' . (string)$message;
        }
        $failedBatches = is_array($summary['failed_pricing_batches'] ?? null) ? $summary['failed_pricing_batches'] : [];
        foreach ($failedBatches as $scope => $batches) {
            $parts[] = $scope . ':batches(' . implode(',', array_map('strval', (array)$batches)) . ')';
        }
        return $parts !== [] ? implode('; ', $parts) : '部分上游分类或批次价格同步未完成';
    }
}
