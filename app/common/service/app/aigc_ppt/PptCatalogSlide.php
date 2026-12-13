<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Fill the content of a versioned Template V2 layout without changing its geometry. */
final class PptCatalogSlide
{
    public const FORMAT = 'presenton-v2';

    public static function profile(array $layout): array
    {
        $fields = [];
        $textPaths = [];
        self::mapLayout($layout, static function (array $element, string $slot, string $path) use (&$fields, &$textPaths): array {
            $type = $element['type'] ?? '';
            if (!empty($element['decorative'])) return $element;
            $name = (string)($element['name'] ?? '');
            $field = ['id'=>$slot, 'type'=>$type, 'name'=>$name];
            $data = $element['data'] ?? [];
            if ($type === 'text') {
                $field['max'] = max(1, min(450, (int)($element['max_length'] ?? 120)));
                $textPaths[$slot] = $path.'.runs.0.text';
            } elseif ($type === 'text-list') {
                $field['max'] = max(1, min(220, (int)($element['max_item_length'] ?? 110)));
                $field['count'] = max(1, min(10, (int)($element['max_items'] ?? count($element['items'] ?? []) ?: 3)));
            } elseif ($type === 'image' && empty($element['is_icon'])) {
                $width = (float)($element['size']['width'] ?? 1);
                $height = max(1.0, (float)($element['size']['height'] ?? 1));
                $field['ratio'] = self::ratio($width / $height);
            } elseif ($type === 'chart') {
                $field['chart_type'] = (string)($element['chart_type'] ?? 'bar');
            } elseif ($type === 'infographic' && is_array($data)) {
                $field['kind'] = (string)($data['type'] ?? '');
                $field['count'] = count($data['items'] ?? []);
            } elseif ($type !== 'table') {
                return $element;
            }
            $fields[$slot] = $field;
            return $element;
        });
        $types = array_column($fields, 'type');
        $name = (string)($layout['id'] ?? '');
        $description = (string)($layout['description'] ?? '');
        $role = match (true) {
            preg_match('/(?:^|[_-])(?:closing|thanks|thank_you|q_and_a|qa|end)(?:[_-]|$)/i', $name) === 1 => 'closing',
            preg_match('/(?:^|[_-])(?:agenda|toc|table_of_contents)(?:[_-]|$)/i', $name) === 1 => 'toc',
            preg_match('/(?:^|[_-])(?:cover|title_slide|opening)(?:[_-]|$)/i', $name) === 1
                || preg_match('/^(?:a |minimal |branded )?(?:cover|title slide)\b/i', $description) === 1 => 'cover',
            default => 'content',
        };
        $kind = match (true) {
            in_array('chart', $types, true) => 'chart',
            in_array('table', $types, true) => 'table',
            $role === 'cover' => 'cover',
            preg_match('/comparison|compare|versus/i', $name) === 1 => 'compare',
            preg_match('/timeline|process|roadmap|step_sequence/i', $name) === 1 => 'timeline',
            default => 'list',
        };
        $title = '';
        foreach ($fields as $field) {
            if ($field['type'] !== 'text') continue;
            if (preg_match('/^(?:(?:primary|top|intro|slide|main|section|cover|page)_)?(?:title|headline|heading)(?:_text)?$/i', $field['name'])) {
                $title = $field['id'];
                break;
            }
        }
        return [
            'id'=>$name, 'description'=>mb_substr($description, 0, 200), 'role'=>$role, 'layout'=>$kind,
            'fields'=>$fields, 'title_slot'=>$title, 'title_path'=>$textPaths[$title] ?? '',
            'images'=>count(array_filter($fields, static fn(array $field): bool => $field['type'] === 'image')),
        ];
    }

