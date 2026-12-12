<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\{PptSmartHtmlLayout, PptSmartResponse, PptSmartValidation};

function expectRecovery(bool $passed, string $description): void
{
    if (!$passed) throw new RuntimeException($description);
}

function rejectsLayout(string $html, bool $equivalent): bool
{
    try {
        PptSmartHtmlLayout::validate($html, $equivalent);
        return false;
    } catch (PptSmartValidation $error) {
        return $error->reason === 'slide_overflow';
    }
}

$section = static fn(string $html): string => '<section class="relative w-[1280px] h-[720px] overflow-hidden" data-slide-type="content">'.$html.'</section>';
$tailwind = $section('<div class="absolute inset-x-[64px] top-[48px] h-[120px]"><h2>技术概览</h2></div>');
expectRecovery(rejectsLayout($tailwind, false) && !rejectsLayout($tailwind, true), 'Safe Tailwind inset was not recognized only for generation');

$safeBox = '<div style="position:absolute;inset:48px 5% 552px"><h2>技术概览</h2></div>';
$overlap = '<div style="position:absolute;left:10%;top:50px;width:300px;height:80px"><p>技术亮点</p></div>';
expectRecovery(!rejectsLayout($section($safeBox), true), 'Explicit inline insets within the 1280×720 canvas failed');
expectRecovery(rejectsLayout($section($safeBox.$overlap), true), 'Equivalent bounds hid a real sibling overlap');
expectRecovery(rejectsLayout($section(str_replace('5%', '-5%', $safeBox)), true), 'Equivalent bounds admitted an off-canvas box');
expectRecovery(rejectsLayout($section('<div style="position:absolute;inset:calc(1% + 2px) 5% 50px">未知几何</div>'), true), 'Guessed unsupported CSS geometry');

$ornament = '<div class="absolute overflow-hidden -translate-x-4"><svg aria-hidden="true" viewBox="0 0 20 20"><title>装饰性图标</title><circle cx="10" cy="10" r="6"></circle></svg></div>';
expectRecovery(!rejectsLayout($section($ornament), true), 'Purely decorative subtree should not cause an additional call');
expectRecovery(rejectsLayout($section(str_replace(' aria-hidden="true"', '', $ornament)), true), 'Unmarked visual geometry must remain validated');
expectRecovery(rejectsLayout($section('<div class="h-[60px] overflow-hidden"><p>仍需完整显示的正文</p></div>'), true), 'Visible clipped text was admitted');

$needsReflow = $section('<div class="grid gap-8"><article class="absolute inset-0 -mt-4 bg-[#123456]">'
    .'<svg aria-hidden="true" viewBox="0 0 100 100"><path d="M10 10 L90 90" fill="#abcdef"></path></svg>'
    .'<div class="h-[18px] overflow-hidden" style="color:#cafe42;height:18px"><h2>保留原文</h2><p>正文段落</p></div>'
    .'</article><article><h2>后续内容</h2></article></div>');
$reflowed = PptSmartHtmlLayout::reflowGenerated($needsReflow);
expectRecovery(rejectsLayout($needsReflow, true) && !rejectsLayout($reflowed, true), 'Recoverable HTML geometry was not repaired');
expectRecovery(!str_contains($reflowed, 'absolute') && !str_contains($reflowed, 'inset-0') && !str_contains($reflowed, '-mt-4')
    && substr_count($reflowed, 'overflow-hidden') === 1 && !str_contains($reflowed, 'height:18px'), 'Local reflow left the original layout cause in place');
expectRecovery(str_contains($reflowed, 'bg-[#123456]') && str_contains($reflowed, '#cafe42') && str_contains($reflowed, 'M10 10 L90 90')
    && strpos($reflowed, '正文段落') < strpos($reflowed, '后续内容'), 'Local reflow changed meaningful copy, ordering or appearance');
$svg = PptSmartHtmlLayout::reflowGenerated($section('<svg class="absolute left-0" viewBox="0 0 60 60">'
    .'<path transform="translate(-2 0)" d="M10 10 L40 40"></path></svg><p>主体示意</p>'));
expectRecovery(!str_contains($svg, 'absolute') && str_contains($svg, 'transform="translate(-2 0)"'),
    'SVG layout was not recovered or drawing transforms changed');

