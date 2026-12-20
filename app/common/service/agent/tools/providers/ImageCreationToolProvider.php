<?php
declare(strict_types=1);

namespace app\common\service\agent\tools\providers;

use app\common\service\app\aigc_image\AigcImageService;
use app\common\service\app\aigc_llm\agent\AgentTurn;
use app\common\service\open_platform\OpenImagePricing;
use InvalidArgumentException;

final class ImageCreationToolProvider extends AbstractCreationAppToolProvider
{
    public function descriptor(): array
    {
        return [
            'code' => 'aigc_image',
            'name' => '图片创作',
            'description' => '文字或参考图生成图片',
            'category' => 'media',
            'model_type' => 'image',
            'execution_mode' => 'async_job',
            'billing_mode' => 'quote_confirm',
            'output_kind' => 'image',
            'input_types' => ['text', 'image'],
            'version' => 'home-1',
            'prompt_hint' => '支持文生图与参考图生图，素材使用 file_id；先 describe 再 plan_creation 保存方案。',
            'supports_cancel' => false,
        ];
    }

    protected function serviceClass(): string
    {
        return AigcImageService::class;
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
                'quantity' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 4],
                'quality' => ['type' => 'string'],
            ],
            'required' => ['prompt'],
            'additionalProperties' => false,
        ];
    }

    protected function quoteAndFinalize(int $tenantId, int $userId, array $run, array &$params, string $modelSelection, array $inputs = []): array
    {
        $conflict = AgentTurn::quantityConflict(
            $this->describe($run)['selected_model'],
            isset($params['quantity']) ? (int)$params['quantity'] : null
        );
        if ($conflict !== null) {
            throw new InvalidArgumentException($conflict);
        }
        try {
            return OpenImagePricing::applicationBudget($tenantId, $userId, $params);
        } catch (\Exception $e) {
            if (!in_array($e->getMessage(), ['当前分辨率不支持所选比例', '当前通道不支持所选分辨率', '生图通道不可用'], true)) {
                throw $e;
            }
            throw new InvalidArgumentException($e->getMessage(), 0, $e);
        }
    }

    protected function dispatchToService(int $tenantId, int $userId, array $prepared, callable $onCreated): array
    {
        return AigcImageService::generateWithBillingOverride($tenantId, $userId, $prepared['params'], [], $onCreated);
    }
}
