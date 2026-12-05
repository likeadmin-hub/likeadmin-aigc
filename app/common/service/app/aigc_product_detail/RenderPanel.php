<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use GdImage;
use RuntimeException;

final class RenderPanel
{
    private const OCR_LANGUAGES = [
        'zh' => 'chi_sim', 'zh-Hant' => 'chi_tra', 'ja' => 'jpn', 'ko' => 'kor', 'ru' => 'rus',
        'ar' => 'ara', 'hi' => 'hin', 'th' => 'tha',
    ];

    public function __construct(private readonly RenderRaster $raster, private readonly string $fonts)
    {
    }

    public function prepare(GdImage $source, int $width, int $height, array $layout, bool $trusted): ?GdImage
    {
        RenderLayout::fields($layout, ['title', 'copy', 'language']);
        $title = RenderLayout::text($layout['title'], 100);
        $copy = $layout['copy'] === '' ? '' : RenderLayout::text($layout['copy'], 360);
        $language = (string)$layout['language'];
        if (!$trusted && $this->containsText($source, $language) !== false) {
            return null;
        }

        $wide = $width / $height > 1.25;
        $margin = (int)round(min($width, $height) * .065);
        if ($wide) {
            $boundary = (int)round($width * .35);
            $art = [$boundary, 0, $width - $boundary, $height];
            $box = [$margin, intdiv($height, 5), $boundary - 2 * $margin, intdiv($height * 3, 5)];
        } else {
            $boundary = (int)round($height * ($copy !== '' ? .26 : .18));
            $art = [0, $boundary, $width, $height - $boundary];
            $box = [$margin, $margin, $width - 2 * $margin, $boundary - 2 * $margin];
        }
        if ($trusted) {
            $canvas = RenderRaster::canvas($width, $height, '#f4f0e9');
            RenderRaster::place($canvas, $source, $art);
            [$ink, $muted] = ['#25201d', '#4b4139'];
        } else {
            $canvas = RenderRaster::cover($source, $width, $height);
            $gradient = $wide ? [(int)round($width * .54), $height] : [$width, $boundary + $margin * 2];
            [$ink, $muted] = self::gradient($canvas, $gradient[0], $gradient[1], $wide);
        }
        $text = new RenderText($this->raster->work, $language, $this->fonts);
        $text->identity();
        $headline = $copy === '' ? $box[3] : (int)round($box[3] * .54);
        $text->copy($canvas, $title, [$box[0], $box[1], $box[2], $headline], 'bold',
            max(18, (int)round(min($width, $height) * .062)), $ink, 3);
        if ($copy !== '') {
            $gap = max(4, intdiv($margin, 5));
            $text->copy($canvas, $copy, [$box[0], $box[1] + $headline + $gap, $box[2], $box[3] - $headline - $gap],
                'regular', max(14, (int)round(min($width, $height) * .032)), $muted, 3);
        }
        return $canvas;
    }

    private function containsText(GdImage $source, string $language): ?bool
    {
        $file = $this->raster->work . '/ocr.png';
        try {
            $program = RenderRaster::binary('AIGC_PRODUCT_DETAIL_TESSERACT', ['tesseract']);
            $languages = ['eng'];
            if (isset(self::OCR_LANGUAGES[$language])) {
                $languages[] = self::OCR_LANGUAGES[$language];
            }
            $available = preg_split('/\R/', trim(RenderRaster::command([$program, '--list-langs'], 3)));
            if (array_diff($languages, $available)) {
                return null;
            }
            $scale = min(1, 1500 / max(imagesx($source), imagesy($source)));
            $width = max(1, (int)round(imagesx($source) * $scale));
            $height = max(1, (int)round(imagesy($source) * $scale));
            $scan = RenderRaster::cover($source, $width, $height);
            imagefilter($scan, IMG_FILTER_GRAYSCALE);
            RenderRaster::save($scan, $file);
            $environment = array_replace(getenv(), ['OMP_THREAD_LIMIT' => '1']);
            $tsv = RenderRaster::command([$program, $file, 'stdout', '-l', implode('+', $languages), '--psm', '11', 'tsv'],
                12, $environment);
            if (!str_starts_with($tsv, "level\tpage_num\t")) {
                return null;
            }
            return self::hasReadableText(preg_split('/\R/', $tsv), max(10, (int)round($height * .008)));
        } catch (RuntimeException) {
            return null;
        } finally {
            @unlink($file);
        }
    }

    public static function hasReadableText(array $rows, int $minHeight): bool
    {
        $lines = [];
        foreach ($rows as $row) {
            $fields = explode("\t", $row, 12);
            if (count($fields) !== 12 || $fields[0] !== '5') {
                continue;
            }
            [$x, $y, $width, $height] = array_map('intval', array_slice($fields, 6, 4));
            $confidence = (float)$fields[10];
            if ($confidence < 72 || $height < $minHeight || $width < 4) {
                continue;
            }
            $word = preg_replace('/[^\p{L}\p{N}]/u', '', $fields[11]) ?? '';
            if ($word === '') {
                continue;
            }
            $cjk = preg_match_all('/[\x{3400}-\x{9fff}\x{3040}-\x{30ff}\x{ac00}-\x{d7af}]/u', $word);
            if ($confidence >= 82 && (mb_strlen($word) >= 4 || $cjk >= 3)) {
                return true;
            }
            $lines[implode('.', array_slice($fields, 1, 4))][] = [$x, $y, $width, $height, $word];
        }
        foreach ($lines as $words) {
            sort($words);
            for ($i = 1; $i < count($words); $i++) {
                [$x, $y, $width, $height, $word] = $words[$i - 1];
                [$nextX, $nextY, , $nextHeight, $nextWord] = $words[$i];
                $size = max($height, $nextHeight);
                $gap = $nextX - ($x + $width);
                if (mb_strlen($word . $nextWord) >= 4 && min($height, $nextHeight) >= $size * .6
                    && abs($y + $height / 2 - ($nextY + $nextHeight / 2)) <= $size * .45
                    && $gap >= -$size * .25 && $gap <= $size * 2) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function gradient(GdImage $canvas, int $width, int $height, bool $wide): array
    {
        $lightPixels = 0;
        $samples = 0;
        for ($y = 0; $y < $height; $y += 4) {
            for ($x = 0; $x < $width; $x += 4) {
                $pixel = imagecolorat($canvas, $x, $y);
                $luminance = (($pixel >> 16) & 255) * .299 + (($pixel >> 8) & 255) * .587 + ($pixel & 255) * .114;
                $lightPixels += (int)($luminance >= 145);
                $samples++;
            }
        }
        $light = $lightPixels * 2 > $samples;
        $tint = RenderRaster::color($light ? '#fffaf2' : '#181614');
        $length = $wide ? $width : $height;
        for ($i = 0; $i < $length; $i++) {
            $opacity = (int)round(120 * (1 - ($i / max(1, $length - 1)) ** 1.55));
            $color = ((127 - $opacity) << 24) | $tint;
            if ($wide) {
                imageline($canvas, $i, 0, $i, $height - 1, $color);
            } else {
                imageline($canvas, 0, $i, $width - 1, $i, $color);
            }
        }
        return $light ? ['#25201d', '#4b4139'] : ['#fffaf4', '#f4ece3'];
    }
}
