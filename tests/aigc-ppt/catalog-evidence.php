<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\PptStandardEvidence as Evidence;
use app\common\service\app\aigc_ppt\{PptCatalogSlide, PptStandardCopy};

function expectCatalogEvidence(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$evidence = <<<'SOURCE'
| 版本 | 机身重量 | 电池额定容量 |
| --- | --- | --- |
| 标准版 | 176 g | 4680 mAh |
| 户外版 | 193 g | 5240 mAh |

| 镜头 | 等效焦距 |
| --- | --- |
| 主摄 | 27 mm |
| 长焦 | 83 mm |
SOURCE;

expectCatalogEvidence(Evidence::hasSourceTable($evidence) && Evidence::singleTable($evidence) === [],
    'The catalog recognizes separate tables without changing single-table fallback in other modes.');
expectCatalogEvidence(Evidence::catalogChart('电池额定容量：续航能力分级', $evidence) === [
    'categories'=>['标准版', '户外版'], 'series'=>[['name'=>'电池额定容量', 'values'=>[4680.0, 5240.0]]],
    'label'=>'电池额定容量 (mAh)',
], 'Chart recovery must use the exact original quantities, category associations, column and unit.');
expectCatalogEvidence(Evidence::catalogChart('标准版与户外版的机身重量', $evidence)['label'] === '机身重量 (g)',
    'A named header at the end of a title should match.');
expectCatalogEvidence(Evidence::catalogChart('机身重量对比：便携性权衡', $evidence)['series'] === [['name'=>'机身重量', 'values'=>[176.0,193.0]]],
    'An exact Chinese field name inside a longer title should match.');
expectCatalogEvidence(Evidence::catalogChart('等效焦距（mm）', $evidence)['series'] === [['name'=>'等效焦距', 'values'=>[27.0,83.0]]],
    'A normalized title should find the matching column in another table.');
expectCatalogEvidence(Evidence::catalogTable('等效焦距：镜头对比', $evidence) === [
    ['镜头','等效焦距'], ['主摄','27 mm'], ['长焦','83 mm'],
], 'Recover the identified source table with exact text, order and units.');
expectCatalogEvidence(Evidence::catalogTable('镜头', $evidence, 2) === [], 'A table must not be truncated to fit.');
foreach (['参数一览','重量与容量','机身重量与电池额定容量'] as $ambiguous) {
    expectCatalogEvidence(Evidence::catalogChart($ambiguous, $evidence) === [], 'Do not guess the metric for '.$ambiguous);
}
expectCatalogEvidence(Evidence::catalogTable('版本和镜头', $evidence) === [], 'Do not choose between two matching tables.');
expectCatalogEvidence(Evidence::catalogTable('参数概览', $evidence) === [], 'Do not choose between multiple unmentioned tables.');
expectCatalogEvidence(Evidence::catalogTable('参数概览', "Product\tWeight\nA\t5\nB\t6") === [
    ['Product','Weight'], ['A','5'], ['B','6'],
], 'A single unambiguous source table can recover without a named metric.');

$duplicateHeading = $evidence."\n\n| 版本 | 电池额定容量 |\n| --- | --- |\n| 另一款 | 5010 mAh |\n| 加强款 | 5020 mAh |";
expectCatalogEvidence(Evidence::catalogChart('电池额定容量', $duplicateHeading) === [], 'Duplicate column headings are ambiguous.');
expectCatalogEvidence(Evidence::catalogChart('Weight', "Model\tWeight (kg)\nA\t1 kg\nB\t945 g") === [], 'Mixed units require no invented conversion.');
expectCatalogEvidence(Evidence::catalogChart('Weight', "Model\tWeight\nA\t1\nB\t2 kg") === [], 'Mixed missing and stated units are ambiguous.');
expectCatalogEvidence(Evidence::catalogChart('Weight', "Model\tWeight\nA\t1 kg\nA\t2 kg") === [], 'Duplicate category labels are ambiguous.');
expectCatalogEvidence(Evidence::catalogChart('Weight', "Model\tWeight (kg)\nA\t1\nB\t2")['label'] === 'Weight (kg)',
    'A unit already written in the source header should be retained exactly.');

echo "Catalog source chart and table recovery preserved exact measures, units, labels, and source order.\n";

$source = "馆藏查询\n部分阅览室支持离线查阅。";
$invented = '索引完全在本地运行，无需传输数据。';
$fixture = ['id'=>'fields', 'components'=>[['elements'=>[
    ['type'=>'text','name'=>'title'], ['type'=>'text','name'=>'body'],
    ['type'=>'text-list','name'=>'sections'],
    ['type'=>'infographic','data'=>['type'=>'timeline','items'=>[['heading'=>'A','description'=>'B']]]],
    ['type'=>'chart', 'title'=>'Unrelated example','x_axis_title'=>'Revenue','y_axis_title'=>'Year'],
]]]];
$filled = PptCatalogSlide::fill($fixture, PptCatalogSlide::profile($fixture),
    ['title'=>$invented,'summary'=>'部分阅览室支持离线查阅。'], ['values'=>[
        'slot-2'=>$invented, 'slot-3'=>[$invented, '所有阅览室支持离线查阅。','部分阅览室支持离线查阅。'],
        'slot-4'=>[['heading'=>'馆藏查询','description'=>$invented]],
    ],'notes'=>$invented], $source, 0);
$fields = $filled['presenton_layout']['components'][0]['elements'];
expectCatalogEvidence($filled['title'] !== $invented && $filled['notes'] === '' && $fields[1]['runs'][0]['text'] === '部分阅览室支持离线查阅。'
    && count($fields[2]['items']) === 1 && $fields[3]['data']['items'][0]['description'] === ''
    && $fields[4]['title'] === '' && !isset($fields[4]['x_axis_title'], $fields[4]['y_axis_title']),
    'Titles, fallback text, lists, infographics, chart labels and speaker notes must not amplify source claims.');
foreach (['无需上传云端。','生物特征数据不出本地。','确保隐私安全。','相册中的人物识别与分组算法完全在设备端运行。'] as $claim) {
    expectCatalogEvidence(PptStandardCopy::line($claim, '相册中的人物分组可离线完成。') === '', 'Unsupported scope: '.$claim);
}
expectCatalogEvidence(PptStandardCopy::line('The system never transmits records.', 'Library project') === ''
    && PptStandardCopy::line('无需预约。', '部分时段无需预约。') === ''
    && PptStandardCopy::line('部分时段无需预约。', '部分时段无需预约。') === '部分时段无需预约。',
    'Missing evidence, topic-only input and stripped qualifications must be distinguished from a sourced claim.');

$source = "District\tVisitors\tHours\nNorth\t0\t8 h\nSouth\t43\t9 h\n\nRoom\tCapacity\nA\t4\nB\t8";
$outline = [
    ['title'=>'District visitors'], ['title'=>'Opening', 'summary'=>'Visitors by district'],
    ['title'=>'District hours and visitors'], ['title'=>'Room capacity'], ['title'=>'Acknowledgments'],
];
$list = ['id'=>'list','role'=>'content','layout'=>'list'];
$chart = ['id'=>'comparison','role'=>'content','layout'=>'chart','fields'=>[['type'=>'chart','chart_type'=>'bar']]];
$table = ['id'=>'original','role'=>'content','layout'=>'table'];
$plan = \app\common\service\app\aigc_ppt\PptStandardDataPlan::apply(array_fill(0, 5, $list), [$list,$chart,$table], $outline, $source, ['include_title'=>true]);
expectCatalogEvidence(array_column($plan, 'layout') === ['list','chart','table','chart','list'], 'Use named source exhibits even when the provider planned only text.');
$chartNode = ['type'=>'chart', 'chart_type'=>'bar', 'title'=>'Old label'];
$fixture = ['id'=>'data','components'=>[['elements'=>[$chartNode]]]];
$filled = PptCatalogSlide::fill($fixture, PptCatalogSlide::profile($fixture), ['title'=>'Opening hours'],
    ['values'=>['slot-1'=>['categories'=>['South','North'],'series'=>[['name'=>'Hours','values'=>[8,9]]]]]], $source, 0);
$node = $filled['presenton_layout']['components'][0]['elements'][0];
expectCatalogEvidence($node['categories'] === ['North','South'] && $node['series'] === [['name'=>'Hours (h)','values'=>[8.0,9.0]]],
    'A valid source measure wins over model values and model ordering, including the unit in the workbook header.');
expectCatalogEvidence(Evidence::sourceSeries(['Hours'], ['North','South'], "District\tHours\nNorth\t1 h\nSouth\t30 min") === []
    && Evidence::sourceSeries(['Visitors','Hours'], ['North','South'], $source) === [], 'Do not plot mixed units on a shared axis.');
expectCatalogEvidence(Evidence::catalogTable('District', "District\tHours\tOpen\nNorth\t\tYes\nSouth\t0\tNo") === [
    ['District','Hours','Open'], ['North','','Yes'], ['South','0','No'],
], 'Keep blank table cells distinct from measured zero.');

$materials = "展厅开放\n\n访客可在周末领取纸质地图。\n区域\t展柜数量\n东厅\t3\n西厅\t0";
$options = ['original_prompt'=>'展厅开放','language'=>'Chinese (Simplified)'];
$passages = \app\common\service\app\aigc_ppt\PptSourcePassages::collect($options, $materials);
$reference = array_search('访客可在周末领取纸质地图。', $passages, true);
expectCatalogEvidence(is_string($reference) && in_array('西厅 · 展柜数量 0', $passages, true), 'Create references from source sentences and labeled cells.');
$outline = PptStandardCopy::outline(['title'=>'展厅开放','summary'=>$reference], $materials, $passages);
$copy = PptStandardCopy::page(['points'=>[$reference,'访客凭地图享受优先入场。','访客可领取纸质地图。','@999']], $materials, $passages);
expectCatalogEvidence($outline['summary'] === '访客可在周末领取纸质地图。' && $copy['points'] === [$outline['summary']],
    'A plausible inference or a deleted qualifier must not become a sourced fact.');
expectCatalogEvidence(\app\common\service\app\aigc_ppt\PptSourcePassages::collect($options, '展厅开放') === []
    && \app\common\service\app\aigc_ppt\PptSourcePassages::collect(['language'=>'English'] + $options, $materials) === [],
    'Topic-only creation and explicit translation must retain their own language and generation path.');

$badOutline = array_fill(0, 3, ['title'=>'展厅开放','summary'=>'','layout'=>'list']);
$recovered = \app\common\service\app\aigc_ppt\PptSourcePassages::completeOutline($badOutline,
    [[],['title'=>'区域介绍'],['title'=>'展柜数量对比']], $passages, $materials, true);
expectCatalogEvidence(array_column($recovered, 'title') === ['展厅开放','区域','展柜数量']
    && str_contains($recovered[2]['summary'], '西厅 · 展柜数量 0'), 'Unsupported outline prose must not collapse every page to the cover title.');

$points = ['chart'=>[['label'=>'A','value'=>1],['label'=>'B','value'=>2]]];
expectCatalogEvidence(Evidence::issue($points, 'chart', "A: 1 kg\nB: 2 g") !== ''
    && Evidence::issue($points, 'chart', "Site\tMass\nA\t1 kg\nB\t2 g") !== '',
    'Written pairs and legacy Standard charts must also enforce common units.');
$rootLayout = ['id'=>'root-copy', 'components'=>[], 'elements'=>[['type'=>'text','name'=>'title','runs'=>[['text'=>'Sample']],]]];
$rootSlide = PptCatalogSlide::fill($rootLayout, PptCatalogSlide::profile($rootLayout), ['title'=>'馆藏查询'], [], '馆藏查询', 0);
expectCatalogEvidence($rootSlide['presenton_layout']['elements'][0]['runs'][0]['text'] === '馆藏查询',
    'Top-level template elements receive the same source projection as components.');


$brief = "制作三页中文演示稿，依次说明场馆、到访人数和开放安排。只使用以下事实，保留单位，不需要外部图片。\n馆周二开放。\n区域|到访人数\n东区|12\n西区|16";
$passages = \app\common\service\app\aigc_ppt\PptSourcePassages::collect(['original_prompt'=>$brief], $brief);
$ref = array_search('馆周二开放。', $passages, true);
$page = PptStandardCopy::reviewedOutline(['content'=>"## 开放安排\n- ".$ref], $brief, $passages);
expectCatalogEvidence($page['title'] === '开放安排' && $page['summary'] === '馆周二开放。'
    && !str_contains(implode("\n", $passages), '只使用以下') && !str_contains(implode("\n", $passages), '制作三页'),
    'An authored section survives source checking and creation instructions are excluded from audience copy.');
expectCatalogEvidence(\app\common\service\app\aigc_ppt\PptSourcePassages::forPage($passages, $page) === [$ref=>'馆周二开放。'],
    'A schedule page cannot reuse an unrelated attendance series.');

$slots = ['@1'=>'下一季将安排两项工作：轮换展品，统一导览。', '@2'=>'到访人数 · 东厅 12', '@3'=>'到访人数 · 西厅 16'];
expectCatalogEvidence(\app\common\service\app\aigc_ppt\PptSourcePassages::slot('导览服务统一规划', $slots, 12, 'step_heading') === ''
    || str_contains($slots['@1'], \app\common\service\app\aigc_ppt\PptSourcePassages::slot('导览服务统一规划', $slots, 12, 'step_heading')), 'A short heading must come from the source.');
expectCatalogEvidence(\app\common\service\app\aigc_ppt\PptSourcePassages::slot('本期到访录得16人', $slots, 80, 'item_description') === $slots['@3']
    && \app\common\service\app\aigc_ppt\PptSourcePassages::slot('增长到99人', $slots, 80, 'item_description') === '',
    'Retain the exact category when putting a supported numeric fact back into a native card.');

$card = ['name'=>'metric_item_1', 'children'=>[
    ['type'=>'text','name'=>'card_heading','runs'=>[]], ['type'=>'text','name'=>'card_description','runs'=>[]],
]];
$matrix = "Measure|Jan|Feb\nVisitors|12|18\nOrders|5|7";
$completed = \app\common\service\app\aigc_ppt\PptCatalogDataCards::complete(
    ['components'=>[['elements'=>[$card, array_replace($card,['name'=>'metric_item_2'])]]]], ['title'=>'Overview'], $matrix);
$cards = $completed['components'][0]['elements'];
expectCatalogEvidence($cards[0]['children'][0]['runs'][0]['text'] === 'Visitors'
    && $cards[1]['children'][1]['runs'][0]['text'] === 'Jan 5 · Feb 7', 'Editable metric cards must retain the original source row and periods.');
$occupied = $card;
$occupied['children'][0]['runs'] = [['text'=>'Orders']];
$grid = ['elements'=>[['type'=>'grid','children'=>[$occupied,$card,$card]]]];
$completed = \app\common\service\app\aigc_ppt\PptCatalogDataCards::complete($grid, ['title'=>'Overview'], $matrix);
$cards = $completed['elements'][0]['children'];
expectCatalogEvidence(count($cards) === 2 && $cards[1]['children'][0]['runs'][0]['text'] === 'Visitors',
    'An occupied card reserves its own source row and surplus decorative cards are removed.');
$literal = ['type'=>'text','name'=>'subtitle','runs'=>[['text'=>'| Measure | Jan | Feb |']]];
$formatted = \app\common\service\app\aigc_ppt\PptCatalogNarrative::finish(['elements'=>[$literal]], ['title'=>'Overview'], $matrix, ['@1'=>'Visitors']);
expectCatalogEvidence($formatted['elements'][0]['runs'][0]['text'] === 'Measure · Jan · Feb', 'Source table headers must render as plain native text.');

$source = "区域|入馆人数|开放天数\n北馆|24|4\n南馆|18|3\n部分阅览室可以查阅纸质地图。";
$refs = \app\common\service\app\aigc_ppt\PptCatalogCopyReview::passages(
    \app\common\service\app\aigc_ppt\PptSourcePassages::collect([], $source), $source);
$reading = '入馆人数：北馆为24，南馆为18。';
$ref = array_search($reading, $refs, true);
$quote = array_search('部分阅览室可以查阅纸质地图。', $refs, true);
$check = static fn(string $text, array $ids): string => \app\common\service\app\aigc_ppt\PptCatalogCopyReview::checked(
    ['text'=>$text,'refs'=>$ids], ['name'=>'panel_description','max'=>90], $refs);
expectCatalogEvidence(is_string($ref) && $check('入馆人数：北馆为18，南馆为24。', [$ref]) === $reading
    && $check('图书馆阅览室可以查地图。', [$quote]) === '' && $check('部分阅览室备有纸质地图。', [$quote]) !== ''
    && $check('纸质地图显著改善了导览体验。', [$quote]) === '' && $check('南馆的占比为75%。', ['@999']) === '',
    'Review must preserve cell associations and qualifications, reject invented results and permit supported editorial copy.');
$layout = ['id'=>'panels','components'=>[['elements'=>[
    ['type'=>'text','name'=>'panel_heading','_generated_value'=>'北馆'],
    ['type'=>'text','name'=>'panel_description','_generated_value'=>$reading],
    ['type'=>'text','name'=>'top_title'],
]]]];
$profile = PptCatalogSlide::profile($layout);
$page = PptCatalogSlide::fill($layout, $profile, ['title'=>'场馆对比'], [], $source, 0, $refs);
expectCatalogEvidence($profile['title_slot'] === 'slot-3' && $page['presenton_layout']['components'][0]['elements'][0]['runs'][0]['text'] === '北馆'
    && $page['presenton_layout']['components'][0]['elements'][1]['runs'][0]['text'] === $reading,
    'Keep the two panel titles and reviewed descriptions distinct from a later page title.');

$pages = [];
foreach (['title_summary_with_metric_cards_and_chart_6720','title_with_comparison_chart_panels_9843',
    'title_intro_with_alternating_vertical_process_2095','intro_copy_with_vertical_step_sequence_2747'] as $layoutId) {
    $pages[] = PptCatalogSlide::profile(\app\common\service\app\aigc_ppt\PptTemplateCatalog::layout('verdant', $layoutId, true));
}
$source = '下季重点工作：更新索引，核查目录。';
$outline = ['title'=>'下季工作','summary'=>$source];
$indices = \app\common\service\app\aigc_ppt\PptCatalogStructure::normalize([2,0,-8,99],5,count($pages));
expectCatalogEvidence($indices[0] === 2 && $indices[1] === 0 && min($indices)>=0 && max($indices)<count($pages)
    && count($indices) === 5, 'Preserve every valid original layout index and normalize only missing or invalid entries.');
$contract = \app\common\service\app\aigc_ppt\PptTemplateCatalog::contentContract('verdant',$pages[3]['id']);
$content = ['vertical_step_sequence'=>['step_sequence_group'=>['steps'=>[[], [], []]]]];
$prompt = PptCatalogSlide::contentPrompt($contract['schema'], [], $outline, 2);
expectCatalogEvidence($prompt['schema']['properties']['vertical_step_sequence'] === $contract['schema']['properties']['vertical_step_sequence'],
    'Do not change template cardinality to match a guessed count in the reference material.');
$stepLayout = \app\common\service\app\aigc_ppt\PptTemplateContent::hydrate(
    \app\common\service\app\aigc_ppt\PptTemplateCatalog::layout('verdant',$pages[3]['id'],true), $content, $contract);
$result = PptCatalogSlide::fill($stepLayout,PptCatalogSlide::profile($stepLayout),$outline,[], $source,0);
$rendered = json_encode($result);
expectCatalogEvidence(substr_count($rendered, '"name":"step_heading"') === 3 && str_contains($rendered, '"text":"01"')
    && str_contains($rendered, '"text":"03"'), 'Render the actual repeated groups in model order.');

$matrix = "区域|入馆人数|开放天数\n北馆|24|4\n南馆|18|3";
$chart = ['type'=>'chart','categories'=>['北馆','南馆'],'series'=>[['name'=>'入馆人数','values'=>[24,18]]]];
$node = static fn(string $name, string $text):array => ['type'=>'text','name'=>$name,'max_length'=>100,'runs'=>[['text'=>$text]]];
$pair = ['type'=>'group','children'=>[$node('panel_heading','质量显著提高'),$node('summary_description','')]];
$testLayout = ['elements'=>[$chart,['type'=>'flex','children'=>[$pair,$pair]]]];
$finish = static fn(array $l,array $o,string $s):array => \app\common\service\app\aigc_ppt\PptCatalogNarrative::finish($l,$o,$s,
    \app\common\service\app\aigc_ppt\PptSourcePassages::collect([], $s));
$done = $finish($testLayout, ['title'=>'场馆'], $matrix);
$cards = $done['elements'][1]['children'];
expectCatalogEvidence(count($cards) === 1 && $cards[0]['children'][1]['runs'][0]['text'] === '入馆人数：北馆为24，南馆为18。'
    && $done === $finish($done,['title'=>'场馆'],$matrix), 'Chart captions must bind to the actual native series and omit unbacked repeat cards.');
$source = "前期团队已更新索引。\n下季重点工作：更新索引，核查目录。";
$outline = ['title'=>'下季工作','summary'=>$source];
// Only the historical two-slot edit can be paired with these two actions.
$content['vertical_step_sequence']['step_sequence_group']['steps'] = [[], []];
$historical = \app\common\service\app\aigc_ppt\PptTemplateContent::hydrate(
    \app\common\service\app\aigc_ppt\PptTemplateCatalog::layout('verdant',$pages[3]['id'],true), $content, $contract);
$result = PptCatalogSlide::fill($historical,PptCatalogSlide::profile($historical),$outline,[],$source,0);
$done = $finish($result['presenton_layout'],$outline,$source);
$text = json_encode($done,JSON_UNESCAPED_UNICODE);
expectCatalogEvidence(str_contains($text,'前期团队已更新索引。') && str_contains($text,'下季重点工作：核查目录。'),
    'A step must use its own supporting background or its scoped source action, even with an empty model description.');

$panel = ['type'=>'group','children'=>[$node('panel_heading','入馆人数'),['type'=>'chart','chart_type'=>'line','series'=>[]],$node('summary_description','')]];
$blank = ['id'=>'comparison','components'=>[
    ['id'=>'panels','elements'=>[$panel]],
    ['id'=>'footer_band','position'=>['x'=>0,'y'=>500],'elements'=>[['type'=>'image','decorative'=>true,'size'=>['width'=>1280,'height'=>220]]]],
]];
$done = $finish($blank,['title'=>'区域'],$matrix);
expectCatalogEvidence(array_column($done['components'],'id') === ['footer_band','panels']
    && $done['components'][1]['elements'][0]['children'][1]['series'][0]['values'] === [24.0,18.0]
    && $done['components'][1]['elements'][0]['children'][2]['runs'][0]['text'] === '入馆人数：北馆为24，南馆为18。',
    'A backdrop must not cover recovered editable series and their caption.');

$resolved = \app\common\service\app\aigc_ppt\PptCatalogStructure::normalize([0,2,-1,'3'],5,4);
expectCatalogEvidence(array_slice($resolved,0,2)===[0,2] && count($resolved)===5 && min($resolved)>=0 && max($resolved)<4,
    'Only missing or invalid indexes may be replaced by a valid catalog position.');

// Independent examples, separate from the marketplace comparison material.
$actions = '本周任务：整理索引，核对页码。';
$actionOutline = ['title'=>'本周任务', 'summary'=>$actions];
$actionLayout = ['elements'=>[
    $node('intro_description',$actions),
    $node('step_heading',''), $node('step_description','本周任务：整理索引。'),
    $node('step_heading',''), $node('step_description','本周任务：核对页码。'),
]];
$compact = $finish($actionLayout, $actionOutline, $actions);
expectCatalogEvidence(array_map(static fn($n)=>$n['runs'][0]['text'], $compact['elements']) === ['', '整理索引', '', '核对页码', '']
    && $finish($compact, $actionOutline, $actions)===$compact, 'Action labels should appear once without losing editable objects.');
$draft = ['presenton_layout'=>$actionLayout, 'notes'=>''];
$settings = ['page_format'=>PptCatalogSlide::FORMAT];
$review = static fn($page,$row,$source)=>\app\common\service\app\aigc_ppt\PptDraftReview::apply([$page], $source, $settings, [$row])[0];
$ready = $review($draft,$actionOutline,$actions);
expectCatalogEvidence($ready['presenton_layout']===$compact && $ready['notes']===$actions && $review($ready,$actionOutline,$actions)===$ready,
    'A draft returned by an older worker must match the new pipeline, without mutating user edits.');
$explicit = ['object_edits'=>[['op'=>'layout']]]+$draft;
expectCatalogEvidence($review($explicit,$actionOutline,$actions)===$explicit, 'Skip edited slots.');
$source = "车站\t周一\t周二\n东站\t0\t13\n西站\t7\t9";
$summary = "| 车站 | 周一 | 周二 |\n| --- | --- | --- |\n| 东站 | 0 | 13 |\n| 西站 | 7 | 9 |";
$dataPage = ['title'=>'客流', 'summary'=>$summary];
$ready = $review($draft,$dataPage,$source);
expectCatalogEvidence($ready['notes']==="东站 — 周一 0 · 周二 13\n西站 — 周一 7 · 周二 9", 'Exact row and column bindings are required in the note.');
expectCatalogEvidence($review($draft,$dataPage,str_replace('13','45',$source))['notes']==='', 'Reject a stale matrix.');
expectCatalogEvidence($review(['notes'=>'保留已有备注']+$draft,$dataPage,$source)['notes']==='保留已有备注', 'Preserve validated notes.');
$contract = PptCatalogSlide::contentPrompt(['type'=>'object','properties'=>['title'=>['type'=>'string']]], [], $actionOutline, 1)['schema'];
expectCatalogEvidence(in_array('__speaker_note__',$contract['required'],true) && $contract['properties']['__speaker_note__']['maxLength']===500
    && $contract['properties']['__speaker_note__']['minLength']===100, 'Keep the upstream speaker note length range.');

$labels = $review(['notes'=>"东站\n西站"]+$draft, $dataPage, $source);
expectCatalogEvidence($labels['notes']===$ready['notes'], 'Do not keep empty row labels as the entire speaker note.');
$fit = static fn($element)=>\app\common\service\app\aigc_ppt\PptCatalogFit::fitHeadings(['elements'=>[$element]])['elements'][0];
$long = $node('main_title', '季度仓库物资流转与各地区库存变更情况');
$long['size']=['width'=>462,'height'=>144];
$long['font']=$long['runs'][0]['font']=['size'=>72,'line_height'=>1,'letter_spacing'=>-3,'color'=>'#001122'];
$scaled=$fit($long);
expectCatalogEvidence($scaled['font']['size']<72 && $scaled['font']===$scaled['runs'][0]['font']
    && $scaled['size']===$long['size'] && $scaled['runs'][0]['text']===$long['runs'][0]['text']
    && $fit($scaled)===$scaled, 'Fit long CJK headings without truncating content or changing the frame.');
$short=$long;
$short['runs'][0]['text']='季度简报';
expectCatalogEvidence($fit($short)===$short, 'Respect the template when the title already fits.');
$compactHeading=$long;
$compactHeading['runs'][0]['text']='季度物资流转情况';
$oneLine=$fit($compactHeading);
expectCatalogEvidence($oneLine['font']['size']*8<=462 && $oneLine['font']['size']>=48
    && $oneLine['font']===$oneLine['runs'][0]['font'] && $oneLine['size']===$compactHeading['size']
    && $oneLine['runs'][0]['text']===$compactHeading['runs'][0]['text'] && $fit($oneLine)===$oneLine,
    'Avoid a short final line on compact Han headings without inserting breaks into the source.');
foreach (["季度物资\n流转情况", '季度物资入库与出库情况', 'Q3物资流转情况'] as $keep) {
    $compactHeading['runs'][0]['text']=$keep;
    expectCatalogEvidence($fit($compactHeading)===$compactHeading, 'Preserve balanced, mixed and manually split headings.');
}

$matrix="线路\t初期\t末期\n去程（次）\t0\t17\n返程（次）\t3\t12";
$topic=['title'=>'班次统计','summary'=>$matrix,'layout'=>'chart'];
$template=['catalog_key'=>'verdant','catalog_version'=>\app\common\service\app\aigc_ppt\PptTemplateCatalog::VERSION];
$base=\app\common\service\app\aigc_ppt\PptTemplateCatalog::layout('verdant','chart_with_header_and_summary_cards_2617',true);
$matrixLayout=PptCatalogSlide::mapLayout($base,static function(array $n):array{
    if (($n['name'] ?? '')==='summary_cards') $n['children']=[];
    if (($n['name'] ?? '')==='intro_description') $n['runs']=[['text'=>"初期\n末期\n去程（次）\n返程（次）"]];
    if ($n['type']==='chart') {
        $n['categories']=['初期','末期'];
        $n['series']=[['name'=>'去程（次）','values'=>[0,17]],['name'=>'返程（次）','values'=>[3,12]]];
    }
    return $n;
});
$recover=static fn($layout,$material,$tpl)=>\app\common\service\app\aigc_ppt\PptCatalogNarrative::completePage(
    ['presenton_layout'=>$layout],$topic,$material,[$material],false,$tpl)['presenton_layout'];
$repaired=$recover($matrixLayout,$matrix,$template);
$cards=static fn($layout)=>$layout['components'][3]['elements'][0]['children'];
$recoveredCards=$cards($repaired);
$originalSurface=$cards($base)[0]['children'][0];
$expanded=$recoveredCards[0]['size']['height'];
expectCatalogEvidence($expanded>$originalSurface['size']['height'] && $expanded*2+17.39<=360.88,
    'Use spare space for the two cards inside the existing frame.');
$originalSurface['size']['height']=$expanded;
expectCatalogEvidence(count($recoveredCards)===2 && $recoveredCards[0]['children'][0]===$originalSurface
    && $recoveredCards[0]['children'][1]['runs'][0]['text']==='去程（次）'
    && $recoveredCards[1]['children'][2]['runs'][0]['text']==='返程（次）：初期为3，末期为12。'
    && $repaired['components'][1]['elements'][0]['children'][1]['runs'][0]['text']==='',
    'Rebuild a missing repeated card from its exact source, without template copy or axis dumps.');
expectCatalogEvidence($recover($repaired,$matrix,$template)===$repaired
    && !$cards($recover($matrixLayout,str_replace('17','18',$matrix),$template))
    && !$cards($recover($matrixLayout,$matrix,['catalog_version'=>'earlier']+$template))
    && !$cards($recover($matrixLayout,$matrix,[])), 'Do not swap templates, alter an existing card or fill unverified series.');
$renamed=['title'=>'本周工作任务','summary'=>$actions];
expectCatalogEvidence($finish($actionLayout,$renamed,$actions)===$compact,'Short task headings with a generic modifier must not be repeated in every description.');
