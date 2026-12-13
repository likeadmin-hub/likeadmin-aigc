<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Review editable template text against identified source passages before publishing the page. */
final class PptCatalogCopyReview
{
    public static function passages(array $passages, string $source): array
    {
        if (!$passages) return [];
        foreach (self::readings($source) as $reading=>$cells) {
            if (count($passages) >= 420) break;
            if (!in_array($reading, $passages, true)) $passages['@'.(count($passages)+1)] = $reading;
        }
        return $passages;
    }

    /** Markdown rows do not literally contain the labelled cell passages.
     * Recover those citations only for a complete, unambiguous source matrix.
     */
    public static function forPage(array $passages, array $outline, string $source): array
    {
        if (!$passages) return [];
        $tables = PptStandardEvidence::tables($outline['summary'] ?? '');
        if (!$tables) {
            if (trim($outline['summary'] ?? '') === '') {
                // A title by itself does not cite a table. Do not expand it to unrelated cells or derived readings.
                $title = trim($outline['title']);
                return array_filter($passages, static fn(string $line): bool =>
                    $title !== '' && str_contains($line, $title) && str_contains($source, $line));
            }
            $relevant = PptSourcePassages::forPage($passages, $outline);
            // A cell label inside a longer cited sentence is not a second reference.
            if (count($relevant) === count($passages)) return $relevant;
            foreach ($relevant as $key=>$part) {
                foreach ($relevant as $whole) {
                    if ($part !== $whole && str_contains($whole, $part)) {
                        unset($relevant[$key]);
                        break;
                    }
                }
            }
            return $relevant;
        }
        $literal = self::literalPassages($passages, $outline);
        if (count($tables) !== 1) return $literal;
        $scope = PptSourceExhibits::pageSource($outline, $source);
        $original = PptStandardEvidence::tables($scope);
        if (count($original) !== 1 || ($original !== $tables && $original[0] !== array_map(null, ...$tables[0]))) {
            return $literal;
        }
        $keys = self::readings($scope);
        $keep = array_fill_keys(array_keys($keys), true);
        foreach ($keys as [$cells, $labels]) {
            foreach ([...$cells, ...$labels] as $entry) $keep[$entry] = true;
        }
        return $literal + array_filter($passages, static fn(string $line): bool => isset($keep[$line]));
    }

    /** Keep only complete readings of cited cells when a draft mixes data and unsupported interpretation. */
    public static function numericCopy(?string $draft, array $readings, int $max): string
    {
        // Null requests a factual speaker note containing the page's verified rows.
        $numbers = $draft === null ? null : PptStandardCopy::numbers($draft);
        if ($numbers !== null && count($numbers) < 2) return '';
        $used = $sentences = [];
        foreach ($readings as $reading=>[$cells]) {
            $values = PptStandardCopy::numbers($reading);
            if (count($values) < 2 || ($numbers !== null && array_diff($values, $numbers)) || array_intersect($used, $cells)) continue;
            if (mb_strlen(implode("\n", [...$sentences, $reading])) > $max) continue;
            $sentences[] = $reading;
            array_push($used, ...$cells);
        }
        return implode("\n", $sentences);
    }

    private static function literalPassages(array $passages, array $outline): array
    {
        $text = $outline['title']."\n".$outline['summary'];
        return array_filter($passages, static fn(string $line): bool => str_contains($text, $line));
    }

    /** Group only cited cells and retain non-tabular source statements. */
    public static function summary(array $refs, array $readings, int $max): string
    {
        $keep = array_fill_keys(array_values($refs), true);
        $grouped = [];
        foreach ($readings as $reading=>[$cells,$labels]) {
            if (array_diff_key(array_flip($cells), $keep)) continue;
            $grouped[] = $reading;
            foreach ([...$cells, ...$labels] as $used) unset($keep[$used]);
        }
        return PptSourcePassages::resolve(implode("\n", [...$grouped,...array_keys($keep)]),
            array_values([...$grouped,...array_keys($keep)]), $max);
    }

