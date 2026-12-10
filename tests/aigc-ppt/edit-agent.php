<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\{PptDeck,PptEditAgent,PptExport};

function expect(bool $ok, string $reason): void
{
    if (!$ok) throw new RuntimeException($reason);
}
$source = '用户提供的用地平衡表，面积单位万平方米。2024年仓储45.2、公园11.2；2027年仓储5.0、公园32.0。';
$cover = PptDeck::slide(['title'=>'城市更新','layout'=>'cover','summary'=>''],[]);
$chart = PptDeck::slide(['title'=>'用地对比','layout'=>'chart','summary'=>'折线说明'],[
    'chart_type'=>'line','chart'=>[['label'=>'2024','value'=>45.2],['label'=>'2027','value'=>5]],
    'series'=>[['name'=>'仓储','values'=>[45.2,5]],['name'=>'公园','values'=>[11.2,32]]],
    'unit'=>'万平方米','source_label'=>'用户提供的用地平衡表','notes'=>'保留原备注',
]);
PptDeck::checkChartEvidence($chart,$source);
$chart['asset'] = ['uri'=>'private/fixture.png'];
$chart['asset_key'] = 'fixture-key';
$slides = [$cover,$chart];
$steps = [
    ['tool'=>'read_source'],['tool'=>'read_pages','pages'=>[2]],
    ['tool'=>'apply','changes'=>[['op'=>'patch','page'=>2,'fields'=>['title'=>'土地用途转型']]],'message'=>'第二页标题已修改'],
];
$call = static function (string $prompt) use (&$steps): array {
    expect(!str_contains($prompt,'private/fixture.png'),'asset receipt disclosed to model');
    if (count($steps) === 1) expect(str_contains($prompt,'2027年仓储') && str_contains($prompt,'保留原备注'),'missing tool results');
    return array_shift($steps);
};
$turn = PptEditAgent::run($slides,$source,1,'只改第二页标题',[],16,$call);
expect($turn['slides'][1] === array_replace($chart,['title'=>'土地用途转型']) && $turn['slides'][0] === $cover,'partial edit changed original data');
expect($turn['tools'] === ['read_source','read_pages','apply'],'trace missing');
$steps = [
    ['tool'=>'read_pages','pages'=>[1,2]],
    ['tool'=>'apply','changes'=>[['op'=>'insert','page'=>2,'fields'=>['layout'=>'list','title'=>'行动','points'=>['复核材料']]],
        ['op'=>'move','page'=>3,'to'=>1],['op'=>'delete','page'=>2]],'message'=>'已调整顺序'],
];
$turn2 = PptEditAgent::run($turn['slides'],$source,1,'调整页序',[['user'=>'上一轮','assistant'=>$turn['message']]],16,
    static function (string $prompt) use (&$steps): array {
        expect(str_contains($prompt,'第二页标题已修改'),'lost conversation history');
        return array_shift($steps);
    });
expect(array_column($turn2['slides'],'title')===['土地用途转型','行动'],'wrong insertion/move/delete order');
$count = 0;
try {
    PptEditAgent::run($slides,$source,1,'修改',[],16,static function () use (&$count): array {
        $count++;
        return $count===1 ? ['tool'=>'read_pages','pages'=>[2]] : ['tool'=>'apply','message'=>'完成','changes'=>[
            ['op'=>'patch','page'=>2,'fields'=>['title'=>'不得部分保存']],['op'=>'patch','page'=>1,'fields'=>['asset'=>[]]]]];
    });
    throw new RuntimeException('invalid edit accepted');
} catch (InvalidArgumentException $e) {
    expect($count===5 && $slides[1]['title']==='用地对比','budget exceeded or leaked partial edit');
}
try {
    PptDeck::checkChartEvidence($chart,'仅要求介绍城市更新。');
    throw new RuntimeException('chart without quantitative evidence accepted');
} catch (InvalidArgumentException $e) {}
$loss = PptDeck::slide(['title'=>'变化','layout'=>'chart','summary'=>''],[
    'chart'=>[['label'=>'甲','value'=>-2],['label'=>'乙','value'=>4]],'chart_type'=>'line',
]);
PptDeck::checkChartEvidence($loss,'甲为−2，乙为4。');
expect($loss['chart'][0]['value']===-2.0,'lost negative values');
$file = tempnam(sys_get_temp_dir(),'ppt-line-');
try {
    PptExport::write([$cover,$chart],'minimal',$file);
    $zip = new ZipArchive();
    expect($zip->open($file)===true,'invalid PPTX');
    $chartXml = '';
    for ($i=0;$i<$zip->numFiles;$i++) {
        $name = $zip->getNameIndex($i);
        if (preg_match('~^ppt/charts/chart[^/]*\\.xml$~',$name)) $chartXml .= $zip->getFromIndex($i);
    }
    expect(str_contains($chartXml,'lineChart') && str_contains($chartXml,'万平方米') && str_contains($chartXml,'45.2'),'missing editable trend/units');
    expect(str_contains($zip->getFromName('ppt/slides/slide2.xml'),'用户提供的用地平衡表'),'missing source');
    $zip->close();
} finally { unlink($file); }
echo "Scoped editing tools, atomic edits, bounded repair, conversation, quantitative evidence and native line chart passed\n";

