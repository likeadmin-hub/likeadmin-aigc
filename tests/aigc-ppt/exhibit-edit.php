<?php
declare(strict_types=1);

use app\common\service\app\aigc_ppt\PptCatalogEdit;

require dirname(__DIR__,2).'/vendor/autoload.php';

function edit(array $slides, array $previous, array $next): array {
    return PptCatalogEdit::applyRows($slides, [['index'=>0,'target'=>'catalog-exhibit:elements.0','previous'=>json_encode($previous),'text'=>json_encode($next)]]);
}
function rejected(callable $operation): void {
    try { $operation(); } catch (InvalidArgumentException) { return; }
    throw new RuntimeException('Expected an invalid edit to be rejected');
}
$cell = ['runs'=>[['text'=>'14','font'=>['size'=>22]]],'color'=>['color'=>'transparent']];
$table = ['type'=>'table','columns'=>[$cell],'rows'=>[[$cell]]];
$slides = [['presenton_layout'=>['elements'=>[$table]]]];
$old = ['rows'=>$table['rows']];
$changed = ['rows'=>[[['runs'=>[['text'=>'22']],'alignment'=>'right','color'=>['color'=>'#166A62']]]]];
$saved = edit($slides,$old,$changed);
if ($saved[0]['presenton_layout']['elements'][0]['rows'] !== $changed['rows']
    || edit($saved,$changed,$old)[0]['presenton_layout'] !== $slides[0]['presenton_layout']) throw new RuntimeException('Rich table failed round trip');
rejected(fn()=>edit($saved,$old,$changed));
rejected(fn()=>edit($slides,$old,['rows'=>[[['runs'=>[['text'=>'invalid','font'=>['size'=>999]]]]]]]));
$chart = [['presenton_layout'=>['elements'=>[['type'=>'chart','series'=>[['name'=>'入库','values'=>[14,22]]]]]]]];
$update = ['series'=>[['name'=>'入库','values'=>[14,22,null]]],'chart_type'=>'line'];
$baseline = ['series'=>$chart[0]['presenton_layout']['elements'][0]['series'],'chart_type'=>null];
if (edit($chart,$baseline,$update)[0]['presenton_layout']['elements'][0]['series'] !== $update['series']) throw new RuntimeException('Lost blank chart cell');
rejected(fn()=>edit($chart,['url'=>null],['url'=>'alter']));
rejected(fn()=>edit($chart,$baseline,array_replace($update,['chart_type'=>'unknown'])));
echo "Chart/table structural changes, rich formatting, undo and stale saves passed\n";
