<?php
declare(strict_types=1);

use app\common\service\app\aigc_product_detail\RenderRuntime;

require dirname(__DIR__, 2) . '/app/common/service/app/aigc_product_detail/RenderRuntime.php';

if ($argc !== 4 || !is_file($argv[1]) || !is_dir($argv[2]) || !is_dir($argv[3])) {
    fwrite(STDERR, "Usage: php tests/product-detail/runtime.php <layout-json> <sample-dir> <private-output-dir>\n");
    exit(2);
}

$layout = json_decode((string)file_get_contents($argv[1]), true, 32, JSON_THROW_ON_ERROR);
$runtime = RenderRuntime::configured();
$first = $runtime->render($layout, $argv[2], $argv[3]);
$layout['sections'][0]['body'] = 'Raspberry Pi 桌面项目的单板计算机。';
$edited = $runtime->render($layout, $argv[2], $argv[3]);
if ($edited['render_hash'] === $first['render_hash'] || $edited['long_image']['height'] !== 8100
    || $edited['sections'][0]['photo'] !== $first['sections'][0]['photo']) {
    throw new RuntimeException('Edited receipt failed to preserve the photo and update the render');
}
try {
    RenderRuntime::currentLongImage($argv[3], $edited['render_hash'], $first['render_hash']);
    throw new RuntimeException('Stale export was incorrectly accepted');
} catch (InvalidArgumentException $error) {
    if (!str_contains($error->getMessage(), '过期')) {
        throw $error;
    }
}
$image = RenderRuntime::currentLongImage($argv[3], $edited['render_hash'], $edited['render_hash']);
if (hash_file('sha256', $image) !== $edited['long_image']['sha256']) {
    throw new RuntimeException('Export does not match the receipt');
}

$originalSize = filesize($image);
$handle = fopen($image, 'ab');
fwrite($handle, 'corrupt');
fclose($handle);
try {
    RenderRuntime::currentLongImage($argv[3], $edited['render_hash'], $edited['render_hash']);
    throw new RuntimeException('Invalid image was incorrectly accepted');
} catch (RuntimeException $error) {
    if (!str_contains($error->getMessage(), '校验失败')) {
        throw $error;
    }
} finally {
    $handle = fopen($image, 'r+b');
    ftruncate($handle, $originalSize);
    fclose($handle);
}
RenderRuntime::currentLongImage($argv[3], $edited['render_hash'], $edited['render_hash']);
echo "PASS rendering through PHP, edit receipts, current export and corrupted-file rejection\n";
