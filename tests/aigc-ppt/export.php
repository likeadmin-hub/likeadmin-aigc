<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use app\common\service\app\aigc_ppt\{PptDeck, PptExport, PptInput};

$outline = PptDeck::outline([
    ['title' => '城市更新方案与中文长标题测试', 'layout' => 'cover'],
    ['title' => '实施计划', 'layout' => 'table'],
    ['title' => '阶段预算', 'layout' => 'chart'],
]);
$slides = [
    PptDeck::slide($outline[0], ['subtitle' => '汇报材料']),
    PptDeck::slide($outline[1], ['rows' => [['阶段', '投入', '单位'], ['第一阶段', '23 万元', '人民币']]]),
    PptDeck::slide($outline[2], ['chart' => [['label' => '第一阶段', 'value' => 23], ['label' => '第二阶段', 'value' => 48]]]),
];
$file = tempnam(sys_get_temp_dir(), 'ppt-export-test-');
try {
    PptExport::write($slides, 'business', $file);
    $text = PptInput::readPowerPoint($file);
    if (!str_contains($text, '城市更新方案与中文长标题测试') || !str_contains($text, '23 万元')) throw new RuntimeException('导出后的文字或表格内容丢失');
    $zip = new ZipArchive();
    if ($zip->open($file) !== true) throw new RuntimeException('导出文件不可读取');
    $chart = false;
    $spreadsheet = false;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = (string)$zip->getNameIndex($i);
        if (preg_match('~^ppt/charts/chart[^/]*\.xml$~', $name)) $chart = true;
        if (preg_match('~^ppt/embeddings/[^/]+\.xlsx$~i', $name)) $spreadsheet = true;
    }
    if (!$chart || !$spreadsheet) throw new RuntimeException('缺少可编辑的图表或图表数据');
    $xml = new DOMDocument();
    $xml->loadXML($zip->getFromName('ppt/presentation.xml'));
    $ids = $xml->getElementsByTagNameNS('http://schemas.openxmlformats.org/presentationml/2006/main', 'sldId');
    $first = $ids->item(0);
    $first->parentNode->insertBefore($ids->item(1), $first);
    $zip->addFromString('ppt/presentation.xml', $xml->saveXML());
    $zip->close();
    $reordered = explode("\n\n第 2 页", PptInput::readPowerPoint($file), 2);
    if (count($reordered) !== 2 || !str_contains($reordered[0], '实施计划') || !str_contains($reordered[1], '城市更新方案')) {
        throw new RuntimeException('重新排序后的 PPTX 导入页序有误');
    }
    echo "PPTX text, table, editable chart and reordered slide import passed\n";
} finally {
    if (is_string($file) && is_file($file)) unlink($file);
}

$stream = new \app\common\service\app\aigc_ppt\PptSlideStream();
$json = json_encode(['slides'=>[['title'=>'括号 } 和 " 引号','chart'=>[['label'=>'甲','value'=>17]]],['title'=>'结束']]],JSON_UNESCAPED_UNICODE);
$pages = [];
foreach (str_split($json,3) as $part) array_push($pages,...$stream->append($part));
if ($pages !== json_decode($json,true)['slides']) throw new RuntimeException('流式分页丢失内容');
if ($slides[0]['frame'] !== 'classic') throw new RuntimeException('旧项目默认版式有误');

