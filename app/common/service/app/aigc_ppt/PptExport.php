<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use app\common\service\FileService;
use app\common\service\storage\{Driver, StorageConfigService};
use PhpOffice\PhpPresentation\{DocumentLayout, IOFactory, PhpPresentation};
use PhpOffice\PhpPresentation\Shape\Chart\Series;
use PhpOffice\PhpPresentation\Shape\Chart\Type\Bar;
use PhpOffice\PhpPresentation\Slide\Background\Color as SlideBackground;
use PhpOffice\PhpPresentation\Style\{Color, Fill};
use RuntimeException;

final class PptExport
{
    public static function write(array $slides, string $theme, string $path, ?string $cover = null, ?array $customPalette = null): void
    {
        $palette = $customPalette ?? PptDeck::theme($theme);
        $deck = new PhpPresentation();
        $deck->getLayout()->setDocumentLayout(DocumentLayout::LAYOUT_SCREEN_16X9);
        foreach ($slides as $index => $page) {
            $slide = $index === 0 ? $deck->getActiveSlide() : $deck->createSlide();
            $slide->setBackground((new SlideBackground())->setColor(new Color('FF' . $palette['background'])));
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
            $width = $isCover && $index === 0 && $cover ? 495 : 820;
            $headingX = (int)round(($page['heading_x'] ?? 6) * 9.6);
            $headingY = (int)round(($page['heading_y'] ?? ($isCover ? 25 : 6.5)) * 5.4);
            $width = min($width, 950-$headingX);
            self::text($slide, $page['title'], $headingX, $headingY, $width, $isCover ? 150 : 105, ($page['font_size'] ?? $size), $palette['ink'], true);
            if ($page['subtitle'] !== '') self::text($slide, $page['subtitle'], $headingX, $headingY+($isCover ? 150 : 102), $width, 68, 17, $palette['accent']);
            if ($isCover && $index === 0 && $cover) $slide->createDrawingShape()->setPath($cover)->setWidth(350)->setOffsetX(555)->setOffsetY(82);
            if ($page['layout'] === 'table') {
                self::table($slide, $page['rows'], $palette);
            } elseif ($page['layout'] === 'chart') {
                self::chart($slide, $page['chart'], $palette);
            } elseif (!$isCover) {
                $columns = $page['layout'] === 'compare' ? 2 : 1;
                foreach ($page['points'] as $i => $point) {
                    $x = 60 + ($i % $columns) * 425;
                    $y = 218 + intdiv($i, $columns) * ($columns === 1 ? 61 : 103);
                    $prefix = $page['layout'] === 'timeline' ? str_pad((string)($i + 1), 2, '0', STR_PAD_LEFT) . '   ' : '•   ';
                    self::text($slide, $prefix . $point, $x, $y, $columns === 1 ? 820 : 395, $columns === 1 ? 59 : 100, $columns === 1 ? 19 : 17, $palette['ink']);
                }
            }
        }
        IOFactory::createWriter($deck, 'PowerPoint2007')->save($path);
        if (!is_file($path) || filesize($path) === 0) throw new RuntimeException('PPTX 导出失败');
    }

    private static function text($slide, string $text, int $x, int $y, int $width, int $height, int $size, string $ink, bool $bold = false): void
    {
        $shape = $slide->createRichTextShape()->setOffsetX($x)->setOffsetY($y)->setWidth($width)->setHeight($height);
        $shape->setInsetLeft(0)->setInsetRight(0)->setInsetTop(0)->setInsetBottom(0);
        $shape->setAutoFit(\PhpOffice\PhpPresentation\Shape\RichText::AUTOFIT_NORMAL);
        $shape->createTextRun($text)->getFont()->setName('Microsoft YaHei')->setSize($size)->setColor(new Color('FF' . $ink))->setBold($bold);
    }

    private static function table($slide, array $rows, array $palette): void
    {
        $columns = count($rows[0]);
        $table = $slide->createTableShape($columns)->setOffsetX(60)->setOffsetY(213)->setWidth(840)->setHeight(235);
        foreach ($rows as $index => $values) {
            $row = $table->createRow()->setHeight(43);
            foreach ($values as $value) {
                $cell = $row->nextCell()->setWidth(840 / $columns);
                if ($index === 0) $cell->getFill()->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF' . $palette['panel']));
                $cell->createTextRun($value)->getFont()->setName('Microsoft YaHei')->setSize(14)->setColor(new Color('FF' . $palette['ink']))->setBold($index === 0);
            }
        }
    }

    private static function chart($slide, array $data, array $palette): void
    {
        $shape = $slide->createChartShape()->setOffsetX(70)->setOffsetY(198)->setWidth(815)->setHeight(272);
        $shape->getLegend()->setVisible(false);
        $shape->setIncludeSpreadsheet(true);
        $series = new Series(' ', array_column($data, 'value', 'label'));
        $series->setShowValue(true);
        $series->setFill((new Fill())->setFillType(Fill::FILL_SOLID)->setStartColor(new Color('FF' . $palette['accent'])));
        $bars = new Bar();
        $bars->addSeries($series);
        $shape->getPlotArea()->setType($bars);
    }

    public static function store(int $tenant, int $user, int $id, array $slides, string $theme, ?string $cover = null, ?array $customPalette = null): array
    {
        $workspace = sys_get_temp_dir() . '/aigc-ppt-' . bin2hex(random_bytes(16));
        if (!mkdir($workspace, 0700)) throw new RuntimeException('无法创建导出文件');
        $temp = $workspace . '/presentation.pptx';
        try {
            self::write($slides, $theme, $temp, $cover, $customPalette);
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