    /** Mirror stream_presentation: write one page from the reviewed Markdown and the selected schema. */
    public static function generate(array $layout, array $contract, array $options, array $outline, int $page, string $source, callable $generate): array
    {
        $run = $options['standard_run'] ?? [];
        $review = $run['reviewed_edits'][$page] ?? '';
        $remaining = max(0, (int)($options['auto_images']['limit'] ?? 0) - count($run['assets'] ?? []));
        $figures = $layout['figures'] ?? [];
        unset($layout['figures']);
        $messages = self::contentPrompt($contract['schema'], $options, $outline, $page);
        $raw = $messages ? $generate($messages) : [];
        if (isset($options['template']['native_pack'])) {
            $layout = self::mapLayout($layout, static function (array $node, string $slot) use ($raw): array {
                if (array_key_exists($slot, $raw)) $node['_generated_value'] = $raw[$slot];
                return $node;
            });
        } elseif ($messages) {
            $layout = PptTemplateContent::hydrate($layout, $raw, $contract);
        }

        // Evidence is a local publication check. Neither a model draft nor another page is a source.
        $material = trim($source."\n".$review);
        $sourcePassages = PptSourcePassages::collect($options, $source, $review);
        $references = PptCatalogCopyReview::passages($sourcePassages, $material);
        $passages = PptCatalogCopyReview::forPage($references, $outline, $material);
        if (!$passages && $sourcePassages) {
            // No scoped evidence. Keep the approved title and media slots, never borrow another page's facts.
            $layout = self::mapLayout($layout, static function (array $node): array {
                if (in_array($node['type'] ?? '', ['text','text-list','infographic'], true)) unset($node['_generated_value']);
                return $node;
            });
            $raw = [];
        }
        $instructions = $options['instructions'] ?? '';
        $evidence = trim($material."\n".$instructions);
        $readings = [];
        if ($passages && PptStandardEvidence::tables($outline['summary'] ?? '')) {
            $scope = PptSourceExhibits::pageSource($outline, $source);
            $readings = array_intersect_key(PptCatalogCopyReview::readings($scope), array_flip($passages));
        }
        $slide = self::fill($layout, self::profile($layout), $outline, $raw, $evidence, $remaining, $passages, $readings);
        if ($figures) array_push($slide['figures'], ...$figures);
        // Bind only explicitly requested paired data, inside the selected layout. Never choose another template.
        $pair = PptSourceExhibits::pair($outline, $source, $instructions);
        if ($pair) $slide['presenton_layout'] = PptSourceExhibits::bind($slide['presenton_layout'], $pair);
        $slide['layout_id'] = $layout['id'];
        $slide['layout'] = $outline['layout'] ?? $slide['layout'];
        return $slide;
    }

    public static function contentPrompt(array $schema, array $options, array $outline, int $page, ?string $now = null): array
    {
        if (empty($schema['properties'])) return [];
        $schema['properties']['__speaker_note__'] = [
            'type'=>'string', 'minLength'=>100, 'maxLength'=>500, 'description'=>'Speaker note for the slide',
        ];
        if (!in_array('__speaker_note__', $schema['required'] ?? [], true)) $schema['required'][] = '__speaker_note__';
        // /prepare clears the upload language so edits in the reviewed outline take precedence.
        $options['language'] = '';
        return PptPresentonRequest::slide($schema, $options, PptCatalogStructure::markdown($outline, $options['single_heading_breaks'] ?? []), $page, $now ?? date('Y-m-d H:i:s'));
    }

