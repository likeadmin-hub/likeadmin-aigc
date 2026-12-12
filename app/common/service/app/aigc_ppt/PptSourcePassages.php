<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Source sentences and labeled table cells that Standard can select without rewriting a fact. */
final class PptSourcePassages
{
    public const RULES = 'When source_passages is nonempty, compose titles, summaries, visible text slots and notes exclusively from its entries. Return the literal passage or its reference (for example @3); join multiple references with newlines. Prefer a short source header for a title and complete sentences for body text. Pick only material relevant to this page. Omit a slot if there is nothing to say. Image briefs and native chart/table structures keep their usual format.';

    public static function collect(array $options, string $source, string $review = ''): array
    {
        $brief = trim((string)($options['original_prompt'] ?? ''));
        $reference = $brief !== '' && str_starts_with($source, $brief) ? trim(substr($source, strlen($brief))) : $source;
        if ($reference === '' && (str_contains($brief, "\n") || mb_strlen($brief) > 100)) $reference = $brief;
        if (trim($reference) === '') return [];
        $language = strtolower($options['language'] ?? '');
        $auto = in_array($language, ['', 'auto', 'auto-detect', 'auto (english)'], true);
        if (!$auto) {
            $han = preg_match('/\p{Han}/u', $reference) && !preg_match('/[ぁ-ゖァ-ヺ]/u', $reference);
            $chinese = str_starts_with($language, 'chinese') && $han;
            $english = $language === 'english' && !$han && preg_match('/\b(?:the|and|with|are|was|is|for)\b/i', $reference);
            if (!$chinese && !$english) return []; // Preserve the requested translation path.
        }
        $entries = [];
        if ($brief !== '' && !str_contains($brief, "\n") && mb_strlen($brief) <= 100) $entries[] = $brief;
        $material = trim($reference."\n".$review);
        foreach (preg_split('/\R/u', $material) ?: [] as $line) {
            if (str_contains($line, '|') || str_contains($line, "\t")) continue;
            foreach (self::sentences($line) as $sentence) {
                if ($sentence !== '' && mb_strlen($sentence) <= 1500 && !self::productionInstruction($sentence)) $entries[] = $sentence;
            }
        }
        foreach (PptStandardEvidence::tables($material) as $table) {
            array_push($entries, ...$table[0]);
            foreach (array_slice($table, 1) as $row) {
                $entries[] = $row[0];
                foreach (array_slice($row, 1, null, true) as $column=>$value) {
                    if ($row[0] !== '' && $value !== '') $entries[] = $row[0].' · '.$table[0][$column].' '.$value;
                }
            }
        }
        // Keep the prompt bounded even for a large attachment.
        $passages = [];
        $length = 0;
        foreach (array_unique($entries) as $entry) {
            if ($entry === '' || mb_strlen($entry) > 1500 || self::productionInstruction($entry)) continue;
            $length += mb_strlen($entry);
            if ($length > 16000 || count($passages) >= 400) break;
            $passages['@'.(count($passages) + 1)] = $entry;
        }
        return $passages;
    }

    public static function forPage(array $passages, array $outline): array
    {
        if (!$passages) return [];
        $reviewed = trim($outline['title']."\n".($outline['summary'] ?? ''));
        $relevant = array_filter($passages, static fn(string $line): bool => str_contains($reviewed, $line));
        // Older drafts and user edits can contain a paraphrase rather than a source reference.
        return $relevant ?: $passages;
    }

