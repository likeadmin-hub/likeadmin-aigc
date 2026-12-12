<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

final class PptOutlineReview
{
    /** Preserve the reviewed layout and reject unusable model output before updating the project. */
    /** Distinct pages may legitimately share a section heading. */
    public static function incomplete(array $pages, bool $cover): array
    {
        $issues = [];
        $seen = [];
        foreach ($pages as $i=>$page) {
            $key = $page['title']."\n".$page['summary'];
            if ($page['title'] === '' || ($page['summary'] === '' && ($i !== 0 || !$cover)) || isset($seen[$key])) {
                $issues[] = $i;
            }
            $seen[$key] = true;
        }
        return $issues;
    }

    /** An incomplete model reply can still be reviewed and corrected without regenerating valid pages. */
    public static function reviewable(array $pages, array $repaired, array $issues, callable $project, string $language): array
    {
        $whole = count($repaired) === count($pages);
        $partial = count($repaired) === count($issues);
        foreach ($issues as $offset=>$i) {
            $raw = $whole ? ($repaired[$i] ?? null) : ($partial ? ($repaired[$offset] ?? null) : null);
            if (is_array($raw)) {
                $candidate = $project($raw, $i);
                foreach (['title','summary'] as $key) {
                    if ($candidate[$key] !== '') $pages[$i][$key] = $candidate[$key];
                }
            }
            if ($pages[$i]['title'] === '') {
                $first = trim(explode("\n", $pages[$i]['summary'], 2)[0]);
                $pages[$i]['title'] = $first !== '' && mb_strlen($first)<=100 && !str_contains($first,'|') ? $first
                    : (str_starts_with(strtolower($language),'chinese') ? '第 '.($i+1).' 页' : 'Slide '.($i+1));
            }
        }
        return $pages;
    }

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
