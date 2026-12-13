<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\PptCatalogEditAgent;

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

function replayCatalogAgent(array $slides, array $rounds, string $target, string $message = '请把这段改成「续航体验覆盖日常使用。」'): array
{
    $project = ['id'=>42, 'tenant_id'=>1, 'user_id'=>8, 'title'=>'新品手机发布会', 'file_name'=>'测试资料',
        'source'=>'本期使用时间13小时，上期使用时间15小时。', 'model'=>'fixture'];
    $options = ['agent_request'=>['page'=>1, 'target'=>$target, 'message'=>$message]];
    $round = 0;
    return PptCatalogEditAgent::run($project, $options, $slides, static function (array $params) use (&$round, $rounds): array {
        expectCatalogAgent($params['action_code'] === 'ppt_edit_agent' && $params['model_selection'] === 'fixture'
            && $params['business_id'] === 42, 'Catalog editing must use the marketplace editing receipt.');
        expectCatalogAgent(!in_array('generateAssets', array_column(array_column($params['tools'], 'function'), 'name'), true),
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

echo "Presenton template Agent scope, receipts, numeric evidence and atomic edits passed.\n";
