<?php

namespace app\common\service\ai;

use app\common\model\ai\AiAppTask;
use app\common\model\ai\AiConsumptionLog;
use app\common\model\ai\AiTaskJob;
use app\common\model\ai\AiTaskResultAsset;
use think\facade\Db;

/** Durable task queue; pre-submit continuation has its own explicit job type. */
class AiTaskJobService
{
    public const TYPE_QUERY_RESULT = 'query_result';
    public const TYPE_IMAGE_SUBMIT_RETRY = 'image_submit_retry';
    // A distinct type keeps pre-upgrade workers from treating music exports as generation.
    public const TYPE_MUSIC_OPERATION = 'music_operation';
    public const TYPE_MOTION_SYNC_SUBMIT = 'motion_sync_submit';
    public const TYPE_ANIMATE_REPLACE_SUBMIT = 'animate_replace_submit';
    public const TYPE_PIC_LIPSYNC_SPEECH = 'pic_lipsync_speech';
    public const TYPE_STORY_COMMERCE = 'story_commerce';
    public const TYPE_STORE_VISIT = 'store_visit';
    public const TYPE_SMART_CLIP = 'native_smart_clip';
    public const TYPE_PPT_STUDIO = \app\common\service\app\aigc_ppt\Projects::JOB;
    public const TYPE_MOTION_RENDER = \app\common\service\app\aigc_motion\MotionRenderQueueService::JOB_TYPE;
    public const TYPE_MOTION_AGENT = \app\common\service\app\aigc_motion\MotionAgentRunService::JOB_TYPE;
    public const TYPE_PROCESS_RESULT = 'process_result';
    public const TYPE_TRANSFER_RESULT = 'transfer_result';
    public const TYPE_SETTLE = 'settle';
    public const TYPE_REFUND = 'refund';
    public const TYPE_ADMIN_ACTION = 'admin_action';

    public static function enqueueQueryResult(int $consumptionId, int $priority = 0, bool $wake = false): int
    {
        return self::enqueue(self::TYPE_QUERY_RESULT, $consumptionId, 0, [], $priority, $wake);
    }
    public static function enqueueSmartClip(int $appTaskId): int
    {
        return self::enqueue(self::TYPE_SMART_CLIP,0,0,['app_task_id'=>$appTaskId],0,false,'native_smart_clip:'.$appTaskId);
    }

    public static function enqueueMusicOperation(int $consumptionId): int
    {
        return self::enqueue(self::TYPE_MUSIC_OPERATION,$consumptionId);
    }

    /**
     * Explicitly restart a completed query job after its consumption record is
     * recovered from an incorrect local terminal state.
     */
    public static function requeueQueryResult(int $consumptionId, int $priority = 0): int
    {
        return self::requeueCompletedJob(self::TYPE_QUERY_RESULT, $consumptionId, $priority);
    }

    /** Re-run terminal business-result persistence after a task recovery. */
    public static function requeueProcessResult(int $consumptionId, int $priority = 0): int
    {
        return self::requeueCompletedJob(self::TYPE_PROCESS_RESULT, $consumptionId, $priority);
    }

    private static function requeueCompletedJob(string $type, int $consumptionId, int $priority): int
    {
        if ($consumptionId <= 0) {
            return 0;
        }

        $jobId = self::enqueue($type, $consumptionId, 0, [], $priority, true);
        $now = time();
        Db::transaction(function () use ($type, $consumptionId, $priority, $jobId, $now) {
            $job = AiTaskJob::where('id', $jobId)->lock(true)->findOrEmpty();
            if ($job->isEmpty() || (string)$job['status'] !== 'success') {
                return;
            }
            $job->save([
                'status' => 'pending',
                'priority' => max((int)$job['priority'], $priority),
                'attempts' => 0,
                'next_run_time' => $now,
                'lease_token' => '',
                'lease_expire_time' => 0,
                'last_error' => '',
                'finish_time' => 0,
                'update_time' => $now,
            ]);
            AiTaskLifecycleEventService::record($consumptionId, 'job_requeued', 'pending', [
                'job_id' => (int)$job['id'],
                'job_type' => $type,
                'reason' => 'consumption_recovered',
            ]);
        });
        return $jobId;
    }

