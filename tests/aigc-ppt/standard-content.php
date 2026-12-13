<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\{PptCreationIntent, PptDeck, PptFigures, PptSmartHtml, PptStandardCopy, PptStandardEvidence, PptStandardLayouts, PptStandardPrompts, PptStandardSchema, PptStandardVisuals, PptWorkflow};

$audience = ['original_prompt'=>'社区文化节开幕式', 'language'=>'Chinese (Simplified)'];
$planning = ['original_prompt'=>'社区文化节活动策划方案', 'language'=>'Chinese (Simplified)'];
if (PptCreationIntent::resolve($audience) !== PptCreationIntent::AUDIENCE
    || PptCreationIntent::resolve($planning) !== PptCreationIntent::PLANNING
    || PptCreationIntent::resolve(['original_prompt'=>'Opening keynote for the science fair']) !== PptCreationIntent::AUDIENCE
    || PptCreationIntent::resolve(['original_prompt'=>'Event logistics for the science fair']) !== PptCreationIntent::PLANNING
    || PptCreationIntent::resolve(['original_prompt'=>'读书会介绍《活动策划方案》']) !== PptCreationIntent::AUDIENCE
    || PptCreationIntent::fromInstruction('给现场观众播放，不要活动策划方案') !== PptCreationIntent::AUDIENCE
    || PptCreationIntent::fromInstruction('把画面风格改为简约') !== null
    || PptCreationIntent::coverTitle($audience, []) !== $audience['original_prompt']
    || PptCreationIntent::coverTitle(array_replace($audience, ['language'=>'English']), []) !== ''
    || PptCreationIntent::coverTitle($audience, [['title'=>'修改后的封面']]) !== '') {
    throw new RuntimeException('Presentation purpose or user-provided cover was inferred incorrectly');
}
$outlinePrompt = PptStandardPrompts::outline($audience, 4, false, $audience['original_prompt']."\n会务方案与人员分工", []);
$smartPrompt = PptSmartHtml::messages($audience['original_prompt'], 4, $audience + ['include_title'=>true, 'include_toc'=>false], '会务方案与人员分工', []);
if (!str_contains($outlinePrompt['system'], 'the talk or deck to present at that event')
    || !str_contains($smartPrompt['content'], 'the talk or deck to present at that event')
    || !str_contains(PptStandardPrompts::outline($planning, 4, false, $planning['original_prompt'], [])['system'], 'planning deliverable')) {
    throw new RuntimeException('Authored purpose was not propagated into both creation flows');
}

$direction = PptStandardVisuals::direction(['subject'=>'A community reading room', 'identity'=>'Oak shelves', 'style'=>'Warm editorial photography']);
$conceptScene = ['subject'=>'A visitor', 'scene'=>'A visitor browsing oak shelves', 'focus'=>'Open access to local stories', 'framing'=>'Wide eye-level composition'];
$brief = PptStandardVisuals::brief($conceptScene);
$coverVisual = PptStandardVisuals::marketPrompt(['title'=>'Community opening'], ['standard_run'=>['visual_direction'=>$direction]],
    ['title'=>'Doors open', 'subtitle'=>'Local stories, one shared space', 'layout_id'=>'cover-image'], 'A wide view of the reading room');
$insideVisual = PptStandardVisuals::marketPrompt(['title'=>'Community opening'], ['standard_run'=>['visual_direction'=>$direction]],
    ['title'=>'Open shelves', 'subtitle'=>'Visitors choose their own path', 'layout_id'=>'image-left'], $brief);
if (!str_contains($coverVisual, 'Oak shelves') || !str_contains($insideVisual, 'Oak shelves')
    || str_contains($coverVisual, 'A visitor browsing') || !str_contains($insideVisual, 'A visitor browsing')
    || PptStandardVisuals::brief(null, 'Existing image description') !== 'Existing image description') {
    throw new RuntimeException('Page-specific illustration lost its scene or shared identity');
}
$fallbackDirection = PptStandardVisuals::deckDirection(null, 'business', true);
if (!str_contains($fallbackDirection['identity'], 'generic conceptual silhouette')
    || !str_contains($fallbackDirection['style'], PptDeck::THEMES['business']['accent'])
    || PptStandardVisuals::deckDirection($direction, 'business', false) !== $direction
    || PptStandardVisuals::deckDirection($direction, 'business', true)['identity'] !== $fallbackDirection['identity']) {
    throw new RuntimeException('Missing model direction did not receive stable visual defaults');
}

