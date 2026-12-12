<?php

declare(strict_types=1);

use app\common\service\app\aigc_ppt\PptTemplateCatalog;

$server = dirname(__DIR__, 2);
require $server.'/app/common/service/app/aigc_ppt/PptTemplateCatalog.php';

$version = PptTemplateCatalog::VERSION;
$root = $server.'/app/apps/aigc_ppt/resources/presenton/'.$version;
$expected = [
    'civic'=>29, 'dynamic'=>32, 'editorial'=>24, 'executive'=>32, 'general'=>12, 'horizon'=>28,
    'landmark'=>27, 'modern'=>10, 'momentum'=>28, 'mosaic'=>34, 'nova'=>28, 'pulse'=>28,
    'signal'=>24, 'standard'=>11, 'swift'=>9, 'verdant'=>27,
];
$catalogPaths = glob($root.'/*/template.json');
if (count($catalogPaths) !== count($expected)) throw new RuntimeException('Unexpected number of template packages');

$assetUrls = [];
foreach ($expected as $key => $count) {
    $template = json_decode(file_get_contents($root.'/'.$key.'/template.json'), true, 512, JSON_THROW_ON_ERROR);
    $layouts = $template['layouts']['layouts'] ?? $template['layouts'];
    if (count($layouts) !== $count || count(array_unique(array_column($layouts, 'id'))) !== $count) {
        throw new RuntimeException($key.' layout inventory differs from the pinned source');
    }
    if (!PptTemplateCatalog::asset($key, $template['thumbnail'], $version)) {
        throw new RuntimeException($key.' is missing its preview image');
    }
    foreach ($layouts as $layout) {
        $result = PptTemplateCatalog::layout($key, $layout['id'], true);
        if ($result['id'] !== $layout['id'] || count($result['components']) !== count($layout['components'])) {
            throw new RuntimeException($key.'/'.$layout['id'].' component inventory changed');
        }
        array_walk_recursive($result, static function (mixed $value) use (&$assetUrls): void {
            if (!is_string($value)) return;
            if (preg_match('~\A(?:static/|/static/|https://(?:fonts.googleapis.com|presenton-public-eu\.s3\.eu-central-1\.amazonaws\.com)/)~', $value)) {
                throw new RuntimeException('Layout includes an unresolved source asset');
            }
            if (str_starts_with($value, '/api/app.aigc_ppt.template_catalog/asset?')) $assetUrls[$value] = true;
        });
    }
}

foreach ($assetUrls as $url => $_) {
    parse_str((string)parse_url($url, PHP_URL_QUERY), $query);
    if ($query['version'] !== $version || !PptTemplateCatalog::asset($query['key'], $query['file'], $query['version'])) {
        throw new RuntimeException('Layout resource is unavailable: '.$url);
    }
}
foreach ([
    ['civic', 'template.json', $version],
    ['../civic', 'static/thumbnail.png', $version],
    ['civic', 'static/../template.json', $version],
    ['civic', 'static/thumbnail.png', 'missing-version'],
    ['civic', 'static/Proxima Nova Bold.otf', $version],
] as $attempt) {
    if (PptTemplateCatalog::asset(...$attempt)) throw new RuntimeException('Asset request escaped its public allowlist');
}

echo count($expected).' Presenton templates, '.array_sum($expected).' layouts and '.count($assetUrls)." asset references verified\n";