    public static function enqueueProcessResult(int $consumptionId, int $priority = 0): int
    {
        return self::enqueue(self::TYPE_PROCESS_RESULT, $consumptionId, 0, [], $priority, true);
    }

    public static function enqueueTransfer(int $assetId, bool $forced = false): int
    {
        $asset=AiTaskResultAsset::findOrEmpty($assetId);if($asset->isEmpty())return 0;
        return self::enqueue(self::TYPE_TRANSFER_RESULT, (int)$asset['consumption_id'], $assetId, ['forced' => $forced], $forced ? 100 : 0, true,self::TYPE_TRANSFER_RESULT.':'.$assetId);
    }

    public static function enqueueAdminAction(int $operationItemId, string $key): int
    {
        return self::enqueue(self::TYPE_ADMIN_ACTION, 0, 0, ['operation_item_id' => $operationItemId], 200, true, $key);
    }

    public static function enqueue(string $type, int $consumptionId = 0, int $assetId = 0, array $payload = [], int $priority = 0, bool $wake = false, string $customKey = ''): int
    {
        $now = time();
        $key = $customKey !== '' ? $customKey : $type . ':' . ($consumptionId ?: $assetId);
        return Db::transaction(function () use ($type, $consumptionId, $assetId, $payload, $priority, $wake, $key, $now) {
            // Two transfers can finish together. Lock an existing parent before locking
            // the absent queue key, whose shared gap locks cannot serialize two inserts.
            $appTaskId = $consumptionId > 0
                ? (int)(AiConsumptionLog::where('id', $consumptionId)->lock(true)->value('app_task_id') ?: 0)
                : 0;
            if($type===self::TYPE_SMART_CLIP){
                $native=AiAppTask::where(['id'=>(int)($payload['app_task_id']??0),'app_code'=>'smart_clip','business_table'=>'smart_clip_task'])->lock(true)->findOrEmpty();
                if($native->isEmpty())throw new \InvalidArgumentException('剪辑作业缺少统一任务');
                $appTaskId=(int)$native['id'];
            }
            // Insert before locking the identity. Missing-key gap locks can deadlock distinct jobs as well.
            $created = Db::name('ai_task_job')->extra('IGNORE')->insert([
                    'app_task_id' => $appTaskId,
                    'consumption_id' => $consumptionId,
                    'result_asset_id' => $assetId,
                    'job_type' => $type,
                    'status' => 'pending',
                    'priority' => $priority,
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'attempts' => 0,
                    'max_attempts' => 0,
                    'next_run_time' => $now,
                    'lease_token' => '',
                    'lease_expire_time' => 0,
                    'last_error' => '',
                    'idempotency_key' => $key,
                    'create_time' => $now,
                    'update_time' => $now,
                    'finish_time' => 0,
                ]);
            $job = AiTaskJob::where('idempotency_key', $key)->lock(true)->findOrEmpty();
            if ($job->isEmpty()) throw new \RuntimeException('结果作业创建失败');
            if ($created) {
                AiTaskLifecycleEventService::record($consumptionId, 'job_enqueued', 'pending', [
                    'job_id' => (int)$job['id'],
                    'job_type' => $type,
                    'priority' => $priority,
                ]);
                return (int)$job['id'];
            }
            if($type===self::TYPE_TRANSFER_RESULT&&$consumptionId>0){
                $linked=$appTaskId;
                if((int)$job['consumption_id']!==$consumptionId||(int)$job['app_task_id']!==$linked)$job->save(['consumption_id'=>$consumptionId,'app_task_id'=>$linked]);
            }
            $liveTransfer=$type===self::TYPE_TRANSFER_RESULT&&$job['status']==='running'&&(int)$job['lease_expire_time']>$now;
            if ($wake && !$liveTransfer && !in_array((string)$job['status'], ['success', 'dead'], true)) {
                $job->save([
                    'status' => 'pending',
                    'priority' => max((int)$job['priority'], $priority),
                    'next_run_time' => $now,
                    'lease_token' => '',
                    'lease_expire_time' => 0,
                    'update_time' => $now,
                ]);
                AiTaskLifecycleEventService::record($consumptionId, 'job_woken', 'pending', [
                    'job_id' => (int)$job['id'],
                    'job_type' => $type,
                    'previous_status' => (string)$job['status'],
                ], (int)$job['attempts']);
            }
            return (int)$job['id'];
        });
    }

