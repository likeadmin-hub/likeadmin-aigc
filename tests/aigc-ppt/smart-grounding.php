<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\{PptSmartHtml, PptSmartValidation};

$options = ['include_title'=>false, 'include_toc'=>false];
$section = static fn(string $body, string $title = '观众体验'): string =>
    '<section class="relative h-[720px] w-[1280px] overflow-hidden" data-slide-title="'.$title.'">'.$body.'</section>';
$check = static function (bool $ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
};
$chart = '<canvas id="chart-a4b5c6" width="280" height="160"></canvas><script>new Chart(document.querySelector("#chart-a4b5c6"),{type:"bar",data:{labels:["A","B"],datasets:[{data:[36,68]}]}});</script>';
$sample = $section('<h2>更从容的日常</h2><p>在通勤中少几次来回切换。进光量提升 <strong>120%</strong>。</p>'
    .'<p>发布地点：杭州</p><p>获第三方认证。</p><div aria-label="IP68 防水">温和的曲面形态</div>'
    .'<p>每秒万亿次运算实时处理数据。</p><p>体验计划：立即预约体验。</p><p>点击下一步查看性能突破。</p>'
    .'<p>预约早期体验计划</p><p>预期寿命基于当前原型测试数据。</p>'
    .'<p>实现真正的“用一天，充一次”。</p><p>现在加入等待名单，优先获得首发权益。</p>'
    .'<p>我们将边框压缩至肉眼不可见的程度。</p><p>目标是探索自然的触控响应。</p>'
    .'<div><svg viewBox="0 0 48 96"><rect width="48" height="96"></rect></svg></div>'
    .$chart.'<span>02</span>', 'IP68 防护');
$slide = PptSmartHtml::slide($sample, 1, $options, '设备体验概念提案');
$check($slide['title'] === '更从容的日常', 'Unverified title should fall back to the surviving heading');
$check(str_contains($slide['html'], '少几次来回切换') && str_contains($slide['html'], '温和的曲面形态')
    && str_contains($slide['html'], '目标是探索自然的触控响应') && str_contains($slide['html'], '<svg')
    && str_contains($slide['html'], '>02<'), 'Local grounding lost concept copy, artwork or page number');
foreach (['120%', '杭州', '认证', 'IP68', '万亿', '预约体验', '预约早期', '原型测试数据', '用一天', '等待名单', '点击下一步', '压缩至', 'chart-a4b5c6', '<canvas', '<script'] as $unsupported) {
    $check(!str_contains($slide['html'], $unsupported), 'Smart exported an unsupported fact or chart: '.$unsupported);
}
$source = '样品 A 为 36，B 为 68。发布时间：明年秋季。';
$sourced = PptSmartHtml::slide($section('<h2>样品对比</h2><p>发布时间：明年秋季。</p>'.$chart
    .'<p>续航提升 36%。</p>'), 1, $options, $source);
$check(str_contains($sourced['html'], '<canvas') && str_contains($sourced['html'], '发布时间：明年秋季。')
    && !str_contains($sourced['html'], '续航提升'), 'Keep actual values attached to their supplied claims');
$legacy = PptSmartHtml::slide($sample, 1, $options);
$check(str_contains($legacy['html'], '120%'), 'The publication check must not rewrite existing or edited pages');

$flow = $section('<header><h2>协作体验</h2><p>在多台设备之间自然切换。</p></header>'
    .'<main class="grid grid-cols-1 md:grid-cols-3 items-stretch flex-1 gap-8" id="flow">'
    .'<article class="flex flex-col rounded-xl border bg-slate-900 p-6"><h3>感知输入</h3><p>已经实现 200% 提速。</p></article>'
    .'<article class="flex flex-col rounded-xl border bg-slate-900 p-6"><h3>任务接续</h3></article>'
    .'<article class="flex flex-col rounded-xl border bg-slate-900 p-6"><h3>延续思路</h3><p>把目光留在正在做的事情上，减少来回寻找上一段工作的时间。</p></article>'
    .'</main><footer>让切换跟随人的节奏。</footer>');
$compacted = PptSmartHtml::slide($flow, 2, $options, '协作体验概念提案')['html'];
$check(!str_contains($compacted, '200%') && str_contains($compacted, 'grid-template-columns')
    && str_contains($compacted, 'align-items:'), 'Sparse peers did not reflow after a removed claim');
$check(strpos($compacted, '感知输入') < strpos($compacted, '任务接续') && strpos($compacted, '任务接续') < strpos($compacted, '延续思路')
    && str_contains($compacted, '把目光留在正在做的事情上') && str_contains($compacted, '让切换跟随人的节奏。'),
    'Reflow changed surviving ideas, their order or the footer');
$check(PptSmartHtml::slide($compacted, 2, $options, '协作体验概念提案')['html'] === $compacted, 'Reapplying publication must be stable');
$uncut = str_replace('已经实现 200% 提速。', '让动作更自然地衔接。', $flow);
$check(PptSmartHtml::slide($uncut, 2, $options, '协作体验概念提案')['html'] === $uncut, 'An untouched layout must stay untouched');

try {
    PptSmartHtml::slide($section('<h2>IP68 防护</h2><p>发布地点：杭州</p>'), 1, $options, '设备体验概念提案');
    throw new RuntimeException('Smart published an empty slide');
} catch (PptSmartValidation $error) {
    $check($error->reason === 'slide_evidence', 'Expected factual validation to stop an empty slide');
}

echo "Smart grounding discarded unsupported claims and charts and preserved authored facts and editable artwork\n";
