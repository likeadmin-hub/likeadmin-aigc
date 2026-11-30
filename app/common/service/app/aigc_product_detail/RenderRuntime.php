<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use InvalidArgumentException;
use RuntimeException;

/** Backend bridge for a trusted layout and private, already authorized staged media. */
final class RenderRuntime
{
    private const MAX_LAYOUT_BYTES = 128 * 1024;
    private const MAX_OUTPUT_BYTES = 48 * 1024 * 1024;
    private const TIMEOUT_SECONDS = 90;

    public function __construct(
        private readonly string $python,
        private readonly string $fontDirectory,
    ) {}

    public static function configured(): self
    {
        return new self(
            (string)getenv('AIGC_PRODUCT_DETAIL_PYTHON'),
            (string)getenv('AIGC_PRODUCT_DETAIL_FONTS'),
        );
    }

    /**
     * Paths are constructed by the project worker, never taken from an API request.
     * The result is a private artifact receipt. The project worker owns publishing
     * it to managed storage and atomically updating the project's current revision.
     */
    public function render(array $layout, string $stagedAssets, string $resultRoot): array
    {
        $assets = realpath($stagedAssets);
        $root = realpath($resultRoot);
        $fonts = realpath($this->fontDirectory);
        if ($assets === false || !is_dir($assets) || $root === false || !is_dir($root) || !is_writable($root)) {
            throw new RuntimeException('详情页任务目录不可用');
        }
        if ($this->python === '' || !is_file($this->python) || !is_executable($this->python)
            || $this->fontDirectory === '' || $fonts === false || !is_dir($fonts) || !function_exists('proc_open')) {
            throw new RuntimeException('详情页渲染环境未配置');
        }
        $payload = json_encode($layout, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        if (strlen($payload) > self::MAX_LAYOUT_BYTES) {
            throw new InvalidArgumentException('详情页排版内容过大');
        }

        $input = tempnam($root, '.layout-');
        if ($input === false) {
            throw new RuntimeException('详情页任务目录不可写');
        }
        try {
            if (dirname($input) !== $root || file_put_contents($input, $payload) !== strlen($payload)) {
                throw new RuntimeException('无法保存详情页排版输入');
            }
            $renderer = dirname(__DIR__, 4) . '/apps/aigc_product_detail/worker/render.py';
            $stdout = self::run([
                $this->python, '-B', $renderer, '--layout', $input,
                '--assets', $assets, '--fonts', $fonts, '--output', $root,
            ]);
            $reportedPath = trim($stdout);
            $hash = basename($reportedPath);
            if (!self::isHash($hash) || $reportedPath !== $root . DIRECTORY_SEPARATOR . $hash) {
                throw new RuntimeException('详情页渲染结果无效');
            }
            $receipt = self::receipt($root, $hash);
            $receipt['directory'] = $reportedPath;
            return $receipt;
        } finally {
            unlink($input);
        }
    }

    /**
     * Internal accessor for the current, authorized project hash.
     * A stale export request cannot select the version that it wants to download.
     */
    public static function currentLongImage(string $resultRoot, string $currentHash, string $requestedHash): string
    {
        if (!self::isHash($currentHash) || !hash_equals($currentHash, $requestedHash)) {
            throw new InvalidArgumentException('导出版本已过期，请重新获取当前作品');
        }
        self::receipt($resultRoot, $currentHash);
        return rtrim($resultRoot, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $currentHash . '/long-image.png';
    }

    public function withoutSection(string $root, string $source, string $section): array
    {
        $root = realpath($root);
        if ($root === false || !is_file($this->python) || !is_executable($this->python) || !function_exists('proc_open')) {
            throw new RuntimeException('详情页渲染环境未配置');
        }
        self::receipt($root, $source);
        $renderer = dirname(__DIR__, 4) . '/apps/aigc_product_detail/worker/render.py';
        $path = trim(self::run([
            $this->python, '-B', $renderer, '--output', $root, '--source', $source, '--omit-section', $section,
        ]));
        $hash = basename($path);
        if (!self::isHash($hash) || $path !== $root . DIRECTORY_SEPARATOR . $hash) {
            throw new RuntimeException('分屏删除结果无效');
        }
        return self::receipt($root, $hash);
    }

    public static function currentSection(string $root, string $hash, array $receipt, string $requested = ''): string
    {
        $sections = $receipt['sections'] ?? [];
        $index = $requested === '' ? 0 : array_search($requested, array_column($sections, 'key'), true);
        if ($index === false) {
            throw new DetailError('INPUT_INVALID', '该分屏不存在');
        }
        $section = $sections[$index] ?? [];
        $key = $section['key'] ?? '';
        if (!self::isHash($hash) || ($receipt['render_hash'] ?? null) !== $hash
            || !is_string($key) || preg_match('/\A[a-z][a-z0-9_-]{0,31}\z/', $key) !== 1) {
            throw new RuntimeException('详情页分屏不可用');
        }
        $directory = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $hash;
        if (is_link($directory)) {
            throw new RuntimeException('详情页分屏不可用');
        }
        [$width, $height] = DetailCreationForm::dimensions($receipt['aspect_ratio'] ?? '4:5');
        $name = sprintf('%02d-%s.png', $index + 1, $key);
        self::verifyImage($directory, $section, $name, $width, $height);
        return $directory . DIRECTORY_SEPARATOR . $name;
    }

    public function publishPanel(string $root, string $source, string $ratio): array
    {
        $filename = self::panelFilename($source, $ratio);
        [$width, $height] = DetailCreationForm::dimensions($ratio);
        $path = $root . '/' . $filename;
        if (!is_file($path)) {
            $renderer = dirname(__DIR__, 4) . '/apps/aigc_product_detail/worker/render.py';
            self::run([$this->python, '-B', $renderer, '--output', $root, '--panel-preview', $source, '--ratio', $ratio]);
        }
        if (is_link($path) || !is_file($path) || filesize($path) > self::MAX_OUTPUT_BYTES) {
            throw new RuntimeException('分屏预览文件不可用');
        }
        $record = ['file' => $filename, 'sha256' => (string)hash_file('sha256', $path), 'width' => $width, 'height' => $height];
        self::verifyImage($root, $record, $filename, $width, $height);
        return $record;
    }

    public function preparePanel(string $root, string $source, string $ratio, array $copy, bool $trustedPhoto = false): string
    {
        $root = realpath($root);
        $fonts = realpath($this->fontDirectory);
        if ($root === false || $fonts === false || !self::isHash($source)) {
            throw new RuntimeException('分屏排版素材或字体不可用');
        }
        $input = tempnam($root, '.panel-copy-');
        if ($input === false) {
            throw new RuntimeException('分屏排版目录不可写');
        }
        try {
            $json = DetailPlan::encode($copy);
            if (dirname($input) !== $root || file_put_contents($input, $json) !== strlen($json)) {
                throw new RuntimeException('无法保存分屏排版输入');
            }
            $renderer = dirname(__DIR__, 4) . '/apps/aigc_product_detail/worker/render.py';
            $command = [$this->python, '-B', $renderer, '--output', $root, '--prepare-panel', $input,
                '--source', $source, '--ratio', $ratio, '--fonts', $fonts];
            if ($trustedPhoto) {
                $command[] = '--trusted-photo';
            }
            $prepared = trim(self::run($command));
            if ((!$trustedPhoto && $prepared === 'reference') || self::isHash($prepared)) {
                return $prepared;
            }
            throw new RuntimeException('分屏排版结果无效');
        } finally {
            unlink($input);
        }
    }

    public static function partialPanel(string $root, array $record, string $source, string $ratio): string
    {
        $filename = self::panelFilename($source, $ratio);
        [$width, $height] = DetailCreationForm::dimensions($ratio);
        self::verifyImage($root, $record, $filename, $width, $height);
        return $root . '/' . $filename;
    }

    private static function panelFilename(string $source, string $ratio): string
    {
        if (!self::isHash($source)) {
            throw new RuntimeException('分屏预览标识无效');
        }
        DetailCreationForm::dimensions($ratio);
        return 'preview-' . $source . '-' . str_replace(':', 'x', $ratio) . '.png';
    }

    private static function run(array $command): string
    {
        $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('详情页渲染进程无法启动');
        }
        fclose($pipes[0]);
        $stdout = '';
        $stderr = '';
        $deadline = hrtime(true) + self::TIMEOUT_SECONDS * 1_000_000_000;
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        try {
            do {
                // Bound both buffers even when a failing dependency produces verbose diagnostics.
                $stdout .= stream_get_contents($pipes[1], 4096);
                $stderr .= stream_get_contents($pipes[2], 4096);
                if (strlen($stdout) > 4096 || strlen($stderr) > 4096) {
                    proc_terminate($process, 9);
                    throw new RuntimeException('详情页渲染进程响应过大');
                }
                $state = proc_get_status($process);
                if (!$state['running']) {
                    $stdout .= stream_get_contents($pipes[1], 4096);
                    if ($state['exitcode'] !== 0 || strlen($stdout) > 4096) {
                        throw new RuntimeException('详情页渲染失败，请检查图层内容或渲染环境');
                    }
                    return $stdout;
                }
                if (hrtime(true) >= $deadline) {
                    proc_terminate($process, 9);
                    throw new RuntimeException('详情页渲染超时');
                }
                usleep(25000);
            } while (true);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
    }

    private static function receipt(string $root, string $hash): array
    {
        if (!self::isHash($hash)) {
            throw new InvalidArgumentException('详情页渲染指纹无效');
        }
        $directory = rtrim($root, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $hash;
        $manifestPath = $directory . '/manifest.json';
        if (is_link($directory) || is_link($manifestPath) || !is_file($manifestPath)
            || filesize($manifestPath) > self::MAX_LAYOUT_BYTES) {
            throw new RuntimeException('详情页渲染清单不可用');
        }
        $manifest = json_decode((string)file_get_contents($manifestPath), true, 32, JSON_THROW_ON_ERROR);
        $sections = $manifest['sections'] ?? null;
        if (($manifest['render_hash'] ?? null) !== $hash
            || ($manifest['profile'] ?? null) !== 'detail_1080_v1'
            || !in_array($manifest['template'] ?? null, [DetailPlan::TEMPLATE, DetailComposition::TEMPLATE, DetailPanelMarket::TEMPLATE], true)
            || !is_array($sections) || !array_is_list($sections) || count($sections) < 1 || count($sections) > 10) {
            throw new RuntimeException('详情页渲染清单不匹配');
        }
        $ratio = $manifest['aspect_ratio'] ?? '4:5';
        [$width, $height] = DetailCreationForm::dimensions($ratio);
        $keys = [];
        foreach ($sections as $index => $section) {
            $key = $section['key'] ?? '';
            if (!is_string($key) || preg_match('/\A[a-z][a-z0-9_-]{0,31}\z/D', $key) !== 1 || isset($keys[$key])) {
                throw new RuntimeException('详情页分屏标识无效');
            }
            $keys[$key] = true;
            self::verifyImage($directory, $section, sprintf('%02d-%s.png', $index + 1, $key), $width, $height);
        }
        self::verifyImage($directory, $manifest['long_image'] ?? [], 'long-image.png', $width, $height * count($sections));
        return $manifest;
    }

    private static function verifyImage(string $directory, array $record, string $filename, int $width, int $height): void
    {
        $path = $directory . DIRECTORY_SEPARATOR . $filename;
        $checksum = $record['sha256'] ?? '';
        if (($record['file'] ?? null) !== $filename || ($record['width'] ?? null) !== $width
            || ($record['height'] ?? null) !== $height || !is_string($checksum) || !self::isHash($checksum)
            || is_link($path) || !is_file($path) || filesize($path) > self::MAX_OUTPUT_BYTES) {
            throw new RuntimeException('详情页产物不符合输出配置');
        }
        $image = @getimagesize($path);
        if (!$image || $image[0] !== $width || $image[1] !== $height || $image[2] !== IMAGETYPE_PNG
            || !hash_equals($checksum, (string)hash_file('sha256', $path))) {
            throw new RuntimeException('详情页产物校验失败');
        }
    }

    private static function isHash(string $hash): bool
    {
        return preg_match('/\A[a-f0-9]{64}\z/D', $hash) === 1;
    }
}
