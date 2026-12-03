<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use GdImage;

final class RenderComposition
{
    private const THEMES = [
        'cover' => ['#181b20', '#fbf5ee', '#d2c7bd', '#ffbd8a', '#292e35', '#4c4b4c'],
        'brand' => ['#181b20', '#fbf5ee', '#d2c7bd', '#ffbd8a', '#292e35', '#4c4b4c'],
        'hero' => ['#f5eee6', '#251c19', '#615046', '#a94429', '#fcf8f1', '#d9c6b6'],
        'details' => ['#22252a', '#fbf5ee', '#cbc4bd', '#fac195', '#32363d', '#555257'],
        'scene' => ['#ede3d5', '#251c19', '#5d4c42', '#a94429', '#f6efe4', '#ccbbab'],
        'specification' => ['#eceae5', '#28211e', '#655953', '#8b472f', '#f8f6f2', '#d7cbc2'],
    ];

    public function __construct(private readonly RenderRaster $raster, private readonly RenderText $text)
    {
    }

    public function legacy(array $section, int $index, array $assets, array $logos, ?array $background): array
    {
        [$base, $ink, $muted, $accent, $surface, $line] = $index % 2 === 1
            ? ['#101a24', '#f3f7f6', '#bac9d2', '#aeeacc', '#1b2a36', '#354957']
            : ['#edf1ef', '#142420', '#435b55', '#23624e', '#f8faf8', '#c3d6cc'];
        $canvas = RenderRaster::canvas(1080, 1350, $base);
        if ($background !== null) {
            [$image] = $this->raster->decode($background, true);
            $cover = RenderRaster::cover($image, 1080, 1350);
            imagecopymerge($canvas, $cover, 0, 0, 0, 0, 1080, 1350, 19);
        }
        foreach ($logos as $position => $logo) {
            [$image] = $this->raster->decode($logo);
            $scale = min(124 / imagesx($image), 42 / imagesy($image));
            $logoWidth = max(1, (int)round(imagesx($image) * $scale));
            RenderRaster::place($canvas, $image, [1004 - $position * 140 - $logoWidth, 30, $logoWidth, 42]);
        }
        RenderRaster::rectangle($canvas, [0, 0, 1080, 13], $accent);
        RenderRaster::rectangle($canvas, [76, 1246, 928, 2], $line);
        $this->text->draw($canvas, $section['label'], [76, 86, 928, 55], 'bold', [36], $accent, 1);
        $this->text->draw($canvas, $section['title'], [76, 170, 928, 177], 'bold', [78, 72, 66, 60], $ink, 2);
        $this->text->draw($canvas, $section['body'], [76, 373, 928, 150], 'regular', [42, 38, 36], $muted, 3);
        if ($section['kind'] === 'photo') {
            RenderRaster::rectangle($canvas, [68, 526, 944, 688], $surface, 0, $line);
            $photo = $section['photo'];
            return [$canvas, $this->photo($canvas, $assets[$photo['file']], $photo['crop'], [76, 534, 928, 672], false)];
        }
        if ($section['kind'] === 'cards') {
            $width = count($section['rows']) === 2 ? 452 : 928;
            foreach ($section['rows'] as $position => $row) {
                $x = 76 + $position * ($width + 24);
                RenderRaster::rectangle($canvas, [$x, 568, $width, 608], $surface, 30, $line);
                foreach ([718, 790, 862] as $y) {
                    RenderRaster::rectangle($canvas, [$x + 40, $y, $width - 80, 2], $line);
                }
                RenderRaster::rectangle($canvas, [$x + 40, 657, 86, 14], $accent);
                $this->text->draw($canvas, $row['label'], [$x + 40, 892, $width - 80, 115], 'bold', [48, 44, 40], $ink, 2);
                $this->text->draw($canvas, $row['value'], [$x + 40, 1015, $width - 80, 131], 'regular', [38, 36], $muted, 3);
            }
        } else {
            RenderRaster::rectangle($canvas, [76, 568, 928, 608], $surface, 30, $line);
            foreach ($section['rows'] as $position => $row) {
                $y = 602 + $position * 140;
                if ($position > 0) {
                    RenderRaster::rectangle($canvas, [112, $y - 12, 856, 2], $line);
                }
                $this->text->draw($canvas, $row['label'], [112, $y + 18, 208, 104], 'bold', [40, 36], $accent, 2);
                $this->text->draw($canvas, $row['value'], [345, $y + 18, 623, 104], 'regular', [40, 36], $ink, 2);
            }
        }
        return [$canvas, null];
    }

