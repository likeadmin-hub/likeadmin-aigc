<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use app\common\service\power\TextModelCapacity;

final class PptSmartGeneration
{
    /** Presenton's Smart generation retry limit. */
    public const MAX_ATTEMPTS = 8;
    private const OUTPUT_TOKENS_PER_PAGE = 2048;

    public static function outputLimit(array $model, int $remainingPages): int
    {
        return TextModelCapacity::output($model, self::OUTPUT_TOKENS_PER_PAGE * max(1, $remainingPages));
    }
}