    /** Render a supported phrase into the selected field, keeping factual body copy verbatim. */
    public static function slot(mixed $value, array $passages, int $max, string $name): string
    {
        $exact = self::resolve($value, $passages, $max);
        if ($exact !== '' || !$passages || !is_string($value) || trim($value) === '' || self::productionInstruction($value)) return $exact;
        $label = (bool)preg_match('/heading|title|label|eyebrow|caption/i', $name);
        $value = trim(strip_tags(str_replace(['**', '__'], '', $value)));
        $numbers = PptStandardCopy::numbers($value);
        $explicit = [];
        if (preg_match_all('/@\d+/u', $value, $ids)) {
            foreach ($ids[0] as $id) if (isset($passages[$id])) $explicit[$id] = $passages[$id];
            if ($explicit) $passages = $explicit;
        }
        // A numeric description identifies one labeled source cell only if its value is unique
        // on this page. Return the entire original association, never a relabeled number.
        if (!$label && count($numbers) === 1) {
            $matches = array_filter($passages, static fn(string $line): bool => str_contains($line, ' · ')
                && PptStandardCopy::numbers($line) === $numbers && mb_strlen($line) <= $max);
            if (count($matches) === 1) return reset($matches);
        }
        $ranked = [];
        foreach ($passages as $line) {
            $candidates = [$line];
            if ($label) {
                // Source table labels, and items explicitly enumerated after a colon, fit a short heading.
                $parts = explode(' · ', $line, 2);
                if (count($parts) === 2) {
                    $candidates = [$parts[0], preg_replace('/\s+[+-]?[\d.,]+.*$/u', '', $parts[1])];
                } elseif (preg_match('/[:：]\s*([^。.!?！？]+)[。.!?！？]?$/u', $line, $items)) {
                    $candidates = [...$candidates, ...preg_split('/[、，,；;]/u', $items[1])];
                }
            }
            foreach ($candidates as $candidate) {
                $candidate = trim($candidate);
                if ($candidate === '' || mb_strlen($candidate) > $max) continue;
                $sourceNumbers = PptStandardCopy::numbers($candidate);
                if ($numbers && array_diff($numbers, $sourceNumbers)) continue;
                // Compare words in spaced languages and adjacent characters in Chinese/Japanese.
                $tokens = self::tokens($candidate);
                if (!$tokens) continue;
                $hits = 0;
                foreach ($tokens as $token) if (mb_stripos($value, $token) !== false) ++$hits;
                if (!$hits || ($hits < 2 && mb_stripos($value, rtrim($candidate, '。.!！')) === false)) continue;
                $score = $hits / count($tokens);
                if ($score >= 0.55) $ranked[$candidate] = $score;
            }
        }
        if (!$ranked) return '';
        arsort($ranked);
        $scores = array_values($ranked);
        return isset($scores[1]) && $scores[0] === $scores[1] ? '' : (string)array_key_first($ranked);
    }

    private static function tokens(string $text): array
    {
        preg_match_all('/[\p{Latin}\d]+|[\p{Han}\p{Hiragana}\p{Katakana}]+/u', $text, $matches);
        $tokens = [];
        foreach ($matches[0] as $part) {
            if (preg_match('/^[\p{Latin}\d]/u', $part)) $tokens[] = mb_strtolower($part);
            else for ($i = 0; $i < mb_strlen($part)-1; ++$i) $tokens[] = mb_substr($part, $i, 2);
        }
        return array_unique($tokens);
    }

    public static function productionInstruction(string $line): bool
    {
        return (bool)preg_match('~(?:^(?:本?材料|原始资料|原始材料|所给材料)(?:中)?(?:没有给出|未给出|未提供|没有提供)|^(?:请|請|帮我|幫我|please\s+)?(?:制作|製作|生成|撰写|撰寫|设计|設計|create|generate|make|prepare)\s*.{0,30}(?:演示稿|演示文稿|幻灯片|簡報|slides?\b|presentation\b|deck\b)|^(?:只|仅|僅)(?:使用|依据|根據|根据|引用).{0,18}(?:事实|事實|材料|资料|資料|数据|數據)|(?:不需要|不要|不使用|无需|無需).{0,6}(?:外部|额外|額外)?(?:配图|插图|圖片|图片)|^(?:use only|only use)\s+(?:the\s+)?(?:following|supplied|provided|source)\b|^(?:do not|don.t|no)\s+(?:use\s+)?(?:external\s+)?images?\b)~iu', trim($line));
    }

    public static function resolve(mixed $value, array $passages, int $max): string
    {
        if (!is_string($value)) return '';
        if (!$passages) return $value;
        $resolved = [];
        $normalize = static fn(string $s): string => (string)preg_replace('/[。.!！?？]+$/u', '', trim($s));
        $lookup = array_map($normalize, $passages);
        foreach (self::sentences($value) as $sentence) {
            // Providers may wrap a reference in brackets or append explanatory copy. Publish only its source.
            preg_match_all('/(?<![\w@])@\d+(?![\w@])/u', $sentence, $matches);
            $refs = $matches[0] ?: [array_search($normalize($sentence), $lookup, true)];
            foreach ($refs as $ref) {
                if ($ref === false || !isset($passages[$ref])) continue;
                $line = $passages[$ref];
                if (mb_strlen(implode("\n", [...$resolved, $line])) <= $max) $resolved[$ref] = $line;
            }
        }
        return implode("\n", $resolved);
    }

