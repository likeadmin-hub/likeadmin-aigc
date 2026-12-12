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
    .'<h3>RAW 域处理</h3><p>连接采用 <strong>UWB</strong> 技术，并提供电影级防抖。</p>'
    .'<p>提供长达多年的系统安全更新。</p><p>异常即刻提醒。</p><small>需搭配同品牌最新固件版本。</small>'
    .'<p>设备实时处理信号。设计目标是让切换更自然。</p><p>建议探索 Bluetooth 作为可选方案。</p>'
    .'<p>我们将边框压缩至肉眼不可见的程度。</p><p>目标是探索自然的触控响应。</p>'
    .'<div><svg viewBox="0 0 48 96"><rect width="48" height="96"></rect></svg></div>'
    .$chart.'<span>02</span>', 'IP68 防护');
$slide = PptSmartHtml::slide($sample, 1, $options, '设备体验概念提案');
$check($slide['title'] === '更从容的日常', 'Unverified title should fall back to the surviving heading');
$check(str_contains($slide['html'], '少几次来回切换') && str_contains($slide['html'], '温和的曲面形态')
    && str_contains($slide['html'], '目标是探索自然的触控响应') && str_contains($slide['html'], '<svg')
    && str_contains($slide['html'], '设计目标是让切换更自然') && str_contains($slide['html'], '建议探索 Bluetooth')
    && str_contains($slide['html'], '>02<'), 'Local grounding lost concept copy, artwork or page number');
foreach (['120%', '杭州', '认证', 'IP68', '万亿', '预约体验', '预约早期', '原型测试数据', '用一天', '等待名单', '点击下一步', '压缩至', 'RAW', 'UWB', '电影级防抖', '系统安全更新', '异常即刻提醒', '固件版本', '实时处理信号', 'chart-a4b5c6', '<canvas', '<script'] as $unsupported) {
    $check(!str_contains($slide['html'], $unsupported), 'Smart exported an unsupported fact or chart: '.$unsupported);
}
$source = 'A 为 36，B 为 68。发布时间：明年秋季。';
$sourced = PptSmartHtml::slide($section('<h2>样品对比</h2><p>发布时间：明年秋季。</p>'.$chart
    .'<p>续航提升 36%。</p>'), 1, $options, $source);
$check(str_contains($sourced['html'], '<canvas') && str_contains($sourced['html'], '发布时间：明年秋季。')
    && !str_contains($sourced['html'], '续航提升'), 'Keep actual values attached to their supplied claims');
$qualified = PptSmartHtml::slide($section('<h2>使用边界</h2><p>支持 UWB。</p><p>仅在受控实验条件下支持 UWB。</p>'
    .'<p>提供系统安全更新。</p><p>计划提供系统安全更新，范围待确认。</p><p>支持 NFC。</p>'), 1, $options,
    '仅在受控实验条件下支持 UWB。计划提供系统安全更新，范围待确认。暂不支持 NFC。')['html'];
$check(!str_contains($qualified, '>支持 UWB。<') && str_contains($qualified, '仅在受控实验条件下支持 UWB。')
    && !str_contains($qualified, '>提供系统安全更新。<') && str_contains($qualified, '范围待确认')
    && !str_contains($qualified, '支持 NFC'), 'Grounding promoted a qualified source statement into a product claim');

$sourceTable = "| 样品 | 亮度 | 重量 |\n| --- | --- | --- |\n| A | 36 | 3.2 kg |\n| B | 68 | 4.5 kg |";
$nativeTable = '<table><thead><tr><th>样品</th><th>重量</th></tr></thead>'
    .'<tbody><tr><td>A</td><td>3.2 kg</td></tr><tr><td>B</td><td>4.5 kg</td></tr></tbody></table>';
$withTable = PptSmartHtml::slide($section('<h2>样品测量</h2>'.$nativeTable), 1, $options, $sourceTable)['html'];
$check(str_contains($withTable, $nativeTable), 'A source table subset must keep cells and their units intact');
$swappedTable = strtr($nativeTable, ['3.2 kg'=>'4.5 kg', '4.5 kg'=>'3.2 kg']);
$swappedChart = str_replace('[36,68]', '[68,36]', $chart);
$misquoted = PptSmartHtml::slide($section('<h2>样品测量</h2>'.$swappedTable.$swappedChart), 1, $options, $sourceTable)['html'];
$check(!str_contains($misquoted, '<table>') && !str_contains($misquoted, '<canvas'),
    'Known numbers are not evidence for swapped rows or series points');
$namedChart = str_replace('data:[36,68]', 'label:"亮度",data:[36,68]', $chart);
$check(str_contains(PptSmartHtml::slide($section('<h2>样品测量</h2>'.$namedChart), 1, $options, $sourceTable)['html'], '<canvas'),
    'A chart must keep its named series when source categories and data match');
$measureSource = "| 样品 | 重量 |\n| --- | --- |\n| A 型 | 3.2 kg |\n| B 型 | 4.5 kg |\n\n可以离线浏览目录。";
$measureSlide = $section('<h2>样品对照</h2><svg viewBox="0 0 180 80"><rect width="180" height="80"></rect>'
    .'<g><text x="10" y="30">重量对比</text><text x="10" y="65">全局生效</text></g></svg>'
    .'<div><span>重量 3.2 kg</span><span>重量 4.5 kg</span></div>'
    .'<p>重量（实验室测定值）</p><p>可以离线浏览目录。</p><p>所有识别算法均在设备端运行。</p>'
    .'<p>确保敏感信息不离开本机。</p><p>Network Upload: DISABLED</p><p>Status: Local AI Engine Active</p>');
$revealed = PptSmartHtml::slide($measureSlide, 1, $options, $measureSource)['html'];
$check(str_contains($revealed, 'A 型 · 重量 3.2 kg') && str_contains($revealed, 'B 型 · 重量 4.5 kg')
    && str_contains($revealed, '<rect') && str_contains($revealed, '>重量对比</text>')
    && str_contains($revealed, '>重量</p>') && str_contains($revealed, '可以离线浏览目录。'),
    'Keep sourced categories, measured values, independent SVG geometry and exact capability boundaries');
foreach (['全局生效', '实验室测定值', '均在设备端运行', '不离开本机', 'Network Upload', 'Local AI Engine'] as $unsupported) {
    $check(!str_contains($revealed, $unsupported), 'An inferred product capability survived: '.$unsupported);
}
$check(PptSmartHtml::slide($revealed, 1, $options, $measureSource)['html'] === $revealed,
    'Source labels and SVG grounding must remain stable when rechecked');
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