    public static function fill(array $layout, array $profile, array $outline, array $response, string $evidence, int $images, array $passages = [], array $readings = []): array
    {
        $values = is_array($response['values'] ?? null) ? $response['values'] : array_intersect_key($response, $profile['fields']);
        $layout = self::mapLayout($layout, static function (array $element, string $slot) use (&$values): array {
            if (array_key_exists('_generated_value', $element)) {
                $values[$slot] = PptTemplateContent::slotValue($element['type'], $element['_generated_value']);
                unset($element['_generated_value']);
            }
            return $element;
        });
        $subtitle = PptStandardCopy::line($outline['summary'] ?? '', $evidence, 200);
        $title = PptStandardCopy::outline($outline, $evidence)['title'];
        $dataSlots = array_count_values(array_column($profile['fields'], 'type'));
        $exhibits = isset($dataSlots['chart']) || isset($dataSlots['table']) ? PptStandardEvidence::exhibits($outline, $evidence) : [];
        $bodyUsed = false;
        $figures = [];
        $cover = ($outline['layout'] ?? $profile['layout']) === 'cover';
        $hasPlannedCoverImage = $cover && array_filter($profile['fields'], static fn(array $field): bool =>
            $field['type'] === 'image' && self::imageBrief($values[$field['id']] ?? null) !== '');
        $layout = self::mapLayout($layout, static function (array $element, string $slot) use ($profile, $values, $evidence, $passages, $readings, $exhibits, $dataSlots, $title, $subtitle, $cover, $hasPlannedCoverImage, &$bodyUsed, &$figures, &$images): array {
            $field = $profile['fields'][$slot] ?? null;
            $type = $element['type'] ?? '';
            $value = $values[$slot] ?? null;
            if (!$field) {
                // Retain authored shapes and image assets while removing example text from the generated presentation.
                if ($type === 'text') $element['runs'] = self::runs($element['runs'] ?? [], '');
                if ($type === 'text-list') $element['items'] = [];
                return $element;
            }
            if ($type === 'text') {
                $copy = $element['_step_ordinal'] ?? '';
                unset($element['_step_ordinal']);
                if ($copy === '') {
                    $copy = $slot === $profile['title_slot'] ? $title : self::line($value, $evidence, $field['max'], $passages, $field['name'], $readings);
                }
                if ($slot !== $profile['title_slot'] && $copy === '' && !$bodyUsed && $subtitle !== ''
                    && (!$cover || !preg_match('/(?:author|presenter|footer|company|organization|marker|badge|label)/i', $field['name']))
                    && $field['max'] >= 36 && !preg_match('/(?:date|page|index|number)/i', $field['name'])) {
                    // A summary can contain Markdown rows or one cited fact per line. A single
                    // text box should contain only a complete statement that fits its geometry.
                    $lines = explode("\n", $subtitle);
                    foreach ($lines as $line) {
                        if ((count($lines) > 1 && mb_strlen($line) < 6) || preg_match('/^\s*\|.*\|\s*$/u', $line)) continue;
                        $copy = self::line($line, $evidence, $field['max']);
                        if ($copy !== '') break;
                    }
                }
                if ($slot !== $profile['title_slot'] && $copy !== '') $bodyUsed = true;
                $element['runs'] = self::emphasizedRuns($element['runs'] ?? [], $copy, $value);
            } elseif ($type === 'text-list') {
                $items = [];
                foreach (array_slice(is_array($value) ? $value : [], 0, $field['count']) as $item) {
                    $copy = self::line($item, $evidence, $field['max'], $passages, $field['name']);
                    if ($copy !== '') $items[] = self::runs($element['items'][0] ?? [], $copy);
                }
                $element['items'] = $items;
            } elseif ($type === 'image') {
                $brief = self::imageBrief($value);
                if ($brief === '' && $cover && !$hasPlannedCoverImage && !$figures) {
                    $brief = 'Create a concept illustration for the subject of this opening slide: '.$title.'. Keep unspecified details generic.';
                }
                if ($images > 0 && $brief !== '') {
                    $images--;
                    $element['asset_slot'] = $slot;
                    $figures[] = ['id'=>$slot, 'heading'=>$field['name'], 'text'=>$subtitle, 'brief'=>$brief, 'ratio'=>$field['ratio']];
                }
            } elseif ($type === 'chart') {
                $data = self::chart($value, $evidence);
                $requestedType = is_array($value) ? ($value['chartType'] ?? $value['chart_type'] ?? '') : '';
                if (in_array($requestedType, ['area','bar','bubble','donut','horizontal_bar','horizontal_stacked_bar','line','pie','polar_area','radar','scatter','stacked_bar'], true)) {
                    $element['chart_type'] = $requestedType;
                }
                $original = $exhibits['chart'];
                if ($original && $dataSlots['chart'] === 1 && count($data['series']) <= 1) {
                    $data = $original;
                    // PowerPoint's embedded workbook also needs the unit when the source cells carry it.
                    $data['series'][0]['name'] = $data['label'];
                }
                if (($element['chart_type'] ?? '') === 'scatter' && array_filter($data['categories'], static fn(string $v): bool => !is_numeric($v))) {
                    $data = ['categories'=>[], 'series'=>[]];
                }
                unset($element['x_axis_title'], $element['y_axis_title']);
                $element['title'] = $data['label'] ?? '';
                $element['categories'] = $data['categories'];
                $element['series'] = $data['series'];
            } elseif ($type === 'table') {
                $rows = $exhibits['table'] ?: self::table($value, $evidence);
                $element = self::fillTable($element, $rows);
            } elseif ($type === 'infographic') {
                $element['data'] = self::infographic($element['data'], $value, $evidence, $passages);
            }
            return $element;
        });
        return [
            'title'=>$title, 'subtitle'=>'', 'layout'=>$profile['layout'], 'points'=>[], 'rows'=>[], 'chart'=>[],
            'notes'=>self::line($response['__speaker_note__'] ?? $response['notes'] ?? null, $evidence, 500, $passages, 'notes', $readings),
            'presenton_layout'=>$layout, 'figures'=>$figures,
        ];
    }

