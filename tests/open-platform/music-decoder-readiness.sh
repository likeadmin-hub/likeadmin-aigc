#!/bin/sh
set -eu
cd "$(dirname "$0")/../.."
export OPEN_PLATFORM_MUSIC_FFMPEG=/outside-site/bin/ffmpeg
"${PHP_BINARY:-php}" -d "open_basedir=$PWD/" <<'PHP'
<?php
use app\common\service\open_platform\OpenToolRegistry;

require 'vendor/autoload.php';
(new think\App(getcwd()))->initialize();
try {
    if (!function_exists('proc_open')) {
        throw new RuntimeException('Enable proc_open in the test runner to exercise binary discovery.');
    }
    $music = OpenToolRegistry::get('aigc_music')['operations'];
    if (OpenToolRegistry::ready('aigc_music', $music['POST export/mp4'])) {
        throw new RuntimeException('MP4 export accepted a restricted decoder.');
    }
    if (!OpenToolRegistry::ready('aigc_music', $music['POST export/wav'])) {
        throw new RuntimeException('An unavailable MP4 decoder also disabled WAV export.');
    }
    echo "PASS catalog readiness with a restricted music decoder\n";
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
PHP
