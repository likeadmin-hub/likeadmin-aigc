<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use app\common\service\app\aigc_llm\agent\{AgentDocumentReader, AgentMediaReader};
use app\common\service\open_platform\{OpenAssets, OpenStore};
use InvalidArgumentException;
use PhpOffice\PhpSpreadsheet\Shared\Date;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use ZipArchive;

final class PptInput
{
    private const IMAGE_EXTENSIONS = ['jpg','jpeg','png','gif','bmp','tiff','webp'];

    public static function referenceExtensions(): array
    {
        $documents = ['txt','pdf','docx','docm','odt','pptx','pptm','odp','xlsx','xlsm','ods','csv','tsv'];
        return AgentMediaReader::canReadImageText() ? [...$documents, ...self::IMAGE_EXTENSIONS] : $documents;
    }

    public static function upload(int $tenant, int $user, $file, string $language = '', bool $assistant = false): array
    {
        if (!$file || (int)$file->getSize() < 1 || (int)$file->getSize() > AgentDocumentReader::MAX_BYTES) {
            throw new InvalidArgumentException('请选择非空且 10 MB 以内的文件');
        }
        $name = PptDeck::text($file->getOriginalName(), 180, true);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === 'pdf') {
            $path = $file->getPathname();
            if (file_get_contents($path, false, null, 0, 5) !== '%PDF-') throw new InvalidArgumentException('文件不是有效的 PDF');
            if ($assistant) return ['name'=>$name,'text'=>self::assistantPdf($path,$language),'file_id'=>''];
            $asset = OpenAssets::upload($tenant, $user, 'file');
            return ['name' => $name, 'text' => '', 'file_id' => $asset['file_id']];
        }
        $path = $file->getPathname();
        $text = match ($ext) {
            'txt','docx' => AgentDocumentReader::extract($path, $name),
            'docm' => AgentDocumentReader::extract($path, 'source.docx'),
            'pptx','pptm' => self::readPowerPoint($path),
            'csv','tsv' => self::delimited($path, $ext),
            'odt','odp','ods' => self::openDocument($path),
            'xlsx','xlsm' => self::spreadsheet($path),
            'jpg','jpeg','png','gif','bmp','tiff','webp' => AgentMediaReader::imageText($path, $language),
            'doc','ppt','xls','rtf' => throw new InvalidArgumentException('请先另存为新版 Office 或 OpenDocument 格式'),
            default => throw new InvalidArgumentException('不支持此参考文档格式'),
        };
        if (mb_strlen($text) > PptDeck::MAX_SOURCE) throw new InvalidArgumentException('材料总字数超过上限');
        return ['name' => $name, 'text' => PptDeck::text($text, PptDeck::MAX_SOURCE, true), 'file_id' => ''];
    }

    /** Parse the local upload before a chat turn. No stored asset or paid parse on attachment selection. */
    private static function assistantPdf(string $path, string $language): string
    {
        $info=AgentMediaReader::command(['/usr/bin/pdfinfo',$path],5,65536);
        if (!preg_match('/^Pages:\s+(\d+)/m',$info,$m) || (int)$m[1]<1 || (int)$m[1]>100)
            throw new InvalidArgumentException('PDF 最多 100 页，请拆分后上传');
        if (preg_match('/^Encrypted:\s+yes/m',$info)) throw new InvalidArgumentException('请先解除 PDF 加密');
        $raw=AgentMediaReader::command(['/usr/bin/pdftotext','-layout','-enc','UTF-8',$path,'-'],12,512000);
        $pages=explode("\f",$raw);
        if (end($pages)==='') array_pop($pages);
        $result=[];
        $scans=0;
        $directory=null;
        try {
            for ($i=0;$i<(int)$m[1];++$i) {
                $page=trim($pages[$i] ?? '');
                if ($page==='' && AgentMediaReader::canReadImageText()) {
                    if (++$scans>5) throw new InvalidArgumentException('扫描页较多，请将扫描件拆分后添加');
                    if ($directory===null) {
                        $directory=sys_get_temp_dir().'/ppt-read-'.bin2hex(random_bytes(12));
                        if (!mkdir($directory,0700)) throw new InvalidArgumentException('无法读取文档');
                    }
                    $number=(string)($i+1);
                    AgentMediaReader::command(['/usr/bin/pdftoppm','-f',$number,'-l',$number,'-singlefile',
                        '-scale-to','1600','-png',$path,$directory.'/scan'],6);
                    $page=trim(AgentMediaReader::imageText($directory.'/scan.png',$language));
                    @unlink($directory.'/scan.png');
                }
                if ($page!=='') $result[]=$page;
                if (mb_strlen(implode("\n\n",$result))>PptDeck::MAX_SOURCE) throw new InvalidArgumentException('材料总字数超过上限');
            }
        } finally {
            if ($directory!==null) {
                @unlink($directory.'/scan.png');
                @rmdir($directory);
            }
        }
        if (!$result) throw new InvalidArgumentException('未读取到文档内容');
        return PptDeck::text(implode("\n\n",$result),PptDeck::MAX_SOURCE,true);
    }

    private static function delimited(string $path, string $extension): string
    {
        $text = AgentDocumentReader::extract($path, 'source.csv');
        $stream = fopen('php://temp', 'w+b');
        try {
            fwrite($stream, $text);
            rewind($stream);
            $rows = [];
            while (($row = fgetcsv($stream, 0, $extension === 'tsv' ? "\t" : ',', '"', '')) !== false) {
                $cells = array_map(static fn($value): string => preg_replace('/[\r\n\t]+/u', ' ', (string)$value), $row);
                $rows[] = implode("\t", $cells);
            }
            return implode("\n", $rows);
        } finally {
            fclose($stream);
        }
    }

    private static function spreadsheet(string $path): string
    {
        $archive = new ZipArchive();
        if ($archive->open($path, ZipArchive::RDONLY) !== true) throw new InvalidArgumentException('文档格式无效');
        $calendar = Date::getExcelCalendar();
        try {
            $formats = [];
            if ($archive->locateName('xl/workbook.xml') !== false) {
                $workbook = self::xmlPart($archive, 'xl/workbook.xml');
                $mac = in_array($workbook->evaluate('string(//*[local-name()="workbookPr"]/@date1904)'), ['1','true'], true);
                Date::setExcelCalendar($mac ? Date::CALENDAR_MAC_1904 : Date::CALENDAR_WINDOWS_1900);
            }
            if ($archive->locateName('xl/styles.xml') !== false) {
                $styles = self::xmlPart($archive, 'xl/styles.xml');
                $custom = [];
                foreach ($styles->query('//*[local-name()="numFmts"]/*[local-name()="numFmt"]') as $format) {
                    $custom[(int)$format->getAttribute('numFmtId')] = $format->getAttribute('formatCode');
                }
                foreach ($styles->query('//*[local-name()="cellXfs"]/*[local-name()="xf"]') as $style) {
                    $id = (int)$style->getAttribute('numFmtId');
                    $formats[] = $custom[$id] ?? NumberFormat::builtInFormatCode($id);
                }
            }
            if ($archive->numFiles > 4096) throw new InvalidArgumentException('模板部件过多');
            $strings = [];
            if ($archive->locateName('xl/sharedStrings.xml') !== false) {
                $xml = self::xmlPart($archive, 'xl/sharedStrings.xml');
                foreach ($xml->query('//*[local-name()="si"]') as $item) $strings[] = $item->textContent;
            }
            $sheets = [];
            for ($i=0; $i<$archive->numFiles; ++$i) {
                $name = $archive->getNameIndex($i);
                if (preg_match('~^xl/worksheets/sheet[0-9]+\.xml$~D', $name)) $sheets[] = $name;
            }
            natsort($sheets);
            $output = [];
            $characters = 0;
            foreach ($sheets as $name) {
                $xml = self::xmlPart($archive, $name);
                $rows = [];
                $width = 0;
                foreach ($xml->query('//*[local-name()="sheetData"]/*[local-name()="row"]') as $row) {
                    $cells = [];
                    foreach ($xml->query('./*[local-name()="c"]', $row) as $cell) {
                        $address = $cell->getAttribute('r');
                        $index = count($cells);
                        if (preg_match('/^([A-Z]+)[0-9]+$/D', $address, $match)) {
                            $index = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($match[1]) - 1;
                        }
                        if ($index > 255) throw new InvalidArgumentException('材料总字数超过上限');
                        $value = $xml->evaluate('string(./*[local-name()="v"])', $cell);
                        if ($cell->getAttribute('t') === 's') $value = $strings[(int)$value] ?? '';
                        if ($cell->getAttribute('t') === 'inlineStr') $value = $xml->evaluate('string(./*[local-name()="is"])', $cell);
                        $format = $formats[(int)$cell->getAttribute('s')] ?? '';
                        if (in_array($cell->getAttribute('t'), ['', 'n'], true) && is_numeric($value) && $format && $format !== 'General') {
                            $value = (string)NumberFormat::toFormattedString((float)$value, $format);
                        }
                        $cells[$index] = preg_replace('/[\t\r\n]+/u', ' ', $value);
                        $width = max($width, $index + 1);
                    }
                    if ($cells) $rows[] = $cells;
                }
                if (count($rows)*$width > PptDeck::MAX_SOURCE) throw new InvalidArgumentException('材料总字数超过上限');
                foreach ($rows as $cells) {
                    $line = implode("\t", array_replace(array_fill(0, $width, ''), $cells));
                    $characters += mb_strlen($line) + 1;
                    if ($characters > PptDeck::MAX_SOURCE) throw new InvalidArgumentException('材料总字数超过上限');
                    $output[] = $line;
                }
                $output[] = '';
            }
            return implode("\n", $output);
        } finally {
            Date::setExcelCalendar($calendar);
            $archive->close();
        }
    }

    private static function openDocument(string $path): string
    {
        $archive = new ZipArchive();
        if ($archive->open($path, ZipArchive::RDONLY) !== true) throw new InvalidArgumentException('文档格式无效');
        try {
            $xml = self::xmlPart($archive, 'content.xml');
            $xml->registerNamespace('text', 'urn:oasis:names:tc:opendocument:xmlns:text:1.0');
            $tableNs = 'urn:oasis:names:tc:opendocument:xmlns:table:1.0';
            $xml->registerNamespace('table', $tableNs);
            $lines = [];
            $length = 0;
            foreach ($xml->query('//table:table-row|//text:h[not(ancestor::table:table-row)]|//text:p[not(ancestor::table:table-row)]') as $part) {
                if ($part->localName !== 'table-row') {
                    $lines[] = $part->textContent;
                    continue;
                }
                $cells = [];
                $position = 0;
                foreach ($xml->query('./table:table-cell|./table:covered-table-cell', $part) as $cell) {
                    $repeat = min(257, max(1, (int)$cell->getAttributeNS($tableNs, 'number-columns-repeated')));
                    $value = trim(preg_replace('/[\r\n\t]+/u', ' ', $cell->textContent));
                    if ($value !== '') {
                        if ($position + $repeat > 256) throw new InvalidArgumentException('材料总字数超过上限');
                        $cells = array_pad($cells, $position, '');
                        array_push($cells, ...array_fill(0, $repeat, $value));
                    }
                    $position += $repeat;
                }
                if (!$cells) continue;
                $line = implode("\t", $cells);
                $repeat = max(1, (int)$part->getAttributeNS($tableNs, 'number-rows-repeated'));
                $length += $repeat * (mb_strlen($line) + 1);
                if ($length > PptDeck::MAX_SOURCE) throw new InvalidArgumentException('材料总字数超过上限');
                array_push($lines, ...array_fill(0, $repeat, $line));
            }
            return implode("\n", $lines);
        } finally {
            $archive->close();
        }
    }

    public static function uploadImage(int $tenant, int $user, $file): array
    {
        if (!$file || $file->getSize() > AgentDocumentReader::MAX_BYTES) throw new InvalidArgumentException('请选择 10 MB 以内的图片');
        $size = @getimagesize($file->getPathname());
        if (!$size || !in_array($size[2],[IMAGETYPE_JPEG,IMAGETYPE_PNG,IMAGETYPE_WEBP],true) || $size[0]*$size[1] > 20000000) throw new InvalidArgumentException('请选择有效的 JPG、PNG 或 WebP 图片');
        return OpenAssets::upload($tenant,$user,'image');
    }

    public static function imageReceipt(int $tenant, int $user, string $id): array
    {
        $asset = OpenAssets::detail($tenant,$user,$id);
        if (!in_array($asset['mime'],['image/jpeg','image/png','image/webp'],true)) throw new InvalidArgumentException('图片素材无效');
        $row = OpenStore::owner('file',$tenant,$user)->where('file_id',$id)->find();
        return array_intersect_key($row,array_flip(['uri','storage_scope','storage_engine','storage_domain']));
    }

    public static function template($file, ?callable $storeImage = null): array
    {
        if (!$file || strtolower(pathinfo($file->getOriginalName(),PATHINFO_EXTENSION)) !== 'pptx' || $file->getSize() > AgentDocumentReader::MAX_BYTES) throw new InvalidArgumentException('请选择 10 MB 以内的 PPTX 模板');
        $archive = new ZipArchive();
        if ($archive->open($file->getPathname(),ZipArchive::RDONLY) !== true) throw new InvalidArgumentException('模板无法读取');
        try {
            if ($archive->numFiles > 4096) throw new InvalidArgumentException('模板部件过多');
            $slides = array_slice(self::orderedSlides($archive),0,PptDeck::MAX_PAGES);
            if (!$slides) throw new InvalidArgumentException('模板中没有幻灯片');
            $palette = PptDeck::THEMES['business'];
            if ($archive->locateName('ppt/theme/theme1.xml') !== false) {
                $theme = self::xmlPart($archive,'ppt/theme/theme1.xml');
                foreach (['background'=>'lt1','ink'=>'dk1','accent'=>'accent1','panel'=>'lt2'] as $key=>$tag) {
                    $node = $theme->query('//*[local-name()="clrScheme"]/*[local-name()="'.$tag.'"]/*')->item(0);
                    if ($node) $palette[$key] = $node->getAttribute('lastClr') ?: $node->getAttribute('val');
                }
            }
            $canvas = self::xmlPart($archive,'ppt/presentation.xml')->query('//*[local-name()="sldSz"]')->item(0);
            $width = $canvas ? max(1,(int)$canvas->getAttribute('cx')) : 9144000;
            $height = $canvas ? max(1,(int)$canvas->getAttribute('cy')) : 5143500;
            $colors = [];
            if (isset($theme)) foreach ($theme->query('//*[local-name()="clrScheme"]/*') as $entry) {
                $value = $entry->firstElementChild;
                if ($value) $colors[$entry->localName] = $value->getAttribute('lastClr') ?: $value->getAttribute('val');
            }
            $colors += ['tx1'=>$colors['dk1'] ?? '111827','bg1'=>$colors['lt1'] ?? 'FFFFFF'];
            $drawing = new PptDrawingImport($archive,$width,$height,$colors,$storeImage);
            $layouts = []; $headings = []; $pages = [];
            foreach ($slides as $i=>$name) {
                $slide = self::xmlPart($archive,$name);
                $heading = [];
                foreach ($slide->query('//*[local-name()="sp"][*[local-name()="txBody"]]') as $shape) {
                    $title = trim((string)$slide->evaluate('string(.//*[local-name()="t"])',$shape));
                    if ($title === '' || is_numeric($title)) continue;
                    $offset = $slide->query('./*[local-name()="spPr"]/*[local-name()="xfrm"]/*[local-name()="off"]',$shape)->item(0);
                    if ($offset) {
                        $heading['heading_x'] = round((int)$offset->getAttribute('x')*100/$width,1);
                        $heading['heading_y'] = round((int)$offset->getAttribute('y')*100/$height,1);
                    }
                    $size = (int)$slide->evaluate('string(.//*[local-name()="rPr"]/@sz)',$shape);
                    if ($size) $heading['font_size'] = round($size/100);
                    break;
                }
                $headings[] = $heading;
                if ($slide->evaluate('count(//*[local-name()="tbl"])')) $layouts[] = 'table';
                elseif ($slide->evaluate('count(//*[local-name()="chart"])')) $layouts[] = 'chart';
                elseif ($i === 0) $layouts[] = 'cover';
                else $layouts[] = $slide->evaluate('count(//*[local-name()="sp"]/*[local-name()="txBody"])') > 2 ? 'compare' : 'list';
                if ($storeImage) $pages[] = $drawing->page($name,$i,$layouts[$i]);
            }
            $template = PptWorkflow::template(['name' => pathinfo($file->getOriginalName(),PATHINFO_FILENAME),'theme'=>'business','frame'=>'classic','palette'=>$palette,'layouts'=>array_values(array_unique([...$layouts,'list'])),'sequence'=>$layouts,'headings'=>$headings]);
            return $storeImage ? $template + ['native_pages'=>$pages,'import_warnings'=>$drawing->warnings()] : $template;
        } finally { $archive->close(); }
    }

    public static function readPowerPoint(string $path): string
    {
        $archive = new ZipArchive();
        if ($archive->open($path, ZipArchive::RDONLY) !== true) throw new InvalidArgumentException('PPTX 无法打开，请检查文件');
        try {
            if ($archive->numFiles > 4096 || $archive->locateName('ppt/presentation.xml') === false) {
                throw new InvalidArgumentException('不是可读取的 PPTX 文件');
            }
            $pages = [];
            $total = 0;
            foreach (self::orderedSlides($archive) as $index => $name) {
                $size = (int)($archive->statName($name)['size'] ?? 0);
                if (($total += $size) > 4194304) throw new InvalidArgumentException('PPTX 页面过大，请拆分后上传');
                $xpath = self::xmlPart($archive, $name);
                $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
                $paragraphs = [];
                foreach ($xpath->query('//a:p') as $paragraph) {
                    $line = '';
                    foreach ($xpath->query('.//a:t', $paragraph) as $node) $line .= $node->textContent;
                    if (trim($line) !== '') $paragraphs[] = trim($line);
                }
                if ($paragraphs) $pages[] = '第 ' . ($index + 1) . " 页\n" . implode("\n", $paragraphs);
            }
            if (!$pages) throw new InvalidArgumentException('PPTX 没有可读取的文字，请上传含文本的原稿');
            return implode("\n\n", $pages);
        } finally {
            $archive->close();
        }
    }

    private static function orderedSlides(ZipArchive $archive): array
    {
        $relationships = self::xmlPart($archive, 'ppt/_rels/presentation.xml.rels');
        $relationships->registerNamespace('rel', 'http://schemas.openxmlformats.org/package/2006/relationships');
        $targets = [];
        foreach ($relationships->query('/rel:Relationships/rel:Relationship') as $relation) {
            $target = $relation->getAttribute('Target');
            if ($relation->getAttribute('TargetMode') !== 'External'
                && str_ends_with($relation->getAttribute('Type'), '/slide')
                && preg_match('~^(?:/ppt/)?(slides/[^/\\\\]+\.xml)$~D', $target, $match)) {
                $targets[$relation->getAttribute('Id')] = 'ppt/' . $match[1];
            }
        }
        $presentation = self::xmlPart($archive, 'ppt/presentation.xml');
        $presentation->registerNamespace('p', 'http://schemas.openxmlformats.org/presentationml/2006/main');
        $names = [];
        foreach ($presentation->query('/p:presentation/p:sldIdLst/p:sldId') as $slide) {
            $id = $slide->getAttributeNS('http://schemas.openxmlformats.org/officeDocument/2006/relationships', 'id');
            if (!isset($targets[$id])) throw new InvalidArgumentException('PPTX 页面引用无效');
            $names[] = $targets[$id];
        }
        return $names;
    }

    public static function xmlPart(ZipArchive $archive, string $name): \DOMXPath
    {
        $limit = 524288;
        $size = (int)($archive->statName($name)['size'] ?? 0);
        if ($size < 1 || $size > $limit) throw new InvalidArgumentException('PPTX 部件缺失或过大');
        $xml = $archive->getFromName($name, $limit + 1);
        if (!is_string($xml) || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) {
            throw new InvalidArgumentException('PPTX 页面格式有误');
        }
        $document = new \DOMDocument();
        if (!@$document->loadXML($xml, LIBXML_NONET) || $document->doctype) throw new InvalidArgumentException('PPTX 页面格式有误');
        return new \DOMXPath($document);
    }
}
