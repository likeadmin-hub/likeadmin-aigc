<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use app\common\service\FileService;
use app\common\service\storage\{Driver, StorageConfigService};
use PhpOffice\PhpPresentation\{DocumentLayout, IOFactory, PhpPresentation};
use PhpOffice\PhpPresentation\Shape\Chart\Series;
use PhpOffice\PhpPresentation\Shape\Chart\Type\{Bar, Line};
use PhpOffice\PhpPresentation\Slide\Background\Color as SlideBackground;
use PhpOffice\PhpPresentation\Style\{Alignment, Color, Fill, Outline};
use RuntimeException;

final class PptExport
{
    public static function write(array $slides, string $theme, string $path, ?string $cover = null, ?array $customPalette = null, array $images = []): void
    {
        $palette = $customPalette ?? PptDeck::theme($theme);
        $bodyFont = $palette['body_font'] ?? 'Microsoft YaHei';
        $headingFont = $palette['heading_font'] ?? $bodyFont;
        $deck = new PhpPresentation();
        $deck->getLayout()->setDocumentLayout(DocumentLayout::LAYOUT_SCREEN_16X9);
        foreach ($slides as $index => $page) {
            $slide = $index === 0 ? $deck->getActiveSlide() : $deck->createSlide();
            $slide->setBackground((new SlideBackground())->setColor(new Color('FF' . $palette['background'])));
            $pattern = $page['layout'] === 'cover' || !empty($page['figures']) ? 'plain' : ($palette['pattern'] ?? 'plain');
            if ($pattern === 'grid' || $pattern === 'rules') {
                $lineColor = new Color('FF' . $palette['panel']);
                for ($y = 60; $y < 540; $y += 60) $slide->createLineShape(0,$y,960,$y)->getBorder()->setLineWidth(0.5)->setColor($lineColor);
                if ($pattern === 'grid') {
                    for ($x = 60; $x < 960; $x += 60) $slide->createLineShape($x,0,$x,540)->getBorder()->setLineWidth(0.5)->setColor($lineColor);
                }
            }
            $frame = $page['frame'] ?? 'classic';
            if ($frame === 'band' || $frame === 'rail') {
                $band = $slide->createRichTextShape()->setOffsetX(0)->setOffsetY(0)
                    ->setWidth($frame === 'rail' ? 24 : 960)->setHeight($frame === 'rail' ? 540 : 18);
                $band->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF'.$palette['accent']));
            }
            if (!empty($page['notes'])) $slide->getNote()->createRichTextShape()->createTextRun($page['notes']);
            self::text($slide, ' ' . str_pad((string)($index + 1), 2, '0', STR_PAD_LEFT), 786, 474, 102, 35, 14, $palette['accent']);
            $isCover = $page['layout'] === 'cover';
            $size = mb_strwidth($page['title']) > 72 ? 25 : ($isCover ? 44 : 32);
            $image = empty($page['figures']) ? ($images[$index]['hero'] ?? (is_string($images[$index] ?? null) ? $images[$index] : null)
                ?? ($isCover && $index === 0 ? $cover : null)) : null;
            $centered = !$image && in_array($page['layout_id'] ?? '', ['cover-text', 'closing-focus'], true);
            if ($image && !empty($page['scene'])) $page['scene'] = PptScene::placeImage($page);
            $imageFree = $image ? [] : PptScene::imageFreeBlocks($page['scene'] ?? []);
            $slots = array_column($page['scene']['visuals'] ?? [],null,'type');
            $composed = $slots && (!$image || isset($slots['image'])) && empty($page['metrics']);
            $bodyWidth = $image ? 470 : 820;
            $width = $image ? 495 : 820;
            $headingX = (int)round(($page['heading_x'] ?? 6) * 9.6);
            $headingY = (int)round(($page['heading_y'] ?? ($isCover ? 25 : 6.5)) * 5.4);
            $mediaLeft = !$composed && $image && ($page['media_side'] ?? '') === 'left' && !in_array($page['layout'], ['table','chart'], true);
            if ($mediaLeft) $headingX = max(430, $headingX);
            elseif (!$composed && $image) $headingX = min(230, $headingX);
            if ($isCover && !$image) $headingX = min(115, $headingX);
            $width = max(200, min($width, 900-$headingX));
            if (!$composed && $image && !$mediaLeft) $width = min($width, 542-$headingX);
            if ($isCover && $image) {
                $headingX = $mediaLeft ? max(480, $headingX) : $headingX;
                $width = ($mediaLeft ? 902 : 482) - $headingX;
            }
            if ($composed) $width = max(200,900-$headingX);
            if ($centered) {
                $headingX = 58;
                $width = 844;
            }
            $headingSize = min($page['font_size'] ?? $size, max(16, (int)floor($width*2 / max(1,min(58,mb_strwidth($page['title']))))));
            $headingHeight = $isCover ? 112 : (!empty($page['figures']) ? 66 : 100);
            if (!empty($page['eyebrow'])) self::text($slide,$page['eyebrow'],$headingX,max(0,$headingY-23),$width,21,12,$palette['accent'],true,$bodyFont,$centered);
            if (!empty($page['source_label'])) self::text($slide,$page['source_label'],60,490,710,34,11,$palette['ink'],false,$bodyFont);
            self::text($slide, $page['title'], $headingX, $headingY, $width, $headingHeight, $headingSize, $palette['ink'], true, $headingFont, $centered);
            if ($page['subtitle'] !== '') self::text($slide, $page['subtitle'], $headingX, $headingY+$headingHeight, $width, $isCover ? 68 : 48, 17, $palette['accent'], false, $bodyFont, $centered);
            if ($composed) {
                $blocks = $page['scene']['blocks'];
                foreach ($blocks as $i=>$block) $blocks[$i] = array_replace($block,$imageFree[$block['id']] ?? []);
                self::blocks($slide,$blocks,$palette,false,58);
                foreach ($slots as $type=>$slot) {
                    $x = 58 + (int)round(845*$slot['col']/12);
                    $y = 186 + (int)round(280*$slot['row']/6);
                    $w = (int)round(845*$slot['w']/12)-8;
                    $h = (int)round(280*$slot['h']/6)-8;
                    if ($type === 'chart') {
                        self::chart($slide,$page['chart'],$page['series'] ?? [],$palette,$w,$page['chart_type'] ?? 'bar',$page['unit'] ?? '',$x,$y,$h);
                    } elseif ($type === 'table') {
                        self::table($slide,$page['rows'],$palette,$w,$x,$y,$h);
                    } elseif ($image) {
                        self::image($slide,$image,$x,$y,$w,$h);
                    } elseif (!$imageFree) {
                        self::text($slide,$slot['caption'],$x,$y,$w,$h,18,$palette['accent'],true,$headingFont);
                    }
                }
                continue;
            }
            if ($image && $isCover) self::image($slide,$image,$mediaLeft ? 20 : 514,40,426,426);
            elseif ($image) self::image($slide,$image,$mediaLeft ? 58 : 554,82,350,360);
            if (!empty($page['figures'])) {
                self::figures($slide,$page['figures'],$images[$index]['figures'] ?? [],$palette);
                continue;
            }
            if ($page['layout'] === 'table') {
                self::table($slide, $page['rows'], $palette,$bodyWidth);
            } elseif ($page['layout'] === 'chart') {
                $metrics = $image ? [] : ($page['metrics'] ?? []);
                self::chart($slide, $page['chart'], $page['series'] ?? [], $palette, $metrics ? 540 : $bodyWidth, $page['chart_type'] ?? 'bar', $page['unit'] ?? '');
                foreach ($metrics as $i => $metric) {
                    $y = 196 + $i * 91;
                    self::text($slide,$metric['label'],638,$y,250,22,13,$palette['ink'],false,$bodyFont);
                    self::text($slide,$metric['value'],638,$y+21,250,35,23,$palette['accent'],true,$headingFont);
                    self::text($slide,$metric['detail'],638,$y+55,250,34,11,$palette['ink'],false,$bodyFont);
                }
            } elseif (!empty($page['scene']['blocks'])) {
                self::blocks($slide,$page['scene']['blocks'],$palette,(bool)$image,$mediaLeft ? 430 : 58,$centered);
            } elseif (!$isCover) {
                $columns = $page['layout'] === 'compare' ? 2 : 1;
                foreach ($page['points'] as $i => $point) {
                    $x = ($mediaLeft ? 430 : 60) + ($i % $columns) * (int)($bodyWidth/2);
                    $y = 218 + intdiv($i, $columns) * ($columns === 1 ? 61 : 103);
                    $prefix = $page['layout'] === 'timeline' ? str_pad((string)($i + 1), 2, '0', STR_PAD_LEFT) . '   ' : '•   ';
                    self::text($slide, $prefix . $point, $x, $y, $columns === 1 ? $bodyWidth : (int)($bodyWidth/2)-12, $columns === 1 ? 59 : 100, $columns === 1 ? 19 : 17, $palette['ink'], false, $bodyFont);
                }
            }
        }
        IOFactory::createWriter($deck, 'PowerPoint2007')->save($path);
        if (!is_file($path) || filesize($path) === 0) throw new RuntimeException('PPTX 导出失败');
    }

