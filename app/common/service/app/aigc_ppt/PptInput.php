<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use app\common\service\app\aigc_llm\agent\AgentDocumentReader;
use app\common\service\open_platform\{OpenAssets, OpenStore};
use InvalidArgumentException;
use ZipArchive;

final class PptInput
{
    public static function upload(int $tenant, int $user, $file): array
    {
        if (!$file || (int)$file->getSize() < 1 || (int)$file->getSize() > AgentDocumentReader::MAX_BYTES) {
            throw new InvalidArgumentException('请选择非空且 10 MB 以内的文件');
        }
        $name = PptDeck::text($file->getOriginalName(), 180, true);
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        if ($ext === 'pdf') {
            $path = $file->getPathname();
            if (file_get_contents($path, false, null, 0, 5) !== '%PDF-') throw new InvalidArgumentException('文件不是有效的 PDF');
            $asset = OpenAssets::upload($tenant, $user, 'file');
            return ['name' => $name, 'text' => '', 'file_id' => $asset['file_id']];
        }
        $path = $file->getPathname();
        $text = match ($ext) {
            'txt','docx' => AgentDocumentReader::extract($path, $name),
            'docm' => AgentDocumentReader::extract($path, 'source.docx'),
            'pptx','pptm' => self::readPowerPoint($path),
            'csv','tsv' => self::delimited($path, $ext),
            'odt','odp' => self::openDocument($path),
            default => throw new InvalidArgumentException('不支持此参考文档格式'),
        };
        return ['name' => $name, 'text' => PptDeck::text($text, PptDeck::MAX_SOURCE, true), 'file_id' => ''];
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

    private static function openDocument(string $path): string
    {
        $archive = new ZipArchive();
        if ($archive->open($path, ZipArchive::RDONLY) !== true) throw new InvalidArgumentException('文档格式无效');
        try {
            $xml = self::xmlPart($archive, 'content.xml');
            $xml->registerNamespace('text', 'urn:oasis:names:tc:opendocument:xmlns:text:1.0');
            $lines = [];
            foreach ($xml->query('//text:h|//text:p') as $paragraph) $lines[] = $paragraph->textContent;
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

    public static function template($file): array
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
            $layouts = []; $headings = [];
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
            }
            return PptWorkflow::template(['name' => pathinfo($file->getOriginalName(),PATHINFO_FILENAME),'theme'=>'business','frame'=>'classic','palette'=>$palette,'layouts'=>array_values(array_unique([...$layouts,'list'])),'sequence'=>$layouts,'headings'=>$headings]);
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

    private static function xmlPart(ZipArchive $archive, string $name): \DOMXPath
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
