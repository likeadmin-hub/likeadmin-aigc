<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_motion;

use app\common\model\ai\AiTaskJob;
use app\common\model\app\aigc_motion\AigcMotionAsset;
use app\common\model\app\aigc_motion\AigcMotionClip;
use app\common\service\ai\AiTaskJobService;
use think\facade\Db;

/**
 * Background async runner for aigc_motion Agent turns.
 *
 * Uses la_ai_task_job (job_type = 'aigc_motion_agent') so runs execute completely
 * outside PHP-FPM's request_terminate_timeout (no more 100s SIGTERM stalls),
 * persisting an append-only event stream under runtime/aigc_motion_runs/ for
 * fast incremental polling and seamless page-refresh resume.
 */
final class MotionAgentRunService
{
    public const JOB_TYPE = 'aigc_motion_agent';

    private const WORKER_MAX_RUNTIME_SEC = 240;
    private const WORKER_MAX_TOOL_STEPS = 14;

    /**
     * @param array<int, array{role: string, text: string}> $history
     * @param array<int, array<string, mixed>> $attachments
     * @return array<string, mixed>
     */
    public static function startRun(
        int $tenantId,
        int $userId,
        int $clipId,
        string $message,
        array $history = [],
        string $modelCode = '',
        array $attachments = [],
        array $mediaOptions = []
    ): array {
        $message = trim($message);
        if ($message === '') {
            throw new \InvalidArgumentException('请输入指令内容。');
        }
        $clip = AigcMotionClip::where([
            'id' => $clipId,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
        ])->find();
        if (!$clip) {
            throw new \InvalidArgumentException('剪辑工程不存在或无权访问。');
        }

        $runId = 'mr_' . date('YmdHis') . '_' . substr(bin2hex(random_bytes(6)), 0, 12);
        $now = time();
        $meta = [
            'run_id' => $runId,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'clip_id' => $clipId,
            'status' => 'queued',
            'message' => $message,
            'seq' => 0,
            'error' => '',
            'created_at' => $now,
            'updated_at' => $now,
            'finished_at' => 0,
        ];
        self::writeMeta($tenantId, $runId, $meta);
        self::writeLatestPointer($tenantId, $clipId, $runId);
        self::appendChatMessage($tenantId, $clipId, [
            'role' => 'user',
            'text' => $message,
            'attachments' => array_slice($attachments, 0, 6),
            'ts' => $now,
        ]);
        self::appendEvent($tenantId, $runId, 'note', ['text' => '任务已进入后台队列，正在调度动效导演 Agent...']);

        $jobId = Db::transaction(static function () use ($tenantId, $userId, $clipId, $runId, $message, $history, $modelCode, $attachments, $mediaOptions, $now): int {
            $job = AiTaskJob::create([
                'job_type' => self::JOB_TYPE,
                'app_task_id' => 0,
                'consumption_id' => 0,
                'result_asset_id' => 0,
                'idempotency_key' => 'motion_agent:' . $runId,
                'status' => 'pending',
                'priority' => 1,
                'attempts' => 0,
                'next_run_time' => $now,
                'lease_expire_time' => 0,
                'locked_by' => '',
                'last_error' => '',
                'payload' => [
                    'run_id' => $runId,
                    'tenant_id' => $tenantId,
                    'user_id' => $userId,
                    'clip_id' => $clipId,
                    'message' => $message,
                    'history' => array_slice($history, -8),
                    'model_code' => $modelCode,
                    'attachments' => array_slice($attachments, 0, 8),
                    'media_options' => $mediaOptions,
                ],
                'create_time' => $now,
                'update_time' => $now,
            ]);
            return (int)$job->id;
        });

        $meta['job_id'] = $jobId;
        self::writeMeta($tenantId, $runId, $meta);

        return [
            'run_id' => $runId,
            'job_id' => $jobId,
            'status' => 'queued',
        ];
    }