    public function modular(array $section, int $width, int $height, array $assets, array $logos, ?array $background): array
    {
        $treatment = $section['composition'];
        [$base, $ink, , $accent, $surface, $line] = self::THEMES[$treatment];
        $canvas = RenderRaster::canvas($width, $height, $base);
        $unit = min($width, $height);
        $padding = max(16, (int)round($unit * .06));
        $gutter = max(12, (int)round($unit * .043));
        $wide = $width / $height >= 1.1;
        if ($wide) {
            $copyWidth = (int)round($width * .40) - $padding;
            $copy = [$padding, $padding, $copyWidth, $height - 2 * $padding];
            $start = $padding + $copyWidth + $gutter;
            $visual = [$start, $padding, $width - $start - $padding, $height - 2 * $padding];
        } else {
            $end = (int)round($height * .54);
            $visual = [$padding, $padding, $width - 2 * $padding, $end - $padding];
            $copy = [$padding, $end + $gutter, $width - 2 * $padding, $height - $end - $gutter - $padding];
        }
        $modules = array_column($section['blocks'], 'module');
        $radius = max(12, (int)round($unit * .038));
        if ($treatment !== 'hero') {
            RenderRaster::rectangle($canvas, $visual, $surface, $radius, $line);
        }
        $scene = self::inset($visual, max(4, intdiv($gutter, 4)));
        [$sx, $sy, $sw, $sh] = $scene;
        if ($background !== null) {
            [$image] = $this->raster->decode($background, true);
            $environment = RenderRaster::cover($image, $sw, $sh);
            imagecopy($canvas, $environment, $sx, $sy, 0, 0, $sw, $sh);
        } elseif (in_array('scene', $modules, true)) {
            $top = $sy + (int)round($sh * .66);
            $lamp = $sx + (int)round($sw * .14);
            $shade = $sy + (int)round($sh * .24);
            RenderRaster::rectangle($canvas, [$sx, $top, $sw, $sy + $sh - $top], '#bca58f', $radius - 3);
            RenderRaster::rectangle($canvas, [$sx + $gutter, $top, $sw - 2 * $gutter, 2], '#826e5b');
            RenderRaster::rectangle($canvas, [$lamp, $shade, max(3, intdiv($gutter, 5)), $top - $shade], '#8e7865');
            imagefilledpolygon($canvas, [$lamp - $gutter, $shade, $lamp + $gutter, $shade,
                $lamp + 2 * $gutter, $shade + $gutter, $lamp - 2 * $gutter, $shade + $gutter], RenderRaster::color('#c19773'));
        } elseif ($treatment === 'hero') {
            foreach ([1, 2, 3] as $offset) {
                [$x, $y, $w, $h] = self::inset($scene, $offset * max(4, intdiv($gutter, 2)));
                imagesetthickness($canvas, max(1, intdiv($gutter, 7)));
                imagearc($canvas, $x + intdiv($w, 2), $y + intdiv($h, 2), $w, $h, 186, 354, RenderRaster::color($line));
            }
            imagesetthickness($canvas, 1);
        } elseif (in_array($treatment, ['brand', 'cover'], true)) {
            RenderRaster::rectangle($canvas, self::inset($scene, max(8, $gutter)), $surface, $radius, $line);
        }

        $product = self::inset($visual, max(13, (int)round($unit * .067)));
        [$px, $py, $pw, $ph] = $product;
        $detail = null;
        if ($treatment === 'details') {
            $gap = intdiv($gutter, 2);
            if ($wide) {
                $extent = (int)round($pw * .56);
                $detail = [$px + $extent + $gap, $py, $pw - $extent - $gap, $ph];
                $product[2] = $extent;
            } else {
                $extent = (int)round($ph * .56);
                $detail = [$px, $py + $extent + $gap, $pw, $ph - $extent - $gap];
                $product[3] = $extent;
            }
        } elseif (in_array('details', $modules, true)) {
            $edge = intdiv(min($pw, $ph), 4);
            $detail = [$visual[0] + $visual[2] - $edge - intdiv($gutter, 2),
                $visual[1] + $visual[3] - $edge - intdiv($gutter, 2), $edge, $edge];
            $product[3] = min($ph, $detail[1] - $py - 4);
        } elseif (in_array('scene', $modules, true)) {
            $offset = (int)round($pw * .22);
            $product[0] += $offset;
            $product[2] -= $offset;
        }
        $photo = $section['photo'];
        $asset = $assets[$photo['file']];
        $projection = $this->photo($canvas, $asset, $photo['crop'], $product);
        if ($detail !== null) {
            RenderRaster::rectangle($canvas, $detail, $surface, max(4, intdiv($radius, 3)), $accent);
            $this->photo($canvas, $asset, [180, 390, 930, 975], self::inset($detail, 5));
        }
        $this->modularCopy($canvas, $section, $copy, $unit, $gutter, $wide, $modules, $logos, $ink, $accent, $surface, $line);
        return [$canvas, $projection];
    }

