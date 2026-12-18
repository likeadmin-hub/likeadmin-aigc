<?php

namespace app\common\service\ai;

use app\common\service\app\aigc_image\AigcImageService;
use app\common\service\app\aigc_product_promo_video\AigcProductPromoVideoService;
use app\common\service\app\aigc_short_drama\AigcShortDramaService;
use app\common\service\app\aigc_video\AigcVideoService;
use app\common\service\app\aigc_watermark_removal\AigcWatermarkRemovalService;
use app\common\service\app\aigc_pic_lipsync\AigcPicLipsyncService;
use app\common\service\app\aigc_digital_human\AigcDigitalHumanService;
use RuntimeException;
use think\facade\Db;

class AiTaskBusinessResultService
{
    private const ADAPTERS = [
        'aigc_image_task'=>'image','aigc_video_task'=>'video','aigc_short_drama_script_task'=>'script',
        'aigc_short_drama_generation_task'=>'short_drama','aigc_canvas_run'=>'canvas',
        'decorate_agent_image_slot'=>'decoration_worker','aigc_music_task'=>'music','aigc_pic_lipsync_task'=>'pic_lipsync',
        'aigc_music_cover_task'=>'music_cover','aigc_digital_human_task'=>'digital_human','aigc_watermark_removal_task'=>'watermark',
        'aigc_video_enhance_task' => 'managed_video',
        'aigc_micro_video_segment'=>'micro_segment','aigc_micro_video_frame'=>'micro_frame',
        'aigc_store_visit_job'=>'store_visit', 'aigc_story_commerce_job'=>'story_commerce', 'aigc_sale_video_job'=>'sale_video', 'aigc_video_replication_job'=>'video_replication', 'aigc_product_video_job'=>'product_video', 'aigc_motion_sync_task'=>'motion_sync',
        'aigc_animate_replace_task'=>'animate_replace',
    ];

    public static function businessTables(): array { return array_keys(self::ADAPTERS); }

    /**
     * Reconcile a result that is already terminal in local storage. This must
     * not query a provider, so list/detail APIs can safely recover a delayed
     * business write without turning reads into upstream polling requests.
     */
    public static function syncTerminalByConsumptionId(int $consumptionId): bool
    {
        $context = self::context($consumptionId);
        if ($context === null || !self::terminal($context['consumption'])) {
            return false;
        }

        // A provider call may fail before its business row is created/bound
        // (for example script validation). Refunded failures have no result
        // to write back; absence of a target is not an unfinished transfer.
        // Keep successful, unsettled and unknown-adapter cases recoverable.
        if (self::refundedWithoutBusinessTarget($context)) {
            return true;
        }

        $assets = AiTaskResultAssetService::recordConsumptionAssets(
            $consumptionId,
            self::requiresForcedTransfer($consumptionId)
        );
        if ((string)($context['consumption']['run_status'] ?? '') === 'success'
            && self::requiresForcedTransfer($consumptionId)
            && self::expectsResultAssets($context['consumption'])
            && !self::assetsPersisted($assets)) {
            return false;
        }
        if (!self::hasBusinessAdapter((string)$context['business_table'], (int)$context['business_id'])) {
            return false;
        }
        $adapter=self::ADAPTERS[(string)$context['business_table']];
        if ($adapter==='store_visit') return \app\common\service\app\aigc_store_visit\StoreVisitWorker::wake($context['consumption'],(int)$context['business_id']);
        if ($adapter==='story_commerce') return \app\common\service\app\aigc_story_commerce\StoryCommerceWorker::wake($context['consumption'],(int)$context['business_id']);
        if ($adapter==='sale_video') return self::wakeSale($context['consumption'], (int)$context['business_id']);
        if ($adapter==='video_replication') return self::wakeReplication($context['consumption'], (int)$context['business_id']);
        if ($adapter==='product_video') { $woke = \app\common\service\app\aigc_product_video\ProductVideoWorker::wake($context['consumption'],(int)$context['business_id']); if ($woke) \app\common\service\wechat\MnpSubscribeEventHook::onAiTaskTerminal($context['consumption'], (string)$context['business_table']); return $woke; }
        if (in_array($adapter,['micro_segment','micro_frame'],true)) return self::acceptRetiredVideoReceipt($context['consumption'],(int)$context['business_id'],$adapter==='micro_frame'?'frame':'segment');
        self::syncByConsumptionId($consumptionId);
        \app\common\service\wechat\MnpSubscribeEventHook::onAiTaskTerminal($context['consumption'], (string)$context['business_table']);
        return true;
    }

