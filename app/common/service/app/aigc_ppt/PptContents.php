<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Presenton outline_utils reserves TOC slots and numbers entries after outline review. */
final class PptContents
{
    public static function reserved(int $total, bool $cover): int
    {
        $first = (int)ceil(($total - (int)$cover) / 10);
        return (int)ceil(($total - $first) / 10);
    }

    public static function prepare(array $rows, bool $cover, ?int $target, string $language): array
    {
        $offset = (int)$cover;
        $entries = array_slice($rows, $offset);
        if (!$entries) return [];
        $count = $target === null ? (int)ceil(count($entries) / 10) : self::reserved(max($target, count($rows)), $cover);
        $count = max(1, min(count($entries), $count));
        $chinese = str_starts_with(strtolower($language), 'chinese')
            || (str_starts_with(strtolower($language), 'auto') && preg_match('/\p{Han}/u', $entries[0]['title']));
        $heading = $chinese ? (str_contains($language, 'Traditional') ? '目錄' : '目录') : 'Table of Contents';
        $position = 0;
        $pages = [];
        for ($i = 0; $i < $count; ++$i) {
            $size = intdiv(count($entries), $count) + (int)($i < count($entries) % $count);
            $lines = [];
            foreach (array_slice($entries, $position, $size) as $entry) {
                $number = $offset + $count + ++$position;
                // The reviewed outline contract stores up to 500 characters per summary.
                $lines[] = $number.'. '.mb_substr($entry['title'], 0, intdiv(500, $size) - 5);
            }
            $pages[] = ['title'=>$heading, 'summary'=>implode("\n", $lines), 'layout'=>'list'];
        }
        return $pages;
    }
}
