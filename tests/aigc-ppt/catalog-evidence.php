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