$evidence = '新门店试点。首批门店支持到店自提。已验证核销耗时 30 秒。';
$copy = PptStandardCopy::page([
    'subtitle'=>'本页详细介绍试点优势',
    'points'=>['首批门店支持到店自提。', '设备内置独立传感器。', '退款响应快两倍。', '小范围验证顾客取货体验。'],
    'blocks'=>[
        ['heading'=>'重点讲解功能', 'text'=>'描述门店如何组织动线。'],
        ['heading'=>'取货路径', 'body'=>'建议把等候区和交付区分开。'],
    ],
], $evidence);
if ($copy['subtitle'] !== '' || $copy['points'] !== ['首批门店支持到店自提。', '小范围验证顾客取货体验。']) {
    throw new RuntimeException('Audience copy and claim filtering failed');
}
if ($copy['blocks'] !== [['heading'=>'取货路径','text'=>'建议把等候区和交付区分开。']]
    || PptStandardCopy::line('已验证核销耗时 30 秒。', $evidence) === ''
    || PptStandardCopy::line('The device ships with an integrated thermal sensor.', 'Field trial proposal') !== ''
    || PptStandardCopy::line('Explain the service offering to the audience.', 'Field trial proposal') !== '') {
    throw new RuntimeException('Supported facts, instructions and unsourced specifications were not distinguished');
}
$claimCopy = PptStandardCopy::page(['blocks'=>[
    ['heading'=>'品牌认证','text'=>'采用 ABC 认证材料，实现零废弃。'],
    ['heading'=>'跨端体验','text'=>'在所有设备间自动同步任务状态。'],
    ['heading'=>'活动参与','text'=>'现在即可预订，首批用户享专属服务。'],
    ['heading'=>'隐私保护','text'=>'敏感信息仅在设备端处理，不上传云端。'],
    ['heading'=>'参考来源','text'=>'获得本地无障碍认证。'],
    ['heading'=>'无障碍愿景','text'=>'目标是让视障来访者也能沿触感指引找到服务台。'],
]], '获得本地无障碍认证。');
if (array_column($claimCopy['blocks'], 'heading') !== ['参考来源', '无障碍愿景']
    || PptStandardCopy::line('总结核心理念，重申品牌愿景。','') !== ''
    || PptStandardCopy::line('短暂补能即可恢复全天所需基础电量。','') !== ''
    || PptStandardCopy::line('目标是让敏感信息仅在设备端处理。','') === ''
    || PptStandardCopy::outline(['title'=>'本页讲解试点','summary'=>"以自提体验验证门店动线。\n将签收流程分开。"], '')['title'] !== '以自提体验验证门店动线') {
    throw new RuntimeException('Unsupported promises and empty cards reached the generated slide');
}
if (!PptStandardPrompts::noImages('社区活动策划', '整套不配图')
    || PptStandardPrompts::noImages('社区活动策划', '重点展示到访路线')) {
    throw new RuntimeException('Image opt-out did not preserve normal visual planning');
}

foreach (['以图表呈现，不需要配图。','无需插图','请不要生成图片','只列结论。全篇不加任何图像。','整套使用文字，不使用外部图片','No images'] as $optOut) {
    if (!PptStandardPrompts::noImages('库存周报', $optOut)) throw new RuntimeException('Missed opt-out '.$optOut);
}
foreach (['第 2 页无需配图','封面只放标题，不需要配图。其他页放照片','不需要配图说明','请不要生成图片以外的内容','图片数量不限','只有结尾页不配图'] as $local) {
    if (PptStandardPrompts::noImages('库存周报', $local)) throw new RuntimeException('Local instruction used globally '.$local);
}

$template = PptWorkflow::TEMPLATES['report'];
$profiles = PptStandardLayouts::catalog($template, PptDeck::LAYOUTS, true);
if (array_diff(['paired-image-cards', 'vertical-timeline', 'evidence-chart-wide'], array_column($profiles, 'id'))) {
    throw new RuntimeException('Upstream layout profiles are missing');
}
foreach ($profiles as $profile) {
    $layout = $profile['layout'];
    $outline = ['title'=>'门店试点', 'summary'=>'小范围验证顾客取货体验。', 'layout'=>$layout];
    $content = [
        'subtitle'=>'以客户动线验证流程',
        'blocks'=>[
            ['heading'=>'等候区', 'text'=>'建议明确队列与引导。'],
            ['heading'=>'交付区', 'text'=>'建议在短路径完成交付。'],
        ],
        'chart'=>[['label'=>'甲店','value'=>28], ['label'=>'乙店','value'=>30]],
        'rows'=>[['服务', '范围'], ['到店自提', '试点']],
    ];
    $slide = PptDeck::slide($outline, PptStandardLayouts::compose($outline, $content, $profile['id'], true));
    if (($slide['layout_id'] ?? '') !== $profile['id']
        || ($layout !== 'cover' && empty($slide['scene']['blocks']) && empty($slide['figures']))) {
        throw new RuntimeException('Layout did not retain editable geometry: '.$profile['id']);
    }
    if (count(PptFigures::plan([$slide], false)) !== count($profile['assets'])) {
        throw new RuntimeException('Image slots and billable jobs differ: '.$profile['id']);
    }
}

