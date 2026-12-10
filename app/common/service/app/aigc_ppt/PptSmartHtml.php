<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use DOMDocument;
use RuntimeException;

/** Presenton Smart delimiter protocol, ported to the application's PHP runtime. */
final class PptSmartHtml
{
    public const FORMAT = 'smart-html';
    public const DEFAULT_PAGES = 8;
    public const FONTS = ['Inter'];
    public const BLOCK = '~<!--\s*SLIDE_START\s*-->\s*(.*?)\s*<!--\s*SLIDE_END\s*-->~is';
    public const TITLE = '~<!--\s*PRESENTATION_TITLE\s*:\s*(.*?)\s*-->~i';
    private const SCRIPT = '~<script\b([^>]*)>(.*?)</script\b[^>]*>~is';
    private const CHART = '~\bnew\s+(?:window\.)?Chart\s*\(~';
    private const UNSAFE_SCRIPT = '~\b(?:fetch|XMLHttpRequest|WebSocket|EventSource|eval|import)\s*\(|\b(?:parent|top|opener|localStorage|sessionStorage)\s*(?:\.|\[)|\bwindow\s*\.\s*(?:parent|top|opener|localStorage|sessionStorage|open)\b|\b(?:document|window)\s*\.\s*(?:cookie|location)\b|\bnavigator\s*\.\s*sendBeacon\b~i';

