<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

final class PerfumeUgcRecipe
{
    public const ID = 'premium-perfume-ugc';

    public static function prepare(array $row, array $assetIds, array $facts, bool $submit): array
    {
        return ProductModelTrialRecipe::prepare($row, $assetIds, $facts, $submit);
    }
}