    private static function image($slide, string $path, int $x, int $y, int $width, int $height): void
    {
        [$sourceWidth, $sourceHeight] = getimagesize($path);
        $scale = min($width/$sourceWidth, $height/$sourceHeight);
        $w = max(1,(int)round($sourceWidth*$scale));
        $h = max(1,(int)round($sourceHeight*$scale));
        $slide->createDrawingShape()->setPath($path)->setWidth($w)
            ->setOffsetX($x+intdiv($width-$w,2))->setOffsetY($y+intdiv($height-$h,2));
    }

    private static function figures($slide, array $figures, array $pictures, array $palette): void
    {
        $width = intdiv(844, count($figures));
        $spread = count($figures) === 1 && !empty($pictures[$figures[0]['id']]);
        foreach ($figures as $i => $figure) {
            $x = 58 + $i*$width;
            $picture = $pictures[$figure['id']] ?? null;
            $y = 160;
            if ($spread) {
                self::image($slide,$picture,$x,160,470,306);
                $x += 494;
                $y = 205;
            } elseif ($picture) {
                self::image($slide,$picture,$x+14,$y,$width-40,175);
            }
            if (!$spread && $pictures) $y += 190;
            $shape = $slide->createRichTextShape()->setOffsetX($x)->setOffsetY($y)->setWidth($spread ? 350 : $width-12)
                ->setHeight($spread ? 205 : min(118,470-$y))->setName($figure['id']);
            $shape->setInsetTop(11)->setInsetLeft(13)->setInsetRight(13)->setInsetBottom(7);
            $shape->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF'.$palette['panel']));
            $shape->setAutoFit(\PhpOffice\PhpPresentation\Shape\RichText::AUTOFIT_NORMAL);
            $ink = new Color('FF'.$palette['ink']);
            $shape->createTextRun($figure['heading'])->getFont()->setName($palette['heading_font'] ?? 'Microsoft YaHei')->setSize(18)->setBold(true)->setColor($ink);
            if ($figure['text'] !== '') {
                $shape->createParagraph()->createTextRun($figure['text'])->getFont()->setName($palette['body_font'] ?? 'Microsoft YaHei')->setSize(13)->setColor($ink);
            }
        }
    }

