<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\{PptCatalogSlide, PptTemplateCatalog};

function requireCatalog(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$expected = [
    'civic'=>29, 'dynamic'=>32, 'editorial'=>24, 'executive'=>32, 'general'=>12, 'horizon'=>28, 'landmark'=>27,
    'modern'=>10, 'momentum'=>28, 'mosaic'=>34, 'nova'=>28, 'pulse'=>28, 'signal'=>24, 'standard'=>11, 'swift'=>9, 'verdant'=>27,
];
$roots = dirname(__DIR__, 2).'/app/apps/aigc_ppt/resources/presenton/'.PptTemplateCatalog::VERSION;
$total = 0;
$seen = [];
foreach ($expected as $key => $count) {
    $template = json_decode(file_get_contents($roots.'/'.$key.'/template.json'), true, 512, JSON_THROW_ON_ERROR);
    $sourceLayouts = $template['layouts']['layouts'] ?? $template['layouts'];
    requireCatalog(count($sourceLayouts) === $count, 'Unexpected layout count for '.$key);
    foreach ($sourceLayouts as $source) {
        $id = $source['id'];
        requireCatalog(!isset($seen[$key][$id]), 'Duplicate layout identifier: '.$key.'/'.$id);
        $seen[$key][$id] = true;
        $layout = PptTemplateCatalog::layout($key, $id, true);
        $profile = PptCatalogSlide::profile($layout);
        requireCatalog($profile['id'] === $id && count($layout['components']) === count($source['components']), 'Layout content missing: '.$key.'/'.$id);
        $row = ['title'=>'Workshop results', 'summary'=>'The library offers two ways to access the collection.'];
        $values = [];
        foreach ($profile['fields'] as $field) {
            $values[$field['id']] = match ($field['type']) {
                'text'=>'Library access options.',
                'text-list'=>['The entrance is on the public square.','Visitors can request assistance at the desk.'],
                'image'=>'A clear photograph of the city library entrance',
                'chart'=>['categories'=>['Standard','Outdoor'],'series'=>[['name'=>'Weight','values'=>[176,193]]]],
                'table'=>[['Version','Weight'],['Standard','176'],['Outdoor','193']],
                'infographic'=>[['heading'=>'Public access','description'=>'Visitors enter from the square.']],
                default=>null,
            };
        }
        $evidence = "Workshop results\nLibrary access options.\nThe library offers two ways to access the collection.\n"
            ."| Version | Weight |\n| --- | --- |\n| Standard | 176 |\n| Outdoor | 193 |";
        $filled = PptCatalogSlide::fill($layout, $profile, $row, ['values'=>$values], $evidence, 2);
        requireCatalog($filled['presenton_layout']['id'] === $id && count($filled['figures']) <= 2, 'Fill changed layout or budget: '.$key.'/'.$id);
        requireCatalog(array_column($filled['presenton_layout']['components'], 'position') === array_column($layout['components'], 'position'),
            'Fill changed component geometry: '.$key.'/'.$id);
        requireCatalog($filled['title'] === $row['title'], 'Fill changed the reviewed slide title');
        ++$total;
    }
}
requireCatalog($total === 383, 'The template library must include all 383 versioned layouts');
$fixed = ['id'=>'chart_fixture','components'=>[['id'=>'main','elements'=>[
    ['type'=>'text','name'=>'title','runs'=>[['text'=>'Example title','font'=>['size'=>32]]]],
    ['type'=>'chart','categories'=>['example'], 'series'=>[['name'=>'example','values'=>[999]]]],
]]]];
$profile = PptCatalogSlide::profile($fixed);
$row = ['title'=>'Real inputs', 'summary'=>'Only original values.'];
$unverified = ['values'=>['slot-2'=>['categories'=>['A','B'],'series'=>[['name'=>'Unsupported','values'=>[88,99]]]]]];
$filled = PptCatalogSlide::fill($fixed, $profile, $row, $unverified, 'Only original values.', 0);
requireCatalog($filled['presenton_layout']['components'][0]['elements'][1]['series'] === [], 'Unexpected chart samples were published as facts');
requireCatalog($filled['presenton_layout']['components'][0]['elements'][0]['runs'][0]['text'] === 'Real inputs', 'Real title did not replace the sample');
$cover = ['id'=>'cover_fixture','components'=>[['elements'=>[
    ['type'=>'text','name'=>'title','runs'=>[['text'=>'Cover']]],
    ['type'=>'image','name'=>'artwork','size'=>['width'=>480,'height'=>320],'position'=>['x'=>60,'y'=>80]],
    ['type'=>'image','name'=>'secondary','size'=>['width'=>240,'height'=>240]],
]]]];
$profile = PptCatalogSlide::profile($cover);
$outline = ['title'=>'Workshop results','summary'=>'Review the outcomes','layout'=>'cover'];
$illustrated = PptCatalogSlide::fill($cover, $profile, $outline, [], 'Workshop results', 2);
requireCatalog(array_column($illustrated['figures'], 'id') === ['slot-2'], 'A missing cover prompt must queue only the first suitable original image slot');
requireCatalog($illustrated['figures'][0]['ratio'] === '3:2', 'The image ratio must match the selected template slot');
requireCatalog($illustrated['presenton_layout']['components'][0]['elements'][1]['position'] === ['x'=>60,'y'=>80], 'Filling the cover image changed the original layout');
$disabled = PptCatalogSlide::fill($cover, $profile, $outline, [], 'Workshop results', 0);
requireCatalog($disabled['figures'] === [], 'Cover fallback bypassed disabled automatic images');
$direct = PptCatalogSlide::fill($cover, $profile, $outline, ['slot-3'=>'Photo of the workshop space'], 'Workshop results', 2);
requireCatalog(array_column($direct['figures'], 'id') === ['slot-3'], 'A valid market image brief should override the missing cover fallback');
echo "383 pinned Presenton layouts load, preserve source geometry and fill editable slots without carrying chart samples into the deck.\n";
