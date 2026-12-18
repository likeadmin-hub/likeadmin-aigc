<?php
declare(strict_types=1);

namespace app\common\service\agent\tools\providers;

use app\common\service\agent\contract\AbstractAgentToolProvider;
use app\common\service\app\aigc_llm\agent\AgentTranscriptionTool;
use InvalidArgumentException;

final class AudioTranscriptionToolProvider extends AbstractAgentToolProvider
{
    public function descriptor(): array
    {
        return [
            'code' => AgentTranscriptionTool::CODE,
            'name' => '语音转文字',
            'description' => '识别音频或视频音轨中的语音，转写完成后继续总结或回答；按次收费，需要先保存方案',
            'category' => 'reader',
            'model_type' => '',
            'execution_mode' => 'sync',
            'billing_mode' => 'quote_confirm',
            'output_kind' => 'text',
            'input_types' => ['audio', 'video'],
            'version' => 'home-stt-1',
            'prompt_hint' => '仅识别本话题音频或视频音轨中的语音，需先 plan_creation 保存收费方案。',
            'supports_cancel' => false,
        ];
    }

    public function isAvailable(int $tenantId, int $userId, array $context = []): bool
    {
        try {
            AgentTranscriptionTool::quote($tenantId);
            return true;
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    public function schema(): array
    {
        return AgentTranscriptionTool::schema();
    }

    public function describe(array $run): array
    {
        return [
            'code' => AgentTranscriptionTool::CODE,
            'schema' => $this->schema(),
            'quote' => AgentTranscriptionTool::quote((int)$run['tenant_id']),
            'instruction' => '只支持本话题音频或视频中的语音识别，不识别音色身份或音乐音效。plan_creation 保存收费转写方案，完成后系统自动恢复当前回答；不要猜测未识别的内容。',
        ];
    }

    public function prepare(array $run, array $params): array
    {
        return AgentTranscriptionTool::prepare($run, $params);
    }

    public function execute(array $prepared): array
    {
        return AgentTranscriptionTool::submit($prepared);
    }

    public function query(array $run, int $taskId): array
    {
        return AgentTranscriptionTool::query((int)$run['tenant_id'], (int)$run['user_id'], $taskId);
    }
}
