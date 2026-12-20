<?php
declare(strict_types=1);

namespace app\common\service\agent\tools\providers;

use app\common\service\app\aigc_llm\agent\{AgentComposerSettings, AgentStore};
use app\common\service\app\aigc_video\AigcVideoService;
use app\common\service\open_platform\{OpenStore, OpenToolAdapter, OpenVault};
use app\common\service\power\MarketCatalogReadScope;
use InvalidArgumentException;

final class VideoCreationToolProvider extends AbstractCreationAppToolProvider
{
    public function descriptor(): array
    {
        return [
            'code' => 'aigc_video',
            'name' => '视频创作',
            'description' => '文字或参考图生成视频',
            'category' => 'media',
            'model_type' => 'video',
            'execution_mode' => 'async_job',
            'billing_mode' => 'quote_confirm',
            'output_kind' => 'video',
            'input_types' => ['text', 'image'],
            'version' => 'home-1',
            'prompt_hint' => '支持文生视频与图生视频；时长与分辨率须遵循模型支持规格。',
            'supports_cancel' => false,
        ];
    }

    protected function serviceClass(): string
    {
        return AigcVideoService::class;
    }

    protected function loadCreationConfig(int $tenantId, string $selection = ''): array
    {
        if ($selection !== '') {
            return AigcVideoService::creationConfig($tenantId, $selection);
        }
        return MarketCatalogReadScope::remember(
            'agent-config:' . $tenantId . ':aigc_video',
            static fn(): array => AigcVideoService::creationConfig($tenantId)
        );
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'prompt' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 10000],
                'negative_prompt' => ['type' => 'string', 'maxLength' => 4000],
                'ratio' => ['type' => 'string'],
                'reference_images' => [
                    'type' => 'array',
                    'maxItems' => 8,
                    'items' => ['type' => 'string', 'pattern' => '^of_[a-f0-9]{32}$'],
                    'description' => '用户素材的 file_id；禁止构造或猜测地址',
                ],
                'duration' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 60],
                'resolution' => ['type' => 'string'],
            ],
            'required' => ['prompt'],
            'additionalProperties' => false,
        ];
    }

    protected function quoteAndFinalize(int $tenantId, int $userId, array $run, array &$params, string $modelSelection, array $inputs = []): array
    {
        $capture = AigcVideoService::openPlatformAdmission($tenantId, $params, $userId);
        $fixed = AgentComposerSettings::parameters(AgentStore::json($run['preferences'] ?? []), 'aigc_video');
        if (isset($fixed['duration']) && (int)$capture['params']['duration'] !== (int)$fixed['duration']) {
            throw new InvalidArgumentException('所选视频模型不支持指定时长，请调整生成偏好');
        }
        $quote = OpenToolAdapter::estimateBudget($capture['quote']);
        if (!$quote) {
            throw new InvalidArgumentException('当前视频模型无法提供可靠估价');
        }
        $quote['snapshot']['native_video_blob'] = OpenVault::seal(
            OpenStore::encode(['tenant_id' => $tenantId, 'user_id' => $userId, 'app_code' => 'aigc_video'] + $capture)
        );
        return $quote;
    }
}
