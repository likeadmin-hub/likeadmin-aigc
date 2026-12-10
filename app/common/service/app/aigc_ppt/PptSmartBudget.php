<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use app\common\service\power\{MarketUsageSettlementService, TextModelCapacity};
use InvalidArgumentException;

final class PptSmartBudget
{
    // One original generation and one automatic continuation by default.
    public const DEFAULT_CALLS = 2;
    public const MAX_CALLS = 8;
    public const OUTPUT_TOKENS_PER_PAGE = 2048;

    public static function options(array $input, array $previous = []): array
    {
        $calls = filter_var($input['text_call_limit'] ?? $previous['calls'] ?? self::DEFAULT_CALLS, FILTER_VALIDATE_INT);
        if ($calls === false || $calls < 1 || $calls > self::MAX_CALLS) {
            throw new InvalidArgumentException('请选择有效的文本调用上限');
        }
        $value = array_key_exists('text_point_budget', $input) ? $input['text_point_budget'] : ($previous['points'] ?? null);
        if ($value === '' || $value === null) return ['calls'=>$calls, 'points'=>null];
        if (!is_scalar($value) || !preg_match('/^\d{1,7}(?:\.\d{1,2})?$/D', (string)$value) || (float)$value <= 0) {
            throw new InvalidArgumentException('请输入有效的文本点数预算');
        }
        return ['calls'=>$calls, 'points'=>round((float)$value, 2)];
    }

    public static function rates(array $model): ?array
    {
        if (!isset($model['input']['tenant_price'], $model['output']['tenant_price'])) return null;
        $input = $model['input'];
        $output = $model['output'];
        return [
            'input'=>['price'=>(float)$input['tenant_price'], 'unit'=>MarketUsageSettlementService::unitSize($input)],
            'output'=>['price'=>(float)$output['tenant_price'], 'unit'=>MarketUsageSettlementService::unitSize($output)],
            'output_capacity'=>TextModelCapacity::metadata($model)['max_output_tokens'],
        ];
    }

    public static function outputLimit(array $model, int $remainingPages): int
    {
        return TextModelCapacity::output($model, self::OUTPUT_TOKENS_PER_PAGE * max(1, $remainingPages));
    }

    /** Admission only. Settlement continues to use the provider's actual token usage. */
    public static function plannedPoints(array $model, array $messages, int $outputTokens): float
    {
        $rates = self::rates($model);
        if ($rates === null) throw new InvalidArgumentException('暂未获取此模型的文本计费单价');
        // Use UTF-8 bytes plus a protocol allowance for admission. A provider can report
        // different quantities, so this figure must never appear as an actual charge.
        $inputTokens = strlen($messages['system_prompt']) + strlen($messages['content']) + 128;
        $inputPrice = max($rates['input']['price'], (float)($model['input']['cached_tenant_price'] ?? 0));
        return ceil(100 * ($inputTokens * $inputPrice / $rates['input']['unit']
            + $outputTokens * $rates['output']['price'] / $rates['output']['unit'])) / 100;
    }
}
