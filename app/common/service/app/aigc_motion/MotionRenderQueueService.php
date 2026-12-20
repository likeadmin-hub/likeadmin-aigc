<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_motion;

use app\common\model\app\aigc_motion\AigcMotionClip;
use app\common\service\point\UserPointService;
use think\facade\Db;

/**
 * Async render queue dispatcher and status tracker for aigc_motion.
 * Reuses the repository's real DB-backed `la_ai_task_job` queue table
 * (supports 1080P / 2K / 4K outputs up to 5 minutes / 300,000 ms).
 */
final class MotionRenderQueueService
{
    public const JOB_TYPE = 'aigc_motion_render';

    /**
     * Enqueue a render job into `la_ai_task_job` and mark the clip as queued.
     *
     * @return array<string, mixed>
     */
    public static function enqueue(
        int $clipId,
        int $tenantId,
        int $userId,
        string $resolution = '1080p',
        ?int $fps = null
    ): array {
        $where = [
            'id' => $clipId,
            'tenant_id' => $tenantId,
        ];
        if ($userId > 0) {
            $where['user_id'] = $userId;
        }
        $clip = AigcMotionClip::where($where)->find();
        if (!$clip) {
            throw new \InvalidArgumentException('剪辑工程不存在或无权导出。');
        }

        $payload = AigcMotionService::buildRenderJobPayload($clipId, $tenantId, $resolution, $fps);
        $now = time();
        $resKey = (string)$payload['output']['resolution'];
        $fpsKey = (int)$payload['output']['fps'];
        $durationMs = (int)($payload['output']['duration_ms'] ?? 0);

        $tenantCfg = MotionConfigService::getTenantConfig($tenantId);
        if (!in_array($resKey, $tenantCfg['enabled_resolutions'], true)) {
            throw new \InvalidArgumentException('当前租户未开放 ' . strtoupper($resKey) . ' 导出清晰度。');
        }
        $maxMs = (int)$tenantCfg['max_duration_sec'] * 1000;
        if ($durationMs > $maxMs) {
            throw new \InvalidArgumentException('工程时长超出当前允许上限（' . (int)$tenantCfg['max_duration_sec'] . '秒）。');
        }

        $quote = MotionConfigService::quoteExportPoints($tenantId, $resKey, $durationMs);
        $chargePoints = (float)$quote['total_points'];
        $chargeSn = "motion_export_{$tenantId}_{$clipId}_{$now}";
        if ($chargePoints > 0 && $userId > 0) {
            UserPointService::assertEnough($userId, $chargePoints);
            UserPointService::consume(
                $userId,
                $chargePoints,
                $chargeSn,
                sprintf('Motion动画导出 (%s · %d秒)', strtoupper($resKey), (int)$quote['seconds']),
                [
                    'app_code' => 'aigc_motion',
                    'clip_id' => $clipId,
                    'resolution' => $resKey,
                    'seconds' => (int)$quote['seconds'],
                    'unit_price' => (float)$quote['unit_price'],
                ]
            );
        }

        $idempotencyKey = "motion_render:t{$tenantId}:c{$clipId}:r{$clip->revision}:{$resKey}:{$fpsKey}";
        $jobData = [
            'clip_id' => $clipId,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'revision' => (int)$clip->revision,
            'resolution' => $resKey,
            'output_dir' => "jobs/t{$tenantId}_c{$clipId}_r{$clip->revision}_{$resKey}_{$now}",
            'charge_points' => $chargePoints,
            'charge_sn' => $chargeSn,
            'pricing_snapshot' => $quote,
            'payload' => $payload,
        ];

        $existing = Db::name('ai_task_job')->where('idempotency_key', $idempotencyKey)->find();
        if ($existing) {
            $jobId = (int)$existing['id'];
            if (!in_array((string)$existing['status'], ['pending', 'running'], true)) {
                Db::name('ai_task_job')->where('id', $jobId)->update([
                    'status' => 'pending',
                    'payload' => json_encode($jobData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'attempts' => 0,
                    'next_run_time' => $now,
                    'lease_token' => '',
                    'lease_expire_time' => 0,
                    'last_error' => '',
                    'update_time' => $now,
                    'finish_time' => 0,
                ]);
            }
        } else {
            $jobId = (int)Db::name('ai_task_job')->insertGetId([
                'app_task_id' => 0,
                'consumption_id' => 0,
                'result_asset_id' => 0,
                'job_type' => self::JOB_TYPE,
                'status' => 'pending',
                'priority' => 50,
                'payload' => json_encode($jobData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                'attempts' => 0,
                'max_attempts' => 3,
                'next_run_time' => $now,
                'lease_token' => '',
                'lease_expire_time' => 0,
                'last_error' => '',
                'idempotency_key' => $idempotencyKey,
                'create_time' => $now,
                'update_time' => $now,
                'finish_time' => 0,
            ]);
        }
        if ($jobId <= 0) {
            throw new \RuntimeException('渲染任务入队失败。');
        }

        $clip->resolution = $resKey;
        $clip->width = (int)$payload['output']['width'];
        $clip->height = (int)$payload['output']['height'];
        $clip->fps = $fpsKey;
        $clip->render_status = 'queued';
        $clip->render_progress = 5;
        $clip->render_error = '';
        $clip->update_time = $now;
        $clip->save();

        return [
            'job_id' => $jobId,
            'clip_id' => $clipId,
            'queue' => self::JOB_TYPE,
            'idempotency_key' => $idempotencyKey,
            'render_status' => 'queued',
            'render_progress' => 5,
            'output' => $payload['output'],
            'segment_count' => count($payload['segments']),
            'billing' => $quote,
        ];
    }

    /**
     * Execute a queued render job inside the background worker process.
     *
     * @param array<string, mixed> $jobData
     */
    public static function processJob(array $jobData): bool
    {
        $clipId = (int)($jobData['clip_id'] ?? 0);
        $tenantId = (int)($jobData['tenant_id'] ?? 0);
        $payload = is_array($jobData['payload'] ?? null) ? $jobData['payload'] : [];
        $outputDir = (string)($jobData['output_dir'] ?? "jobs/c{$clipId}_" . time());

        $clip = AigcMotionClip::where([
            'id' => $clipId,
            'tenant_id' => $tenantId,
        ])->find();
        if (!$clip) {
            return true;
        }

        $clip->render_status = 'running';
        $clip->render_progress = 20;
        $clip->render_error = '';
        $clip->update_time = time();
        $clip->save();

        try {
            $result = MotionRenderClient::call('render_timeline', [
                'output_dir' => $outputDir,
                'payload' => $payload,
            ]);

            $rawOutput = ltrim((string)($result['output_file'] ?? ''), '/');
            $clip->render_progress = 90;
            $clip->update_time = time();
            $clip->save();

            $stored = MotionExportStorageService::persistRenderedVideo(
                $tenantId,
                (int)($jobData['user_id'] ?? $clip->user_id),
                $clipId,
                $rawOutput,
                (string)($jobData['resolution'] ?? $clip->resolution ?: '1080p')
            );
            $publicUrl = (string)$stored['url'];

            $clip->render_status = 'success';
            $clip->render_progress = 100;
            $clip->output_url = mb_substr($publicUrl, 0, 500, 'UTF-8');
            $clip->render_error = '';
            $clip->update_time = time();
            $clip->save();
            return true;
        } catch (\Throwable $e) {
            $clip->render_status = 'failed';
            $clip->render_progress = 0;
            $clip->render_error = mb_substr($e->getMessage(), 0, 500, 'UTF-8');
            $clip->update_time = time();
            $clip->save();

            // Automatic idempotent refund on render failure
            $chargePoints = (float)($jobData['charge_points'] ?? 0);
            $chargeSn = trim((string)($jobData['charge_sn'] ?? ''));
            $uid = (int)($jobData['user_id'] ?? 0);
            if ($chargePoints > 0 && $chargeSn !== '' && $uid > 0) {
                try {
                    UserPointService::refund(
                        $uid,
                        $chargePoints,
                        $chargeSn . '_refund',
                        "Motion动画导出失败自动退款 (clip #{$clipId})",
                        ['app_code' => 'aigc_motion', 'clip_id' => $clipId, 'origin_sn' => $chargeSn]
                    );
                } catch (\Throwable) {
                    // Best-effort refund logged by UserPointService
                }
            }
            return false;
        }
    }

    /**
     * Atomically claim and execute one pending `aigc_motion_render` job from `la_ai_task_job`.
     */
    public static function claimAndRunOne(string $workerName): bool
    {
        $now = time();
        $row = Db::name('ai_task_job')
            ->where('job_type', self::JOB_TYPE)
            ->where(static function ($query) use ($now) {
                $query->where('status', 'pending')
                    ->where('next_run_time', '<=', $now)
                    ->whereOr(static function ($q) use ($now) {
                        $q->where('status', 'running')
                            ->where('lease_expire_time', '<', $now);
                    });
            })
            ->order('priority desc, id asc')
            ->find();

        if (!$row) {
            return false;
        }

        $jobId = (int)$row['id'];
        $lease = $workerName . ':' . bin2hex(random_bytes(4));
        $affected = Db::name('ai_task_job')
            ->where('id', $jobId)
            ->where('status', (string)$row['status'])
            ->update([
                'status' => 'running',
                'lease_token' => $lease,
                'lease_expire_time' => $now + 600,
                'attempts' => (int)$row['attempts'] + 1,
                'update_time' => $now,
            ]);

        if ($affected <= 0) {
            return false;
        }

        $jobData = json_decode((string)$row['payload'], true);
        if (!is_array($jobData)) {
            Db::name('ai_task_job')->where('id', $jobId)->update([
                'status' => 'failed',
                'last_error' => 'Invalid render payload JSON',
                'finish_time' => time(),
                'update_time' => time(),
            ]);
            return true;
        }

        $ok = self::processJob($jobData);
        Db::name('ai_task_job')->where('id', $jobId)->update([
            'status' => $ok ? 'succeeded' : 'failed',
            'last_error' => $ok ? '' : (string)(AigcMotionClip::where('id', (int)($jobData['clip_id'] ?? 0))->value('render_error') ?: 'render failed'),
            'finish_time' => time(),
            'update_time' => time(),
        ]);
        return true;
    }

    /**
     * Query current render status and output file metadata for a clip.
     *
     * @return array<string, mixed>
     */
    public static function status(int $clipId, int $tenantId, int $userId): array
    {
        $clip = AigcMotionClip::field('id,resolution,width,height,fps,duration_ms,render_status,render_progress,output_url,render_error,update_time')
            ->where([
                'id' => $clipId,
                'tenant_id' => $tenantId,
                'user_id' => $userId,
            ])->find();
        if (!$clip) {
            throw new \InvalidArgumentException('剪辑工程不存在。');
        }
        return $clip->toArray();
    }
}
