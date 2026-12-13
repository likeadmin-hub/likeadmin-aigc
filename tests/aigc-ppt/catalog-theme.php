<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\PptTemplateCatalog;

$root = dirname(__DIR__, 2).'/app/apps/aigc_ppt/resources/presenton/'.PptTemplateCatalog::VERSION;
$templates = glob($root.'/*/template.json');
if (!$templates) throw new RuntimeException('No templates');
foreach ($templates as $path) {
    $template = json_decode(file_get_contents($path),true,512,JSON_THROW_ON_ERROR);
    $key = basename(dirname($path));
    $selection = ['catalog_key'=>$key, 'catalog_version'=>PptTemplateCatalog::VERSION];
    $assets = PptTemplateCatalog::componentAssets($selection);
    foreach ($assets as $url=>$_) {
        parse_str(parse_url($url,PHP_URL_QUERY),$spec);
        if (!in_array($spec['key'],[$key,'shared'],true) || !PptTemplateCatalog::asset($spec['key'],$spec['file'],$spec['version'])) {
            throw new RuntimeException('Unresolved component asset '.$key.' '.$spec['file']);
        }
    }
    if ($assets) {
        $original = ['id'=>'sample','elements'=>[]];
        $slide = ['presenton_layout'=>$original];
        $next = ['id'=>'sample','elements'=>[['type'=>'image','data'=>array_key_first($assets)]]];
        \app\common\service\app\aigc_ppt\PptCanvasLayout::apply($slide,json_encode($original),json_encode($next),null,$selection);
        if ($slide['presenton_layout']!==$next) throw new RuntimeException('Missing component image');
        $next['elements'][0]['data'].='&unknown=1';
        $rejected=false;
        try {
            \app\common\service\app\aigc_ppt\PptCanvasLayout::apply($slide,json_encode($slide['presenton_layout']),json_encode($next),null,$selection);
        } catch (InvalidArgumentException) { $rejected=true; }
        if (!$rejected) throw new RuntimeException('Unlisted component image accepted');
    }
    $theme = PptTemplateCatalog::presentationTheme(['catalog_key'=>$key,'catalog_version'=>PptTemplateCatalog::VERSION]);
    if (!$theme || $theme['colors'] !== $template['theme']['colors']) throw new RuntimeException('Color mismatch '.$key);
    if (isset($theme['fonts'])) {
        $font = $theme['fonts']['textFont'];
        if ($font['name'] !== $template['theme']['fonts']['textFont']['name'] || !str_starts_with($font['url'],'/api/')) {
            throw new RuntimeException('Non-local theme font '.$key);
        }
        parse_str(parse_url($font['url'],PHP_URL_QUERY),$params);
        if (!PptTemplateCatalog::asset($params['key'],$params['file'],$params['version'])) throw new RuntimeException('Missing font '.$key);
    }
    if (PptTemplateCatalog::presentationTheme(['catalog_key'=>$key,'catalog_version'=>'legacy']) !== null) {
        throw new RuntimeException('Replaced historical theme');
    }
}
if (PptTemplateCatalog::presentationTheme([])!==null) throw new RuntimeException('Unexpected fallback');


$frame = ['id'=>'block','elements'=>[]];
$slide=['presenton_layout'=>$frame];
$next=['id'=>'block','elements'=>[[
    'type'=>'group','component_slot'=>'title_stack','component_id'=>'headline',
    'component_instance_id'=>'headline:2','component_description'=>'内容区块',
    'children'=>[['type'=>'flex','layout'=>['grow'=>1,'shrink'=>1],
        'min_children'=>1,'max_children'=>2,'children'=>[['type'=>'text','min_length'=>2,
        'max_length'=>42,'runs'=>[['text'=>'标题']]]]]]
]]];
\app\common\service\app\aigc_ppt\PptCanvasLayout::apply($slide,json_encode($frame),json_encode($next),null);
if ($slide['presenton_layout']!==$next) throw new RuntimeException('Lost block metadata');

$mask = $next;
$mask['elements'][0]['clippath']="path('M 0 0 L 20.25 2 L 0 0 Z')";
\app\common\service\app\aigc_ppt\PptCanvasLayout::apply($slide,json_encode($next),json_encode($mask),null);
$bad = $mask;
$bad['elements'][0]['clippath']='url(https://example.org/mask.svg)';
try {
    \app\common\service\app\aigc_ppt\PptCanvasLayout::apply($slide,json_encode($mask),json_encode($bad),null);
    throw new RuntimeException('Unexpected external mask');
} catch (InvalidArgumentException) {}
