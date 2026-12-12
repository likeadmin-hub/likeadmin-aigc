<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

final class PptOutlineReview
{
    /** Preserve the reviewed layout and reject unusable model output before updating the project. */
    public static function replacement(array $original, array $reply, string $source): array
    {
        if (!is_string($reply['title'] ?? null) || !is_string($reply['summary'] ?? null)) {
            throw new InvalidArgumentException('大纲内容格式有误');
        }
        $evidence = $source."\n".$original['title']."\n".$original['summary'];
        $title = PptStandardCopy::line($reply['title'], $evidence, 100);
        $summary = PptStandardCopy::line($reply['summary'], $evidence, 500);
        if ($title === '' || ($summary === '' && trim($reply['summary']) !== '')) {
            throw new InvalidArgumentException('大纲内容格式有误');
        }
        return array_replace($original, ['title'=>$title, 'summary'=>$summary]);
    }
}
