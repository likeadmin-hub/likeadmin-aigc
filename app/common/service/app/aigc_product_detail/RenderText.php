<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use GdImage;
use RuntimeException;

final class RenderText
{
    private const FAMILIES = [
        'ar' => 'Noto Sans Arabic', 'hi' => 'Noto Sans Devanagari', 'th' => 'Noto Sans Thai',
        'ja' => 'Noto Sans CJK JP', 'ko' => 'Noto Sans CJK KR', 'zh-Hant' => 'Noto Sans CJK TC',
        'ru' => 'Noto Sans', 'tr' => 'Noto Sans', 'id' => 'Noto Sans', 'vi' => 'Noto Sans',
    ];
    private readonly string $family;
    private readonly string $pango;
    private readonly array $environment;
    private readonly string $version;
    private readonly bool $reportsLayout;
    private array $characterRanges = [];

    public function __construct(private readonly string $work, private readonly string $language, string $fonts = '')
    {
        $this->family = self::FAMILIES[$language] ?? 'Noto Sans CJK SC';
        $this->pango = RenderRaster::binary('AIGC_PRODUCT_DETAIL_PANGO', ['pango-view']);
        $this->environment = array_replace(getenv(), ['LC_ALL' => 'C.UTF-8'],
            $fonts === '' ? [] : $this->fontEnvironment($fonts));
        $this->version = trim(RenderRaster::command([$this->pango, '--version'], 5, $this->environment));
        $this->reportsLayout = preg_match('/\b(\d+\.\d+(?:\.\d+)?)\b/', $this->version, $match)
            && version_compare($match[1], '1.50', '>=');
    }

    public function identity(): array
    {
        $matcher = RenderRaster::binary('AIGC_PRODUCT_DETAIL_FONTCONFIG', ['fc-match']);
        $files = [];
        foreach (['Regular', 'Bold'] as $weight) {
            $match = RenderRaster::command([$matcher, '-f', "%{family}\n%{file}\n%{charset}", $this->family . ":style=$weight"],
                10, $this->environment);
            [$families, $path, $charset] = array_pad(explode("\n", trim($match), 3), 3, '');
            if (!in_array($this->family, explode(',', $families), true) || !is_file($path)) {
                throw new RuntimeException('详情页缺少字体：' . $this->family . ' ' . $weight);
            }
            $files[$weight] = hash_file('sha256', $path);
            if (!$this->reportsLayout) {
                foreach (preg_split('/\s+/', $charset, -1, PREG_SPLIT_NO_EMPTY) as $entry) {
                    $bounds = explode('-', $entry, 2);
                    $this->characterRanges[strtolower($weight)][] = [hexdec($bounds[0]), hexdec($bounds[1] ?? $bounds[0])];
                }
            }
        }
        $files['pango'] = $this->version;
        return $files;
    }

    private function fontEnvironment(string $fonts): array
    {
        $directory = realpath($fonts);
        if ($directory === false || !is_dir($directory)) {
            throw new RuntimeException('详情页配置的字体目录不可用');
        }
        $config = $this->work . '/fonts.conf';
        $escaped = htmlspecialchars($directory, ENT_QUOTES | ENT_XML1, 'UTF-8');
        $xml = '<?xml version="1.0"?><!DOCTYPE fontconfig SYSTEM "urn:fontconfig:fonts.dtd"><fontconfig>'
            . '<include ignore_missing="yes">/etc/fonts/fonts.conf</include><dir>' . $escaped . '</dir></fontconfig>';
        if (file_put_contents($config, $xml) !== strlen($xml)) {
            throw new RuntimeException('无法准备详情页字体配置');
        }
        return ['FONTCONFIG_FILE' => $config];
    }

    public function draw(GdImage $canvas, string $text, array $box, string $weight, array $sizes, string $color,
        int $maxLines): void
    {
        foreach ($sizes as $size) {
            $glyphs = $this->fit($text, $box, $weight, $size, $color, $maxLines);
            if ($glyphs !== null) {
                $this->paste($canvas, $glyphs, $box);
                return;
            }
        }
        throw new RuntimeException('文字超出模板安全区域，请缩短文案');
    }

