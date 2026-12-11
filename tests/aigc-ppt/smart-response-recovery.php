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

$legacy = new PptSmartResponse(0, 2, $options);
expectRecovery(count($legacy->finish($data)) === 1, 'Delimiter recovery unexpectedly altered the legacy parser');

$invalid = new PptSmartResponse(0, 2, $options, $evidence);
$incomplete = preg_replace('~</section><!-- SLIDE_E$~', '', $data);
expectRecovery(count($invalid->finish($incomplete)) === 1, 'Physically incomplete HTML must still request recovery');

$withExtraHtml = new PptSmartResponse(0, 2, $options, $evidence);
$extra = $first.'<!-- SLIDE_START -->'.$section('<h2>使用场景</h2>').'<p>未归属的内容</p>';
expectRecovery(count($withExtraHtml->finish($extra)) === 1, 'Trailing content outside a section must never be silently accepted');

echo "Smart paid-response recovery preserved complete data and rejected unsafe layout changes\n";