    /** @return array<int,array<string,mixed>> */
    public static function claim(string $worker, int $leaseSeconds, int $batch, string $appCode = '', int $consumptionId = 0, bool $pptLive = false): array
    {
        if ($pptLive && ($appCode !== 'aigc_ppt' || $consumptionId !== 0)) {
            throw new \InvalidArgumentException('Invalid live question scope');
        }
        $jobs = [];
        $batch = max(1, min(100, $batch));
        for ($index = 0; $index < $batch; $index++) {
            $claimed = Db::transaction(function () use ($worker, $leaseSeconds, $appCode, $consumptionId, $pptLive) {
                $now = time();
                $job = AiTaskJob::where(function ($query) use ($now) {
                    $query->where(function ($pending) use ($now) {
                        $pending->whereIn('status', ['pending', 'retrying'])->where('next_run_time', '<=', $now);
                    })->whereOr(function ($expired) use ($now) {
                        $expired->where('status', 'running')->where('lease_expire_time', '<=', $now);
                    });
                })->whereIn('job_type', [self::TYPE_QUERY_RESULT, self::TYPE_IMAGE_SUBMIT_RETRY, self::TYPE_MUSIC_OPERATION, self::TYPE_MOTION_SYNC_SUBMIT, self::TYPE_ANIMATE_REPLACE_SUBMIT, self::TYPE_PIC_LIPSYNC_SPEECH, self::TYPE_STORY_COMMERCE, self::TYPE_STORE_VISIT, self::TYPE_SMART_CLIP, self::TYPE_PPT_STUDIO, self::TYPE_MOTION_RENDER, self::TYPE_MOTION_AGENT, self::TYPE_PROCESS_RESULT, self::TYPE_TRANSFER_RESULT, self::TYPE_SETTLE, self::TYPE_REFUND, self::TYPE_ADMIN_ACTION])
                    // Use the normal atomic lease. The general consumer is still a fallback.
                    ->when($pptLive, static function ($query) {
                        $query->where(['job_type'=>self::TYPE_PPT_STUDIO, 'priority'=>1,
                            'app_task_id'=>0,'consumption_id'=>0,'result_asset_id'=>0]);
                    })
                    ->when(!$pptLive && $appCode !== '', function ($query) use ($appCode) {
                        $query->where(function ($owned) use ($appCode) {
                            $owned->whereIn('app_task_id', Db::raw(AiAppTask::where('app_code', $appCode)->field('id')->buildSql()));
                            if ($appCode === 'aigc_ppt') {
                                $owned->whereOr(function ($native) {
                                    $native->where('app_task_id', 0)->where('consumption_id', 0)->where('job_type', self::TYPE_PPT_STUDIO);
                                });
                            }
                            if (in_array($appCode, ['aigc_story_commerce','aigc_store_visit'], true)) {
                                $nativeType = $appCode === 'aigc_store_visit' ? self::TYPE_STORE_VISIT : self::TYPE_STORY_COMMERCE;
                                // Native story jobs exist before the first paid model call creates ai_app_task.
                                // Bind to the generated queue key and a real non-deleted native job, not arbitrary payload claims.
                                $keys = Db::name($appCode.'_job')->where('delete_time', 0)
                                    ->fieldRaw("CONCAT('".$nativeType.":', id)")->buildSql();
                                $owned->whereOr(function ($native) use ($keys, $nativeType) {
                                    $native->where('app_task_id', 0)->where('consumption_id', 0)
                                        ->where('job_type', $nativeType)->whereIn('idempotency_key', Db::raw($keys));
                                });
                            }
                        });
                    })
                    ->when($consumptionId > 0, function ($query) use ($consumptionId) {
                        $query->where(function ($owned) use ($consumptionId) {
                            $owned->where('consumption_id', $consumptionId)->whereOr('result_asset_id', 'in',
                                Db::raw(\app\common\model\ai\AiTaskResultAsset::where('consumption_id', $consumptionId)->field('id')->buildSql()));
                        });
                    })
                    ->order(['priority' => 'desc', 'next_run_time' => 'asc', 'id' => 'asc'])
                    ->lock(true)
                    ->findOrEmpty();
                if ($job->isEmpty()) return null;
                $leaseSeconds = $job['job_type'] === self::TYPE_PPT_STUDIO ? max($leaseSeconds, 600) : $leaseSeconds;
                $token = $worker . '-' . bin2hex(random_bytes(8));
                $job->save([
                    'status' => 'running',
                    'attempts' => (int)$job['attempts'] + 1,
                    'lease_token' => $token,
                    'lease_expire_time' => $now + max(10, $leaseSeconds),
                    'update_time' => $now,
                ]);
                $data = $job->toArray();
                $data['lease_token'] = $token;
                AiTaskLifecycleEventService::record((int)$data['consumption_id'], 'worker_claim', 'running', [
                    'job_id' => (int)$data['id'],
                    'job_type' => (string)$data['job_type'],
                    'lease_seconds' => max(10, $leaseSeconds),
                ], (int)$data['attempts']);
                return $data;
            });
            if ($claimed === null) break;
            $jobs[] = $claimed;
            // One PPT step can wait minutes on the provider. Leave subsequent leases
            // available to other workers instead of letting them expire in this batch.
            if ($claimed['job_type'] === self::TYPE_PPT_STUDIO) break;
        }
        return $jobs;
    }

