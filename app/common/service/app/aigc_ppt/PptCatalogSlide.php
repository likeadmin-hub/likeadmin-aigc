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
        $name = (string)$layout['id'];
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
            if (preg_match('/^(?:(?:primary|top|intro|slide|main|section|cover|page)_)?(?:title|headline|main_heading|slide_heading|page_heading)(?:_text)?$/i', $field['name'])) {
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

    /** Slot-based contract used by workers that already loaded the previous generation pipeline. */
    public static function prompt(array $options, array $outline, int $page, array $profile, string $evidence, int $images, array $passages = []): array
    {
        $slots = [];
        foreach ($profile['fields'] as $field) {
            if ($field['id'] === $profile['title_slot']) continue;
            if ($field['type'] === 'image') {
                if ($images <= 0) continue;
                $images--;
            }
            $slots[] = $field;
        }
        return [
            'system'=> PptStandardCopy::RULES."\n".($passages ? PptSourcePassages::RULES."\n" : '').<<<'PROMPT'
Fill the editable content slots of one already selected presentation layout. Return exactly one JSON object with this shape: {"values":{"slot-id":"content"},"notes":"optional speaker notes"}. Replace slot-id with each literal id from slots, such as slot-5. The slide title is already assigned. Write actual audience-facing copy, not instructions to the slide maker. Follow the selected language. Use only supported claims and do not invent figures, benchmarks, quotations or sources. Enforce each field's maximum character length. For text return a string; for text-list return a string array. If an image slot is supplied, return a short English visual brief that depicts the subject, avoids rendered text and distinguishes speculative appearance from a fact. For a native chart return an object with categories (strings) and series (objects with name and numeric values arrays). Copy the exact source headers and categories. For a table return an array of original source rows including headings. Omit a chart or table when the materials lack the necessary facts. For an infographic return either a sourced numeric value or an array of items with heading, description and optional short focus or sourced numeric value. Values are plain data and must never include markup, code or URLs.
PROMPT,
            'content'=>json_encode([
                'page'=>$page+1, 'layout'=>$profile['description'], 'outline'=>$outline,
                'language'=>$options['language'] ?? '', 'tone'=>$options['tone'] ?? '',
                'instructions'=>$options['instructions'] ?? '', 'slots'=>$slots, 'source'=>$evidence, 'source_passages'=>$passages,
            ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ];
    }

    public static function contentPrompt(array $schema, array $options, array $outline, int $page, string $evidence, int $images, array $passages): array
    {
        if ($passages) {
            $schema = self::evidenceCapacity($schema);
            $steps = PptCatalogFit::steps($outline, $passages);
            $schema = PptCatalogFit::fitStepCount($schema, count($steps));
        }
        // Presenton adds a speaker note to the page contract. A short source takes
        // precedence over the usual minimum length. Never pad it with new claims.
        $schema['properties']['__speaker_note__'] = [
            'type'=>'string', 'minLength'=>$passages ? 0 : 100, 'maxLength'=>500,
            'description'=>'Speaker note for this slide only. Use the supplied facts. Leave empty if unsupported.',
        ];
        if (!in_array('__speaker_note__', $schema['required'] ?? [], true)) $schema['required'][] = '__speaker_note__';
        $language = $options['language'] ?? 'auto';
        if (in_array(strtolower($language), ['','auto','auto-detect','auto (english)'], true)) $language = 'auto-detect from the slide content and use the same language as the slide content';
        $system = PptStandardPrompts::upstream('slide', [
            '{markdown_emphasis_rules}'=>'Use Markdown bold or italic for important words. Editable text runs preserve the emphasis.',
            '{user_instructions}'=>empty($options['instructions']) ? '' : "# User Instructions:\n".$options['instructions'],
            '{tone_instructions}'=>empty($options['tone']) ? '' : "# Tone Instructions:\nMake slide as ".$options['tone']." as possible.",
            '{verbosity_instructions}'=>"# Verbosity Instructions:\nMake slide as ".($options['verbosity'] ?? 'standard')." as possible.",
            '{output_fields_instructions}'=>"# Output Fields:\nFollow this response schema exactly: ".json_encode($schema,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
        ]);
        $number = $page + 1;
        $brief = PptCatalogStructure::markdown($outline);
        $source = $evidence === '' ? '' : "\n# Supplied evidence\n".$evidence;
        return ['system'=>$system."\n".PptStandardCopy::RULES,
            'content'=>"# Current Date and Time:\n".date('Y-m-d H:i:s')."\n\n# Icon Query And Image Prompt Language:\nEnglish"
                ."\n\n# Slide Language:\n{$language}\n\n# Slide Number:\n{$number}\n\n# SLIDE CONTENT: START\n{$brief}\n# SLIDE CONTENT: END"
                .$source."\nRemaining automatic image slots: ".$images,
            'schema'=>$schema];
    }

    /** Sparse source material may fill fewer cards or use shorter copy than a template sample. */
    private static function evidenceCapacity(array $schema): array
    {
        unset($schema['minLength'], $schema['minItems']);
        foreach ($schema['properties'] ?? [] as $key=>$field) $schema['properties'][$key] = self::evidenceCapacity($field);
        if (isset($schema['items'])) $schema['items'] = self::evidenceCapacity($schema['items']);
        return $schema;
    }

    /** Keep the rendered slot IDs and group paths so the reviewer can distinguish repeated cards. */
    public static function reviewFields(array $layout, array $profile): array
    {
        $fields = [];
        self::mapLayout($layout, static function (array $node, string $id, string $path) use (&$fields, $profile): array {
            $field = $profile['fields'][$id] ?? [];
            if (!$field || $id === $profile['title_slot'] || isset($node['_step_ordinal'])) return $node;
            if (in_array($field['type'], ['text','chart'], true)) {
                $fields[$id] = $field + ['path'=>$path,'draft'=>$node['_generated_value'] ?? null];
            }
            return $node;
        });
        return $fields;
    }

    public static function fill(array $layout, array $profile, array $outline, array $response, string $evidence, int $images, array $passages = [], array $reviewed = []): array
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
        $layout = self::mapLayout($layout, static function (array $element, string $slot) use ($profile, $values, $reviewed, $evidence, $passages, $exhibits, $dataSlots, $title, $subtitle, $cover, $hasPlannedCoverImage, &$bodyUsed, &$figures, &$images): array {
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
                    $copy = $slot === $profile['title_slot'] ? $title : ($reviewed[$slot] ?? self::line($value, $evidence, $field['max'], $passages, $field['name']));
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
            'notes'=>$reviewed['notes'] ?? self::line($response['__speaker_note__'] ?? $response['notes'] ?? null, $evidence, 960, $passages),
            'presenton_layout'=>PptCatalogDataCards::complete($layout, $outline, $evidence), 'figures'=>$figures,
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

    private static function line(mixed $value, string $evidence, int $max, array $passages = [], string $field = ''): string
    {
        return PptStandardCopy::line(PptSourcePassages::slot($value, $passages, $max, $field), $evidence, $max);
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
