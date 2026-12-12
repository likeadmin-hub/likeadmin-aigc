<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\PptCatalogEdit;

function checkCatalogEdit(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

function rejectsCatalogEdit(callable $work): void
{
    try {
        $work();
    } catch (InvalidArgumentException) {
        return;
    }
    throw new RuntimeException('Unsafe catalog edit was accepted');
}

$title = 'components.0.elements.0.child.runs.0.text';
$body = 'components.0.elements.1.items.0.0.text';
$chart = 'components.0.elements.2';
$table = 'components.0.elements.3';
$path = 'elements.0.data.items.0.heading';
$slide = [
    'title'=>'Product overview', 'notes'=>'Read original specs',
    'figures'=>[['id'=>'photo', 'asset_key'=>'abc', 'asset'=>['uri'=>'photo.png']]],
    'presenton_layout'=>['id'=>'fixture', 'components'=>[['elements'=>[
        ['type'=>'container', 'position'=>['x'=>40,'y'=>50], 'child'=>[
            'type'=>'text','name'=>'title','max_length'=>35,'runs'=>[['text'=>'Product overview','font'=>['bold'=>true]]],
        ]],
        ['type'=>'text-list','items'=>[[['text'=>'Result 120 Hz']],[['text'=>'Read the label']]]],
        ['type'=>'chart','chart_type'=>'line','title'=>'Refresh testing','x_axis_title'=>'Profile',
            'categories'=>['Standard','Outdoor'],'series'=>[['name'=>'Refresh rate','values'=>[60,120]]]],
        ['type'=>'table','columns'=>[['runs'=>[['text'=>'Screen']]]],
            'rows'=>[['cells'=>[['runs'=>[['text'=>'Matte']]]]]]],
        ['type'=>'image','position'=>['x'=>65,'y'=>85],'asset_slot'=>'photo'],
        ['type'=>'group','decorative'=>true,'children'=>[['type'=>'text','runs'=>[['text'=>'Decorative label']]]]],
    ]]], 'elements'=>[['type'=>'infographic','data'=>['items'=>[['heading'=>'Fast display','focus'=>'Navigation','value'=>120]]]]]],
];
$native = $slide['presenton_layout'];
$native['components'][0]['elements'][0]['position']['x'] = 85;
$native['components'][0]['elements'][0]['child']['runs'][0]['text'] = 'Product facts';
$native['components'][0]['elements'][0]['child']['__presenton_manual_position'] = true;
$canvasPatch = static fn(array $scene): array => [['index'=>0,'target'=>'catalog-layout','previous'=>json_encode($slide['presenton_layout']),'text'=>json_encode($scene)]];
$persisted = PptCatalogEdit::applyRows([$slide],$canvasPatch($native))[0];
checkCatalogEdit($persisted['presenton_layout'] === $native && $persisted['figures'] === $slide['figures'], 'Canonical scene and project receipts must round trip');
$outside = $native;
$outside['fonts'] = ['Example'=>'https://example.invalid/font'];
rejectsCatalogEdit(fn()=>PptCatalogEdit::applyRows([$slide],$canvasPatch($outside)));

$fields = PptCatalogEdit::fields($slide);
checkCatalogEdit($fields[$title] === 'Product overview' && $fields[$body] === 'Result 120 Hz', 'Nested text and list paths did not resolve');
checkCatalogEdit($fields[$chart.'.x_axis_title'] === 'Profile' && $fields[$table.'.columns.0.runs.0.text'] === 'Screen', 'Chart and table labels unavailable');
checkCatalogEdit($fields[$path] === 'Fast display' && !in_array('Decorative label', $fields, true), 'Infographic or decorative boundary regressed');
checkCatalogEdit(!isset($fields[$chart.'.series.0.values.0']) && !isset($fields[$table.'.rows.0.cells.0.runs.0.text'])
    && !isset($fields['elements.0.data.items.0.value']), 'Data became editable');

$save = [
    ['index'=>0, 'target'=>'catalog:'.$title, 'previous'=>'Product overview', 'text'=>'Product at a glance'],
    ['index'=>0, 'target'=>'catalog:'.$chart.'.title', 'previous'=>'Refresh testing', 'text'=>'Refresh test results'],
];
$expected = $slide;
$expected['title'] = 'Product at a glance';
$expected['presenton_layout']['components'][0]['elements'][0]['child']['runs'][0]['text'] = 'Product at a glance';
$expected['presenton_layout']['components'][0]['elements'][2]['title'] = 'Refresh test results';
checkCatalogEdit(PptCatalogEdit::applyRows([$slide,$slide], $save) === [$expected,$slide], 'Save modified geometry, data, assets or another page');
checkCatalogEdit(PptCatalogEdit::apply($slide, $body, 'Display at 120 Hz')['title'] === $slide['title'], 'Unrelated title changed');
rejectsCatalogEdit(fn()=>PptCatalogEdit::apply($slide, $body, 'Display at 160 Hz'));
rejectsCatalogEdit(fn()=>PptCatalogEdit::apply($slide, $body, 'Display at 120 ms'));
rejectsCatalogEdit(fn()=>PptCatalogEdit::apply($slide, $chart.'.series.0.name', 'Other'));
rejectsCatalogEdit(fn()=>PptCatalogEdit::apply($slide, $table.'.rows.0.cells.0.runs.0.text', 'Glossy'));
rejectsCatalogEdit(fn()=>PptCatalogEdit::apply($slide, $title, '<script>unsafe</script>'));
rejectsCatalogEdit(fn()=>PptCatalogEdit::apply($slide, $title, str_repeat('a',36)));
rejectsCatalogEdit(fn()=>PptCatalogEdit::apply($slide, $title, '', 'Stale text'));
rejectsCatalogEdit(fn()=>PptCatalogEdit::apply($slide, $title, 'Ships with a charger', null, 'Product demo only'));
rejectsCatalogEdit(fn()=>PptCatalogEdit::applyRows([$slide], [$save[0], $save[0]]));
rejectsCatalogEdit(fn()=>PptCatalogEdit::applyRows([$slide], [$save[0], array_replace($save[1], ['index'=>1])]));
echo "Template V2 patches preserve other pages, layout geometry, chart/table data and image receipts.\n";

$dataSlide = ['presenton_layout'=>['elements'=>[
    ['type'=>'chart','categories'=>['A','B'],'series'=>[['name'=>'Count','values'=>[0,null]]]],
    ['type'=>'table','columns'=>[['runs'=>[['text'=>'Label']]]],'rows'=>[['cells'=>[['runs'=>[['text'=>'200','font'=>['bold'=>true]]]]]]]],
]]];
$changes = [
    ['index'=>0,'target'=>'catalog-data:elements.0.series.0.values.0','previous'=>'0','text'=>'-120000.5'],
    ['index'=>0,'target'=>'catalog-data:elements.0.series.0.values.1','previous'=>'','text'=>'0'],
    ['index'=>0,'target'=>'catalog-data:elements.1.rows.0.cells.0.runs.0.text','previous'=>'200','text'=>'201'],
];
$edited = PptCatalogEdit::applyRows([$dataSlide], $changes)[0]['presenton_layout']['elements'];
checkCatalogEdit($edited[0]['series'][0]['values'] === [-120000.5,0.0] && $edited[1]['rows'][0]['cells'][0]['runs'][0] === ['text'=>'201','font'=>['bold'=>true]], 'Data edits lost units, signed values, zero or the cell style');
rejectsCatalogEdit(fn()=>PptCatalogEdit::applyRows([$dataSlide],[array_replace($changes[0],['previous'=>'9'])]));
rejectsCatalogEdit(fn()=>PptCatalogEdit::applyRows([$dataSlide],[array_replace($changes[0],['target'=>'catalog-data:elements.0.position.x'])]));
rejectsCatalogEdit(fn()=>PptCatalogEdit::applyRows([$dataSlide],[array_replace($changes[0],['text'=>'1e999'])]));