$media = [
    PptDeck::slide(['title'=>'新品手机发布会','layout'=>'cover'],['subtitle'=>'移动体验与工业设计','media_side'=>'left','image_brief'=>'产品主视觉']),
    PptDeck::slide(['title'=>'细节结构','layout'=>'compare'],['figures'=>[
        ['id'=>'frame','heading'=>'金属边框','text'=>'连续曲面','brief'=>'侧面细节'],
        ['id'=>'back','heading'=>'磨砂背板','text'=>'表面处理','brief'=>'背板细节'],
        ['id'=>'lens','heading'=>'镜头模组','text'=>'光学布局','brief'=>'镜头细节'],
    ]]),
    $slides[2],
];
if (count(\app\common\service\app\aigc_ppt\PptFigures::plan($media, false)) !== 4) throw new RuntimeException('配图计划与页面内容不符');
$png = tempnam(sys_get_temp_dir(), 'ppt-media-');
$file = tempnam(sys_get_temp_dir(), 'ppt-smart-');
try {
    $fixture = imagecreatetruecolor(960, 540);
    imagefill($fixture, 0, 0, imagecolorallocate($fixture, 21, 57, 91));
    imagepng($fixture, $png);
    PptExport::write($media, 'technology', $file, $png, null, [1 => ['figures'=>array_fill_keys(['frame','back','lens'],$png)]]);
    $zip = new ZipArchive();
    if ($zip->open($file) !== true) throw new RuntimeException('Smart 文件不可读取');
    $page = new DOMDocument();
    $page->loadXML($zip->getFromName('ppt/slides/slide2.xml'));
    $namespace = 'http://schemas.openxmlformats.org/presentationml/2006/main';
    if ($page->getElementsByTagNameNS($namespace,'pic')->length !== 3 || !str_contains($page->textContent,'磨砂背板')) {
        throw new RuntimeException('图文页缺少单独可编辑的图片或文字对象');
    }
    $page->loadXML($zip->getFromName('ppt/slides/slide3.xml'));
    if (!$page->getElementsByTagNameNS('http://schemas.openxmlformats.org/drawingml/2006/chart','chart')->length) {
        throw new RuntimeException('Smart 数据页缺少可编辑的图表');
    }
    $zip->close();
    echo "Smart cover, independent figures and native chart passed\n";
} finally {
    unlink($png);
    unlink($file);
}

$plan = ['title'=>'阶段比较','layout'=>'chart','summary'=>'列出需核实的阶段指标'];
$content = ['chart'=>[['label'=>'第一阶段','value'=>23],['label'=>'第二阶段','value'=>48]],'unit'=>'万元'];
$fallback = PptDeck::smartSlide($plan,$content,'项目阶段比较');
if ($fallback['layout'] !== 'list' || $fallback['chart'] || $fallback['unit'] !== '' || !$fallback['points']) {
    throw new RuntimeException('缺少数据时应保留定性内容并移除无依据的图表');
}
if (PptDeck::smartSlide($plan,$content,'第一阶段 23 万元，第二阶段 48 万元')['layout'] !== 'chart') {
    throw new RuntimeException('有来源的图表不应回退');
}
echo "Smart quantitative fallback and chart evidence passed\n";
$block = ['id'=>'item','col'=>0,'row'=>0,'w'=>4,'h'=>2,'heading'=>'主要观点','text'=>str_repeat('用于说明细节的长文字',16)];
$generated = PptDeck::smartSlide(['title'=>'内容示例','layout'=>'compare'],['scene'=>['version'=>2,'blocks'=>[$block]]],'');
if (empty($generated['scene']['blocks'][0]['text']) || mb_strwidth($generated['scene']['blocks'][0]['text']) > 56) {
    throw new RuntimeException('超长模型文案应裁到有效区块容量');
}

$qualitative = PptDeck::smartSlide(['title'=>'场地选择','layout'=>'compare'],['points'=>['园区：通勤方便','郊区：场地充足']],'');
if (array_column($qualitative['scene']['blocks'],'heading') !== ['园区','郊区']) throw new RuntimeException('qualitative comparison missing');
$jobs = \app\common\service\app\aigc_ppt\PptFigures::automaticPlan([
    ['layout'=>'cover','image_brief'=>'入口'],
    ['layout'=>'compare','figures'=>[['id'=>'east','brief'=>'东侧'],['id'=>'west','brief'=>'西侧']]],
    ['layout'=>'chart','image_brief'=>'忽略'],
    ['layout'=>'list','image_brief'=>'步行路线'],
    ['layout'=>'list','image_brief'=>'已上传','asset'=>['uri'=>'existing']],
],3);
if (array_column($jobs,'page') !== [0,1,3] || array_column($jobs,'figure') !== ['','east','']) throw new RuntimeException('image allocation exceeded budget or duplicated a page');
echo "Adaptive comparison and capped automatic illustration passed\n";

$evidence = PptDeck::smartSlide(['title'=>'产线验收','layout'=>'table'],['rows'=>[['项目','状态'],['校准','待复核']],
    'points'=>['校准：先对准基准标记','记录：保留验收照片']], '产线验收记录');
