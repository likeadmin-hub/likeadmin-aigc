<?php
declare(strict_types=1);

use app\common\service\app\aigc_product_detail\RenderRuntime;
use app\common\service\app\aigc_product_detail\RenderPanel;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$root = $argv[1] ?? '';
if (!is_dir($root) || !is_writable($root)) {
    throw new RuntimeException('Pass an empty, writable fixture directory');
}

$assets = $root . '/assets';
mkdir($assets);
foreach (['s01' => 0xC71F30, 's02' => 0x269C51] as $key => $color) {
    $image = imagecreatetruecolor(240, 300);
    imagefill($image, 0, 0, $color);
    imagepng($image, "$assets/generated-$key.img");
}

putenv('AIGC_PRODUCT_DETAIL_PYTHON=/nonexistent/aigc-python');
$runtime = RenderRuntime::configured();
$layout = [
    'schema_version' => 3,
    'template' => 'aplus_generated_v3',
    'output_profile' => 'detail_1080_v1',
    'aspect_ratio' => '4:5',
    'reference_panels' => ['s01'],
    'generated' => ['s01' => 'generated-s01.img', 's02' => 'generated-s02.img'],
    'sections' => [],
];
foreach (['s01' => 'cover', 's02' => 'hero'] as $key => $composition) {
    $layout['sections'][] = [
        'key' => $key, 'kind' => 'photo', 'label' => '商品', 'title' => '商品展示', 'body' => '展示商品细节',
        'composition' => $composition, 'photo' => ['file' => 'unused.img'],
        'blocks' => [['module' => 'hero', 'label' => '商品', 'copy' => ['商品展示']]],
    ];
}

$receipt = $runtime->render($layout, $assets, $root);
$hash = $receipt['render_hash'];
$longImage = RenderRuntime::currentLongImage($root, $hash, $hash);
$long = imagecreatefrompng($longImage);
if ($receipt['long_image']['height'] !== 2700 || imagecolorat($long, 50, 50) !== 0xC71F30
    || imagecolorat($long, 50, 1400) !== 0x269C51 || $receipt['sections'][0]['scene_source'] !== 'original'
    || $receipt['sections'][1]['scene_source'] !== 'market'
    || $runtime->render($layout, $assets, $root)['render_hash'] !== $hash) {
    throw new RuntimeException('Generated panels must preserve their order, scene source and cached version');
}

$removed = $runtime->withoutSection($root, $hash, 's01');
if (count($removed['sections']) !== 1 || $removed['sections'][0]['key'] !== 's02'
    || $removed['sections'][0]['file'] !== '01-s02.png'
    || $removed['sections'][0]['sha256'] !== $receipt['sections'][1]['sha256']) {
    throw new RuntimeException('Removing a panel must preserve the surviving pixels and renumber the file');
}

$source = hash_file('sha256', "$assets/generated-s01.img");
copy("$assets/generated-s01.img", "$root/background-$source.img");
$preview = $runtime->publishPanel($root, $source, '1:1');
RenderRuntime::partialPanel($root, $preview, $source, '1:1');
if ($preview['width'] !== 1080 || $preview['height'] !== 1080) {
    throw new RuntimeException('Preview must preserve the requested aspect ratio');
}

$legacy = [
    'schema_version' => 1, 'template' => 'clean_tech_v1', 'output_profile' => 'detail_1080_v1',
    'sections' => [
        ['key' => 's01', 'kind' => 'photo', 'label' => '商品概览', 'title' => '连接你需要的设备',
            'body' => '简洁的桌面设计。', 'photo' => ['file' => 'generated-s01.img']],
        ['key' => 's02', 'kind' => 'cards', 'label' => '功能', 'title' => '双屏连接',
            'body' => '为工作和学习保留更多空间。', 'rows' => [['label' => '主屏', 'value' => '工作区']]],
        ['key' => 's03', 'kind' => 'table', 'label' => '规格', 'title' => '接口和尺寸',
            'body' => '比较商品规格。', 'rows' => [['label' => '接口', 'value' => 'USB-C']]],
    ],
];
$legacyReceipt = $runtime->render($legacy, $assets, $root);
$photo = $legacyReceipt['sections'][0]['photo'];
[$left, $top] = $photo['output_box_px'];
$photoPanel = imagecreatefrompng(RenderRuntime::currentSection($root, $legacyReceipt['render_hash'], $legacyReceipt, 's01'));
if (imagecolorat($photoPanel, $left + 20, $top + 20) !== 0xC71F30
    || $photo['source_sha256'] !== $source || $legacyReceipt['long_image']['height'] !== 4050) {
    throw new RuntimeException('Rendering modified the product photo or lost the legacy section order');
}
$before = $legacyReceipt['sections'][1]['sha256'];
$legacy['sections'][0]['title'] = '重新排版后的商品标题';
$edited = $runtime->render($legacy, $assets, $root);
if ($legacyReceipt['render_hash'] === $edited['render_hash'] || $before !== $edited['sections'][1]['sha256']) {
    throw new RuntimeException('An edit must invalidate its version while preserving the other panels');
}

$modular = [
    'schema_version' => 2, 'template' => 'aplus_modular_v2', 'output_profile' => 'detail_1080_v1',
    'language' => 'ar', 'aspect_ratio' => '16:9',
    'sections' => [[
        'key' => 's01', 'kind' => 'photo', 'label' => 'المنتج', 'title' => 'مواصفات المنتج',
        'body' => 'تصميم مريح', 'photo' => ['file' => 'generated-s01.img'],
        'composition' => 'cover', 'blocks' => [['module' => 'hero', 'label' => 'المنتج', 'copy' => ['تصميم مريح']]],
    ]],
];
$wide = $runtime->render($modular, $assets, $root);
if ($wide['long_image']['width'] !== 1072 || $wide['sections'][0]['modules'] !== ['hero']) {
    throw new RuntimeException('The wide modular layout must render with multilingual text and keep its module metadata');
}
$withCopy = $runtime->preparePanel($root, $source, '4:5', [
    'title' => '商品实拍', 'copy' => '商品原图搭配中文文案。', 'language' => 'zh',
], true);
if ($withCopy === 'reference' || $withCopy === $source || !is_file("$root/background-$withCopy.img")) {
    throw new RuntimeException('Trusted photos must produce a new, verified panel with local copy');
}

$word = static fn(int $x, int $y, int $width, string $text): string =>
    implode("\t", [5, 1, 1, 1, 1, 1, $x, $y, $width, 18, 87, $text]);
if (RenderPanel::hasReadableText([$word(10, 10, 23, 'wh')], 12)
    || !RenderPanel::hasReadableText([$word(10, 10, 100, 'Comforter')], 12)
    || !RenderPanel::hasReadableText([$word(10, 10, 21, '12'), $word(35, 10, 21, 'kg')], 12)) {
    throw new RuntimeException('OCR must reject readable artwork copy and ignore short texture fragments');
}

echo "PASS PHP rendering without Python: all three templates, multilingual text, editable receipts, previews, OCR and deletion\n";