    private static function blocks($slide, array $blocks, array $palette, bool $withImage, int $left, bool $centered = false): void
    {
        $areaWidth = $withImage ? 470 : 845;
        foreach ($blocks as $block) {
            $x = (int)round($left + $block['col']*$areaWidth/12);
            $y = (int)round(186 + $block['row']*280/6);
            $width = (int)round($block['w']*$areaWidth/12)-8;
            $height = (int)round($block['h']*280/6)-8;
            $shape = $slide->createRichTextShape()->setName($block['id'])->setOffsetX($x)->setOffsetY($y)->setWidth($width)->setHeight($height);
            $shape->setInsetLeft(10)->setInsetRight(10)->setInsetTop(7)->setInsetBottom(5);
            $shape->setAutoFit(\PhpOffice\PhpPresentation\Shape\RichText::AUTOFIT_NORMAL);
            $tone = $block['style'];
            if ($tone !== 'plain') {
                $fill = $tone === 'accent' ? $palette['ink'] : $palette['panel'];
                $shape->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF'.$fill));
            }
            $ink = new Color('FF'.($tone === 'accent' ? $palette['background'] : $palette['ink']));
            if ($centered) $shape->getActiveParagraph()->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
            $shape->createTextRun($block['heading'])->getFont()->setName($palette['heading_font'] ?? 'Microsoft YaHei')->setSize($withImage ? 14 : 18)->setBold(true)->setColor($ink);
            if ($block['text'] !== '') {
                $paragraph = $shape->createParagraph();
                if ($centered) $paragraph->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
                $paragraph->createTextRun($block['text'])->getFont()->setName($palette['body_font'] ?? 'Microsoft YaHei')->setSize($withImage ? 11 : 14)->setColor($ink);
            }
        }
    }

