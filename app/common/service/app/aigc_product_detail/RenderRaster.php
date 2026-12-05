<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use GdImage;
use RuntimeException;

final class RenderRaster
{
    private const SOURCE_LIMIT = 20 * 1024 * 1024;
    private const PIXEL_LIMIT = 24_000_000;
    private const OUTPUT_LIMIT = 48 * 1024 * 1024;
    private const FORMATS = [IMAGETYPE_JPEG => 'jpeg', IMAGETYPE_PNG => 'png', IMAGETYPE_WEBP => 'webp'];

    public function __construct(public readonly string $work)
    {
        if (!extension_loaded('gd')) {
            throw new RuntimeException('详情页需要 PHP GD');
        }
    }

    public static function color(string $color): int
    {
        return (int)hexdec(substr($color, 1));
    }

    public static function canvas(int $width, int $height, string $color = '#ffffff'): GdImage
    {
        if ($width < 1 || $height < 1 || $width * $height > self::PIXEL_LIMIT) {
            throw new RuntimeException('详情页图像尺寸超限');
        }
        $image = imagecreatetruecolor($width, $height);
        if (!$image) {
            throw new RuntimeException('无法创建详情页画布');
        }
        imagefill($image, 0, 0, self::color($color));
        return $image;
    }

    public static function png(string $path): GdImage
    {
        $image = @imagecreatefrompng($path);
        if (!$image) {
            throw new RuntimeException('无法读取详情页 PNG 图像');
        }
        return $image;
    }

    public static function save(GdImage $image, string $path): void
    {
        $png = fopen('php://temp/maxmemory:1048576', 'w+b');
        $out = fopen($path, 'xb');
        if ($png === false || $out === false) {
            throw new RuntimeException('无法打开详情页 PNG 文件');
        }
        try {
            if (!imagepng($image, $png, 6) || ftell($png) > self::OUTPUT_LIMIT - 1024) {
                throw new RuntimeException('详情页 PNG 写入失败或超出大小限制');
            }
            $profile = file_get_contents(self::colorProfile());
            if ($profile === false) {
                throw new RuntimeException('详情页 sRGB 配置不可用');
            }
            $chunk = 'sRGB' . "\0\0" . gzcompress($profile, 9);
            $icc = pack('N', strlen($chunk)) . 'iCCP' . $chunk . pack('N', crc32('iCCP' . $chunk));
            rewind($png);
            $prefix = fread($png, 33) . $icc;
            $remaining = fstat($png)['size'] - 33;
            if (fwrite($out, $prefix) !== strlen($prefix) || stream_copy_to_stream($png, $out) !== $remaining) {
                throw new RuntimeException('详情页 PNG 色彩配置写入失败');
            }
        } finally {
            fclose($out);
            fclose($png);
        }
    }

    public static function source(string $directory, string $name): array
    {
        if (!preg_match('/\A[A-Za-z0-9][A-Za-z0-9_.-]{0,95}\z/D', $name)) {
            throw new RuntimeException('商品素材文件名无效');
        }
        $path = $directory . '/' . $name;
        if (is_link($path) || !is_file($path) || filesize($path) > self::SOURCE_LIMIT) {
            throw new RuntimeException('商品素材不可用或超出大小限制');
        }
        $image = @getimagesize($path);
        if (!$image || !isset(self::FORMATS[$image[2]]) || $image[0] * $image[1] > self::PIXEL_LIMIT) {
            throw new RuntimeException('需要 JPEG、PNG 或 WebP 静态商品图，且像素量不得超过 2400 万');
        }
        return ['path' => $path, 'info' => $image, 'sha256' => hash_file('sha256', $path)];
    }

    public function decode(array $source, bool $opaque = false): array
    {
        $path = $source['path'];
        $info = $source['info'];
        $format = self::FORMATS[$info[2]];
        $imageData = file_get_contents($path, false, null, 0, self::SOURCE_LIMIT + 1);
        if ($imageData === false || strlen($imageData) > self::SOURCE_LIMIT
            || !hash_equals($source['sha256'], hash('sha256', $imageData))) {
            throw new RuntimeException('商品素材在渲染期间发生变化');
        }
        if (($format === 'png' && self::animatedPng($imageData))
            || ($format === 'webp' && substr($imageData, 12, 4) === 'VP8X' && (ord($imageData[20] ?? "\0") & 2))) {
            throw new RuntimeException('商品素材需要使用静态图片');
        }
        if ($format === 'jpeg' && ($info['channels'] ?? 0) === 4 && !str_contains($imageData, "ICC_PROFILE\0")) {
            throw new RuntimeException('CMYK 素材缺少色彩配置');
        }

        $input = $this->work . '/source.img';
        if (file_put_contents($input, $imageData) !== strlen($imageData)) {
            throw new RuntimeException('无法准备商品素材');
        }
        unset($imageData);
        $normalized = $this->work . '/normalized.png';
        $program = self::binary('AIGC_PRODUCT_DETAIL_IMAGEMAGICK', ['magick', 'convert']);
        $command = [$program, '-limit', 'thread', '2', '-limit', 'memory', '256MiB',
            '-limit', 'map', '256MiB', '-limit', 'disk', '512MiB',
            '-define', 'registry:temporary-path=' . $this->work, $format . ':' . $input . '[0]', '-auto-orient'];
        array_push($command, '-profile', self::colorProfile(), '-colorspace', 'sRGB', '-strip', '-depth', '8');
        if ($opaque) {
            array_push($command, '-alpha', 'off');
        }
        array_push($command,
            '-format', '%[channels]', '-write', 'info:', 'PNG32:' . $normalized);
        try {
            $channels = trim(self::command($command, 15));
            return [self::png($normalized), str_ends_with($channels, 'a')];
        } finally {
            @unlink($input);
            @unlink($normalized);
        }
    }