    public static function mapLayout(array $layout, callable $map): array
    {
        $next = 0;
        $visit = static function (array $element, string $path) use (&$visit, &$next, $map): array {
            if (isset($element['type'])) $element = $map($element, 'slot-'.(++$next), $path);
            foreach (['elements', 'children'] as $children) {
                if (!is_array($element[$children] ?? null)) continue;
                foreach ($element[$children] as $index=>$child) {
                    $element[$children][$index] = $visit($child, "$path.$children.$index");
                }
            }
            if (is_array($element['child'] ?? null)) $element['child'] = $visit($element['child'], $path.'.child');
            return $element;
        };
        foreach ($layout['components'] ?? [] as $index=>$component) {
            $layout['components'][$index] = $visit($component, 'components.'.$index);
        }
        foreach ($layout['elements'] ?? [] as $index=>$element) {
            $layout['elements'][$index] = $visit($element, 'elements.'.$index);
        }
        return $layout;
    }

    private static function line(mixed $value, string $evidence, int $max, array $passages = [], string $field = '', array $readings = []): string
    {
        if (is_string($value) && $passages) {
            $value = str_replace(['**', '__'], '', $value);
            // A supported paraphrase can be kept without asking a second model to rewrite it.
            $literal = PptSourcePassages::slot($value, $passages, $max, $field);
            if ($field === 'notes' && $readings && !PptStandardCopy::numbers($literal)) {
                // Read only the confirmed rows for this page, omitting overlapping column readings.
                $literal = PptCatalogCopyReview::numericCopy(null, $readings, $max);
            } elseif ($literal === '' && $readings) {
                $literal = PptCatalogCopyReview::numericCopy($value, $readings, $max);
            }
            $ref = array_search($literal, $passages, true);
            if (is_string($ref) && $literal !== $value && !PptStandardCopy::numbers($value)) {
                $verified = PptCatalogCopyReview::checked(['text'=>$value, 'refs'=>[$ref]], ['name'=>$field, 'max'=>$max], $passages);
                if ($verified !== '') return $verified;
            }
            $value = $literal;
        }
        return PptStandardCopy::line($value, $evidence, $max);
    }

    private static function runs(array $sample, string $copy): array
    {
        return [array_replace($sample[0] ?? [], ['text'=>$copy])];
    }

    private static function emphasizedRuns(array $sample, string $copy, mixed $raw): array
    {
        if (!is_string($raw) || !preg_match_all('/(\*\*|__|\*|_)([^*_\n]+?)\1/u', $raw, $matches, PREG_SET_ORDER)) return self::runs($sample,$copy);
        $copy = preg_replace('/(\*\*|__|\*|_)([^*_\n]+?)\1/u', '$2', $copy);
        $runs = [];
        foreach ($matches as [, $emphasis, $words]) {
            $offset = strpos($copy, $words);
            if ($offset === false) continue;
            if ($offset > 0) $runs[] = self::runs($sample, substr($copy,0,$offset))[0];
            $run = self::runs($sample,$words)[0];
            $run['font'][strlen($emphasis) === 2 ? 'bold' : 'italic'] = true;
            $runs[] = $run;
            $copy = substr($copy, $offset + strlen($words));
        }
        if ($copy !== '' || !$runs) $runs[] = self::runs($sample,$copy)[0];
        return $runs;
    }

    private static function imageBrief(mixed $value): string
    {
        $brief = is_string($value) ? PptDeck::text($value, 400) : '';
        return preg_match('~https?://|<[^>]+>~i', $brief) ? '' : $brief;
    }

    private static function ratio(float $aspect): string
    {
        return match (true) {
            $aspect >= 1.633 => '16:9',
            $aspect >= 1.414 => '3:2',
            $aspect >= 1.155 => '4:3',
            $aspect >= 0.866 => '1:1',
            $aspect >= 0.707 => '3:4',
            $aspect >= 0.612 => '2:3',
            default => '9:16',
        };
    }