    /**
     * Bounded worker fallback for scheduled reconciliation. The realtime
     * daemon remains the primary consumer; this prevents completed results
     * from being stranded when that daemon is restarted or temporarily down.
     *
     * @return array{processed:int,succeeded:int,waiting:int,retried:int}
     */
    public static function drain(string $worker, int $leaseSeconds, int $limit): array
    {
        $summary = ['processed' => 0, 'succeeded' => 0, 'waiting' => 0, 'retried' => 0];
        $limit = max(1, min(500, $limit));
        while ($summary['processed'] < $limit) {
            $jobs = self::claim($worker, $leaseSeconds, 1);
            if ($jobs === []) {
                break;
            }
            $job = $jobs[0];
            try {
                if (self::run($job)) {
                    self::succeed($job);
                    $summary['succeeded']++;
                } else {
                    self::reschedule($job, 5);
                    $summary['waiting']++;
                }
            } catch (\Throwable $e) {
                self::retry($job, $e);
                $summary['retried']++;
            }
            $summary['processed']++;
        }
        return $summary;
    }

    public static function run(array $job): bool
    {
        $type = (string)$job['job_type'];
        AiTaskLifecycleEventService::record((int)$job['consumption_id'], 'job_run', 'running', [
            'job_id' => (int)$job['id'],
            'job_type' => $type,
        ], (int)$job['attempts']);
        if (in_array($type, [self::TYPE_QUERY_RESULT, self::TYPE_PIC_LIPSYNC_SPEECH], true)) {
            return self::queryResult((int)$job['consumption_id'], (int)$job['attempts']);
        }
        if ($type === self::TYPE_MOTION_SYNC_SUBMIT) return \app\common\service\app\aigc_motion_sync\MotionSyncJobs::run((int)$job['consumption_id']);
        if ($type === self::TYPE_ANIMATE_REPLACE_SUBMIT) return \app\common\service\app\aigc_animate_replace\AnimateReplaceTasks::run((int)$job['consumption_id']);
        if ($type === self::TYPE_STORE_VISIT) return \app\common\service\app\aigc_store_visit\StoreVisitWorker::runQueue((array)$job['payload']);
        if ($type === self::TYPE_PPT_STUDIO) return \app\common\service\app\aigc_ppt\StudioWorker::runQueue((array)$job['payload']);
        if ($type === self::TYPE_MOTION_RENDER) return \app\common\service\app\aigc_motion\MotionRenderQueueService::processJob((array)$job['payload']);
        if ($type === self::TYPE_MOTION_AGENT) return \app\common\service\app\aigc_motion\MotionAgentRunService::processJob((array)$job['payload']);
        if ($type === self::TYPE_STORY_COMMERCE) return \app\common\service\app\aigc_story_commerce\StoryCommerceWorker::runQueue((array)$job['payload']);
        if ($type === self::TYPE_SMART_CLIP) return \app\common\service\app\smart_clip\SmartClipTaskRuntime::run((int)$job['app_task_id']);
        if ($type === self::TYPE_IMAGE_SUBMIT_RETRY) {
            return \app\common\service\power\MarketImageModelRuntimeService::resumeDeferredSubmit((int)$job['consumption_id'], (array)$job['payload']);
        }
        if ($type === self::TYPE_MUSIC_OPERATION) {
            \app\common\service\power\MarketMusicOperationRuntimeService::refresh((int)$job['consumption_id']);
            $c=AiConsumptionLog::findOrEmpty((int)$job['consumption_id']);
            return !$c->isEmpty()&&in_array($c['billing_status'],['settled','refunded'],true);
        }
        if ($type === self::TYPE_PROCESS_RESULT) {
            $consumption = AiConsumptionLog::findOrEmpty((int)$job['consumption_id']);
            if (!$consumption->isEmpty() && in_array((string)$consumption['run_status'], ['success', 'failed', 'canceled', 'cancelled'], true)) {
                return AiTaskBusinessResultService::syncTerminalByConsumptionId((int)$job['consumption_id']);
            }
            AiTaskBusinessResultService::syncByConsumptionId((int)$job['consumption_id']);
            return true;
        }
        if ($type === self::TYPE_TRANSFER_RESULT) {
            AiTaskResultAssetService::transfer((int)$job['result_asset_id']);
            return true;
        }
        if ($type === self::TYPE_ADMIN_ACTION) {
            return AiTaskOperationService::runItem((int)($job['payload']['operation_item_id'] ?? 0));
        }
        // Settlement/refund are intentionally represented as durable jobs. The
        // market runtimes own their idempotent row-locked finalization today.
        self::enqueueProcessResult((int)$job['consumption_id']);
        return true;
    }