$parts = [
    ['id'=>'finding','col'=>0,'row'=>0,'w'=>7,'h'=>6,'heading'=>'调整用途','text'=>'核对工业仓储的实际利用情况。','style'=>'accent'],
    ['id'=>'action','col'=>7,'row'=>0,'w'=>5,'h'=>6,'heading'=>'下一步','text'=>'审阅用地平衡表。','style'=>'card'],
];
$scenePage = PptDeck::slide(['title'=>'方案','summary'=>'','layout'=>'compare'],['scene'=>['version'=>2,'blocks'=>$parts]]);
$steps = [['tool'=>'read_pages','pages'=>[2]],['tool'=>'apply','message'=>'已修改区块','changes'=>[['op'=>'patch_block','page'=>2,'id'=>'action','fields'=>['heading'=>'复核步骤']]]]];
$edit = PptEditAgent::run([$cover,$scenePage],$source,1,'只改右侧标题',[],16,static function () use (&$steps) {return array_shift($steps);});
$updated = $edit['slides'][1]['scene']['blocks'];
expect($updated[0]===$scenePage['scene']['blocks'][0] && $updated[1]['heading']==='复核步骤','element edit changed sibling');
$parts[1]['col']=4;
try {
    \app\common\service\app\aigc_ppt\PptScene::normalize(['version'=>2,'blocks'=>$parts]);
    throw new RuntimeException('overlapping regions accepted');
} catch (InvalidArgumentException $e) {}
$file = tempnam(sys_get_temp_dir(),'ppt-block-');
try {
    PptExport::write($edit['slides'],'minimal',$file);
    $zip=new ZipArchive();expect($zip->open($file)===true,'invalid scene export');
    $xml=$zip->getFromName('ppt/slides/slide2.xml');
    expect(str_contains($xml,'复核步骤') && str_contains($xml,'审阅用地平衡表。') && str_contains($xml,'调整用途'),'lost native block text');
    $zip->close();
} finally { unlink($file); }
echo "Semantic slide blocks, overlap rejection, stable element editing and PowerPoint text export passed\n";

$media = [
    ['title'=>'城市更新','layout'=>'cover'],
    ['title'=>'步行网络','layout'=>'compare','figures'=>[
        ['id'=>'entry','heading'=>'入口','text'=>'入口空间','brief'=>'街景','asset_key'=>'one','asset'=>['uri'=>'first.png']],
        ['id'=>'exit','heading'=>'出口','text'=>'交通转接','brief'=>'路口','asset_key'=>'two','asset'=>['uri'=>'second.png']],
    ]],
];
$reply = [
    ['tool'=>'read_pages','pages'=>[2]],
    ['tool'=>'apply','message'=>'已交换图片','changes'=>[
        ['op'=>'swap_figure_images','page'=>2,'id'=>'entry','with'=>'exit'],
        ['op'=>'patch_figure','page'=>2,'id'=>'exit','fields'=>['heading'=>'换乘出口']],
    ]],
];
$result = PptEditAgent::run($media,'',1,'交换图片区块并修改出口标题',[],16,
    static function () use (&$reply): array { return array_shift($reply); });
$figures = $result['slides'][1]['figures'];
if ($figures[0]['asset']['uri'] !== 'second.png' || $figures[1]['asset_key'] !== 'one' || $figures[1]['heading'] !== '换乘出口' || $figures[0]['text'] !== '入口空间') {
    throw new RuntimeException('局部修改破坏图片资产或未选中的内容');
}
echo "Independent figure edits passed\n";