    /** A column label by itself establishes no fact. Prefer a matching original table or source sentence. */
    public static function outlineEvidence(string $summary, string $heading, string $body, array $passages, string $source): string
    {
        if (!$passages) return $summary;
        $tables = PptStandardEvidence::tables($source);
        $labels = [];
        foreach ($tables as $table) $labels = [...$labels,...$table[0],...array_column(array_slice($table,1),0)];
        $lines = array_filter(array_map('trim', explode("\n",$summary)), 'strlen');
        if (array_diff($lines,$labels)) return $summary;

        $matched = [];
        foreach ($tables as $table) {
            $axes = array_unique([...$table[0],...array_column(array_slice($table,1),0)]);
            $tokens = self::tokens(implode(' ', $axes));
            $headingHits = array_intersect(self::tokens($heading),$tokens);
            $bodyLabels = array_filter($axes, static fn(string $v):bool => $v !== '' && mb_stripos($body, $v)!==false);
            if ((count($headingHits)>=2 && preg_match('/比较|比較|对比|對比|对照|比較|compar|contrast|versus/iu',$heading))
                || (count($bodyLabels)>=2 && $headingHits)) $matched[]=$table;
        }
        if (count($matched)===1) {
            $rows=array_map(static fn(array $row):string=>'| '.implode(' | ', $row).' |',$matched[0]);
            array_splice($rows,1,0,['| '.implode(' | ',array_fill(0,count($matched[0][0]),'---')).' |']);
            $markdown=implode("\n",$rows);
            if (mb_strlen($markdown)<=500) return $markdown;
        }

        $candidates = array_filter($passages,static fn(string $line):bool=>!in_array($line,$labels,true)
            && !str_contains($line,' · ') && mb_strlen($line)<=500);
        $headingWords=self::tokens($heading);
        $bodyWords=self::tokens($body);
        $ranks=[];
        foreach ($candidates as $line) {
            $words=self::tokens($line);
            $titleHits=count(array_intersect($words,$headingWords));
            $hits=count(array_intersect($words,$bodyWords));
            if ($titleHits<2 && $hits<3) continue;
            $ranks[$line]=($titleHits*2+$hits)/max(count($words),1);
        }
        arsort($ranks);
        $scores=array_values($ranks);
        return $scores && ($scores[0]>($scores[1]??0)) ? (string)array_key_first($ranks) : '';
    }

    /** Recover dropped or duplicated outline topics from original headers and statements. */
    public static function completeOutline(array $outline, array $raw, array $passages, string $source, bool $cover): array
    {
        if (!$passages) return $outline;
        $topics = [];
        foreach (PptStandardEvidence::tables($source) as $table) {
            foreach ($table[0] as $column=>$heading) {
                if ($heading === '' || mb_strlen($heading) > 90 || isset($topics[$heading])) continue;
                $details = [];
                foreach (array_slice($table, 1) as $row) {
                    if ($column === 0) $details[] = implode(' · ', $row);
                    elseif ($row[$column] !== '') $details[] = $row[0].' · '.$heading.' '.$row[$column];
                }
                $topics[$heading] = implode("\n", $details);
            }
        }
        foreach ($passages as $line) {
            if (mb_strlen($line) <= 90 && mb_strlen($line) > 3 && !str_contains($line, ' · ')) {
                $topics[$line] ??= $line;
            }
        }
        $used = [];
        $missing = [];
        foreach ($outline as $page=>$row) {
            $title = $row['title'];
            if (($page === 0 && $cover) || ($row['summary'] !== '' && !isset($used[$title]))) {
                $used[$title] = true;
            } else $missing[] = $page;
        }
        foreach ($missing as $page) {
            $remaining = array_diff_key($topics, $used);
            if (!$remaining) break;
            $proposed = is_string($raw[$page]['title'] ?? null) ? $raw[$page]['title'] : '';
            $resolved = self::resolve($proposed, $passages, 90);
            $title = isset($remaining[$resolved]) ? $resolved : '';
            // Match literal topic labels before using an uncovered source topic.
            foreach ($remaining as $label=>$summary) {
                if (str_contains($proposed, (string)$label) && mb_strlen((string)$label) > mb_strlen($title)) $title = (string)$label;
            }
            if ($title === '') $title = (string)array_key_first($remaining);
            $used[$title] = true;
            $summary = '';
            foreach (explode("\n", $remaining[$title]) as $line) {
                if (mb_strlen($summary."\n".$line) > 500) break;
                $summary = trim($summary."\n".$line);
            }
            $outline[$page] = PptDeck::outlinePage(['title'=>$title, 'summary'=>$summary]);
        }
        return $outline;
    }

    private static function sentences(string $value): array
    {
        return array_map('trim', preg_split('/(?<=[。！？!?])|(?<=\.)\s+|\R/u', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }
}