if (($evidence['scene']['visuals'][0]['type'] ?? '') !== 'table') throw new RuntimeException('table and observations not composed');
$mixed = PptDeck::smartSlide(['title'=>'湿地水位','layout'=>'chart'],['chart'=>[['label'=>'春','value'=>16],['label'=>'秋','value'=>24]],
    'scene'=>['version'=>2,'visuals'=>[['type'=>'chart','col'=>0,'row'=>0,'w'=>7,'h'=>6],['type'=>'image','col'=>7,'row'=>0,'w'=>5,'h'=>3,'caption'=>'样方位置']],
    'blocks'=>[['id'=>'observed','heading'=>'秋季复测','text'=>'保留同一采样位置','style'=>'card','col'=>7,'row'=>3,'w'=>5,'h'=>3]]]], '春16，秋24');
$file = tempnam(sys_get_temp_dir(),'ppt-evidence-');
try {
    PptExport::write([$evidence,$mixed],'minimal',$file);
    $zip = new ZipArchive();
    if ($zip->open($file) !== true) throw new RuntimeException('missing export');
    $tableXml = $zip->getFromName('ppt/slides/slide1.xml');
    $chartXml = $zip->getFromName('ppt/slides/slide2.xml');
    if (!str_contains($tableXml,'a:tbl') || !str_contains($tableXml,'记录') || !str_contains($chartXml,'c:chart')
        || str_contains($chartXml,'样方位置') || !str_contains($chartXml,'秋季复测')) throw new RuntimeException('native evidence and notes missing from same slide');
    $zip->close();
} finally {unlink($file);}
echo "Native chart, table, missing-image caption and editable observations exported\n";

$projectPage=static fn(array $raw,int $i)=>\app\common\service\app\aigc_ppt\PptSmartComposer::page($raw,$i===0,'湿地季度巡查');
$rows=[['title'=>'湿地季度巡查','layout'=>'unknown'],['title'=>'水位','composition'=>'focus','cards'=>[['heading'=>'年度变化','text'=>'增长35%']]],
    ['title'=>'样方边界','composition'=>'image-left','cards'=>[['heading'=>'复查','text'=>'沿样方边界巡查']],'image_brief'=>'湿地样方全貌']];
$fixed=\app\common\service\app\aigc_ppt\PptSmartComposer::compose($rows,$projectPage,'湿地季度巡查',static function($issues){
    if (array_column($issues,'page')!==[2]) throw new RuntimeException('incorrect repair scope');
    return [['page'=>2,'title'=>'水位记录','composition'=>'sequence','cards'=>[['heading'=>'定位','text'=>'确认点位'],['heading'=>'复测','text'=>'记录水位']]]];
});
if ($fixed[0]['layout']!=='cover'||count($fixed[1]['scene']['blocks'])!==2||$fixed[2]['scene']['visuals'][0]['col']!==0)throw new RuntimeException('Smart creation produced plain outline');
echo "Direct Smart creation, sourced repair and picture geometry passed\n";

$photoScene = \app\common\service\app\aigc_ppt\PptScene::placeImage($fixed[1]);
if (array_column($photoScene['blocks'],'id') !== array_column($fixed[1]['scene']['blocks'],'id')
    || array_column($photoScene['blocks'],'text') !== array_column($fixed[1]['scene']['blocks'],'text')
    || array_column($photoScene['blocks'],'row') !== [0,3]
    || !in_array('image',array_column($photoScene['visuals'],'type'),true)) throw new RuntimeException('Agent photo missing its own space');
$geometry = \app\common\service\app\aigc_ppt\PptScene::imageFreeBlocks($mixed['scene']);
if ($geometry !== ['observed'=>['col'=>7,'row'=>0,'w'=>5,'h'=>6]]) throw new RuntimeException('missing image must keep chart geometry');
echo "Missing and late image geometry passed\n";

$offer = array_replace($fixed[1], ['subtitle'=>'前一千名参与者可领取礼包']);
if (\app\common\service\app\aigc_ppt\PptSmartComposer::issue($offer,'活动计划') === ''
    || \app\common\service\app\aigc_ppt\PptSmartComposer::issue($offer,'前一千名参与者可领取礼包') !== '') {
    throw new RuntimeException('unsupported eligibility limit');
}
