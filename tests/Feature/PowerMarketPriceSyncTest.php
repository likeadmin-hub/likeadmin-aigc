<?php
declare(strict_types=1);

namespace Tests\Feature;

use app\common\service\power\MarketPriceRuleService;
use app\common\service\power\PowerMarketPriceSyncService;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use think\facade\Db;

final class PowerMarketPriceSyncTest extends TestCase
{
    private static bool $booted = false;

    protected function setUp(): void
    {
        parent::setUp();
        if (!self::$booted) {
            (new \think\App())->initialize();
            self::$booted = true;
        }
        $host = (string)Db::connect()->getConfig('hostname');
        $database = (string)Db::connect()->getConfig('database');
        self::assertContains($host, ['localhost', '127.0.0.1'], 'Refusing to run DB test against non-local host: ' . $host);
        self::assertContains($database, ['x_cn', 'z_cn'], 'Refusing to run DB test against unexpected DB: ' . $database);

        Db::startTrans();
        Db::name('config')->where([
            'type' => 'power_market',
            'name' => 'auto_price_sync',
        ])->delete();
    }

    protected function tearDown(): void
    {
        Db::rollback();
        parent::tearDown();
    }

    public function testDailyIntervalGatingAndForceSync(): void
    {
        $now = 1790000000;
        $syncCalls = 0;

        $service = new PowerMarketPriceSyncService(
            static fn(): array => [
                'active_base_url' => 'https://upstream.example.test',
                'active_api_key' => 'test-key',
            ],
            static function () use (&$syncCalls, &$now): array {
                $syncCalls++;
                return [
                    'products' => 12,
                    'skus' => 34,
                    'unavailable' => 1,
                    'retired' => 0,
                    'partial_success' => false,
                    'synced_at' => date('Y-m-d H:i:s', $now),
                ];
            },
            static function () use (&$now): int {
                return $now;
            }
        );

        // 1. 首次触发立即同步并写入 24 小时后的下次同步时间
        $first = $service->run(false, PowerMarketPriceSyncService::DEFAULT_INTERVAL_SECONDS);
        self::assertSame('synced', $first['status']);
        self::assertTrue($first['synced']);
        self::assertSame(1, $syncCalls);
        self::assertSame($now, $first['last_success_at']);
        self::assertSame($now + 86400, $first['next_sync_at']);

        // 2. 1 小时后再次触发应直接跳过，不请求上游
        $now += 3600;
        $skipped = $service->run(false, PowerMarketPriceSyncService::DEFAULT_INTERVAL_SECONDS);
        self::assertSame('not_due', $skipped['status']);
        self::assertFalse($skipped['synced']);
        self::assertSame(1, $syncCalls);
        self::assertSame(82800, $skipped['remaining_seconds']);

        // 3. --force 可在周期内立即执行同步
        $forced = $service->run(true, PowerMarketPriceSyncService::DEFAULT_INTERVAL_SECONDS);
        self::assertSame('synced', $forced['status']);
        self::assertSame(2, $syncCalls);
        self::assertSame($now + 86400, $forced['next_sync_at']);

        // 4. 满 24 小时后自动再次同步
        $now += 86401;
        $due = $service->run(false, PowerMarketPriceSyncService::DEFAULT_INTERVAL_SECONDS);
        self::assertSame('synced', $due['status']);
        self::assertSame(3, $syncCalls);
    }

    public function testUnconfiguredSourceSkipsCleanlyWithoutError(): void
    {
        $now = 1790001000;
        $syncCalls = 0;

        $service = new PowerMarketPriceSyncService(
            static fn(): array => [
                'active_base_url' => '',
                'active_api_key' => '',
            ],
            static function () use (&$syncCalls): array {
                $syncCalls++;
                return [];
            },
            static fn(): int => $now
        );

        $result = $service->run(false);
        self::assertSame('unconfigured', $result['status']);
        self::assertFalse($result['synced']);
        self::assertSame(0, $syncCalls);
        self::assertSame(0, $result['next_sync_at']);
    }