    public static function succeed(array $job): void
    {
        if ((string)$job['lease_token'] === '') return;
        $updated = AiTaskJob::where(['id' => (int)$job['id'], 'status' => 'running', 'lease_token' => (string)$job['lease_token']])->update([
            'status' => 'success', 'lease_token' => '', 'lease_expire_time' => 0,
            'last_error' => '', 'finish_time' => time(), 'update_time' => time(),
        ]);
        if (!$updated) return;
        AiTaskLifecycleEventService::record((int)$job['consumption_id'], 'job_success', 'success', [
            'job_id' => (int)$job['id'],
            'job_type' => (string)$job['job_type'],
        ], (int)$job['attempts']);
    }

    public static function retry(array $job, \Throwable $error): void
    {
        $attempts = max(1, (int)$job['attempts']);
        $delay = min(300, max(2, 2 ** min(8, $attempts)));
        if ((string)$job['lease_token'] === '') return;
        $updated = AiTaskJob::where(['id' => (int)$job['id'], 'status' => 'running', 'lease_token' => (string)$job['lease_token']])->update([
            'status' => 'retrying', 'lease_token' => '', 'lease_expire_time' => 0,
            'next_run_time' => time() + $delay,
            'last_error' => mb_substr($error->getMessage(), 0, 1000),
            'update_time' => time(),
        ]);
        if (!$updated) return;
        AiTaskLifecycleEventService::record((int)$job['consumption_id'], 'job_retry', 'retrying', [
            'job_id' => (int)$job['id'],
            'job_type' => (string)$job['job_type'],
            'delay_seconds' => $delay,
            'error_class' => get_class($error),
            'error' => mb_substr($error->getMessage(), 0, 300),
        ], $attempts);
    }