    /**
     * Claim and run a single pending aigc_motion_agent job from la_ai_task_job.
     *
     * @return bool True if a job was claimed and processed, false if idle.
     */
    public static function claimAndRunOne(string $workerName = 'motion-agent-worker'): bool
    {
        $now = time();
        $claimed = Db::transaction(static function () use ($workerName, $now): ?array {
            $job = AiTaskJob::where('job_type', self::JOB_TYPE)
                ->where(function ($q) use ($now) {
                    $q->where(function ($p) use ($now) {
                        $p->whereIn('status', ['pending', 'retrying'])->where('next_run_time', '<=', $now);
                    })->whereOr(function ($e) use ($now) {
                        $e->where('status', 'running')->where('lease_expire_time', '<=', $now);
                    });
                })
                ->order('priority', 'desc')
                ->order('id', 'asc')
                ->lock(true)
                ->find();
            if (!$job) {
                return null;
            }
            $job->status = 'running';
            $job->attempts = (int)$job->attempts + 1;
            $job->locked_by = $workerName;
            $job->lease_expire_time = $now + 360;
            $job->update_time = $now;
            $job->save();
            return $job->toArray();
        });

        if (!$claimed) {
            return false;
        }

        $jobId = (int)$claimed['id'];
        $payload = is_array($claimed['payload'] ?? null)
            ? $claimed['payload']
            : (json_decode((string)($claimed['payload'] ?? '{}'), true) ?: []);

        try {
            self::processJob($payload);
            AiTaskJob::where('id', $jobId)->update([
                'status' => 'succeeded',
                'lease_expire_time' => 0,
                'last_error' => '',
                'update_time' => time(),
            ]);
        } catch (\Throwable $e) {
            AiTaskJob::where('id', $jobId)->update([
                'status' => 'failed',
                'lease_expire_time' => 0,
                'last_error' => mb_substr($e->getMessage(), 0, 500, 'UTF-8'),
                'update_time' => time(),
            ]);
        }
        return true;
    }

    /**
     * Execute a claimed aigc_motion_agent job payload outside PHP-FPM timeout limits.
     *
     * @param array<string, mixed> $payload
     */
    public static function processJob(array $payload): bool
    {
        $runId = trim((string)($payload['run_id'] ?? ''));
        $tenantId = (int)($payload['tenant_id'] ?? 0);
        $userId = (int)($payload['user_id'] ?? 0);
        $clipId = (int)($payload['clip_id'] ?? 0);
        $message = (string)($payload['message'] ?? '');
        $history = is_array($payload['history'] ?? null) ? $payload['history'] : [];
        $modelCode = trim((string)($payload['model_code'] ?? ''));
        $attachments = is_array($payload['attachments'] ?? null) ? $payload['attachments'] : [];
        $mediaOptions = is_array($payload['media_options'] ?? null) ? $payload['media_options'] : [];

        if ($runId === '' || $tenantId <= 0 || $userId <= 0 || $clipId <= 0) {
            throw new \InvalidArgumentException('无效的 Motion Agent 异步任务参数。');
        }

        $meta = self::readMeta($tenantId, $runId) ?: [
            'run_id' => $runId,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'clip_id' => $clipId,
            'seq' => 0,
            'created_at' => time(),
        ];
        $meta['status'] = 'running';
        $meta['updated_at'] = time();
        self::writeMeta($tenantId, $runId, $meta);

        $collectedNotes = [];
        $collectedBrief = null;
        $emit = static function (string $event, array $data) use ($tenantId, $runId, &$collectedNotes, &$collectedBrief): void {
            if ($event === 'note' && !empty($data['text'])) {
                $collectedNotes[] = (string)$data['text'];
            } elseif ($event === 'brief' && !empty($data['brief']) && is_array($data['brief'])) {
                $collectedBrief = $data['brief'];
            }
            self::appendEvent($tenantId, $runId, $event, $data);
        };

        try {
            $result = MotionAgentService::chat(
                $tenantId,
                $userId,
                $clipId,
                $message,
                $history,
                $modelCode,
                $attachments,
                $emit,
                self::WORKER_MAX_RUNTIME_SEC,
                self::WORKER_MAX_TOOL_STEPS,
                $mediaOptions
            );
            self::appendChatMessage($tenantId, $clipId, [
                'role' => 'assistant',
                'text' => (string)($result['reply'] ?? ''),
                'notes' => $collectedNotes,
                'brief' => $collectedBrief,
                'steps' => is_array($result['steps'] ?? null) ? $result['steps'] : [],
                'options' => is_array($result['options'] ?? null) ? $result['options'] : [],
                'mode' => (string)($result['mode'] ?? 'llm'),
                'elapsedMs' => (int)($result['total_elapsed_ms'] ?? 0),
                'expanded' => false,
                'ts' => time(),
            ]);
            $meta = self::readMeta($tenantId, $runId) ?: $meta;
            $meta['status'] = 'succeeded';
            $meta['updated_at'] = time();
            $meta['finished_at'] = time();
            self::writeMeta($tenantId, $runId, $meta);
            return true;
        } catch (\Throwable $e) {
            self::appendEvent($tenantId, $runId, 'error', ['message' => $e->getMessage()]);
            self::appendChatMessage($tenantId, $clipId, [
                'role' => 'assistant',
                'text' => $e->getMessage(),
                'notes' => $collectedNotes,
                'brief' => $collectedBrief,
                'ts' => time(),
            ]);
            $meta = self::readMeta($tenantId, $runId) ?: $meta;
            $meta['status'] = 'failed';
            $meta['error'] = mb_substr($e->getMessage(), 0, 500, 'UTF-8');
            $meta['updated_at'] = time();
            $meta['finished_at'] = time();
            self::writeMeta($tenantId, $runId, $meta);
            return false;
        }
    }