$outside = ['op'=>'patch_block','page'=>2,'id'=>'finding','fields'=>['heading'=>'越界修改']];
$inside = ['op'=>'patch_block','page'=>2,'id'=>'action','fields'=>['heading'=>'已复核']];
$round = 0;
$focused = PptEditAgent::run([$cover,$scenePage],$source,1,'修改选区标题',[],16,
    static function (string $prompt) use (&$round,$outside,$inside): array {
        $round++;
        if ($round === 2) expect(str_contains($prompt,'修改超出所选元素范围'),'missing selection feedback');
        return ['tool'=>'apply','message'=>'已完成','changes'=>$round === 1 ? [$inside,$outside] : [$inside]];
    }, 'block:action');
expect($round === 2 && $focused['slides'][1]['scene']['blocks'][0] === $scenePage['scene']['blocks'][0]
    && $focused['slides'][1]['scene']['blocks'][1]['heading'] === '已复核','selected edit escaped its scope');
try {
    PptEditAgent::target($scenePage,'block:missing');
    throw new RuntimeException('missing selection accepted');
} catch (InvalidArgumentException) {}
echo "Selected element restriction and recovery passed\n";

$composition = ['version'=>2,'visuals'=>[
    ['type'=>'chart','col'=>0,'row'=>0,'w'=>7,'h'=>6],
    ['type'=>'image','col'=>7,'row'=>0,'w'=>5,'h'=>3,'caption'=>'调查样方']
], 'blocks'=>[['id'=>'finding','col'=>7,'row'=>3,'w'=>5,'h'=>3,'heading'=>'优先复查','text'=>'记录低水位位置','style'=>'accent']]];
$sample = PptDeck::smartSlide(['title'=>'湿地调查','layout'=>'chart'],['scene'=>$composition,
    'chart'=>[['label'=>'春','value'=>16],['label'=>'秋','value'=>24]],'image_brief'=>'调查样方'], '春季16，秋季24');
expect(count($sample['scene']['visuals']) === 2 && count(\app\common\service\app\aigc_ppt\PptFigures::plan([$sample],false)) === 1,'mixed evidence or photo request missing');
$apply = ['tool'=>'apply','message'=>'调整版面','changes'=>[['op'=>'patch','page'=>2,'fields'=>['subtitle'=>'按两季读数复查样点']]],
    'image'=>['page'=>2,'figure'=>'','prompt'=>'水位调查样方']];
$read = ['tool'=>'read_pages','pages'=>[2]];
$steps = [$read,$apply];
$next = static function () use (&$steps): array {return array_shift($steps);};
$reply = PptEditAgent::run([$cover,$sample],'',1,'补图并修改本页副标题',[],8,$next,'page',true);
expect($reply['image_job'] === ['page'=>1,'figure'=>'','prompt'=>'水位调查样方'] && $reply['slides'][0] === $cover && $reply['slides'][1]['subtitle'] !== $sample['subtitle'],'combined edit or image target lost');
foreach ([[$apply,'page',false],[$apply,'title',true],[array_replace($apply,['image'=>['page'=>1,'prompt'=>'图']]),'page',true]] as [$invalid,$target,$enabled]) {
    $steps = [$read,$invalid,['tool'=>'answer','message'=>'请调整范围']];
    $rejected = PptEditAgent::run([$cover,$sample],'',1,'改稿',[],8,$next,$target,$enabled);
    expect(!$rejected['changed'] && !$rejected['image_job'] && $rejected['slides'] === [$cover,$sample],'unauthorized image or partial patch applied');
}
$invalid = $composition;
$invalid['visuals'][0]['w'] = 9;
try {
    \app\common\service\app\aigc_ppt\PptScene::normalize($invalid);
    throw new RuntimeException('overlapping chart and image accepted');
} catch (InvalidArgumentException) {}
$fallback = PptDeck::smartSlide(['title'=>'培训计划','layout'=>'chart'],['scene'=>$composition,'chart'=>$sample['chart']], '没有量化数据');
expect($fallback['layout'] === 'list' && !in_array('chart',array_column($fallback['scene']['visuals'],'type'),true),'unsupported chart survived fallback');
echo "Composite layout, authorized image, atomic rejection and source fallback passed\n";

$designCall = static fn()=>['tool'=>'design_page','page'=>2,'composition'=>'image-right','cards'=>[
    ['heading'=>'复核记录','text'=>'复核样方边界'],['heading'=>'交接','text'=>'二次记录同一位置']],'image_brief'=>'样方样貌'];
$one = PptEditAgent::run([$cover,$scenePage],'',1,'保留标题，左侧两条说明，右侧补图',[],8,$designCall,'page',true);
expect($one['image_job']['page']===1 && $one['tools']===['design_page','apply'] && $one['slides'][0]===$cover
    && $one['slides'][1]['scene']['visuals'][0]['col']===5,'single action scene and image failed');