    private static function animatedPng(string $bytes): bool
    {
        $length = strlen($bytes);
        for ($offset = 8; $offset + 12 <= $length;) {
            $size = unpack('N', substr($bytes, $offset, 4))[1];
            $type = substr($bytes, $offset + 4, 4);
            if ($size > $length - $offset - 12 || $type === 'IDAT') {
                return false;
            }
            if ($type === 'acTL') {
                return true;
            }
            $offset += $size + 12;
        }
        return false;
    }

    public static function place(GdImage $canvas, GdImage $image, array $box, ?array $crop = null, bool $grow = true): array
    {
        [$x, $y, $width, $height] = $box;
        [$left, $top, $right, $bottom] = $crop ?? [0, 0, imagesx($image), imagesy($image)];
        $sourceWidth = $right - $left;
        $sourceHeight = $bottom - $top;
        if (min($sourceWidth, $sourceHeight, $width, $height) < 1) {
            throw new RuntimeException('商品裁切区域太小');
        }
        $scale = min($width / $sourceWidth, $height / $sourceHeight, $grow ? INF : 1);
        $targetWidth = max(1, (int)round($sourceWidth * $scale));
        $targetHeight = max(1, (int)round($sourceHeight * $scale));
        $x += intdiv($width - $targetWidth, 2);
        $y += intdiv($height - $targetHeight, 2);
        imagecopyresampled($canvas, $image, $x, $y, $left, $top, $targetWidth, $targetHeight, $sourceWidth, $sourceHeight);
        return [$x, $y, $x + $targetWidth, $y + $targetHeight];
    }

    public static function cover(GdImage $image, int $width, int $height): GdImage
    {
        $canvas = self::canvas($width, $height);
        $scale = max($width / imagesx($image), $height / imagesy($image));
        $sourceWidth = min(imagesx($image), max(1, (int)round($width / $scale)));
        $sourceHeight = min(imagesy($image), max(1, (int)round($height / $scale)));
        imagecopyresampled($canvas, $image, 0, 0, intdiv(imagesx($image) - $sourceWidth, 2),
            intdiv(imagesy($image) - $sourceHeight, 2), $width, $height, $sourceWidth, $sourceHeight);
        return $canvas;
    }

    public static function rectangle(GdImage $canvas, array $box, string $color, int $radius = 0, ?string $outline = null): void
    {
        [$x, $y, $width, $height] = $box;
        if ($width < 1 || $height < 1) {
            return;
        }
        $radius = min($radius, intdiv($width, 2), intdiv($height, 2));
        if ($outline !== null) {
            self::rectangle($canvas, $box, $outline, $radius);
            self::rectangle($canvas, [$x + 2, $y + 2, $width - 4, $height - 4], $color, max(0, $radius - 2));
            return;
        }
        $rgb = self::color($color);
        imagefilledrectangle($canvas, $x + $radius, $y, $x + $width - 1 - $radius, $y + $height - 1, $rgb);
        if ($radius > 0) {
            imagefilledrectangle($canvas, $x, $y + $radius, $x + $width - 1, $y + $height - 1 - $radius, $rgb);
            foreach ([$x + $radius, $x + $width - 1 - $radius] as $cx) {
                foreach ([$y + $radius, $y + $height - 1 - $radius] as $cy) {
                    imagefilledellipse($canvas, $cx, $cy, $radius * 2, $radius * 2, $rgb);
                }
            }
        }
    }

    public static function binary(string $variable, array $names): string
    {
        $configured = trim((string)getenv($variable));
        if ($configured !== '') {
            if (str_starts_with($configured, '/') && is_file($configured) && is_executable($configured)) {
                return $configured;
            }
            throw new RuntimeException("详情页运行工具配置无效：$variable");
        }
        foreach (explode(PATH_SEPARATOR, (string)getenv('PATH')) as $directory) {
            if (!str_starts_with($directory, '/')) {
                continue;
            }
            foreach ($names as $name) {
                $path = "$directory/$name";
                if (is_file($path) && is_executable($path)) {
                    return $path;
                }
            }
        }
        throw new RuntimeException('详情页运行工具未安装：' . implode(' / ', $names));
    }

    public static function colorProfile(): string
    {
        return dirname(__DIR__, 4) . '/apps/aigc_product_detail/worker/srgb.icc';
    }

    public static function command(array $args, int $seconds, ?array $environment = null): string
    {
        $process = proc_open($args, [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes, null, $environment);
        if (!is_resource($process)) {
            throw new RuntimeException('详情页运行工具无法启动');
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = '';
        $errors = '';
        $deadline = hrtime(true) + $seconds * 1_000_000_000;
        try {
            do {
                $state = proc_get_status($process);
                $out .= stream_get_contents($pipes[1], 65536);
                $errors .= stream_get_contents($pipes[2], 4096);
                if (strlen($out) > 1024 * 1024 || strlen($errors) > 16384 || hrtime(true) >= $deadline) {
                    proc_terminate($process, 9);
                    throw new RuntimeException('详情页运行工具超时或响应过大');
                }
                if (!$state['running']) {
                    if ($state['exitcode'] !== 0) {
                        throw new RuntimeException('详情页运行工具处理失败：' . basename($args[0]) . ' ' . trim($errors));
                    }
                    return $out;
                }
                usleep(5000);
            } while (true);
        } finally {
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
    }
}
