<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use app\common\service\power\TextModelCapacity;

final class PptSmartGeneration
{
    public const MAX_BATCH_PAGES = 2;
    private const TOKENS_PER_PAGE = 2048;
    private const SINGLE_PAGE_OUTPUT_TOKENS = 3600;
    private const TWO_PAGE_OUTPUT_TOKENS = 4400;

    public static function batchEnd(array $model, int $start, int $count, int $preferredPages = self::MAX_BATCH_PAGES): int
    {
        $capacity = max(1, intdiv(self::outputLimit($model, self::MAX_BATCH_PAGES), self::TOKENS_PER_PAGE));
        return min($count, $start + min(self::MAX_BATCH_PAGES, max(1, $preferredPages), $capacity));
    }

    public static function outputLimit(array $model, int $batchPages): int
    {
        $budget = $batchPages > 1 ? self::TWO_PAGE_OUTPUT_TOKENS : self::SINGLE_PAGE_OUTPUT_TOKENS;
        return TextModelCapacity::output($model, $budget);
    }
}
