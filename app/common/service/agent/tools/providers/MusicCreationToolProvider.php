<?php
declare(strict_types=1);

namespace app\common\service\agent\tools\providers;

use app\common\service\app\aigc_llm\agent\AgentExtendedTools;
use app\common\service\app\aigc_music\AigcMusicService;
use app\common\service\open_platform\OpenToolPricing;

final class MusicCreationToolProvider extends AbstractCreationAppToolProvider
{
    public function descriptor(): array
    {
        return [
            'code' => 'aigc_music',
            'name' => '音乐创作',
            'description' => '生成歌曲或纯音乐，不是朗读配音 TTS',
            'category' => 'audio',
            'model_type' => 'music',
            'execution_mode' => 'async_job',
            'billing_mode' => 'quote_confirm',
            'output_kind' => 'audio',
            'input_types' => ['text'],
            'version' => 'home-1',
            'prompt_hint' => '仅用于歌曲或纯音乐，不用于配音朗读；成品时长由模型决定，不可承诺精确秒数。',
            'supports_cancel' => false,
        ];
    }

    protected function serviceClass(): string
    {
        return AigcMusicService::class;
    }

    public function schema(): array
    {
        return AgentExtendedTools::schema('aigc_music');
    }

    public function constraints(): array
    {
        return AgentExtendedTools::constraints('aigc_music');
    }

    protected function quoteAndFinalize(int $tenantId, int $userId, array $run, array &$params, string $modelSelection, array $inputs = []): array
    {
        return OpenToolPricing::applicationMusicBudget($tenantId, $userId, $params);
    }

    protected function dispatchToService(int $tenantId, int $userId, array $prepared, callable $onCreated): array
    {
        return AigcMusicService::generate($tenantId, $userId, $prepared['params']);
    }
}
