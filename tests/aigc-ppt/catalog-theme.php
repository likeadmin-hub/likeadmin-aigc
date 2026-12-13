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