    public function testPartialFailureAndExceptionUseOneHourRetryBackoff(): void
    {
        $now = 1790002000;
        $attempt = 0;

        $service = new PowerMarketPriceSyncService(
            static fn(): array => [
                'active_base_url' => 'https://upstream.example.test',
                'active_api_key' => 'test-key',
            ],
            static function () use (&$attempt, &$now): array {
                $attempt++;
                if ($attempt === 1) {
                    return [
                        'products' => 5,
                        'skus' => 10,
                        'unavailable' => 0,
                        'retired' => 0,
                        'partial_success' => true,
                        'type_errors' => ['video' => '同步失败'],
                        'failed_pricing_batches' => [],
                        'synced_at' => date('Y-m-d H:i:s', $now),
                    ];
                }
                if ($attempt === 2) {
                    throw new RuntimeException('upstream timeout');
                }
                return [
                    'products' => 10,
                    'skus' => 25,
                    'unavailable' => 0,
                    'retired' => 0,
                    'partial_success' => false,
                    'synced_at' => date('Y-m-d H:i:s', $now),
                ];
            },
            static function () use (&$now): int {
                return $now;
            }
        );

        // 1. 部分失败 -> 退避 3600 秒（1 小时），而不是 86400 秒
        $partial = $service->run(false);
        self::assertSame('partial_success', $partial['status']);
        self::assertSame($now + 3600, $partial['next_sync_at']);

        // 2. 30 分钟后仍在退避期内
        $now += 1800;
        self::assertSame('not_due', $service->run(false)['status']);
        self::assertSame(1, $attempt);

        // 3. 1 小时后重试发生异常 -> 捕获并继续退避 3600 秒
        $now += 1801;
        $failed = $service->run(false);
        self::assertSame('failed', $failed['status']);
        self::assertFalse($failed['synced']);
        self::assertSame('upstream timeout', $failed['error']);
        self::assertSame($now + 3600, $failed['next_sync_at']);

        // 4. 再过 1 小时重试完全成功 -> 恢复 24 小时周期
        $now += 3601;
        $recovered = $service->run(false);
        self::assertSame('synced', $recovered['status']);
        self::assertSame($now + 86400, $recovered['next_sync_at']);
    }

    public function testUpstreamPriceIncreaseBlocksManualBelowCostAndReportsAudit(): void
    {
        $now = 1790005000;
        $suffix = bin2hex(random_bytes(4));

        $productId = (int)Db::name('power_market_product')->insertGetId([
            'source_code' => 'likeadmin_api',
            'resource_type' => 'model',
            'model_type' => 'image',
            'upstream_model_code' => 'fixture-price-hike-' . $suffix,
            'upstream_channel_code' => 'official',
            'upstream_app_code' => '',
            'upstream_api_code' => '',
            'name' => '测试涨价模型-' . $suffix,
            'description' => 'fixture',
            'status' => 1,
            'create_time' => $now,
            'update_time' => $now,
        ]);

        $skuId = (int)Db::name('power_market_sku')->insertGetId([
            'product_id' => $productId,
            'sku_key' => 'fixture-sku-' . $suffix,
            'title' => '标准 1K',
            'billing_mode' => 'fixed',
            'locked_params' => '{}',
            'selectable_params' => '{}',
            'usage_unit' => 'per_call',
            'usage_unit_size' => '1.000000',
            'upstream_price' => '10.000000',
            'sale_points' => '12.000000',
            'price_hash' => sha1('before-' . $suffix),
            'source_payload' => '{}',
            'status' => 1,
            'sale_status' => 1,
            'sort' => 0,
            'create_time' => $now,
            'update_time' => $now,
        ]);

        // 平台对该规格设置了手动固定售价 12 点（涨价前高于 10 点进货价）
        MarketPriceRuleService::manual(0, $productId, $skuId, 12.0);
        $beforeSku = Db::name('power_market_sku')->where('id', $skuId)->find();
        self::assertTrue(MarketPriceRuleService::platform($beforeSku)['valid']);

        // 模拟每日同步时上游涨价至 18 点（高于平台手动价 12 点）
        $service = new PowerMarketPriceSyncService(
            static fn(): array => [
                'active_base_url' => 'https://upstream.example.test',
                'active_api_key' => 'test-key',
            ],
            static function () use ($skuId, $now): array {
                Db::name('power_market_sku')->where('id', $skuId)->update([
                    'upstream_price' => '18.000000',
                    'update_time' => $now,
                ]);
                return [
                    'products' => 1,
                    'skus' => 1,
                    'unavailable' => 0,
                    'retired' => 0,
                    'partial_success' => false,
                    'synced_at' => date('Y-m-d H:i:s', $now),
                ];
            },
            static fn(): int => $now
        );

        $result = $service->run(false);
        self::assertSame('synced', $result['status']);
        self::assertGreaterThanOrEqual(1, (int)$result['price_audit']['invalid_platform_skus']);

        $sampleIds = array_column($result['price_audit']['platform_samples'], 'sku_id');
        self::assertContains($skuId, $sampleIds);

        // 验证下游计费立即拦截低于新进货价的调用，避免亏本
        $afterSku = Db::name('power_market_sku')->where('id', $skuId)->find();
        self::assertFalse(MarketPriceRuleService::platform($afterSku)['valid']);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('当前手动售价低于进货价');
        MarketPriceRuleService::tenantPrice(1, $afterSku);
    }
}
