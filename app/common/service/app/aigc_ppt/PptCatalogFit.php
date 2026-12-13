<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Match the authored components' capacity to the evidence in the reviewed slide. */
final class PptCatalogFit
{
    /** English character limits alone cannot prevent CJK titles from colliding with the next flex item. */
    public static function fitHeadings(array $layout): array
    {
        return PptCatalogSlide::mapLayout($layout, static function (array $node): array {
            if ($node['type'] !== 'text' || !empty($node['decorative'])
                || !preg_match('/(?:^|_)(?:title|heading|headline)(?:_text)?$/iD', $node['name'] ?? '')) return $node;
            $text = trim(implode('', array_column($node['runs'] ?? [], 'text')));
            if (!preg_match('/[\p{Han}\p{Hangul}\p{Hiragana}\p{Katakana}]/u', $text)) return $node;
            $width = (float)($node['size']['width'] ?? 0);
            $height = (float)($node['size']['height'] ?? 0);
            $base = (float)($node['font']['size'] ?? 0);
            $largest = $base;
            foreach ($node['runs'] as $run) $largest = max($largest, (float)($run['font']['size'] ?? 0));
            if ($width <= 0 || $height <= 0 || $largest < 16 || $largest > 600) return $node;
            $lines = array_map(static fn($s)=>mb_strwidth($s)/2, preg_split('/\R/u', $text));
            $lineHeight = (float)($node['font']['line_height'] ?? 1.15);
            if ($lineHeight <= 0 || $lineHeight > 3) return $node;
            $spacing = max(0, (float)($node['font']['letter_spacing'] ?? 0));
            // Latin display fonts sometimes use a line height below one em.
            // Chinese fallback glyphs need a full em when the title wraps.
            if ($lineHeight < 1 && (count($lines) > 1 || max($lines) * ($largest + $spacing) > $width)) {
                $lineHeight = 1.1;
                $node['font']['line_height'] = $lineHeight;
                foreach ($node['runs'] as &$run) if (isset($run['font'])) $run['font']['line_height'] = $lineHeight;
                unset($run);
            }
            $fits = static function(float $size) use ($width,$height,$lines,$lineHeight,$spacing): bool {
                $columns = floor($width / ($size + $spacing));
                if (!$columns) return false;
                $count = 0;
                foreach ($lines as $length) $count += max(1, (int)ceil($length / $columns));
                return $count * $size * $lineHeight <= $height + 1;
            };
            $size = $largest;
            if (!$fits($size)) {
                for ($size=(int)floor($largest); $size>14 && !$fits($size); --$size) {}
            }
            // Avoid a short second line on compact Han titles. Keep the authored
            // breaks, generous two-line titles and mixed-script headings intact.
            if ($size >= 36 && count($lines) === 1 && preg_match('/^\p{Han}+$/uD', $text)) {
                $capacity = floor($width / ($size + $spacing));
                $length = $lines[0];
                if ($length > $capacity && $length <= 1.5 * $capacity) {
                    $single = floor(0.98 * $width / $length - $spacing);
                    if ($single >= max(24, $size * 2 / 3)) $size = $single;
                }
            }
            if ($size === $largest) return $node;
            $ratio = $size / $largest;
            $scale = static function(array &$font) use ($ratio): void {
                if (isset($font['size'])) $font['size'] = floor($font['size'] * $ratio * 100) / 100;
                if (isset($font['letter_spacing'])) $font['letter_spacing'] = round($font['letter_spacing'] * $ratio, 2);
            };
            if (isset($node['font'])) $scale($node['font']);
            foreach ($node['runs'] as &$run) if (isset($run['font'])) $scale($run['font']);
            unset($run);
            return $node;
        });
    }

    /** Keep the original heading and move only its literal qualifier to the subtitle.
     * A repeated title is not a reason to invent author, date or organisation fields.
     */
    public static function coverSubtitle(array $layout, string $title, string $source): array
    {
        if ($title === '') return $layout;
        $profile = PptCatalogSlide::profile($layout);
        $titleSlot = $profile['title_slot'];
        if (!$titleSlot) return $layout;
        $visibleTitle = '';
        PptCatalogSlide::mapLayout($layout, static function (array $node, string $slot) use ($titleSlot, &$visibleTitle): array {
            if ($slot === $titleSlot) $visibleTitle = trim(implode('', array_column($node['runs'] ?? [], 'text')));
            return $node;
        });
        if ($visibleTitle !== $title) return $layout;
        return PptCatalogSlide::mapLayout($layout, static function (array $node) use ($title, $source): array {
            if ($node['type'] !== 'text' || !empty($node['decorative'])
                || !preg_match('/^(?:(?:.*_)?sub_?title(?:_text)?|supporting_paragraph|summary)$/iD', $node['name'] ?? '')) return $node;
            $raw = implode('', array_column($node['runs'] ?? [], 'text'));
            $copy = trim($raw);
            if (!str_starts_with($copy, $title)) return $node;
            $rest = trim(mb_substr($copy, mb_strlen($title)));
            if ($rest !== '') {
                if (!str_contains($source, $copy) || !preg_match('/^(?:（([^（）]+)）|\(([^()]+)\)|[：:—–]\s*(.+))$/uD', $rest, $m)) return $node;
                $rest = trim(end($m));
                if ($rest === '') return $node;
            }
            // Slice the original runs so emphasis on the qualifier is preserved.
            $start = $rest === '' ? mb_strlen($copy) : mb_strpos($copy, $rest, mb_strlen($title));
            $start += mb_strlen($raw) - mb_strlen(ltrim($raw));
            $end = $start + mb_strlen($rest);
            $offset = 0;
            foreach ($node['runs'] as &$run) {
                $value = $run['text'] ?? '';
                $length = mb_strlen($value);
                $left = max(0, $start - $offset);
                $run['text'] = mb_substr($value, $left, max(0, min($length, $end - $offset) - $left));
                $offset += $length;
            }
            unset($run);
            return $node;
        });
    }

