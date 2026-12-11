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
    .'<p>我们将边框压缩至肉眼不可见的程度。</p><p>目标是探索自然的触控响应。</p>'
    .'<div><svg viewBox="0 0 48 96"><rect width="48" height="96"></rect></svg></div>'
    .$chart.'<span>02</span>', 'IP68 防护');
$slide = PptSmartHtml::slide($sample, 1, $options, '设备体验概念提案');
$check($slide['title'] === '更从容的日常', 'Unverified title should fall back to the surviving heading');
$check(str_contains($slide['html'], '少几次来回切换') && str_contains($slide['html'], '温和的曲面形态')
    && str_contains($slide['html'], '目标是探索自然的触控响应') && str_contains($slide['html'], '<svg')
    && str_contains($slide['html'], '>02<'), 'Local grounding lost concept copy, artwork or page number');
foreach (['120%', '杭州', '认证', 'IP68', '万亿', '预约体验', '点击下一步', '压缩至', 'chart-a4b5c6', '<canvas', '<script'] as $unsupported) {
    $check(!str_contains($slide['html'], $unsupported), 'Smart exported an unsupported fact or chart: '.$unsupported);
}
$source = '样品 A 为 36，B 为 68。发布时间：明年秋季。';
$sourced = PptSmartHtml::slide($section('<h2>样品对比</h2><p>发布时间：明年秋季。</p>'.$chart
    .'<p>续航提升 36%。</p>'), 1, $options, $source);
$check(str_contains($sourced['html'], '<canvas') && str_contains($sourced['html'], '发布时间：明年秋季。')
    && !str_contains($sourced['html'], '续航提升'), 'Keep actual values attached to their supplied claims');
$legacy = PptSmartHtml::slide($sample, 1, $options);
$check(str_contains($legacy['html'], '120%'), 'The publication check must not rewrite existing or edited pages');

try {
    PptSmartHtml::slide($section('<h2>IP68 防护</h2><p>发布地点：杭州</p>'), 1, $options, '设备体验概念提案');
    throw new RuntimeException('Smart published an empty slide');
} catch (PptSmartValidation $error) {
    $check($error->reason === 'slide_evidence', 'Expected factual validation to stop an empty slide');
}

echo "Smart grounding discarded unsupported claims and charts and preserved authored facts and editable artwork\n";
