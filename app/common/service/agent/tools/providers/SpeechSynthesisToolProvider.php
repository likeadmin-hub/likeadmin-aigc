<?php
declare(strict_types=1);

namespace app\common\service\agent\tools\providers;

use app\common\service\agent\contract\AbstractAgentToolProvider;
use app\common\service\app\aigc_llm\agent\AgentSpeechTool;
use app\common\service\power\MarketCatalogReadScope;
use InvalidArgumentException;

final class SpeechSynthesisToolProvider extends AbstractAgentToolProvider
{
    public function descriptor(): array
    {
        return [
            'code' => AgentSpeechTool::CODE,
            'name' => '文字配音',
            'description' => '把正文朗读为MP3，最多10000字符；系统按正文长度选择可用服务。使用默认音色，不是音乐或音色克隆',
            'category' => 'audio',
            'model_type' => 'voice',
            'execution_mode' => 'async_job',
            'billing_mode' => 'quote_confirm',
            'output_kind' => 'audio',
            'input_types' => ['text'],
            'version' => 'home-speech-2',
            'prompt_hint' => '把用户确认的完整正文朗读为 MP3（默认音色，不克隆音色）。',
            'supports_cancel' => false,
        ];
    }

    public function modelOptions(int $tenantId): array
    {
        return MarketCatalogReadScope::remember(
            'agent-speech:' . $tenantId,
            static fn(): array => AgentSpeechTool::models($tenantId)
        );
    }

    public function isAvailable(int $tenantId, int $userId, array $context = []): bool
    {
        return !empty($this->modelOptions($tenantId)['models']);
    }

    public function assertEntry(int $tenantId, int $userId, string $selection = ''): void
    {
        if (!$this->isAvailable($tenantId, $userId)) {
            throw new InvalidArgumentException('配音服务暂不可用。');
        }
    }

    public function schema(): array
    {
        return AgentSpeechTool::schema();
    }

    public function describe(array $run): array
    {
        return AgentSpeechTool::describe($run);
    }

    public function prepare(array $run, array $params): array
    {
        return AgentSpeechTool::prepare($run, $params);
    }

    public function execute(array $prepared): array
    {
        return AgentSpeechTool::submit($prepared);
    }

    public function query(array $run, int $taskId): array
    {
        return AgentSpeechTool::query((int)$run['tenant_id'], (int)$run['user_id'], $taskId);
    }
}
