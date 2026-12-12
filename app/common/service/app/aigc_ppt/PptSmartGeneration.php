<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use app\common\service\power\TextModelCapacity;

final class PptSmartGeneration
{
    public const MAX_BATCH_PAGES = 2;
    public const MAX_DECK_ATTEMPTS = 8;

    public static function deckOutputLimit(array $model, int $remainingPages): int
    {
        // A short deck need not reserve the entire channel output allowance.
        return TextModelCapacity::output($model, self::SINGLE_PAGE_OUTPUT_TOKENS * max(1, $remainingPages));
    }
    private const MIN_PAIR_OUTPUT_TOKENS = 4400;
    private const SINGLE_PAGE_OUTPUT_TOKENS = 3600;
    private const COMPACT_PAGE_OUTPUT_TOKENS = 3800;
    private const TWO_PAGE_OUTPUT_TOKENS = 5200;
    private const PAIR_TIME_LIMIT_SECONDS = 95;
    private const PAIR_TIME_RESERVE_SECONDS = 10;

    public static function batchEnd(array $model, int $start, int $count, int $preferredPages = self::MAX_BATCH_PAGES): int
    {
        $canFitPair = self::outputLimit($model, self::MAX_BATCH_PAGES) >= self::MIN_PAIR_OUTPUT_TOKENS;
        $pages = $canFitPair && $preferredPages >= self::MAX_BATCH_PAGES ? self::MAX_BATCH_PAGES : 1;
        return min($count, $start + $pages);
    }

    public static function outputLimit(array $model, int $batchPages, bool $compact = false): int
    {
        $budget = match (true) {
            $batchPages > 1 => self::TWO_PAGE_OUTPUT_TOKENS,
            $compact => self::COMPACT_PAGE_OUTPUT_TOKENS,
            default => self::SINGLE_PAGE_OUTPUT_TOKENS,
        };
        return TextModelCapacity::output($model, $budget);
    }

    /** Use settled, complete output per page as the sample for the next pair. */
    public static function canPair(array $model, int $pageTokens, float $elapsedSeconds): bool
    {
        if ($pageTokens <= 0 || !is_finite($elapsedSeconds) || $elapsedSeconds <= 0) return false;

        $budget = self::outputLimit($model, self::MAX_BATCH_PAGES);
        // Leave 20% output headroom and a time allowance for the next request.
        $nextPairTokens = $pageTokens * self::MAX_BATCH_PAGES * 1.2;
        $nextPairSeconds = $elapsedSeconds * self::MAX_BATCH_PAGES + self::PAIR_TIME_RESERVE_SECONDS;
        return $budget >= self::MIN_PAIR_OUTPUT_TOKENS && $nextPairTokens <= $budget
            && $nextPairSeconds <= self::PAIR_TIME_LIMIT_SECONDS;
    }
}