    public static function readings(string $source): array
    {
        $output = [];
        // Add a complete reading of each row and column. This preserves both axes when the
        // model describes a comparison, including when the source matrix is transposed.
        foreach (PptStandardEvidence::tables($source) as $table) {
            $head = $table[0];
            $rows = array_slice($table, 1);
            if (count($rows) < 1 || count(array_unique($head)) !== count($head)
                || count(array_unique(array_column($rows, 0))) !== count($rows)) continue;
            $readings = [];
            foreach ($rows as $row) {
                foreach (array_slice($row, 1, null, true) as $column=>$value) {
                    if ($value === '' || $head[$column] === '' || $row[0] === '') continue;
                    $cell = $row[0].' · '.$head[$column].' '.$value;
                    $readings['r:'.$row[0]][] = [$head[$column], $value, $cell];
                    $readings['c:'.$head[$column]][] = [$row[0], $value, $cell];
                }
            }
            foreach ($readings as $key=>$pairs) {
                if (count($pairs) < 2) continue;
                $label = substr($key, 2);
                $han = preg_match('/\p{Han}/u', $label.$pairs[0][0]);
                $pieces = array_map(static fn(array $pair): string => $pair[0].($han ? '为' : ' ').$pair[1], $pairs);
                $reading = $label.($han ? '：' : ': ').implode($han ? '，' : ', ', $pieces).($han ? '。' : '.');
                if (mb_strlen($reading) <= 250) $output[$reading] = [array_column($pairs, 2), [$label,$head[0],...array_column($pairs, 0)]];
                if (count($output) >= 400) return $output;
            }
        }
        return $output;
    }

    public static function checked(mixed $entry, array $field, array $passages, array $readings = []): string
    {
        if (!is_array($entry) || !is_string($entry['text'] ?? null) || !is_array($entry['refs'] ?? null)) return '';
        $text = trim(str_replace(['**','__'], '', $entry['text']));
        if ($text === '' || preg_match('~<[^>]+>|https?://~i', $text)) return '';
        $refs = [];
        foreach ($entry['refs'] as $ref) {
            if (!is_string($ref) || !isset($passages[$ref])) return '';
            $refs[$ref] = $passages[$ref];
        }
        if (!$refs) return '';
        $max = $field['max'];
        $literal = PptSourcePassages::resolve($text, $refs, $max);
        if ($literal !== '') {
            // A review consisting exclusively of axis labels loses a verified comparison.
            // Keep the authored reading only when it is present verbatim on this page.
            $draft = is_string($field['draft'] ?? null) ? trim($field['draft']) : '';
            if (isset($readings[$draft]) && mb_strlen($draft) <= $max && in_array($draft, $passages, true)
                && !array_diff(explode("\n", $literal), $readings[$draft][1])) return $draft;
            return $literal;
        }
        $source = implode("\n", $refs);
        if (preg_match('/@\d+/u', $text)) return '';
        if (PptStandardCopy::numbers($text)) {
            // An editor can still transpose two real numbers or turn a count into a rate.
            // Use an original reading for prose, or the scalar from one identified cell.
            if (count($refs) === 1 && preg_match('/(?:value|amount|figure|count)$/i', $field['name'])
                && preg_match('/ · .+\s(\S+(?:\s[^\d\s]+)?)$/u', $source, $cell)
                && $text === $cell[1] && mb_strlen($text) <= $max) return $text;
            return self::summary($refs, $readings, $max);
        }
        // A qualitative causal assertion requires a literal source statement, even after review.
        if (preg_match('/得益于|归功于|归因于|显著|從而|从而|使得|导致|導致|因而|带来|帶來|(?:提高|提升|改善|降低|减少)了|resulted in|led to|thanks to|as a result|significantly/iu', $text)) return '';
        if (!preg_match('/heading|title|label|caption|eyebrow/i', $field['name'])) {
            foreach (['部分','仅在','可能','尚未','不得','限于','只有','仅限','some','might','only','unless'] as $qualifier) {
                if (mb_stripos($source, $qualifier) !== false && mb_stripos($text, $qualifier) === false) return '';
            }
        }
        // A valid reference ID is not sufficient to establish a new actor, mechanism or outcome.
        // Keep grammatical glue and reordering, but require substantive phrases in the cited text.
        $plain = preg_replace('/(?:备有|设有|其中|分别|包括|列入|将会|可以|则为|的是|的一项|的|了|将|是|为|与|在)/u', ' ', $text);
        preg_match_all('/\p{Han}{2,}|[a-zA-Z]{3,}/u', $plain, $terms);
        foreach ($terms[0] as $term) {
            if (mb_stripos($source, $term) !== false) continue;
            if (preg_match('/^[a-z]/i', $term)) {
                if (!in_array(strtolower($term), ['the','and','with','that','are','was','were','for','will','this','also','from','next'], true)) return '';
                continue;
            }
            for ($i = 0; $i < mb_strlen($term)-1; ++$i) {
                if (mb_strpos($source, mb_substr($term, $i, 2)) === false) return '';
            }
        }
        return PptStandardCopy::line($text, $source, $max);
    }
}