$check = static function (array $row, string $profile, string $source = ''): string {
    $profile = PptStandardLayouts::find($profile);
    $row = PptStandardSchema::normalize($row, $profile, $source);
    return PptStandardSchema::issue($row, PptStandardCopy::page($row, $source), $profile, $source);
};
$firstBlock = ['heading'=>'等候区', 'text'=>'保留靠窗的座位。引导顾客有序等候。'];
$secondBlock = ['heading'=>'交付区', 'text'=>'专用窗口集中处理交付。'];
$shortBlocks = ['blocks'=>[$firstBlock, $secondBlock]];
$pair = PptStandardLayouts::find('paired-image-cards');
$pairOutline = ['title'=>'服务动线', 'summary'=>'等候和交付各有空间。', 'layout'=>'compare'];
$pairScenes = ['visual-1'=>$conceptScene, 'visual-2'=>array_replace($conceptScene, ['scene'=>'Picking up a parcel at a counter'])];
$pairContent = $shortBlocks + ['visual_scenes'=>$pairScenes];
$pairSlide = PptDeck::slide($pairOutline, PptStandardLayouts::compose($pairOutline, $pairContent, $pair['id'], true));
$pairPrompt = PptStandardPrompts::slide($audience, $pairOutline, 1, $pair, '');
if ($check($pairContent, $pair['id']) !== ''
    || $check($shortBlocks + ['visual_scenes'=>['visual-1'=>$conceptScene]], $pair['id']) === ''
    || $pairPrompt['schema']['properties']['visual_scenes']['required'] !== array_keys($pairScenes)
    || array_column($pairSlide['figures'], 'heading') !== ['等候区', '交付区']
    || array_column(PptFigures::plan([$pairSlide], false), 'figure') !== array_keys($pairScenes)
    || !str_contains($pairSlide['figures'][1]['brief'], 'Picking up a parcel at a counter')) {
    throw new RuntimeException('Paired template visuals lost the per-slot descriptions or editable captions');
}
$timeline = PptDeck::slide(
    array_replace($pairOutline, ['layout'=>'timeline']),
    PptStandardLayouts::compose(array_replace($pairOutline, ['layout'=>'timeline']), $shortBlocks, 'vertical-timeline', false)
);
$wideChart = PptStandardLayouts::compose(
    array_replace($pairOutline, ['layout'=>'chart']), $shortBlocks, 'evidence-chart-wide', false
);
if (array_column($timeline['scene']['blocks'], 'col') !== [0, 4]
    || array_column($timeline['scene']['blocks'], 'row') !== [0, 3]
    || $wideChart['scene']['visuals'][0] !== ['type'=>'chart', 'col'=>0, 'row'=>2, 'w'=>12, 'h'=>4]) {
    throw new RuntimeException('Mapped timeline or wide chart lost its layout geometry');
}
$warning = PptDeck::slide($pairOutline, $pairSlide + [
    'planned_layout_id'=>'paired-image-cards', 'layout_warning'=>'layout_fallback',
    'asset_slots'=>[['id'=>'visual-1', 'status'=>'failed'], ['id'=>'unrelated', 'status'=>'success']],
]);
if (($warning['planned_layout_id'] ?? '') !== 'paired-image-cards' || ($warning['layout_warning'] ?? '') !== 'layout_fallback'
    || ($warning['asset_slots'] ?? []) !== [['id'=>'visual-1', 'status'=>'failed']]) {
    throw new RuntimeException('Page layout and asset statuses did not survive an editable slide save');
}
if ($check($shortBlocks, 'comparison-cards') !== ''
    || $check(['blocks'=>[$firstBlock]], 'comparison-cards') === ''
    || $check(['blocks'=>[$firstBlock]], 'visual-left') === ''
    || $check(['blocks'=>[$firstBlock], 'visual_scene'=>$conceptScene], 'visual-left') !== ''
    || $check(['blocks'=>[$firstBlock, ['heading'=>'交付区','text'=>str_repeat('宽', 39)]]], 'summary-split') === ''
    || $check(['blocks'=>array_fill(0, 4, ['heading'=>str_repeat('宽', 16),'text'=>'保留座位。'])], 'step-cards') === ''
    || $check(['subtitle'=>'在开放中相遇', 'chart'=>[]], 'cover-text') !== ''
    || $check(['subtitle'=>'在开放中相遇', 'unrecognized'=>[]], 'cover-text') === '') {
    throw new RuntimeException('Per-layout required fields, capacity or wide-glyph geometry were not enforced');
}

