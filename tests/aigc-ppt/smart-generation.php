<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\{PptSmartGeneration, PptSmartHtml, PptSmartResponse};

function expectSmartGeneration(bool $valid, string $description): void
{
    if (!$valid) throw new RuntimeException($description);
}

expectSmartGeneration(PptSmartGeneration::batchEnd([], 0, 8) === 2
    && PptSmartGeneration::batchEnd([], 6, 8, 1) === 7
    && PptSmartGeneration::batchEnd([], 7, 8) === 8
    && PptSmartGeneration::batchEnd(['max_output_tokens'=>2500], 2, 8) === 3
    && PptSmartGeneration::outputLimit(['max_output_tokens'=>4096], 2) === 4096
    && PptSmartGeneration::outputLimit([], 1) === 3600
    && PptSmartGeneration::outputLimit([], 8) === 5200, 'Smart batch exceeds the route capacity or deck limit');

$options = ['include_title'=>true, 'include_toc'=>true, 'language'=>'Chinese (Simplified)'];
$topic = '社区活动开幕式';
$initial = PptSmartHtml::messages($topic, 8, $options, '', [], '', 2);
expectSmartGeneration(str_contains($initial['system_prompt'], 'output only the page range specified by the user message')
    && str_contains($initial['system_prompt'], 'one unmistakable main subject')
    && str_contains($initial['system_prompt'], 'Change the dominant arrangement')
    && str_contains($initial['content'], 'Total presentation: 8 slides')
    && str_contains($initial['content'], 'covering only deck pages 1–2')
    && str_contains($initial['content'], 'page 1: title; page 2: toc')
    && str_contains($initial['content'], PptSmartResponse::CONTENT_COMPLETE)
    && str_contains($initial['content'], 'This is a concept brief')
    && str_contains($initial['system_prompt'], 'A concept label on the cover does not make later claims factual')
    && !str_contains($initial['content'], 'new Chart')
    && str_contains($initial['content'], 'Do not output charts or canvas'), 'Topic-only Smart prompt lost global positions, visual guidance, or chart restriction');

$evidence = PptSmartHtml::messages($topic, 8, $options, '2024 年有 120 人参加，2025 年有 160 人参加。', [], '', 2);
expectSmartGeneration(str_contains($evidence['content'], 'Only chart quantitative values actually provided by the source')
    && str_contains($evidence['content'], 'original category, unit, period, baseline and qualification')
    && str_contains($evidence['content'], 'Copy category and series labels exactly')
    && str_contains($evidence['content'], 'new Chart') && str_contains($evidence['content'], '2025 年有 160 人参加'),
    'Source-backed chart instructions were lost');

$html = static fn(string $type, string $title): string =>
    '<section class="relative h-[720px] w-[1280px] overflow-hidden bg-slate-950" data-slide-type="'.$type.'"'
    .' data-slide-composition="'.($type === 'title' ? 'hero' : 'editorial').'"><h2>'.$title.'</h2></section>';
$block = static fn(string $html): string => '<!-- SLIDE_START -->'.$html.'<!-- SLIDE_END -->';
$first = new PptSmartResponse(0, 2, $options);
$firstBody = '<!-- PRESENTATION_TITLE: 社区活动 -->'.$block($html('title', '欢迎开幕')).$block($html('toc', '活动议程'));
$part = substr($firstBody, 0, -12);
$accepted = array_merge($first->feed($part), $first->finish($firstBody));
expectSmartGeneration(count($accepted) === 2 && $first->title() === '社区活动', 'Streamed prefix or buffered remainder lost a completed page');

$resume = PptSmartHtml::messages($topic, 8, $options, '', $accepted, 'Keep text in bounds.', 4)['content'];
expectSmartGeneration(str_contains($resume, 'covering only deck pages 3–4')
    && str_contains($resume, 'page 3: content; page 4: content')
    && str_contains($resume, 'Slides 1-2 below are an accepted, immutable prefix')
    && str_contains($resume, 'Slide 1: type=title; title=欢迎开幕; composition=hero')
    && str_contains($resume, 'Slide 2: type=toc; title=活动议程; composition=editorial')
    && str_contains($resume, 'bg-slate-950')
    && !str_contains($resume, '<h2>活动议程</h2>')
    && str_contains($resume, 'Keep text in bounds.'), 'Continuation lost its global positions, reference, or retry feedback');
$repair = PptSmartHtml::messages($topic, 8, $options, '', $accepted, 'Keep text in bounds.', 3, true);
expectSmartGeneration(str_contains($repair['system_prompt'], 'On descendants, do not write the classes absolute, fixed, overflow-hidden')
    && str_contains($repair['system_prompt'], 'On a layout repair')
    && str_contains($repair['content'], 'covering only deck pages 3–3')
    && str_contains($repair['content'], 'Slide 2: type=toc; title=活动议程')
    && !str_contains($repair['content'], 'Accepted slide 2 HTML:'), 'Single-page repair copied raw layout patterns from an accepted page');

$next = new PptSmartResponse(2, 4, $options);
expectSmartGeneration(count($next->feed($block($html('content', '社区分享')).$block($html('content', '现场行动')))) === 2,
    'Content following the cover and TOC was rejected as the start of a new deck');

echo "Smart generation batch, immutable prefix, and global page positions passed\n";