    private function modularCopy(GdImage $canvas, array $section, array $box, int $unit, int $gutter, bool $wide,
        array $modules, array $logos, string $ink, string $accent, string $surface, string $line): void
    {
        [$x, $top, $width, $height] = $box;
        $cover = $section['composition'] === 'cover';
        $y = $top + ($wide && $cover && count($modules) === 1 ? (int)round($height * .23) : 0);
        $kicker = max(14, (int)round($unit * .033));
        if ($cover) {
            $this->text->draw($canvas, $section['label'], [$x, $y, $width, $kicker * 2], 'bold',
                range($kicker, 10), $accent, 2);
            $y += $kicker * 2;
        }
        $titleHeight = (int)round($height * (mb_strlen($section['title']) <= 14 ? .25 : .35));
        $this->text->copy($canvas, $section['title'], [$x, $y, $width, $titleHeight], 'bold',
            max(24, (int)round($unit * .086)), $ink, 3);
        $y += $titleHeight;
        RenderRaster::rectangle($canvas, [$x, $y, min($width, $gutter * 3), max(2, intdiv($gutter, 5))], $accent);
        $y += max(8, intdiv($gutter, 2));
        $lines = [];
        foreach ($section['blocks'] as $position => $block) {
            if ($position > 0) {
                $lines[] = [$block['label'], 'bold', null];
            }
            foreach ($block['copy'] as $copy) {
                $lines[] = [$copy, 'regular', $block['module']];
            }
        }
        if ($lines === [] && !$cover) {
            $lines[] = [$section['body'], 'regular', null];
        }
        $logoHeight = 0;
        if (in_array('brand', $modules, true) && $logos !== []) {
            $logoHeight = max(18, (int)round($unit * .06));
            $size = min(intdiv($width, count($logos)), (int)round($unit * .23));
            foreach ($logos as $position => $logo) {
                [$image] = $this->raster->decode($logo);
                RenderRaster::place($canvas, $image, [$x + $position * $size, $top + $height - $logoHeight, $size - 4, $logoHeight]);
            }
        }
        $available = $top + $height - $y - ($logoHeight ? $logoHeight + 3 : 0);
        if ($lines === [] || $available < 1) {
            return;
        }
        $lineHeight = min(intdiv($available, count($lines)), max(48, (int)round($unit * .145)));
        foreach ($lines as [$text, $weight, $module]) {
            if ($lineHeight >= 14) {
                $size = min(max(15, (int)round($unit * .054)), max(9, (int)round($lineHeight * .50)));
                $label = [$x, $y + 1, $width, $lineHeight - 2];
                if ($module === 'hero' && $lineHeight >= 42) {
                    $margin = max(8, intdiv($gutter, 2));
                    $tile = [$x, $y, $width, $lineHeight - max(6, intdiv($margin, 2))];
                    RenderRaster::rectangle($canvas, $tile, $surface, $margin, $line);
                    $mark = min(30, intdiv($tile[3], 2));
                    self::mark($canvas, $x + $margin, $y + intdiv($tile[3] - $mark, 2), $mark, $accent, $text);
                    $offset = $mark + 2 * $margin;
                    $label = [$x + $offset, $y + $margin, $width - $offset - $margin, $tile[3] - 2 * $margin];
                    $weight = 'bold';
                }
                $this->text->copy($canvas, $text, $label, $weight, $size, $weight === 'bold' ? $accent : $ink, 3);
            }
            $y += $lineHeight;
        }
    }

    private static function mark(GdImage $canvas, int $x, int $y, int $size, string $color, string $text): void
    {
        $rgb = RenderRaster::color($color);
        $mid = $y + intdiv($size, 2);
        imagesetthickness($canvas, max(1, intdiv($size, 12)));
        if (preg_match('/降噪|降躁|noise|ruido|bruit|geräusch|ノイズ|소음/iu', $text)) {
            $shape = [.55, .20, .83, .28, .70, .44, .59, .49, .53];
            for ($i = 1; $i < count($shape); $i++) {
                imageline($canvas, $x + intdiv(($i - 1) * $size, 8), $y + (int)round($shape[$i - 1] * $size),
                    $x + intdiv($i * $size, 8), $y + (int)round($shape[$i] * $size), $rgb);
            }
        } elseif (preg_match('/环绕|環繞|立体声|立體聲|surround|stereo|stéréo|サラウンド|서라운드/iu', $text)) {
            $cx = $x + intdiv($size, 2);
            foreach ([$size, $size - 2 * intdiv($size, 5)] as $diameter) {
                imagearc($canvas, $cx, $mid, $diameter, $diameter, 18, 343, $rgb);
            }
            imagefilledellipse($canvas, $cx, $mid, max(2, intdiv($size, 5)), max(2, intdiv($size, 5)), $rgb);
        } else {
            imagepolygon($canvas, [$x, $mid, $x + intdiv($size, 2), $y,
                $x + $size, $mid, $x + intdiv($size, 2), $y + $size], $rgb);
        }
        imagesetthickness($canvas, 1);
    }

    private static function inset(array $box, int $padding): array
    {
        [$x, $y, $width, $height] = $box;
        return [$x + $padding, $y + $padding, $width - 2 * $padding, $height - 2 * $padding];
    }

    private function photo(GdImage $canvas, array $asset, array $crop, array $box, bool $grow = true): array
    {
        [$image, $alpha] = $this->raster->decode($asset);
        foreach ([imagesx($image), imagesy($image), imagesx($image), imagesy($image)] as $index => $side) {
            $crop[$index] = intdiv($crop[$index] * $side, 1000);
        }
        return [
            'source_sha256' => $asset['sha256'], 'source_crop_px' => $crop,
            'output_box_px' => RenderRaster::place($canvas, $image, $box, $crop, $grow),
            'composition' => $alpha ? 'original_rgb_with_alpha' : 'original_rgb',
        ];
    }
}
