<?php

// Run the probe in an isolated PHP process with a Baota-style directory allowlist.
$root = dirname(__DIR__);
$directory = sys_get_temp_dir() . '/duration-probe-' . bin2hex(random_bytes(8));
mkdir($directory, 0700);
$sample = $directory . '/sample.m4a';
$binary = $directory . '/ffprobe';
$childScript = <<<'PHP'
try {
    require $argv[1] . '/vendor/autoload.php';
    (new think\App($argv[1]))->initialize();
    if (app\common\service\MediaDurationService::detect($argv[2]) !== 2.88) {
        throw new RuntimeException('Unexpected media duration');
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
PHP;

try {
    file_put_contents($sample, 'fixture-media');
    file_put_contents($binary, "#!/bin/sh\nif IFS= read -r input; then exit 1; fi\nprintf 2.88\n");
    chmod($binary, 0700);
    $process = proc_open([
        PHP_BINARY, '-d', 'open_basedir=' . $root . PATH_SEPARATOR . $directory,
        '-r', $childScript, $root, $sample,
    ], [1 => STDOUT, 2 => STDERR], $pipes, null, ['FFPROBE_BINARY' => $binary]);
    if (!is_resource($process) || proc_close($process) !== 0) {
        throw new RuntimeException('Media probe failed under open_basedir');
    }
    echo "PASS media probe detects duration with closed stdin and restricted open_basedir\n";
} finally {
    @unlink($sample);
    @unlink($binary);
    @rmdir($directory);
}
