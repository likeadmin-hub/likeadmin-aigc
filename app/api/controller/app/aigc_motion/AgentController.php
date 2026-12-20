<?php
declare(strict_types=1);

namespace app\api\controller\app\aigc_motion;

use app\common\service\app\aigc_motion\MotionAgentRunService;
use app\common\service\app\aigc_motion\MotionAgentService;

final class AgentController extends MotionEndpoint
{
    public function chat()
    {
        return $this->handle('POST', static function (int $t, int $u, array $p): array {
            $clipId = (int)($p['clip_id'] ?? 0);
            $message = (string)($p['message'] ?? '');
            $history = is_array($p['history'] ?? null) ? $p['history'] : [];
            $modelCode = trim((string)($p['model_code'] ?? ''));
            $attachments = is_array($p['attachments'] ?? null) ? array_slice($p['attachments'], 0, 8) : [];
            return MotionAgentService::chat($t, $u, $clipId, $message, $history, $modelCode, $attachments);
        });
    }

    /**
     * Enqueue a background async Motion Agent run (never blocked by PHP-FPM 100s timeout).
     */
    public function start()
    {
        return $this->handle('POST', static function (int $t, int $u, array $p): array {
            $clipId = (int)($p['clip_id'] ?? 0);
            $message = (string)($p['message'] ?? '');
            $history = is_array($p['history'] ?? null) ? $p['history'] : [];
            $modelCode = trim((string)($p['model_code'] ?? ''));
            $attachments = is_array($p['attachments'] ?? null) ? array_slice($p['attachments'], 0, 8) : [];
            $mediaOptions = [
                'image_model_id' => trim((string)($p['image_model_id'] ?? '')),
                'voice_id' => trim((string)($p['voice_id'] ?? '')),
            ];
            return MotionAgentRunService::startRun($t, $u, $clipId, $message, $history, $modelCode, $attachments, $mediaOptions);
        });
    }

    /**
     * Incrementally poll events, status, latest clip, and assets for a background Agent run.
     */
    public function poll()
    {
        return $this->handle('GET', static function (int $t, int $u, array $p): array {
            $runId = trim((string)($p['run_id'] ?? ''));
            $afterSeq = max(0, (int)($p['after_seq'] ?? 0));
            return MotionAgentRunService::pollRun($t, $u, $runId, $afterSeq);
        });
    }

    /**
     * Check if the clip has an in-flight background Agent run so page refresh can resume.
     */
    public function latest()
    {
        return $this->handle('GET', static function (int $t, int $u, array $p): array {
            $clipId = (int)($p['clip_id'] ?? 0);
            $run = MotionAgentRunService::latestActiveRun($t, $u, $clipId);
            return ['run' => $run];
        });
    }

    /**
     * Return persisted conversation history for the clip so page refresh keeps chat records.
     */
    public function history()
    {
        return $this->handle('GET', static function (int $t, int $u, array $p): array {
            $clipId = (int)($p['clip_id'] ?? 0);
            return ['messages' => MotionAgentRunService::getChatHistory($t, $u, $clipId)];
        });
    }

    /**
     * Real-time SSE streaming endpoint for Motion Agent tool progress and reply deltas.
     */
    public function stream()
    {
        if ($this->request->method() !== 'POST') {
            return $this->fail('请求方法错误');
        }
        $tenantId = (int)($this->request->tenantId ?? 0);
        $userId = (int)($this->userId ?? 0);
        if ($userId <= 0) {
            return $this->fail('请先登录', [], 0, 0);
        }

        $p = $this->request->post('', [], null);
        if (!is_array($p)) {
            $p = [];
        }
        $clipId = (int)($p['clip_id'] ?? 0);
        $message = (string)($p['message'] ?? '');
        $history = is_array($p['history'] ?? null) ? $p['history'] : [];
        $modelCode = trim((string)($p['model_code'] ?? ''));
        $attachments = is_array($p['attachments'] ?? null) ? array_slice($p['attachments'], 0, 8) : [];

        if (!headers_sent()) {
            header('Content-Type: text/event-stream; charset=utf-8');
            header('Cache-Control: no-cache, no-transform');
            header('Connection: keep-alive');
            header('X-Accel-Buffering: no');
        }
        while (ob_get_level() > 0) {
            @ob_end_flush();
        }
        @set_time_limit(180);

        $emit = static function (string $event, array $data): void {
            echo 'event: ' . $event . "\n";
            echo 'data: ' . json_encode($data, JSON_UNESCAPED_UNICODE) . "\n\n";
            @flush();
        };

        try {
            MotionAgentService::chat($tenantId, $userId, $clipId, $message, $history, $modelCode, $attachments, $emit);
        } catch (\Throwable $e) {
            $emit('error', ['message' => $e->getMessage()]);
        }
        exit;
    }
}