$evidence = "|区域|现有|目标|\n|---|---:|---:|\n|甲区|28|34|\n|乙区|30|25|";
$chart = [
    'blocks'=>[['heading'=>'片区服务', 'text'=>'就近服务是布局目标。']],
    'chart'=>[['label'=>'甲区', 'value'=>28], ['label'=>'乙区', 'value'=>30]],
    'series'=>[['name'=>'现有','values'=>[28,30]], ['name'=>'目标','values'=>[34,25]]],
];
$table = ['blocks'=>$chart['blocks'], 'rows'=>[['区域', '目标'], ['甲区', '34'], ['乙区', '25']]];
$wrongSeries = $chart;
$wrongSeries['series'][1]['values'] = [25,34];
$wrongTable = $table;
$wrongTable['rows'][1][1] = '25';
$single = $chart;
unset($single['series']);
if ($check($chart, 'evidence-chart', $evidence) !== ''
    || $check($wrongSeries, 'evidence-chart', $evidence) === ''
    || $check($table, 'evidence-table', $evidence) !== ''
    || $check($wrongTable, 'evidence-table', $evidence) === ''
    || $check($single, 'evidence-chart', '甲区：28，乙区：30。') !== ''
    || $check($single, 'evidence-chart', '甲区：30，乙区：28。') === '') {
    throw new RuntimeException('Source categories and values must stay paired for charts and tables');
}

$selected = PptStandardLayouts::find('evidence-chart');
$original = [['区域', '现有', '目标'], ['甲区', '28', '34'], ['乙区', '30', '25']];
$tablePrompt = PptStandardPrompts::slide($audience, ['title'=>'片区数据', 'summary'=>'现有与目标数据', 'layout'=>'table'], 1,
    PptStandardLayouts::find('evidence-table'), $evidence);