    /** Use some of a blank description's height for the adjacent short heading.
     * Preserve the two editable boxes, their overall height and the flex gap.
     */
    public static function sparseSteps(array $layout): array
    {
        return PptCatalogSlide::mapLayout($layout, static function (array $node): array {
            if ($node['type'] !== 'flex' || !array_is_list($node['children'] ?? []) || ($node['direction'] ?? '') !== 'column'
                || count($node['children'] ?? []) !== 2) return $node;
            [$heading,$detail] = $node['children'];
            if (($heading['type'] ?? '') !== 'text' || ($detail['type'] ?? '') !== 'text'
                || !empty($heading['decorative']) || !empty($detail['decorative'])
                || !preg_match('/^(step|stage)_heading$/iD', $heading['name'] ?? '', $parts)
                || strtolower($detail['name'] ?? '') !== strtolower($parts[1]).'_description'
                || trim(implode('', array_column($detail['runs'] ?? [], 'text'))) !== '') return $node;
            $label = trim(implode('', array_column($heading['runs'] ?? [], 'text')));
            $size = (float)($heading['font']['size'] ?? 0);
            $line = (float)($heading['font']['line_height'] ?? 1.2);
            $height = (float)($heading['size']['height'] ?? 0);
            $spare = (float)($detail['size']['height'] ?? 0);
            $width = (float)($heading['size']['width'] ?? 0);
            if ($size < 10 || $size >= 20 || $height <= 0 || $line < 0.8 || $line > 2
                || $label === '' || preg_match('/\R/u', $label)) return $node;
            foreach ($heading['runs'] as $run) if ((float)($run['font']['size'] ?? $size) !== $size) return $node;
            $spacing = max(0, (float)($heading['font']['letter_spacing'] ?? 0));
            $target = floor(min(24, $width / max(1, mb_strwidth($label) * 0.6) - $spacing, ($height + $spare / 2) / $line));
            if ($target < 20) return $node;
            $delta = max(0, ceil($target * $line) - $height);
            if ($spare - $delta < 16) return $node;
            $heading['size']['height'] = $height + $delta;
            $detail['size']['height'] = $spare - $delta;
            $heading['font']['size'] = $target;
            foreach ($heading['runs'] as &$run) {
                if (isset($run['font']['size'])) $run['font']['size'] = $target;
            }
            unset($run);
            $node['children'] = [$heading, $detail];
            return $node;
        });
    }

    public static function steps(array $outline, array $passages): array
    {
        $body = ($outline['summary'] ?? '')."\n".($outline['title'] ?? '');
        $found = [];
        foreach ($passages as $line) {
            if (!str_contains($body, $line) || !preg_match('/^([^：:]{2,80})[：:]\s*(.+)$/u', $line, $m)) continue;
            if (!preg_match('/工作|步骤|步驟|事项|任务|任务清单|举措|安排|actions?|tasks?|steps?|priorities/i', $m[1])) continue;
            $items = preg_split('/\s*(?:[、，,；;]|\band\b)\s*/iu', preg_replace('/[。.!！]+$/u', '', $m[2]));
            if (count($items) < 2 || count($items) > 10 || array_filter($items, static fn(string $s): bool =>
                mb_strlen($s) < 2 || mb_strlen($s) > 60)) continue;
            $found[] = $items;
        }
        return count($found) === 1 ? $found[0] : [];
    }

    public static function stepArray(array $schema): bool
    {
        if (($schema['type'] ?? '') !== 'array') return false;
        $keys = json_encode($schema['items']['properties'] ?? []);
        return preg_match('/"(?:step|stage)_(?:heading|description|marker|number|index)"/i', $keys) === 1;
    }

    public static function fitStepCount(array $schema, int $count): array
    {
        if (!$count) return $schema;
        if (self::stepArray($schema) && $count <= ($schema['maxItems'] ?? 10)) {
            $schema['minItems'] = $schema['maxItems'] = $count;
        }
        foreach ($schema['properties'] ?? [] as $key=>$field) $schema['properties'][$key] = self::fitStepCount($field, $count);
        return $schema;
    }

    /** A partially populated provider response still needs one editable group per source action. */
    public static function stepItems(array $content, array $schema, array $steps): array
    {
        foreach ($schema['properties'] ?? [] as $key=>$field) {
            if (self::stepArray($field) && count($steps) <= ($field['maxItems'] ?? 10)) {
                $items = is_array($content[$key] ?? null) && array_is_list($content[$key]) ? $content[$key] : [];
                $content[$key] = array_pad(array_slice($items, 0, count($steps)), count($steps), []);
            } elseif (isset($field['properties'])) {
                $child = self::stepItems(is_array($content[$key] ?? null) ? $content[$key] : [], $field, $steps);
                if ($child) $content[$key] = $child;
            }
        }
        return $content;
    }
}