try {
    PptSmartHtmlLayout::reflowGenerated($section($safeBox.$overlap));
    throw new RuntimeException('Local reflow admitted a complete, known overlapping box');
} catch (PptSmartValidation $error) {
    expectRecovery(str_contains($error->getMessage(), 'overlap'), 'Failed geometry lost its retry explanation');
}

$options = ['include_title'=>false, 'include_toc'=>false];
$evidence = '技术介绍';
$first = '<!-- SLIDE_START -->'.$section('<h2>技术概览</h2>').'<!-- SLIDE_END -->';
$last = '<!-- SLIDE_START -->'.$section('<h2>使用场景</h2>').'<!-- SLIDE_E';
$data = $first.$last;
$response = new PptSmartResponse(0, 2, $options, $evidence);
expectRecovery(count($response->feed($data)) === 1, 'A final block was exposed before the transport finished');
$recovered = $response->finish($data);
expectRecovery(count($recovered) === 1 && $recovered[0]['title'] === '使用场景', 'Complete HTML was discarded because its trailing marker was truncated');
expectRecovery($response->finish($data) === [], 'Recovered page was published twice');

$markerTail = new PptSmartResponse(0, 2, $options, $evidence);
expectRecovery(count($markerTail->finish($first.'<!-- SLIDE_START -->'.$section('<h2>使用场景</h2>').'<!-- SLIDE_END -')) === 2,
    'Recovery lost an already closed root with a partially written end marker');

$start = '<!-- SLIDE_START --><section class="relative w-[1280px] h-[720px] overflow-hidden" data-slide-type="content">';
$proof = PptSmartResponse::CONTENT_COMPLETE;
$authored = $start.'<h2>应用方向</h2><div><p title="光照 > 明暗">先介绍形态<br>再展示场景。</p>'
    .'<svg viewBox="0 0 10 10"><path d="M0 0 L10 10"/></svg></div>';
$declaredCut = $first.$authored.$proof.'</sect';
$settledLimit = new PptSmartResponse(0, 2, $options, $evidence);
$accepted = $settledLimit->feed($declaredCut);
expectRecovery(count($accepted) === 1, 'A page with missing closing tags was published during streaming');
$recovered = $settledLimit->finish($declaredCut, 'length');
expectRecovery(count($recovered) === 1 && $recovered[0]['title'] === '应用方向'
    && str_contains($recovered[0]['html'], '再展示场景。') && $settledLimit->finish($declaredCut, 'length') === [],
    'The length-terminal marker did not preserve and publish exactly one finished page');

$declaredWithoutClose = new PptSmartResponse(0, 2, $options, $evidence);
expectRecovery(count($declaredWithoutClose->finish($first.$authored.$proof, 'max_tokens')) === 2,
    'The declaration at the section root did not allow recovery before its first closing token');

foreach ([
    [$declaredCut, ''],
    [$declaredCut, 'stop'],
    [$first.$authored.'</sect', 'length'],
    [$first.$start.'<div><h2>仍在内部</h2>'.$proof.'</sect', 'length'],
    [$first.$start.'<p><span>仍有未闭合的行内元素</p>'.$proof.'</sect', 'length'],
    [$first.$start.'<div title="'.$proof.'</sect', 'length'],
    [$first.$start.'<script>/* '.$proof.'</sect', 'length'],
    [$first.$authored.$proof.'<p>标记后还有内容', 'length'],
] as [$cut, $reason]) {
    $unproven = new PptSmartResponse(0, 2, $options, $evidence);
    expectRecovery(count($unproven->finish($cut, $reason)) === 1, 'Recovery accepted incomplete or unproven content');
}

$legacy = new PptSmartResponse(0, 2, $options);
expectRecovery(count($legacy->finish($data)) === 1, 'Delimiter recovery unexpectedly altered the legacy parser');

$invalid = new PptSmartResponse(0, 2, $options, $evidence);
$incomplete = preg_replace('~</section><!-- SLIDE_E$~', '', $data);
expectRecovery(count($invalid->finish($incomplete)) === 1, 'Physically incomplete HTML must still request recovery');

$withExtraHtml = new PptSmartResponse(0, 2, $options, $evidence);
$extra = $first.'<!-- SLIDE_START -->'.$section('<h2>使用场景</h2>').'<p>未归属的内容</p>';
expectRecovery(count($withExtraHtml->finish($extra)) === 1, 'Trailing content outside a section must never be silently accepted');

echo "Smart paid-response recovery preserved complete data and rejected unsafe layout changes\n";
