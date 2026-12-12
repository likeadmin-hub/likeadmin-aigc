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
                if ($sentence !== '' && mb_strlen($sentence) <= 1500) $entries[] = $sentence;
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
            if ($entry === '' || mb_strlen($entry) > 1500) continue;
            $length += mb_strlen($entry);
            if ($length > 16000 || count($passages) >= 400) break;
            $passages['@'.(count($passages) + 1)] = $entry;
        }
        return $passages;
    }

    public static function resolve(mixed $value, array $passages, int $max): string
    {
        if (!is_string($value)) return '';
        if (!$passages) return $value;
        $resolved = [];
        $normalize = static fn(string $s): string => (string)preg_replace('/[。.!！?？]+$/u', '', trim($s));
        $lookup = array_map($normalize, $passages);
        foreach (self::sentences($value) as $sentence) {
            $refs = preg_match('/^@\d+(?:[\s,，、]+@\d+)*$/uD', $sentence)
                ? preg_split('/[\s,，、]+/u', $sentence) : [array_search($normalize($sentence), $lookup, true)];
            foreach ($refs as $ref) {
                if ($ref === false || !isset($passages[$ref])) continue;
                $line = $passages[$ref];
                if (mb_strlen(implode("\n", [...$resolved, $line])) <= $max) $resolved[$ref] = $line;
            }
        }
        return implode("\n", $resolved);
    }

    private static function sentences(string $value): array
    {
        return array_map('trim', preg_split('/(?<=[。！？!?])|(?<=\.)\s+|\R/u', trim($value), -1, PREG_SPLIT_NO_EMPTY) ?: []);
    }
}
