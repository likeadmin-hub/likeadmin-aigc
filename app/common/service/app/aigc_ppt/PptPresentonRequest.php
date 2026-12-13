<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Standard message assembly from Presenton 2c232599d. See presenton/ORIGIN.md. */
final class PptPresentonRequest
{
    private const JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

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