if (PptStandardEvidence::singleTable($evidence) !== $original
    || PptStandardEvidence::singleTable($evidence."\n\n".$evidence) !== []
    || PptStandardEvidence::singleTable($evidence."\n|丙区|31|24|\n|丁区|33|25|\n|戊区|35|27|") !== []
    || json_decode($tablePrompt['content'], true, flags: JSON_THROW_ON_ERROR)['source_table'] !== $original) {
    throw new RuntimeException('Source table must be exact, unambiguous and within the native layout capacity');
}
$unitEvidence = $evidence."\n单位：人次。";
$providerChart = array_replace($chart, [
    'chart'=>[['label'=>'甲区','value'=>28], ['label'=>'甲区','value'=>34], ['label'=>'乙区','value'=>30], ['label'=>'乙区','value'=>25]],
    'series'=>[['name'=>'现有（人次）','values'=>[28,30]], ['name'=>'目标（人次）','values'=>[34,25]]],
    'unit'=>'人次', 'notes'=>'本页展示两组数据。关心服务需求的变化。',
]);
$normalized = PptStandardSchema::normalize($providerChart, $selected, $unitEvidence);
$normalizedCopy = PptStandardCopy::page($normalized, $unitEvidence);
$redundantValuesDisagree = $providerChart;
$redundantValuesDisagree['chart'][1]['value'] = 25;
$agreesWithWrongSeries = $providerChart;
$agreesWithWrongSeries['chart'][1]['value'] = 25;
$agreesWithWrongSeries['chart'][3]['value'] = 34;
$agreesWithWrongSeries['series'][1]['values'] = [25,34];
$wrongUnit = $providerChart;
$wrongUnit['series'][1]['name'] = '目标（件）';
if ($check($providerChart, 'evidence-chart', $unitEvidence) !== ''
    || $normalized['chart'] !== $chart['chart'] || $normalized['series'] !== $chart['series']
    || $normalizedCopy['notes'] !== '关心服务需求的变化。'
    || $check($redundantValuesDisagree, 'evidence-chart', $unitEvidence) === ''
    || $check($agreesWithWrongSeries, 'evidence-chart', $unitEvidence) === ''
    || $check($wrongUnit, 'evidence-chart', $unitEvidence) === ''
    || $check($providerChart, 'evidence-chart', $evidence."\n报告提到了人次。") === ''
    || $check($table + ['notes'=>'本页介绍核对结果。'], 'evidence-table', $evidence) !== ''
    || $check($shortBlocks + ['notes'=>'本页展示两种动线。'], 'comparison-cards') !== ''
    || $check(['blocks'=>[['heading'=>'等候区','text'=>'本页展示动线。'.$firstBlock['text']],$secondBlock]], 'comparison-cards') !== ''
    || $check(['blocks'=>[['heading'=>'等候区','text'=>'本页展示动线。'],$secondBlock]], 'comparison-cards') === '') {
    throw new RuntimeException('Optional notes, safe legacy fields, or redundant multi-series rows were not handled without losing data validation');
}
$pagePrompt = PptStandardPrompts::slide($audience, ['title'=>'片区服务', 'summary'=>'就近服务是布局目标。', 'layout'=>'chart'], 1, $selected, $evidence, 'Keep category values paired.');
$pageSettings = json_decode($pagePrompt['content'], true, flags: JSON_THROW_ON_ERROR);
$wrongSeries['subtitle'] = '甲区目标为25。';
$fallback = PptStandardCopy::fallback(PptStandardCopy::page($wrongSeries, $evidence), PptStandardCopy::page([], $evidence), ['layout'=>'chart'], $evidence);
if (($fallback['points'][0] ?? '') !== '就近服务是布局目标。' || isset($fallback['chart']) || isset($fallback['rows'])
    || $fallback['subtitle'] !== ''
    || $pageSettings['response_schema'] !== $pagePrompt['schema'] || $pageSettings['prior_validation_issue'] !== 'Keep category values paired.'
    || PptStandardSchema::responseFormat($pagePrompt['schema'], ['capabilities'=>['supports_structured_output'=>true]])['type'] !== 'json_object'
    || PptStandardSchema::responseFormat($pagePrompt['schema'], ['params_schema'=>['response_format'=>['enum'=>['json_schema']]]])['json_schema']['schema'] !== $pagePrompt['schema']) {
    throw new RuntimeException('Standard repair, fallback or market compatibility contract was lost');
}
echo "Standard audience copy, source claims, template geometry and asset slots passed\n";

$pages = [['title'=>'交付','summary'=>'北区交付 12 件'],['title'=>'交付','summary'=>'南区交付 9 件'],['title'=>'验收','summary'=>'']];
$issues = \app\common\service\app\aigc_ppt\PptOutlineReview::incomplete($pages, false);
$project = static fn(array $row,int $i):array => PptStandardCopy::reviewedOutline($row,'现场签收。',['@1'=>'现场签收。']);
$fixed = \app\common\service\app\aigc_ppt\PptOutlineReview::reviewable($pages,[['content'=>"## 验收\n已验收",'source_refs'=>[1]]],$issues,$project,'Chinese (Simplified)');
if ($issues !== [2] || $fixed[0] !== $pages[0] || $fixed[1] !== $pages[1] || $fixed[2]['summary'] !== '现场签收。') throw new RuntimeException('Partial repair changed a valid page or lost a source reference');
$blank = \app\common\service\app\aigc_ppt\PptOutlineReview::reviewable($pages,[],$issues,$project,'English');
if ($blank !== $pages) throw new RuntimeException('Unverified repair filled an empty body');
echo "Reviewable partial outlines and repeated section headings passed\n";

$material = "| 交付指标 | 一期 | 二期 |\n| --- | --- | --- |\n| 完成批次 | 9 | 12 |\n下一阶段完成场地复测。";
$passages = \app\common\service\app\aigc_ppt\PptSourcePassages::collect([], $material);
$label = array_search('二期',$passages,true);
$work = PptStandardCopy::reviewedOutline(['content'=>"## 下一阶段工作\n完成场地复测。",'source_refs'=>[$label]], $material,$passages);
$compare = PptStandardCopy::reviewedOutline(['content'=>"## 批次交付对比\n比较一期和二期",'source_refs'=>[$label]], $material,$passages);
if ($work['summary'] !== '下一阶段完成场地复测。' || !str_contains($compare['summary'],'| 完成批次 | 9 | 12 |'))
    throw new RuntimeException('A bare column label displaced the evidence for the requested topic');