    public static function reschedule(array $job, int $delay = 5): int
    {
        $delay = self::rescheduleDelay($job, $delay);
        if ((string)$job['lease_token'] === '') return $delay;
        $updated = AiTaskJob::where(['id' => (int)$job['id'], 'status' => 'running', 'lease_token' => (string)$job['lease_token']])->update([
            'status' => 'pending', 'lease_token' => '', 'lease_expire_time' => 0,
            'next_run_time' => time() + max(1, $delay), 'update_time' => time(),
        ]);
        if (!$updated) return $delay;
        AiTaskLifecycleEventService::record((int)$job['consumption_id'], 'job_waiting', 'pending', [
            'job_id' => (int)$job['id'],
            'job_type' => (string)$job['job_type'],
            'delay_seconds' => $delay,
        ], (int)$job['attempts']);
        return $delay;
    }

    private static function queryResult(int $consumptionId, int $attempt = 0): bool
    {
        $consumption = AiConsumptionLog::findOrEmpty($consumptionId);
        if ($consumption->isEmpty()) return true;
        if($consumption['app_code']==='aigc_llm'&&$consumption['action_code']==='agent_speech'){
            \app\common\service\app\aigc_llm\agent\AgentSpeechTool::reconcile($consumptionId,(int)$consumption['tenant_id']);
            return true;
        }
        if($consumption['app_code']==='aigc_llm'&&$consumption['action_code']==='agent_transcribe'){
            \app\common\service\app\aigc_llm\agent\AgentTranscriptionRecovery::reconcile($consumptionId,(int)$consumption['tenant_id']);
            // The dedicated STT worker owns pending review; never use generic provider query/settlement.
            return true;
        }
        AiTaskLifecycleEventService::record($consumptionId, 'query_start', 'running', [
            'provider' => (string)$consumption['provider'],
            'protocol' => (string)$consumption['protocol'],
            'upstream_task_id' => (string)$consumption['upstream_task_id'],
        ], $attempt);
        AiMarketTaskRuntimeService::refresh($consumptionId);
        $latest = AiConsumptionLog::findOrEmpty($consumptionId);
        if (!$latest->isEmpty()) {
            AiTaskLifecycleEventService::record($consumptionId, 'query_finish', self::readyForBusinessProcessing($latest->toArray()) ? 'terminal' : 'running', [
                'run_status' => (string)$latest['run_status'],
                'billing_status' => (string)$latest['billing_status'],
                'error_code' => (string)$latest['error_code'],
            ], $attempt);
        }
        if (!$latest->isEmpty() && self::readyForBusinessProcessing($latest->toArray())) {
            // A recovered task may have a completed process job from its
            // earlier incorrect terminal state, so explicitly wake it again.
            self::requeueProcessResult($consumptionId);
            return true;
        }
        return false;
    }

    private static function readyForBusinessProcessing(array $consumption): bool
    {
        if (AiMarketTaskRuntimeService::awaitsUsageSettlement($consumption)) {
            return false;
        }
        return in_array((string)($consumption['run_status'] ?? ''), ['success', 'failed', 'canceled', 'cancelled'], true)
            || in_array((string)($consumption['billing_status'] ?? ''), ['settled', 'refunded'], true);
    }

    private static function rescheduleDelay(array $job, int $delay): int
    {
        if (!in_array((string)($job['job_type'] ?? ''), [self::TYPE_QUERY_RESULT, self::TYPE_MUSIC_OPERATION, self::TYPE_MOTION_SYNC_SUBMIT, self::TYPE_ANIMATE_REPLACE_SUBMIT, self::TYPE_PIC_LIPSYNC_SPEECH, self::TYPE_STORY_COMMERCE, self::TYPE_STORE_VISIT, self::TYPE_SMART_CLIP, self::TYPE_PPT_STUDIO, self::TYPE_MOTION_RENDER, self::TYPE_MOTION_AGENT, self::TYPE_PROCESS_RESULT], true)) {
            return max(1, $delay);
        }

        // Keep early result polls responsive, then reduce pressure from tasks
        // that remain pending while the provider, result transfer or business
        // binding is slow. Waiting does not imply failure or authorize refund.
        $attempts = max(1, (int)($job['attempts'] ?? 1));
        return min(60, max(5, $delay, 5 * (int)ceil($attempts / 10)));
    }
}
