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
