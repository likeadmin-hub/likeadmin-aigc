<?php
declare(strict_types=1);

namespace app\common\service\agent\tools\providers;

use app\common\service\app\aigc_fitting\AigcFittingService;
use app\common\service\app\aigc_llm\agent\AgentExtendedTools;
use app\common\service\open_platform\{OpenImagePricing, OpenStore, OpenVault};
use InvalidArgumentException;

final class FittingToolProvider extends AbstractCreationAppToolProvider
{
    public function descriptor(): array
    {
        return [
            'code' => 'aigc_fitting',
            'name' => 'AI试衣',
            'description' => '用户上传服装图和模特图生成试衣图片',
            'category' => 'media',
            'model_type' => 'image',
            'execution_mode' => 'async_job',
            'billing_mode' => 'quote_confirm',
            'output_kind' => 'image',
            'input_types' => ['garment_image', 'model_image'],
            'version' => 'home-1',
            'prompt_hint' => '必须明确区分服装图 garment_images 与模特图 model_images，不可猜测角色。',
            'supports_cancel' => false,
        ];
    }

    protected function serviceClass(): string
    {
        return AigcFittingService::class;
    }

    public function schema(): array
    {
        return AgentExtendedTools::schema('aigc_fitting');
    }

    protected function quoteAndFinalize(int $tenantId, int $userId, array $run, array &$params, string $modelSelection, array $inputs = []): array
    {
        $params['mode'] = 'custom';
        // The native quote resolves and authorizes its own inputs. Preserve
        // the owned file IDs here, including generated images without an upload row.
        $quoteInputs = array_replace($params, array_intersect_key($inputs, array_flip(['garment_images', 'model_images'])));
        $quote = OpenImagePricing::applicationFittingBudget($tenantId, $userId, $quoteInputs);
        $recipe = OpenStore::json(OpenVault::open($quote['snapshot']['native_prepared_blob']))['prepared']['image_payload'];
        if ((string)$recipe['model_id'] !== $modelSelection) {
            throw new InvalidArgumentException('所选图片模型不支持试衣，请在模型偏好中选择支持的模型');
        }
        foreach (['quality', 'ratio'] as $field) {
            if (!empty($params[$field]) && (string)$params[$field] !== (string)$recipe[$field]) {
                throw new InvalidArgumentException('所选试衣模型不支持此规格，请调整画质或比例');
            }
        }
        $params = array_replace($params, array_intersect_key($recipe, array_flip(['quality', 'ratio', 'quantity'])));
        return $quote;
    }
}
