<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Standard message assembly from Presenton 2c232599d. See presenton/ORIGIN.md. */
final class PptPresentonRequest
{
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /** generate_presentation_outlines.py and get_dynamic_models.py. The tenant page cap still applies. */
    public static function outline(string $system, array $options, int $count, bool $auto, string $context, array $previous, string $date): array
    {
        $item = $auto ? 'SlideOutlineModel' : 'SlideOutlineModelWithNSlides';
        $field = $auto
            ? ['description'=>'Audience-facing Markdown content and data for the finished slide; never slide-creation commands, visual/layout configuration, styling notes, or model instructions. Maximum 100 words.']
            : ['description'=>'Audience-facing Markdown content and data for the finished slide. Maximum 100 words.',
                'maxLength'=>1200, 'minLength'=>100];
        $field += ['title'=>'Content','type'=>'string'];
        $slides = ['description'=>'List of slide outlines','items'=>['$ref'=>'#/$defs/'.$item],'maxItems'=>$count];
        if (!$auto) $slides['minItems'] = $count;
        $schema = [
            '$defs'=>[$item=>['properties'=>['content'=>$field],'required'=>['content'],'title'=>$item,'type'=>'object']],
            'properties'=>['slides'=>$slides + ['title'=>'Slides','type'=>'array']],
            'required'=>['slides'],'title'=>$auto ? 'PresentationOutlineModel' : 'PresentationOutlineModelWithNSlides','type'=>'object',
        ];
        $language = trim($options['language'] ?? '');
        $instructions = $options['instructions'] ?? '';
        if (!empty($options['outline_request'])) {
            $instructions = trim($instructions."\n".$options['outline_request']);
            if ($previous) $context = trim($context."\n\n".implode("\n\n", array_map(PptCatalogStructure::markdown(...), $previous)));
        }
        $content = PptStandardPrompts::upstream('outline-user', [
            '{slides}'=>$auto ? "auto-detect, maximum {$count}" : (string)$count,
            '{title}'=>($options['include_title'] ?? true) ? 'True' : 'False',
            '{toc}'=>!empty($options['include_toc']) ? "Include Table Of Contents: true\n" : '',
            '{date}'=>$date, '{language}'=>in_array(strtolower($language), ['', 'auto', 'auto (english)'], true) ? 'auto-detect' : $language,
            '{tone}'=>$options['tone'] ?? '', '{content}'=>$options['original_prompt'] ?? '',
            '{instructions}'=>$instructions, '{context}'=>$context !== '' ? $context : 'None',
        ]);
        return compact('system', 'content', 'schema');
    }

    /** Normalize stream output before projecting it into the title and summary editor. */
    public static function outlines(mixed $rows, int $limit): array
    {
        if (is_string($rows)) {
            $decoded = json_decode($rows, true);
            $rows = $decoded['slides'] ?? $decoded;
        }
        if (!is_array($rows) || !array_is_list($rows)) return [];
        return array_map(static function ($row): array {
            $text = is_array($row) ? ($row['content'] ?? '') : $row;
            $text = is_scalar($text) ? (string)$text : '';
            return ['content'=>self::limitWords($text)];
        }, array_slice($rows, 0, $limit));
    }

    public static function limitWords(string $text): string
    {
        if (preg_match_all('/\S+/u', $text, $words, PREG_OFFSET_CAPTURE) <= 100) return $text;
        [$last, $offset] = $words[0][99];
        return substr($text, 0, $offset + strlen($last));
    }

    public static function responseFormat(array $schema, array $model, bool $strict = false): array
    {
        $format = PptStandardSchema::responseFormat($schema, $model);
        if ($format['type'] === 'json_schema') {
            $format['json_schema']['name'] = 'response';
            $format['json_schema']['strict'] = $strict;
        }
        return $format;
    }

    public static function quoted(string $markdown): string
    {
        $quote = str_contains($markdown, "'") && !str_contains($markdown, '"') ? '"' : "'";
        $body = strtr($markdown, ["\\"=>"\\\\",$quote=>"\\".$quote,"\n"=>"\\n","\r"=>"\\r","\t"=>"\\t"]);
        return $quote.$body.$quote;
    }

    /** Python json.dumps(ensure_ascii=False) spacing, preserving whitespace in strings. */
    private static function schemaText(array $schema): string
    {
        $pretty = json_encode($schema, self::JSON | JSON_PRETTY_PRINT);
        return preg_replace(["/,\n */", "/\n */"], [', ', ''], $pretty);
    }

    public static function slide(array $schema, array $options, string $markdown, int $page, string $dateTime): array
    {
        $language = trim($options['language'] ?? '');
        if (in_array(strtolower($language), ['', 'auto', 'auto-detect', 'auto (english)'], true)) {
            $language = 'auto-detect from the slide content and use the same language as the slide content';
        }
        $tone = $options['tone'] ?? '';
        $verbosity = $options['verbosity'] ?? '';
        $system = PptStandardPrompts::upstream('slide', [
            '{markdown_emphasis_rules}'=>'- Strictly use markdown to emphasize important points, by bolding or italicizing the part of text.',
            '{user_instructions}'=>empty($options['instructions']) ? '' : "# User Instructions:\n".$options['instructions'],
            '{tone_instructions}'=>$tone === '' ? '' : "# Tone Instructions:\nMake slide as {$tone} as possible.",
            '{verbosity_instructions}'=>$verbosity === '' ? '' : "# Verbosity Instructions:\nMake slide as {$verbosity} as possible.",
            '{output_fields_instructions}'=>"# Output Fields:\n- Follow this response schema exactly: ".self::schemaText($schema),
        ]);
        $content = PptStandardPrompts::upstream('slide-user', [
            '{current_date_time}'=>$dateTime, '{language}'=>$language,
            '{slide_number_section}'=>"# Slide Number:\n".($page + 1)."\n", '{content}'=>$markdown,
        ]);
        return compact('system', 'content', 'schema');
    }

    /** The JSON-object adapter adds the schema to the latest user turn only. */
    public static function turns(array $prompt, array $format, array $feedback = []): array
    {
        $messages = [['role'=>'user', 'content'=>$prompt['content']]];
        foreach ($feedback as $text) $messages[] = ['role'=>'user', 'content'=>$text];
        if (($format['type'] ?? '') === 'json_object') {
            $messages[array_key_last($messages)]['content'] .= "\nReturn JSON with this schema: ".json_encode($prompt['schema'], self::JSON);
        }
        return $messages;
    }

    public static function feedback(array $candidate, array $errors): string
    {
        $lines = array_slice($errors, 0, 10);
        if (count($errors) > 10) $lines[] = '...and '.(count($errors) - 10).' more validation errors.';
        $pretty = json_encode($candidate, self::JSON | JSON_PRETTY_PRINT);
        $previous = preg_replace_callback('/^ +/m', static fn($m)=>str_repeat(' ', intdiv(strlen($m[0]), 2)), $pretty);
        if (mb_strlen($previous) > 6000) $previous = mb_substr($previous, 0, 6000)."\n... (truncated)";
        return rtrim(PptStandardPrompts::upstream('feedback', [
            '{issues}'=>'- '.implode("\n- ", $lines), '{previous_response}'=>$previous,
        ]));
    }
}