    public static function messages(
        string $content,
        int $count,
        array $options,
        string $source,
        array $accepted,
        string $error = ''
    ): array {
        $hasPrefix = count($accepted);
        $lead = $hasPrefix ? 'Continue the presentation in one response.' : 'Generate the complete presentation in one response.';
        $remaining = $count - $hasPrefix;
        $length = $hasPrefix
            ? "Generate exactly {$remaining} remaining slide blocks in this response. Slides 1-{$hasPrefix} are already accepted."
            : "Generate exactly {$count} total slides.";
        $instructions = array_filter([
            trim($options['instructions'] ?? ''),
            !empty($options['tone']) ? 'Tone: '.trim($options['tone']) : '',
            !empty($options['verbosity']) ? 'Verbosity: '.trim($options['verbosity']) : '',
        ], static fn(string $text): bool => $text !== '');
        if (isset($options['auto_images'])) {
            $limit = (int)$options['auto_images']['limit'];
            $instructions[] = "For optional supplied image assets, plan at most {$limit} images across the whole deck. "
                .'Use an img element with a descriptive alt and data-ppt-image="unique-slot" and data-ppt-prompt="photographic art direction". '
                .'Do not supply an image URL. Keep the slide readable while images are pending. Do not use photo slots for charts or diagrams.';
        }
        $extra = implode("\n", $instructions) ?: 'None';
        $language = $options['language'] ?: 'auto-detect';
        $fonts = json_encode(self::FONTS, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $title = $options['include_title'] ? 'True' : 'False';
        $toc = $options['include_toc'] ? 'True' : 'False';
        $continuation = self::continuation($accepted, $error);
        $content = trim($content) ?: 'Create a presentation from the supplied references.';
        $source = $source ?: 'No source documents supplied';
        $reference = $options['design_reference'] ?? null;
        $context = $reference ? "\n\n".json_encode($reference, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) : '';
        $body = <<<PROMPT

{$lead}
Plan the narrative, slide sequence, titles, content, and visual variety
internally. Do not output an outline, manifest, plan, commentary, JSON, or
markdown fences.

Original user prompt:
{$content}

Additional instructions: {$extra}
Language: {$language}
Available fonts: {$fonts}
{$length}
Include title slide: {$title}
Include a visible table-of-contents slide: {$toc}
{$continuation}

PROMPT;
        return [
            'system_prompt' => self::readPrompt('smart-system'),
            'content' => trim($body.self::readPrompt('smart-html')."\n\nSource context:\n{$source}\n{$context}\n"),
        ];
    }

    private static function continuation(array $accepted, string $error): string
    {
        $feedback = $error === '' ? '' : "\nThe prior response failed validation. Correct this before returning the next slide: ".mb_substr($error, 0, 1200)."\n";
        $count = count($accepted);
        if ($count === 0) return $feedback;
        $summaries = [];
        $tail = [];
        foreach ($accepted as $index => $slide) {
            $page = $index + 1;
            $summaries[] = "- Slide {$page}: type={$slide['slide_type']}; title={$slide['title']}";
            if ($page > $count - 3) $tail[] = "Accepted slide {$page} HTML:\n{$slide['html']}";
        }
        $next = $count + 1;
        $summaries = implode("\n", $summaries);
        $tail = implode("\n\n", $tail);
        return <<<PROMPT

CONTINUATION MODE
Slides 1-{$count} below are an accepted, immutable prefix. Do not
regenerate, repeat, rewrite, renumber, or contradict them. Continue at slide
{$next}, preserving their narrative, visual system, terminology,
palette, typography, density, and layout rhythm. Return the presentation title
marker followed by only the remaining slide blocks.

Accepted deck sequence:
{$summaries}

Exact HTML for the most recent accepted slides (visual continuity reference):
{$tail}
{$feedback}

PROMPT;
    }

    private static function readPrompt(string $name): string
    {
        $prompt = file_get_contents(__DIR__."/presenton/{$name}.txt");
        if ($prompt === false) throw new RuntimeException('Presenton prompt could not be loaded');
        return $prompt;
    }

    public static function slide(string $html, int $index, array $options): array
    {
        $html = trim($html);
        if (strlen($html) > 96000) throw new PptSmartValidation('slide_size', 'The Smart slide is too large.');
        $html = preg_replace('~</?(?:html|head|body|style|link|meta|base|iframe|object|embed|form)\b[^>]*>~i', '', $html);
        $html = preg_replace_callback(self::SCRIPT, static function (array $part): string {
            if (preg_match('~\bsrc\s*=~i', $part[1]) || !preg_match(self::CHART, $part[2]) || preg_match(self::UNSAFE_SCRIPT, $part[2])
                || preg_match('~\b(?:new\s+)?Function\s*\(~', $part[2])) return '';
            return '<script>'.$part[2].'</script>';
        }, $html);
        $html = preg_replace('~\s+on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)~i', '', $html);
        $html = preg_replace('~\s+(href|src)\s*=\s*(["\'])\s*javascript:[^"\']*\2~i', '', $html);
        if (!preg_match('~^\s*<section\b([^>]*)>~i', $html, $root) || !preg_match('~</section>\s*$~i', $html)) {
            throw new PptSmartValidation('slide_structure', 'The model returned an invalid Smart slide');
        }
        $classes = preg_split('/\s+/', self::attribute($root[1], 'class'));
        if (array_diff(['relative', 'h-[720px]', 'w-[1280px]', 'overflow-hidden'], $classes)) {
            throw new PptSmartValidation('slide_canvas', 'The model returned a Smart slide with an invalid canvas');
        }
        $type = strtolower(self::attribute($root[1], 'data-slide-type')) ?: 'content';
        self::validatePosition($type, $index, $options);
        self::validateLayout($html, $type);
        $title = trim(self::attribute($root[1], 'data-slide-title'));
        if (!$title && preg_match('~<h[1-3]\b[^>]*>(.*?)</h[1-3]\s*>~is', $html, $heading)) $title = strip_tags($heading[1]);
        $slide = [
            'title' => PptDeck::text($title ?: 'Slide '.($index + 1), 92),
            'layout' => $type === 'title' ? 'cover' : 'list',
            'slide_type' => $type, 'html' => $html, 'subtitle' => '', 'points' => [],
            'rows' => [], 'chart' => [], 'notes' => '',
        ];
        $figures = self::figures($html);
        if ($figures) $slide['figures'] = $figures;
        return $slide;
    }

    private static function validatePosition(string $type, int $index, array $options): void
    {
        $title = $options['include_title'] && $index === 0;
        $toc = $options['include_toc'] && $index === (int)$options['include_title'];
        if ($title !== ($type === 'title')) {
            throw new PptSmartValidation('slide_position', $title ? 'The first Smart slide must be a title slide' : 'The model repeated the Smart title slide');
        }
        if ($toc !== in_array($type, ['toc','table_of_contents'], true)) {
            throw new PptSmartValidation('slide_position', $toc ? 'The Smart table of contents is missing' : 'The model repeated the Smart table of contents');
        }
    }

    private static function validateLayout(string $html, string $type): void
    {
        preg_match_all(self::SCRIPT, $html, $scripts);
        preg_match_all('~<canvas\b[^>]*\bid\s*=\s*(["\'])(chart-[a-z0-9_-]+)\1~i', $html, $canvases);
        $chartScripts = implode("\n", $scripts[2]);
        foreach ($canvases[2] as $id) {
            if (!str_contains($chartScripts, $id)) throw new PptSmartValidation('slide_chart', 'The Smart slide chart canvas is missing its inline Chart.js initialization script: '.$id);
        }
        preg_match_all('~\bclass\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~i', $html, $classes, PREG_SET_ORDER);
        foreach ($classes as $value) {
            if (preg_match('~(?:^|\s)(?:overflow-(?:auto|scroll)|overflow-[xy]-(?:auto|scroll)|line-clamp-[^\s]+|truncate|text-ellipsis)(?:\s|$)~i', $value[2] ?? $value[1])) {
                throw new PptSmartValidation('slide_overflow', 'The Smart slide uses scrolling or text clipping. Refit the content inside the 1280x720 canvas without scrollbars, clamps, truncation, or ellipses.');
            }
        }
        if (preg_match('~\boverflow(?:-[xy])?\s*:\s*(?:auto|scroll)\b~i', $html)) {
            throw new PptSmartValidation('slide_overflow', 'The Smart slide uses scrolling or text clipping.');
        }
        $visible = preg_replace('~<!--.*?-->|<[^>]+>~s', ' ', preg_replace(self::SCRIPT, '', $html));
        $visible = trim(preg_replace('/\s+/u', ' ', html_entity_decode($visible, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $characters = mb_strlen($visible);
        $words = $visible === '' ? 0 : count(explode(' ', $visible));
        [$charLimit, $wordLimit] = match($type) {
            'title' => [800, 80],
            'toc','table_of_contents' => [1900, 220],
            default => preg_match('~<(?:canvas|img|svg|video)\b~i', $html) ? [1400,160] : [1700,190],
        };
        if ($characters > $charLimit || $words > $wordLimit) {
            throw new PptSmartValidation('slide_density', "The Smart {$type} slide is too text-dense for its 1280x720 composition ({$words} words, {$characters} characters). Shorten or reflow the copy, or redistribute it across the fixed deck without dropping important content.");
        }
        PptSmartHtmlLayout::validate($html);
    }

    private static function attribute(string $attributes, string $name): string
    {
        $name = preg_quote($name, '~');
        if (!preg_match('~\b'.$name.'\s*=\s*(?:"([^"]*)"|\'([^\']*)\')~i', $attributes, $match)) return '';
        return html_entity_decode($match[2] ?? $match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function figures(string $html): array
    {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $figures = [];
        foreach ($document->getElementsByTagName('img') as $image) {
            $id = $image->getAttribute('data-ppt-image');
            $brief = PptDeck::text($image->getAttribute('data-ppt-prompt'), 400);
            if (!preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $id) || !$brief || isset($figures[$id])) continue;
            $figures[$id] = ['id'=>$id, 'brief'=>$brief, 'heading'=>PptDeck::text($image->getAttribute('alt'), 40), 'text'=>''];
            if (count($figures) === 3) break;
        }
        return array_values($figures);
    }
}
