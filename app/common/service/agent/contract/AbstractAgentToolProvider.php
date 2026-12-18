<?php
declare(strict_types=1);

namespace app\common\service\agent\contract;

/**
 * Convenience base class providing safe defaults for standard Agent tool providers.
 */
abstract class AbstractAgentToolProvider implements AgentToolProviderInterface
{
    public function constraints(): array
    {
        return [];
    }

    public function modelOptions(int $tenantId): array
    {
        return [];
    }

    public function assertEntry(int $tenantId, int $userId, string $selection = ''): void
    {
        if (!$this->isAvailable($tenantId, $userId, ['selection' => $selection])) {
            throw new \InvalidArgumentException('当前工具暂不可用。');
        }
    }

    public function cancel(array $run, int $taskId): bool
    {
        return false;
    }

    /**
     * Normalize heterogeneous native query payloads into a consistent progress summary
     * for conversational progress Q&A and UI task cards.
     *
     * @param array<string, mixed> $raw
     * @return array<string, mixed>
     */
    public static function summarizeJobProgress(array $raw): array
    {
        $status = strtolower(trim((string)($raw['status'] ?? $raw['task_status'] ?? 'running')));
        $normalizedStatus = match ($status) {
            '1', 'queued', 'pending', 'waiting', 'submitted' => 'queued',
            '2', 'running', 'processing', 'in_progress', 'generating' => 'running',
            '3', 'success', 'succeeded', 'completed', 'done', 'finished' => 'success',
            'partial_success' => 'partial_success',
            '4', 'failed', 'fail', 'error' => 'failed',
            '5', 'canceled', 'cancelled', 'stopped' => 'canceled',
            default => $status !== '' ? $status : 'running',
        };
        $progress = isset($raw['progress']) && is_numeric($raw['progress'])
            ? max(0, min(100, (int)$raw['progress']))
            : match ($normalizedStatus) {
                'success', 'partial_success' => 100,
                'queued' => 5,
                'running' => 50,
                default => 0,
            };
        $stageLabel = (string)($raw['stage_label'] ?? $raw['status_text'] ?? match ($normalizedStatus) {
            'queued' => '排队中',
            'running' => '生成中',
            'success' => '已完成',
            'partial_success' => '部分完成',
            'failed' => '执行失败',
            'canceled' => '已取消',
            default => '处理中',
        });

        return [
            'status' => $normalizedStatus,
            'progress' => $progress,
            'stage_label' => $stageLabel,
            'error' => (string)($raw['error'] ?? $raw['error_msg'] ?? $raw['fail_reason'] ?? ''),
        ];
    }
}