    /**
     * Poll incremental events and current status for a background Agent run.
     *
     * @return array<string, mixed>
     */
    public static function pollRun(int $tenantId, int $userId, string $runId, int $afterSeq = 0): array
    {
        $runId = preg_replace('/[^a-zA-Z0-9_-]/', '', $runId) ?? '';
        if ($runId === '') {
            throw new \InvalidArgumentException('缺少 run_id。');
        }
        $meta = self::readMeta($tenantId, $runId);
        if (!$meta || (int)($meta['user_id'] ?? 0) !== $userId) {
            throw new \InvalidArgumentException('任务不存在或无权访问。');
        }

        $events = [];
        $nextSeq = $afterSeq;
        $hasClipUpdate = false;
        $path = self::eventsPath($tenantId, $runId);
        if (is_file($path)) {
            $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach ($lines as $line) {
                $row = json_decode($line, true);
                if (!is_array($row)) {
                    continue;
                }
                $seq = (int)($row['seq'] ?? 0);
                if ($seq <= $afterSeq) {
                    continue;
                }
                $events[] = $row;
                $nextSeq = max($nextSeq, $seq);
                if (in_array((string)($row['event'] ?? ''), ['clip_updated', 'done'], true)) {
                    $hasClipUpdate = true;
                }
            }
        }

        $status = (string)($meta['status'] ?? 'queued');
        $clipData = null;
        $assetsData = null;
        if ($hasClipUpdate || in_array($status, ['succeeded', 'failed'], true)) {
            $clip = AigcMotionClip::where([
                'id' => (int)($meta['clip_id'] ?? 0),
                'tenant_id' => $tenantId,
                'user_id' => $userId,
            ])->find();
            if ($clip) {
                $clipData = $clip->toArray();
                $assetsData = AigcMotionAsset::where([
                    'clip_id' => (int)$clip->id,
                    'tenant_id' => $tenantId,
                ])->order('id', 'asc')->select()->toArray();
            }
        }

        return [
            'run_id' => $runId,
            'clip_id' => (int)($meta['clip_id'] ?? 0),
            'status' => $status,
            'error' => (string)($meta['error'] ?? ''),
            'events' => $events,
            'next_seq' => $nextSeq,
            'elapsed_ms' => max(0, (time() - (int)($meta['created_at'] ?? time())) * 1000),
            'clip' => $clipData,
            'assets' => $assetsData,
        ];
    }