    public static function syncByConsumptionId(int $consumptionId): void
    {
        $context = self::context($consumptionId);
        if ($context === null) {
            return;
        }

        $consumption = $context['consumption'];
        $businessTable = (string)$context['business_table'];
        $businessId = (int)$context['business_id'];
        if ($businessTable === '' || $businessId <= 0) {
            return;
        }

        match (self::ADAPTERS[$businessTable] ?? 'unsupported') {
            'image' => self::syncImageTask($consumption,$businessId),
            'video' => self::syncVideoTask($consumption, $businessId),
            'script' => AigcShortDramaService::refreshScriptTask($businessId),
            'short_drama' => AigcShortDramaService::refreshMarketGenerationTask($businessId),
            'canvas' => \app\common\service\app\aigc_canvas\AigcCanvasService::syncManagedConsumption($consumption, $businessId),
            // The decoration worker owns slot hydration after managed assets settle.
            'decoration_worker' => null,
            // The tool reads its settled result directly from the shared consumption receipt.
            'managed_video' => null,
            'music' => self::syncMusicTask($consumption, $businessId),
            'pic_lipsync' => AigcPicLipsyncService::syncConsumption($businessId, (int)$consumption['user_id']),
            'music_cover' => \app\common\service\app\aigc_music_cover\AigcMusicCoverService::syncConsumption($businessId,(int)$consumption['user_id'],(int)$consumption['id']),
            'digital_human' => AigcDigitalHumanService::syncMarketConsumption($consumptionId, $businessId),
            'watermark' => AigcWatermarkRemovalService::syncConsumption($businessId, (int)$consumption['user_id']),
            'motion_sync' => \app\common\service\app\aigc_motion_sync\MotionSyncJobs::syncConsumption($consumption, $businessId),
            'animate_replace' => \app\common\service\app\aigc_animate_replace\AnimateReplaceTasks::sync($consumption, $businessId),
            'store_visit' => \app\common\service\app\aigc_store_visit\StoreVisitWorker::wake($consumption,$businessId),
            'story_commerce' => \app\common\service\app\aigc_story_commerce\StoryCommerceWorker::wake($consumption,$businessId),
            'sale_video' => self::wakeSale($consumption, $businessId),
            'video_replication' => self::wakeReplication($consumption, $businessId),
            'product_video' => \app\common\service\app\aigc_product_video\ProductVideoWorker::wake($consumption,$businessId),
            'micro_segment' => self::acceptRetiredVideoReceipt($consumption,$businessId,'segment'),
            'micro_frame' => self::acceptRetiredVideoReceipt($consumption,$businessId,'frame'),
            default => self::assertOptionalBusinessAdapter($consumption, $businessTable),
        };
    }

    private static function wakeSale(array $consumption, int $id): bool
    {
        return \app\common\service\app\aigc_product_video\ProductVideoPolicy::forSale(
            fn() => \app\common\service\app\aigc_product_video\ProductVideoWorker::wake($consumption, $id)
        );
    }

    private static function wakeReplication(array $consumption, int $id): bool
    {
        return \app\common\service\app\aigc_product_video\ProductVideoPolicy::forReplication(
            fn() => \app\common\service\app\aigc_product_video\ProductVideoWorker::wake($consumption, $id)
        );
    }

    private static function syncImageTask(array $consumption,int $businessId): void
    {
        AigcImageService::refreshAsyncTaskResult((int)$consumption['tenant_id'],$businessId,(int)$consumption['user_id']);
        \app\common\service\app\aigc_image\ImageAppTaskSync::projectParents($consumption,$businessId);
    }

    private static function syncMusicTask(array $consumption, int $businessId): void
    {
        $provider = Db::name('aigc_music_task')->where(['id' => $businessId, 'consumption_id' => $consumption['id'], 'tenant_id' => $consumption['tenant_id'], 'user_id' => $consumption['user_id']])->value('provider');
        if ($provider === \app\common\service\app\aigc_music\AigcMusicMarketService::PROVIDER) {
            \app\common\service\app\aigc_music\AigcMusicMarketService::syncConsumption((int)$consumption['id'], $businessId);
            return;
        }
        \app\common\service\power\MarketMusicOperationRuntimeService::syncNative($consumption, $businessId);
    }