    private static function text($slide, string $text, int $x, int $y, int $width, int $height, int $size, string $ink, bool $bold = false, string $font = 'Microsoft YaHei', bool $centered = false): void
    {
        $shape = $slide->createRichTextShape()->setOffsetX($x)->setOffsetY($y)->setWidth($width)->setHeight($height);
        $shape->setInsetLeft(0)->setInsetRight(0)->setInsetTop(0)->setInsetBottom(0);
        $shape->setAutoFit(\PhpOffice\PhpPresentation\Shape\RichText::AUTOFIT_NORMAL);
        if ($centered) $shape->getActiveParagraph()->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER);
        $shape->createTextRun($text)->getFont()->setName($font)->setSize($size)->setColor(new Color('FF' . $ink))->setBold($bold);
    }

    private static function table($slide, array $rows, array $palette, int $width, int $x = 60, int $y = 213, int $height = 235): void
    {
        $columns = count($rows[0]);
        $table = $slide->createTableShape($columns)->setOffsetX($x)->setOffsetY($y)->setWidth($width)->setHeight($height);
        foreach ($rows as $index => $values) {
            $row = $table->createRow()->setHeight(min(43,intdiv($height,count($rows))));
            foreach ($values as $column => $value) {
                $cellWidth = intdiv(($column+1)*$width,$columns) - intdiv($column*$width,$columns);
                $cell = $row->nextCell()->setWidth($cellWidth);
                if ($index === 0) $cell->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF' . $palette['panel']));
                $cell->createTextRun($value)->getFont()->setName($palette['body_font'] ?? 'Microsoft YaHei')->setSize(14)->setColor(new Color('FF' . $palette['ink']))->setBold($index === 0);
            }
        }
    }

    private static function chart($slide, array $data, array $groups, array $palette, int $width, string $type, string $unit, int $x = 70, int $y = 198, int $height = 272): void
    {
        $shape = $slide->createChartShape()->setOffsetX($x)->setOffsetY($y)->setWidth($width)->setHeight($height);
        $shape->getLegend()->setVisible(count($groups) > 0);
        $shape->setIncludeSpreadsheet(true);
        $colors = [$palette['accent'], $palette['secondary'] ?? $palette['ink'], $palette['muted'] ?? $palette['panel']];
        $labels = array_column($data,'label');
        $plot = $type === 'line' ? new Line() : new Bar();
        if ($unit !== '') $shape->getPlotArea()->getAxisY()->setTitle($unit);
        foreach ($groups ?: [['name'=>' ', 'values'=>array_column($data,'value')]] as $index => $group) {
            $series = new Series($group['name'],array_combine($labels,$group['values']));
            $series->setShowValue(true);
            $fill = (new Fill())->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF'.$colors[$index]));
            $series->setFill($fill);
            if ($type === 'line') $series->setOutline((new Outline())->setFill($fill)->setWidth(2));
            $plot->addSeries($series);
        }
        $shape->getPlotArea()->setType($plot);
    }

    public static function store(int $tenant, int $user, int $id, array $slides, string $theme, ?string $cover = null, ?array $customPalette = null): array
    {
        $workspace = sys_get_temp_dir() . '/aigc-ppt-' . bin2hex(random_bytes(16));
        if (!mkdir($workspace, 0700)) throw new RuntimeException('无法创建导出文件');
        $temp = $workspace . '/presentation.pptx';
        $images = [];
        try {
            foreach ($slides as $index=>$slide) {
                if (!empty($slide['asset'])) $images[$index]['hero'] = PptCover::temporary($slide['asset'],$tenant);
                foreach ($slide['figures'] ?? [] as $figure) {
                    if (!empty($figure['asset'])) $images[$index]['figures'][$figure['id']] = PptCover::temporary($figure['asset'],$tenant);
                }
            }
            self::write($slides, $theme, $temp, $cover, $customPalette, $images);
            $config = StorageConfigService::getEffectiveConfig($tenant);
            $driver = new Driver($config);
            $file = bin2hex(random_bytes(16)) . '.pptx';
            $driver->setUploadFileByReal($temp, $file);
            $size = filesize($temp);
            $dir = "uploads/aigc_ppt/$tenant/$user/$id";
            if (!$driver->upload($dir)) throw new RuntimeException('PPTX 保存失败');
            return [
                'uri' => $dir . '/' . $file,
                'storage_scope' => $config['scope'] ?? 'tenant',
                'storage_engine' => $config['default'] ?? 'local',
                'storage_domain' => StorageConfigService::getStorageDomain($config),
                'file_size' => $size,
            ];
        } finally {
            array_walk_recursive($images, static function ($image) {
                if ($image && is_file($image)) unlink($image);
            });
            if (is_file($temp)) unlink($temp);
            rmdir($workspace);
        }
    }

    public static function url(array $file, int $tenant): string
    {
        if (empty($file['uri'])) return '';
        return FileService::getFileUrlByStorage($file['uri'], $file['storage_scope'], $file['storage_engine'], $file['storage_domain'], $tenant);
    }
}
