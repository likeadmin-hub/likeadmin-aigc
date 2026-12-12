<?php
declare(strict_types=1);
require dirname(__DIR__,2).'/vendor/autoload.php';
use app\common\service\app\aigc_ppt\{PptCatalogEdit,PptStandardEvidence};

$outline = ['title'=>'交付统计','summary'=>"| 日期 | 数量 |\n| --- | --- |\n| 三月 | 13 |\n| 六月 | 24 |"];
$source = '数量：三月13套、六月24套。';
$exhibits = PptStandardEvidence::exhibits($outline,$source);
if ($exhibits['chart']['series'][0]['values'] !== [13.0,24.0] || $exhibits['table'][2][1] !== '24套') {
    throw new RuntimeException('Written records lost their category or unit');
}
foreach (['数量：三月24套、六月13套。','数量：三月13套、六月24件。','其他数量：三月13套、六月24套。'] as $mismatch) {
    if (PptStandardEvidence::exhibits($outline,$mismatch)['table']) throw new RuntimeException('Unverified source row accepted');
}
$slides = [['presenton_layout'=>['id'=>'canvas','components'=>[['elements'=>[['type'=>'image']]]]]]];
$element = ['key'=>'components.0.elements.0','x'=>25,'y'=>43,'w'=>80,'h'=>60,'z'=>1];
$textBox = ['key'=>'new-abcdef12','x'=>80,'y'=>90,'w'=>300,'h'=>60,'z'=>2,'kind'=>'text','content'=>'Caption','color'=>'#006677'];
function patch(array $slides, array $edits, array $previous = []): array {
    return PptCatalogEdit::applyRows($slides,[['index'=>0,'target'=>'catalog-objects','previous'=>json_encode($previous),'text'=>json_encode($edits)]]);
}
$saved = patch($slides,[$element,$textBox]);
if ($saved[0]['object_edits'] !== [$element,$textBox] || patch($saved,[],[$element,$textBox]) !== $slides) throw new RuntimeException('Object undo did not restore the original scene');
foreach ([[$element+['html'=>'extra']], [array_replace($element,['key'=>'components.9.elements.0'])],[$element,$element],[array_replace($textBox,['w'=>0])]] as $invalid) {
    try { patch($slides,$invalid); } catch (InvalidArgumentException) { continue; }
    throw new RuntimeException('Invalid object edit accepted');
}
try { patch($saved,[]); } catch (InvalidArgumentException) { echo "Written-source grounding, geometry, insertion, undo and revision checks passed\n"; exit(0); }
throw new RuntimeException('Stale object edit accepted');