    /**
     * Return the latest active (queued/running) run for a clip so page refresh can resume.
     *
     * @return array<string, mixed>|null
     */
    public static function latestActiveRun(int $tenantId, int $userId, int $clipId): ?array
    {
        $ptr = self::latestPointerPath($tenantId, $clipId);
        if (!is_file($ptr)) {
            return null;
        }
        $runId = trim((string)@file_get_contents($ptr));
        if ($runId === '') {
            return null;
        }
        $meta = self::readMeta($tenantId, $runId);
        if (!$meta || (int)($meta['user_id'] ?? 0) !== $userId) {
            return null;
        }
        $status = (string)($meta['status'] ?? '');
        if (!in_array($status, ['queued', 'running'], true)) {
            return null;
        }
        return [
            'run_id' => $runId,
            'status' => $status,
            'message' => (string)($meta['message'] ?? ''),
            'created_at' => (int)($meta['created_at'] ?? 0),
        ];
    }

    /**
     * Return persisted chat history for a clip so page refresh preserves full conversation.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function getChatHistory(int $tenantId, int $userId, int $clipId): array
    {
        $clip = AigcMotionClip::where([
            'id' => $clipId,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
        ])->find();
        if (!$clip) {
            return [];
        }
        $path = self::chatHistoryPath($tenantId, $clipId);
        if (!is_file($path)) {
            return [];
        }
        $raw = @file_get_contents($path);
        $list = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($list) ? array_values($list) : [];
    }

    /** @param array<string, mixed> $msg */
    public static function appendChatMessage(int $tenantId, int $clipId, array $msg): void
    {
        $path = self::chatHistoryPath($tenantId, $clipId);
        self::ensureDir(dirname($path));
        $list = [];
        if (is_file($path)) {
            $raw = @file_get_contents($path);
            $decoded = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($decoded)) {
                $list = $decoded;
            }
        }
        $list[] = $msg;
        if (count($list) > 60) {
            $list = array_slice($list, -60);
        }
        $tmp = $path . '.tmp';
        @file_put_contents($tmp, json_encode($list, JSON_UNESCAPED_UNICODE));
        @rename($tmp, $path);
    }

    private static function chatHistoryPath(int $tenantId, int $clipId): string
    {
        return self::baseDir($tenantId) . '/chat_' . $clipId . '.json';
    }

    private static function appendEvent(int $tenantId, string $runId, string $event, array $data): void
    {
        $meta = self::readMeta($tenantId, $runId) ?: ['seq' => 0];
        $seq = (int)($meta['seq'] ?? 0) + 1;
        $meta['seq'] = $seq;
        $meta['updated_at'] = time();
        $row = [
            'seq' => $seq,
            'event' => $event,
            'data' => $data,
            'ts' => time(),
        ];
        $path = self::eventsPath($tenantId, $runId);
        self::ensureDir(dirname($path));
        @file_put_contents($path, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
        self::writeMeta($tenantId, $runId, $meta);
    }

    private static function baseDir(int $tenantId): string
    {
        return root_path() . 'runtime/aigc_motion_runs/' . max(0, $tenantId);
    }

    private static function metaPath(int $tenantId, string $runId): string
    {
        return self::baseDir($tenantId) . '/' . $runId . '.meta.json';
    }

    private static function eventsPath(int $tenantId, string $runId): string
    {
        return self::baseDir($tenantId) . '/' . $runId . '.events.jsonl';
    }

    private static function latestPointerPath(int $tenantId, int $clipId): string
    {
        return self::baseDir($tenantId) . '/latest_' . $clipId . '.txt';
    }

    /** @return array<string, mixed>|null */
    private static function readMeta(int $tenantId, string $runId): ?array
    {
        $path = self::metaPath($tenantId, $runId);
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($data) ? $data : null;
    }

    /** @param array<string, mixed> $meta */
    private static function writeMeta(int $tenantId, string $runId, array $meta): void
    {
        $path = self::metaPath($tenantId, $runId);
        self::ensureDir(dirname($path));
        $tmp = $path . '.tmp';
        @file_put_contents($tmp, json_encode($meta, JSON_UNESCAPED_UNICODE));
        @rename($tmp, $path);
    }

    private static function writeLatestPointer(int $tenantId, int $clipId, string $runId): void
    {
        $path = self::latestPointerPath($tenantId, $clipId);
        self::ensureDir(dirname($path));
        @file_put_contents($path, $runId);
    }

    private static function ensureDir(string $dir): void
    {
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
    }
}
