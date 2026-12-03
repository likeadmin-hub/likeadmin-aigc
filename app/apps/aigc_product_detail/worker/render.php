<?php
declare(strict_types=1);

use app\common\service\app\aigc_product_detail\{PhpDetailRenderer, RenderRaster, RenderText};

require dirname(__DIR__, 4) . '/vendor/autoload.php';

umask(0077);
$options = getopt('', ['output:', 'assets:', 'fonts:', 'layout:', 'omit-section:', 'source:', 'ratio:',
    'panel-preview:', 'prepare-panel:', 'trusted-photo', 'check']);
$check = array_key_exists('check', $options);
$fonts = (string)($options['fonts'] ?? getenv('AIGC_PRODUCT_DETAIL_FONTS'));
$root = realpath((string)($options['output'] ?? ($check ? sys_get_temp_dir() : '')));
if (!$root || !is_dir($root) || !is_writable($root)) {
    fwrite(STDERR, "详情页任务目录不可用\n");
    exit(1);
}
$work = PhpDetailRenderer::temporaryDirectory($root);
$status = 0;
try {
    $renderer = new PhpDetailRenderer($root, $work, $fonts);
    if ($check) {
        RenderRaster::command([RenderRaster::binary('AIGC_PRODUCT_DETAIL_IMAGEMAGICK', ['magick', 'convert']), '-version'], 5);
        foreach (['zh', 'zh-Hant', 'ja', 'ko', 'ru', 'ar', 'hi', 'th'] as $language) {
            (new RenderText($work, $language, $fonts))->identity();
        }
        $result = 'A+ PHP rendering environment verified';
    } elseif (isset($options['layout'])) {
        $assets = realpath((string)($options['assets'] ?? ''));
        if (!$assets || !is_dir($assets)) {
            throw new RuntimeException('详情页素材目录不可用');
        }
        $result = $renderer->render(PhpDetailRenderer::readDocument($options['layout']), $assets);
    } elseif (isset($options['omit-section'])) {
        $result = $renderer->withoutSection((string)($options['source'] ?? ''), $options['omit-section']);
    } elseif (isset($options['prepare-panel'])) {
        $result = $renderer->panel((string)($options['source'] ?? ''), (string)($options['ratio'] ?? ''),
            PhpDetailRenderer::readDocument($options['prepare-panel']), array_key_exists('trusted-photo', $options));
    } elseif (isset($options['panel-preview'])) {
        $result = $renderer->panel($options['panel-preview'], (string)($options['ratio'] ?? ''));
    } else {
        throw new RuntimeException('详情页渲染方式不可用');
    }
    fwrite(STDOUT, $result . "\n");
} catch (Throwable $error) {
    fwrite(STDERR, '渲染失败：' . $error->getMessage() . "\n");
    $status = 1;
} finally {
    PhpDetailRenderer::removeTemporaryDirectory($work);
}
exit($status);