    public function copy(GdImage $canvas, string $text, array $box, string $weight, int $size, string $color,
        int $maxLines): void
    {
        $low = 9;
        $high = max($low, $size);
        $best = null;
        while ($low <= $high) {
            $try = intdiv($low + $high, 2);
            $glyphs = $this->fit($text, $box, $weight, $try, $color, $maxLines);
            if ($glyphs === null) {
                $high = $try - 1;
            } else {
                $best = $glyphs;
                $low = $try + 1;
            }
        }
        if ($best === null) {
            $low = 1;
            $high = min(mb_strlen($text) - 1, intdiv($box[2] * $maxLines, 6));
            while ($low <= $high) {
                $length = intdiv($low + $high, 2);
                $excerpt = rtrim(mb_substr($text, 0, $length)) . '…';
                $glyphs = $this->fit($excerpt, $box, $weight, 9, $color, $maxLines);
                if ($glyphs === null) {
                    $high = $length - 1;
                } else {
                    $best = $glyphs;
                    $low = $length + 1;
                }
            }
        }
        if ($best === null) {
            throw new RuntimeException('文字超出模板安全区域，请缩短文案');
        }
        $this->paste($canvas, $best, $box);
    }

    private function fit(string $text, array $box, string $weight, int $size, string $color, int $maxLines): ?GdImage
    {
        [, , $width, $height] = $box;
        if ($width < 1 || $height < 1) {
            return null;
        }
        $file = $this->work . '/text.png';
        $report = $this->work . '/text.json';
        $input = $this->work . '/text.txt';
        if (file_put_contents($input, $text) !== strlen($text)) {
            throw new RuntimeException('无法保存详情页排版文字');
        }
        $font = $this->family . ($weight === 'bold' ? ' Bold ' : ' ') . $size;
        $arguments = [$this->pango, '--no-display', '--pixels', '--margin=0', '--wrap=word',
            '--background=transparent', '--foreground=' . $color, '--font=' . $font,
            '--width=' . $width];
        if ($this->language === 'ar') {
            $arguments[] = '--rtl';
        }
        $bounded = $this->work . '/text-bounded.png';
        try {
            if ($this->reportsLayout) {
                RenderRaster::command([...$arguments, '--serialize-to=' . $report, '--output=' . $file, $input],
                    6, $this->environment);
                $layout = json_decode((string)file_get_contents($report), true, 48, JSON_THROW_ON_ERROR)['output'] ?? null;
                if (!is_array($layout) || !isset($layout['lines'], $layout['width'], $layout['unknown-glyphs'])) {
                    throw new RuntimeException('详情页文字排版结果缺失');
                }
                if ($layout['unknown-glyphs'] > 0) {
                    throw new RuntimeException('固定字体缺少字形');
                }
                if (count($layout['lines']) > $maxLines || $layout['width'] > $width * 1024) {
                    return null;
                }
            } else {
                $this->assertFontCoverage($text, $weight);
                RenderRaster::command([...$arguments, '--output=' . $file, $input], 6, $this->environment);
                RenderRaster::command([...$arguments, '--height=-' . $maxLines, '--ellipsize=end',
                    '--output=' . $bounded, $input], 6, $this->environment);
                if (!hash_equals((string)hash_file('sha256', $file), (string)hash_file('sha256', $bounded))) {
                    return null;
                }
            }
            $raster = RenderRaster::png($file);
            if (imagesx($raster) > $width) {
                return null;
            }
            $glyphs = imagecropauto($raster, IMG_CROP_TRANSPARENT);
            return $glyphs && imagesx($glyphs) <= $width && imagesy($glyphs) <= $height ? $glyphs : null;
        } finally {
            @unlink($file);
            @unlink($report);
            @unlink($input);
            @unlink($bounded);
        }
    }

    private function assertFontCoverage(string $text, string $weight): void
    {
        $ranges = $this->characterRanges[$weight] ?? [];
        foreach (array_unique(preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY)) as $symbol) {
            if (preg_match('/\s/u', $symbol)) {
                continue;
            }
            $codepoint = mb_ord($symbol);
            foreach ($ranges as [$first, $last]) {
                if ($codepoint >= $first && $codepoint <= $last) {
                    continue 2;
                }
            }
            throw new RuntimeException('固定字体缺少字形');
        }
    }

    private function paste(GdImage $canvas, GdImage $glyphs, array $box): void
    {
        [$x, $y, $width] = $box;
        if ($this->language === 'ar') {
            $x += $width - imagesx($glyphs);
        }
        imagecopy($canvas, $glyphs, $x, $y, 0, 0, imagesx($glyphs), imagesy($glyphs));
    }
}