    /** Late receipts for retired paid work remain owner-checked; never enqueue the removed worker. */
    private static function acceptRetiredVideoReceipt(array $consumption, int $businessId, string $kind): bool
    {
        if(!\app\common\service\app\RetiredAppService::historyAvailable($kind))return true;
        $table='aigc_micro_video_'.$kind;
        $source=Db::name($table)->where('id',$businessId)->find();
        if(!$source)return true;
        if((int)$source['tenant_id']!==(int)$consumption['tenant_id']||(int)$source['user_id']!==(int)$consumption['user_id'])throw new RuntimeException('历史生成任务归属不一致');
        return true;
    }

    public static function requiresForcedTransfer(int $consumptionId): bool
    {
        $context = self::context($consumptionId);
        if ($context === null) {
            return false;
        }
        return self::requiresForcedTransferFor($context['consumption'],(string)$context['app_code'],(string)$context['business_table']);
    }

    public static function requiresForcedTransferFor(array $consumption, string $appCode, string $businessTable): bool
    {
        return (($consumption['provider']??'')==='power_market' && $appCode!=='aigc_watermark_removal')
            || $appCode==='aigc_short_drama' || $businessTable==='aigc_short_drama_generation_task';
    }

    private static function assertOptionalBusinessAdapter(array $consumption, string $businessTable): void
    {
        if (self::terminal($consumption)) {
            throw new RuntimeException('未注册的关联业务结果处理器: ' . $businessTable);
        }
    }

    private static function syncVideoTask(array $consumption, int $businessId): void
    {
        AigcVideoService::refreshMarketTask((int)$consumption['tenant_id'], $businessId, (int)$consumption['user_id']);
        AigcProductPromoVideoService::syncMarketVideoTask((int)$consumption['tenant_id'], $businessId);
    }

    private static function hasBusinessAdapter(string $businessTable, int $businessId): bool
    {
        return $businessId > 0 && isset(self::ADAPTERS[$businessTable]);
    }

    private static function refundedWithoutBusinessTarget(array $context): bool
    {
        $consumption = $context['consumption'];
        return (int)($consumption['app_task_id'] ?? 0) > 0
            && (int)$context['business_id'] === 0
            && self::hasBusinessAdapter((string)$context['business_table'], 1)
            && in_array((string)($consumption['run_status'] ?? ''), ['failed', 'canceled', 'cancelled'], true)
            && (string)($consumption['billing_status'] ?? '') === 'refunded';
    }

    private static function terminal(array $consumption): bool
    {
        return in_array((string)($consumption['run_status'] ?? ''), ['success', 'failed', 'canceled', 'cancelled'], true)
            || in_array((string)($consumption['billing_status'] ?? ''), ['settled', 'refunded'], true);
    }

    private static function assetsPersisted(array $assets): bool
    {
        if ($assets === []) {
            return false;
        }
        foreach ($assets as $asset) {
            if ((string)($asset['transfer_status'] ?? '') !== 'stored'
                || trim((string)($asset['local_uri'] ?? '')) === ''
                || trim((string)($asset['storage_scope'] ?? '')) === ''
                || trim((string)($asset['storage_engine'] ?? '')) === '') {
                return false;
            }
        }
        return true;
    }

    private static function expectsResultAssets(array $consumption): bool
    {
        $summary = $consumption['response_summary'] ?? [];
        if (is_string($summary)) {
            $summary = json_decode($summary, true) ?: [];
        }
        if (!is_array($summary)) {
            return false;
        }
        foreach (['images', 'videos', 'items', 'audio', 'assets'] as $key) {
            if (is_array($summary[$key] ?? null) && $summary[$key] !== []) {
                return true;
            }
        }
        foreach (['image_count', 'video_count', 'audio_count', 'asset_count'] as $key) {
            if ((int)($summary[$key] ?? 0) > 0) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string,mixed>|null */
    private static function context(int $consumptionId): ?array
    {
        if ($consumptionId <= 0) {
            return null;
        }
        $row = Db::name('ai_consumption_log')->alias('c')
            ->leftJoin('ai_app_task t', 't.id = c.app_task_id')
            ->where('c.id', $consumptionId)
            ->field('c.*,t.app_code as linked_app_code,t.business_table,t.business_id')
            ->find();
        if (!$row) {
            return null;
        }
        return [
            'consumption' => $row,
            'app_code' => (string)($row['linked_app_code'] ?? $row['app_code'] ?? ''),
            'business_table' => (string)($row['business_table'] ?? ''),
            'business_id' => (int)($row['business_id'] ?? 0),
        ];
    }
}
