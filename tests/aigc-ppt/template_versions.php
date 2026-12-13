<?php
declare(strict_types=1);

use app\common\service\app\aigc_ppt\PptImportedTemplate;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$pages = ['imported_1_cover'=>[], 'imported_2_list'=>[]];
$rows = [
    ['original_id'=>'imported_1_cover','id'=>'Cover_1','description'=>'  封面  ','components'=>['untrusted']],
    ['original_id'=>'imported_2_list','id'=>'Body-2','description'=>'要点','native_pack'=>['uri'=>'ignored']],
];
$expected = [['id'=>'Cover_1','description'=>'封面'],['id'=>'Body-2','description'=>'要点']];
if (PptImportedTemplate::layoutMetadata($pages,$rows) !== $expected) throw new Exception('Unexpected metadata');
foreach ([null, [], array_reverse($rows), [$rows[0]], [['id'=>'Body-2']+$rows[0],$rows[1]],
          [['id'=>'../item']+$rows[0],$rows[1]], [['id'=>str_repeat('x',81)]+$rows[0],$rows[1]]] as $invalid) {
    try {
        PptImportedTemplate::layoutMetadata($pages,$invalid);
        throw new Exception('Accepted invalid template version');
    } catch (InvalidArgumentException) {}
}
echo "Template version checks passed\n";