    private static function chart(mixed $value, string $evidence): array
    {
        $empty = ['categories'=>[], 'series'=>[]];
        if (!is_array($value) || !is_array($value['categories'] ?? null) || !is_array($value['series'] ?? null)) return $empty;
        $categories = array_values(array_slice($value['categories'], 0, 14));
        if (count($categories) < 2 || array_filter($categories, static fn(mixed $v): bool => !is_string($v) || trim($v) === '')) return $empty;
        $series = [];
        foreach (array_slice($value['series'], 0, 6) as $row) {
            if (!is_array($row) || !is_string($row['name'] ?? null) || !is_array($row['values'] ?? null)
                || count($row['values']) !== count($categories)
                || array_filter($row['values'], static fn(mixed $v): bool => !is_numeric($v) || !is_finite((float)$v))) return $empty;
            $series[] = ['name'=>PptDeck::text($row['name'], 65), 'values'=>array_map('floatval', array_values($row['values']))];
        }
        if (!$series) return $empty;
        if (PptStandardEvidence::hasSourceTable($evidence)) {
            return PptStandardEvidence::sourceSeries(array_column($series, 'name'), $categories, $evidence) ?: $empty;
        }
        $points = array_map(static fn(string $label, float $n): array => ['label'=>$label, 'value'=>$n], $categories, $series[0]['values']);
        $data = ['chart'=>$points, 'series'=>$series];
        if (PptStandardEvidence::issue($data, 'chart', $evidence) !== '') {
            if (count($series) > 1 || PptStandardEvidence::issue(['chart'=>$points], 'chart', $evidence) !== '') return $empty;
            if (!str_contains($evidence, $series[0]['name'])) $series[0]['name'] = '';
        }
        return ['categories'=>$categories, 'series'=>$series];
    }

    private static function table(mixed $value, string $evidence): array
    {
        if (is_array($value) && array_is_list($value) && count($value) >= 2 && count($value) <= 13) {
            $valid = true;
            foreach ($value as $row) {
                if (!is_array($row) || !array_is_list($row) || count($row) < 2 || count($row) > 9
                    || array_filter($row, static fn(mixed $cell): bool => !is_string($cell))) $valid = false;
            }
            if ($valid && PptStandardEvidence::issue(['rows'=>$value], 'table', $evidence) === '') return $value;
        }
        return [];
    }

    public static function fillTable(array $element, array $rows): array
    {
        $element['columns'] = self::cells($element['columns'] ?? [], $rows[0] ?? []);
        $styles = $element['rows'] ?? [];
        $element['rows'] = [];
        foreach (array_slice($rows, 1) as $i=>$row) {
            $sourceStyle = $styles[$i] ?? end($styles) ?: [];
            $rowStyles = $sourceStyle['cells'] ?? $sourceStyle;
            $cells = self::cells($rowStyles, $row);
            $element['rows'][] = isset($sourceStyle['cells']) ? array_replace($sourceStyle, ['cells'=>$cells]) : $cells;
        }
        return $element;
    }

    private static function cells(array $sample, array $row): array
    {
        return array_map(static function (string $value, int $index) use ($sample): array {
            $style = $sample[$index] ?? $sample[0] ?? [];
            return array_replace($style, ['runs'=>self::runs($style['runs'] ?? [], $value)]);
        }, $row, array_keys($row));
    }

    private static function infographic(array $sample, mixed $value, string $evidence, array $passages): array
    {
        if (isset($sample['items'])) {
            $items = [];
            foreach (array_slice(is_array($value) ? $value : [], 0, count($sample['items'])) as $index => $row) {
                if (!is_array($row)) continue;
                $item = $sample['items'][$index] ?? [];
                foreach (['heading', 'description', 'focus'] as $field) {
                    if (isset($item[$field])) $item[$field] = self::line($row[$field] ?? null, $evidence, 110, $passages);
                }
                if (isset($item['value'])) $item['value'] = self::sourcedNumber($row['value'] ?? null, $evidence, $item['heading'] ?? '');
                if (!empty($item['heading']) || !empty($item['description'])) $items[] = $item;
            }
            $sample['items'] = $items;
        }
        if (isset($sample['value'])) $sample['value'] = self::sourcedNumber($value, $evidence, '');
        return $sample;
    }

    private static function sourcedNumber(mixed $value, string $evidence, string $label): ?float
    {
        if ($label === '' || !is_numeric($value) || !is_finite((float)$value)) return null;
        $pair = ['chart'=>[['label'=>$label, 'value'=>(float)$value]]];
        return PptStandardEvidence::issue($pair, 'chart', $evidence) === '' ? (float)$value : null;
    }
}
