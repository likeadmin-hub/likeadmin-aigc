<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\PptCatalogEditAgent;
use app\common\service\app\aigc_ppt\PptDeck;
use app\common\service\app\aigc_ppt\PptPageEdits;

function expectCatalogAgent(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function catalogAgentPage(string $title): array
{
    return [
        'title'=>$title, 'notes'=>'留存讲稿', 'layout'=>'chart', 'subtitle'=>'',
        'figures'=>[['id'=>'slot-4', 'asset_key'=>'approved-image', 'asset'=>['uri'=>'upload/test-phone.png']]],
        'presenton_layout'=>['id'=>'own-layout', 'components'=>[['id'=>'content', 'elements'=>[
            ['type'=>'text','name'=>'title','position'=>['x'=>42,'y'=>42], 'size'=>['width'=>300,'height'=>70],
                'runs'=>[['text'=>$title, 'font'=>['size'=>26]]]],
            ['type'=>'text','name'=>'description','position'=>['x'=>48,'y'=>135], 'size'=>['width'=>400,'height'=>160],
                'runs'=>[['text'=>'续航体验，聚焦日常使用。', 'font'=>['size'=>18]]]],
            ['type'=>'chart','name'=>'sample chart','chart_type'=>'line','categories'=>['本期','上期'],
                'series'=>[['name'=>'使用时间','values'=>[13,15]]]],
            ['type'=>'image','asset_slot'=>'slot-4','position'=>['x'=>540,'y'=>135], 'size'=>['width'=>600,'height'=>460]],
        ]]]],
    ];
}

function replayCatalogAgent(array $slides, array $rounds, string $target, string $message = '请把这段改成「续航体验覆盖日常使用。」', bool $image = false): array
{
    $project = ['id'=>42, 'tenant_id'=>1, 'user_id'=>8, 'title'=>'新品手机发布会', 'file_name'=>'测试资料',
        'source'=>'本期使用时间13小时，上期使用时间15小时。', 'model'=>'fixture'];
    $project += ['status'=>'pending', 'phase'=>'agent', 'stage'=>'render', 'attempt'=>2, 'page_count'=>count($slides),
        'slides'=>json_encode($slides), 'outline'=>json_encode(PptDeck::outline($slides))];
    $options = ['template'=>['name'=>'fixture'], 'agent_request'=>['page'=>1, 'target'=>$target, 'message'=>$message, 'page_limit'=>5]];
    if ($image) $options['agent_request']['image_model']='fixture';
    $round = 0;
    return PptCatalogEditAgent::run($project, $options, $slides, static function (array $params) use (&$round, $rounds, $image): array {
        expectCatalogAgent($params['action_code'] === 'ppt_edit_agent' && $params['model_selection'] === 'fixture'
            && $params['business_id'] === 42, 'Catalog editing must use the marketplace editing receipt.');
        expectCatalogAgent($image === in_array('generateAssets', array_column(array_column($params['tools'], 'function'), 'name'), true),
            'A scoped text edit cannot request an image replacement.');
        $turn = $round++;
        $step = $rounds[$turn] ?? [];
        if (is_callable($step)) $step = $step($params['messages']);
        if (isset($step['raw'])) return $step['raw'];
        if (!$step) return ['content'=>'修改已应用'];
        $calls = [];
        foreach ($step as $index=>[$name, $arguments]) {
            $calls[] = ['id'=>"$turn-$index", 'type'=>'function', 'function'=>['name'=>$name,
                'arguments'=>json_encode((object)$arguments, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)]];
        }
        return ['tool_calls'=>$calls];
    });
}

$path = 'components.0.elements.1.runs.0.text';
$titlePath = 'components.0.elements.0.runs.0.text';
$read = static fn(int $page, string $address): array => ['getSlideAtIndex', ['index'=>$page, 'elementPath'=>$address]];
$update = static fn(int $page, string $address, string $text = '续航体验覆盖日常使用。'): array =>
    ['updateElement', ['index'=>$page, 'elementPath'=>$address, 'text'=>$text]];
$slides = [catalogAgentPage('新品手机发布会'), catalogAgentPage('核心体验'), catalogAgentPage('互动环节')];
$selected = 'catalog:'.$path;
$result = replayCatalogAgent($slides, [
    [['getSlideAtIndex', ['index'=>1]]],
    static function (array $messages) use ($path, $update): array {
        $tool = json_decode(end($messages)['content'], true, 10, JSON_THROW_ON_ERROR);
        expectCatalogAgent($tool['result']['elements'] === [['elementPath'=>$path, 'type'=>'text', 'value'=>'续航体验，聚焦日常使用。']],
            'The default selection read must expose just one original text leaf.');
        return [$update(1, $path)];
    },
], $selected);
$expected = $slides;
$expected[1]['presenton_layout']['components'][0]['elements'][1]['runs'][0]['text'] = '续航体验覆盖日常使用。';
expectCatalogAgent($result['changed'] && $result['slides'] === $expected && $result['image_job'] === null,
    'Only the selected text may change. Preserve every layout node, another page, numeric data and picture receipt.');

foreach ([
    [[$update(1, $path)]],
    [[$read(1, $path), $read(2, $path)], [$update(1, $path), $update(2, $path)]],
    [[$read(1, $path), $read(1, $titlePath)], [$update(1, $path), $update(1, $titlePath, '越界更新')]],
    [[$read(1, $path)], [$update(1, $path), ['updateElement', ['index'=>1, 'elementPath'=>$path, 'text'=>'另一句', 'position'=>[4,5]]]]],
    [[$read(1, $path)], [$update(1, $path)], ['raw'=>['finish_reason'=>'length','content'=>'修改已应用']]],
    [[$read(1, $path)], [$update(1, $path)], ['raw'=>['billing'=>['billing_status'=>'settlement_pending'],'content'=>'修改已应用']]],
    [[$read(1, $path)], [$update(1, $path, '电池容量达到7200毫安时。')]],
] as $rounds) {
    $failure = replayCatalogAgent($slides, $rounds, $selected);
    expectCatalogAgent(!$failure['changed'] && $failure['slides'] === $slides,
        'Out-of-scope, unread, invalid, unsupported and unsettled edits must leave the deck intact.');
}

$secondText = '续航体验面向日常使用。';
$second = replayCatalogAgent($result['slides'], [[$read(1, $path)], [$update(1, $path, $secondText)]], $selected);
$expected[1]['presenton_layout']['components'][0]['elements'][1]['runs'][0]['text'] = $secondText;
expectCatalogAgent($second['changed'] && $second['slides'] === $expected, 'A second scoped edit must use the persisted first edit as its input.');

$chartPath='components.0.elements.2';
$tablePath='components.0.elements.4';
$cell=static fn(string $text)=>['runs'=>[['text'=>$text,'font'=>['size'=>18]]]];
$slides[1]['presenton_layout']['components'][0]['elements'][]=[
    'type'=>'table','columns'=>[$cell('周期'),$cell('数量')],'rows'=>[['cells'=>[$cell('本期'),$cell('17')]]],
];
$scope='catalog-scope:'.$chartPath.','.$tablePath;
$object=static fn(string $path,array $patch)=>['updateElement',['index'=>1,'elementPath'=>$path]+$patch];
$line=$object($chartPath,['chart'=>['chartType'=>'bar','colors'=>['#286A47'],'legend'=>true]]);
$fix=$object($tablePath,['tableCell'=>['section'=>'rows','columnIndex'=>1,'rowIndex'=>0,'text'=>'21']]);
$both=[$read(1,$chartPath),$read(1,$tablePath)];
$response=replayCatalogAgent($slides,[$both,[$line,$fix]],$scope,'折线图改成柱状图，表格中本期数量改为21');
$expected=$slides;
$expected[1]['presenton_layout']['components'][0]['elements'][2]=array_replace(
    $slides[1]['presenton_layout']['components'][0]['elements'][2],['chart_type'=>'bar','legend'=>true,'colors'=>['#286A47']]);
$expected[1]['presenton_layout']['components'][0]['elements'][4]['rows'][0]['cells'][1]['runs'][0]['text']='21';
expectCatalogAgent($response['slides']==$expected && $response['changed'],'Read and patch native chart and table data without affecting styling or other elements.');
$rewrite=$object($chartPath,['chart'=>['series'=>[['name'=>'使用时间','values'=>[13,96]]]]]);
foreach ([
    [[$both,[$line,$fix]],$scope,'给图表设置颜色'],
    [[$both,[$line,$rewrite]],$scope,'调整图表配色'],
    [[$both,[$line,$fix]],'catalog-scope:'.$chartPath,'将本期改为21'],
    [[[$fix]],$scope,'将本期改为21'],
    [[$both,[$object($tablePath,['tableCell'=>['section'=>'rows','rowIndex'=>1,'columnIndex'=>1,'text'=>'21']])]],$scope,'改为21'],
] as [$steps,$target,$instruction]) {
    $reply=replayCatalogAgent($slides,$steps,$target,$instruction);
    expectCatalogAgent(!$reply['changed'] && $reply['slides']===$slides,'Atomic object rollback failed.');
}
$reply=replayCatalogAgent($slides,[$both,[$rewrite]],$scope,'上期使用时间更正为96小时');
expectCatalogAgent($reply['changed'] && $reply['slides'][1]['presenton_layout']['components'][0]['elements'][2]['series'][0]['values']===[13,96],
    'Use a user-specified correction on a single existing chart point.');

$multi=replayCatalogAgent($slides,[
    [['getAvailableLayouts',[]],['getContentSchemaFromLayoutId',['layoutId'=>'own-layout']]],
    [$read(0,$path),$read(2,$path)],[$update(0,$path),$update(2,$path)],
], 'page','请把第1页和第3页的段落改为「续航体验覆盖日常使用。」');
expectCatalogAgent($multi['changed'] && $multi['slides'][1]===$slides[1] && $multi['slides'][0]!==$slides[0]
    && $multi['slides'][2]!==$slides[2] && count($multi['tools'])===6,'Use the project template catalogue and only explicitly requested pages.');
$note=replayCatalogAgent($slides,[[$read(1,'speaker_note')],[$update(1,'speaker_note','续航体验覆盖日常使用。')]],
    'page','将本页备注改为「续航体验覆盖日常使用。」');
expectCatalogAgent($note['changed'] && $note['slides'][1]['notes']==='续航体验覆盖日常使用。','Allow explicit speaker note edits.');
$forbidden=replayCatalogAgent($slides,[[$read(1,'speaker_note')],[$update(1,'speaker_note')]],$scope,'改全稿备注');
expectCatalogAgent(!$forbidden['changed'],'An element selection takes precedence over full deck instructions.');

$delete=['deleteSlide',['index'=>1]];
$erase=[[$read(1,$path)],[$delete]];
$removed=replayCatalogAgent($slides,$erase,'page','删除当前页');
$ids=array_column(PptPageEdits::identify(42,$slides),'slide_id');
expectCatalogAgent($removed['changed'] && array_column($removed['slides'],'slide_id')===[$ids[0],$ids[2]]
    && isset($removed['page_batch']['options']['removed_pages'][$ids[1]]) && count($removed['page_batch']['rows'])===2,
    'Delete only the requested page and keep a recoverable receipt and aligned outline.');
foreach ([
    [[[$delete]],'page','删除当前页'],
    [$erase,'page','请不要删除当前页'],
    [$erase,'page','删除第3页'],
    [$erase,$selected,'删除当前页'],
    [[[$read(1,$path)],[$delete,$delete]],'page','删除当前页'],
    [[...$erase,['raw'=>['finish_reason'=>'length']]],'page','删除当前页'],
] as [$steps,$target,$instruction]) {
    $reply=replayCatalogAgent($slides,$steps,$target,$instruction);
    expectCatalogAgent(!$reply['changed'] && !isset($reply['page_batch']) && $reply['slides']===$slides,
        'No partial or unrequested structural change may survive a failed turn.');
}

$element=['type'=>'text','text'=>'测试文字','x'=>32,'y'=>100,'width'=>220,'height'=>70,'color'=>'#213D57'];
$add=static fn(array $node)=>['addElement',['index'=>1,'element'=>json_encode($node)]];
$added=replayCatalogAgent($slides,[[$read(1,$path)],[$add($element)]],'page','请添加文本框，内容为测试文字');
expectCatalogAgent($added['changed'] && $added['slides'][1]['presenton_layout']['elements'][0]['runs'][0]['text']==='测试文字',
    'Append a grounded text box through the regular canvas validator.');
foreach ([['x'=>1250],['color'=>'invalid'],['text'=>'增长了96%']] as $bad) {
    $reply=replayCatalogAgent($slides,[[$read(1,$path)],[$add($bad+$element)]],'page','请添加文本框，内容为测试文字');
    expectCatalogAgent(!$reply['changed'],'Reject ungrounded or malformed new elements.');
}
$removeObject=static fn(string $path)=>['deleteElement',['index'=>1,'elementPath'=>$path]];
$reply=replayCatalogAgent($slides,[[$read(1,$chartPath)],[$removeObject($chartPath)]],'catalog-scope:'.$chartPath,'删除所选图表');
$expected=$slides;
array_splice($expected[1]['presenton_layout']['components'][0]['elements'],2,1);
expectCatalogAgent($reply['changed'] && $reply['slides']===$expected,'Remove only the selected chart and keep all image receipts.');
$reply=replayCatalogAgent($slides,[$both,[$removeObject($tablePath)]],$scope,'删除图表');
expectCatalogAgent(!$reply['changed'],'The model cannot substitute a table for the requested chart.');
$imagePath='components.0.elements.3';
$imageStep=[['generateAssets',['assets'=>[['kind'=>'image','prompt'=>'蓝色手机']]]]];
$imageSteps=[[$read(1,$imagePath)],$imageStep];
$reply=replayCatalogAgent($slides,$imageSteps,'catalog-scope:'.$imagePath,'替换这张图片',true);
expectCatalogAgent($reply['changed'] && $reply['image_job']===['page'=>1,'figure'=>'slot-4','prompt'=>'蓝色手机']
    && $reply['slides'][1]['figures'][0]['asset_key']==='approved-image','Stage the selected image without losing its original receipt.');
$reply=replayCatalogAgent($slides,[...$imageSteps,['raw'=>['billing'=>['billing_status'=>'settlement_pending']]]],
    'catalog-scope:'.$imagePath,'替换这张图片',true);
expectCatalogAgent(!$reply['changed'] && $reply['image_job']===null && $reply['slides']===$slides,'Unsettled edits cannot enqueue a paid image.');
$blankSlides=$slides;
$blankSlides[]=PptPageEdits::newPage(PptPageEdits::blank());
$layoutArgs=['index'=>2,'layoutId'=>'__blank_slide__','content'=>json_encode(['title'=>'核心体验'])];
$discover=[['getAvailableLayouts',[]],['getContentSchemaFromLayoutId',['layoutId'=>'__blank_slide__']],$read(1,$path)];
$swap=['updateSlide',['index'=>1]+$layoutArgs];
$reply=replayCatalogAgent($blankSlides,[$discover,[$swap]],'page','请更换当前页的版式');
expectCatalogAgent(!$reply['changed'] && $reply['slides']===$blankSlides,
    'A layout with no room for existing chart, table or image cannot replace the original slide.');
$insert=['addNewSlideLayout',$layoutArgs];
$reply=replayCatalogAgent($blankSlides,[$discover,[$insert]],'page','在当前页后面新增一页，标题为核心体验');
expectCatalogAgent($reply['changed'] && count($reply['slides'])===5 && $reply['page_batch']['rows'][2]['title']==='核心体验',
    'Insert only a schema-inspected layout from this project.');
$reply=replayCatalogAgent($blankSlides,[[$read(1,$path)],[$insert]],'page','新增一页，标题为核心体验');
expectCatalogAgent(!$reply['changed'],'An unread layout must not be inserted.');
$reply=replayCatalogAgent([...$blankSlides,$slides[0]],[$discover,[$insert]],'page','新增一页，标题为核心体验');
expectCatalogAgent(!$reply['changed'],'The same tenant page limit applies to the assistant and manual insertion.');

$blank=replayCatalogAgent($slides,[[$read(1,$path)],[['addNewSlide',['index'=>null]]]],'page','在末尾添加空白页');
expectCatalogAgent($blank['changed'] && $blank['slides'][3]['layout_id']==='__blank_slide__','Append a blank slide with a fresh id.');
$blocks=$slides;
[$title,$body,$chart,$image]=$blocks[1]['presenton_layout']['components'][0]['elements'];
$chart+=['position'=>['x'=>5,'y'=>6],'size'=>['width'=>310,'height'=>180]];
$parts=[
    ['id'=>'heading','elements'=>[$title],'position'=>['x'=>10,'y'=>15]],
    ['id'=>'graph','elements'=>[$chart],'position'=>['x'=>400,'y'=>145]],
    ['id'=>'media','elements'=>[$image],'position'=>['x'=>20,'y'=>10]],
];
$blocks[1]['presenton_layout']['components']=$parts;
$change=static fn(string $id,string $action,array $extra=[])=>['updateComponent',
    ['index'=>1,'componentId'=>$id,'action'=>$action]+$extra];
$all=[['getSlideAtIndex',['index'=>1]]];
$first='catalog-scope:components.0';
$graph='catalog-scope:components.1';
$last='catalog-scope:components.2';
$reply=replayCatalogAgent($blocks,[$all,[$change('graph','bringToFront')]],$graph,'将图表组件置顶');
expectCatalogAgent(array_column($reply['slides'][1]['presenton_layout']['components'],'id')===['heading','media','graph'],'Layer order.');
$reply=replayCatalogAgent($blocks,[$all,[$change('graph','update',['position'=>['x'=>50,'y'=>200]])]],$graph,'移动图表组件');
expectCatalogAgent($reply['slides'][1]['presenton_layout']['components'][1]['position']===['x'=>50,'y'=>200],'Position a whole selected component.');
$reply=replayCatalogAgent($blocks,[$all,[$change('heading','group',['componentIds'=>['heading','graph']])]],$first.',components.1','组合所选组件');
$group=$reply['slides'][1]['presenton_layout']['components'][0];
expectCatalogAgent($reply['changed'] && $group['elements'][1]['position']===['x'=>395,'y'=>136]
    && $group['elements'][1]['series']===$chart['series'],'Preserve absolute positions and chart values after grouping.');
$split=replayCatalogAgent($reply['slides'],[$all,[$change($group['id'],'ungroup')]],$first,'取消组合');
expectCatalogAgent(count($split['slides'][1]['presenton_layout']['components'])===3,'Ungroup selected objects.');
$reply=replayCatalogAgent($blocks,[$all,[$change('media','duplicate')]],$last,'复制图片组件');
$copy=$reply['slides'][1];
expectCatalogAgent(count($copy['figures'])===2 && $copy['figures'][1]['id']!==$copy['figures'][0]['id']
    && $copy['figures'][1]['asset']===$copy['figures'][0]['asset']
    && $copy['presenton_layout']['components'][3]['elements'][0]['asset_slot']===$copy['figures'][1]['id'],'Independent slots for duplicated assets.');
$removed=replayCatalogAgent($blocks,[$all,[['deleteComponent',['index'=>1,'componentId'=>'media']]]],$last,'删除图片组件');
expectCatalogAgent($removed['changed'] && !$removed['slides'][1]['figures'],'Remove only unreferenced figure receipts.');
$reuse=['addComponent',['index'=>1,'sourceBlockId'=>'slide-1-block-1','component'=>'{"position":{"x":200,"y":200}}']];
$reply=replayCatalogAgent($blocks,[$all,[['getAvailableBlocks',['elementType'=>'chart']]],[$reuse]],'page','复用图表组件');
expectCatalogAgent($reply['changed'] && $reply['slides'][1]['presenton_layout']['components'][3]['elements'][0]===$chart,
    'Only a previously discovered project block may be reused.');
foreach ([
    [$graph,$change('graph','update',['position'=>['x'=>1200,'y'=>8]]),'移动组件'],
    [$first,$change('graph','bringToFront'),'置顶组件'],
    [$graph.'.elements.0',$change('graph','duplicate'),'复制图表组件'],
    [$last,$change('media','duplicate'),'不要复制图片组件'],
    ['page',$reuse,'复用图表组件'],
] as [$selection,$call,$instruction]) {
    $reply=replayCatalogAgent($blocks,[$all,[$call]],$selection,$instruction);
    expectCatalogAgent(!$reply['changed'] && $reply['slides']===$blocks,'No uninspected, negated, out-of-scope or off-canvas block edits.');
}


$scaled=$change('graph','update',['size'=>['width'=>630,'height'=>372]]);
$reply=replayCatalogAgent($blocks,[$all,[$scaled]],$graph,'放大图表组件');
$resized=$reply['slides'][1]['presenton_layout']['components'];
$node=$resized[1]['elements'][0];
expectCatalogAgent($reply['changed'] && $resized[0]===$parts[0] && $resized[2]===$parts[2]
    && $node['size']['width']==620 && $node['position']['x']==10 && $node['series']===$chart['series'],'Scale the coordinate space only.');
$moved=$scaled;
$moved[1]['position']=['x'=>0,'y'=>0];
$reply=replayCatalogAgent($blocks,[$all,[$moved]],$graph,'放大图表组件');
expectCatalogAgent(!$reply['changed'],'Resizing alone cannot move the origin.');
$reply=replayCatalogAgent($blocks,[$all,[$scaled]],$graph,'不要放大图表组件');
expectCatalogAgent(!$reply['changed'],'Negative resize instruction.');
$create=static fn(string $text)=>['createComponent',['index'=>1,'component'=>json_encode([
    'position'=>['x'=>40,'y'=>60],'elements'=>[
        ['type'=>'rectangle','x'=>0,'y'=>0,'width'=>200,'height'=>95],
        ['type'=>'text','text'=>$text,'x'=>10,'y'=>10,'width'=>180,'height'=>70,'color'=>'#FFFFFF'],
    ]])]];
$reply=replayCatalogAgent($blocks,[$all,[$create('本期使用时间13小时')]],'page','创建一个使用时间卡片');
expectCatalogAgent($reply['changed'] && count($reply['slides'][1]['presenton_layout']['components'][3]['elements'])===2,'Compose new block from supplied text.');
$reply=replayCatalogAgent($blocks,[$all,[$create('本期使用时间42小时')]],'page','创建一个使用时间卡片');
expectCatalogAgent(!$reply['changed'],'Reject unsupported claims in new blocks.');
$insert=$imageStep;
$insert[0][1]['frame']=['x'=>960,'y'=>20,'width'=>300,'height'=>100];
foreach ([true,false] as $hasImage) {
    $deck=$slides;
    if (!$hasImage) {
        array_pop($deck[1]['presenton_layout']['components'][0]['elements']);
        $deck[1]['figures']=[];
    }
    $reply=replayCatalogAgent($deck,[$all,$insert],'page','新增一张手机配图',true);
    $next=$reply['slides'][1];
    expectCatalogAgent($reply['changed'] && $next['presenton_layout']['components']===$deck[1]['presenton_layout']['components']
        && $next['presenton_layout']['elements'][0]['asset_slot']===$reply['image_job']['figure']
        && count($next['figures'])===($hasImage ? 2 : 1),'Stage a new slot without overwriting an image.');
}
$insert[0][1]['frame']['x']=1200;
$reply=replayCatalogAgent($slides,[$all,$insert],'page','新增一张手机配图',true);
expectCatalogAgent(!$reply['changed'] && !$reply['image_job'],'Do not queue images beyond the canvas.');

echo "Presenton template Agent scope, receipts, numeric evidence and atomic edits passed.\n";
