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
    PptDeck::slide($outline[1], ['rows' => [['阶段', '投入'], ['第一阶段', '23 万元']]]),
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
    for ($i = 0; $i < $zip->numFiles; $i++) {
        if (preg_match('~^ppt/charts/chart[^/]*\.xml$~', (string)$zip->getNameIndex($i))) $chart = true;
    }
    $zip->close();
    if (!$chart) throw new RuntimeException('没有可编辑的 PowerPoint 图表对象');
    echo "PPTX text, table, chart and re-import passed\n";
} finally {
    if (is_string($file) && is_file($file)) unlink($file);
}
