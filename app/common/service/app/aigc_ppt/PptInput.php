<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use app\common\service\app\aigc_llm\agent\AgentDocumentReader;
use app\common\service\open_platform\OpenAssets;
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
        if (!in_array($ext, ['txt', 'docx', 'pptx'], true)) {
            throw new InvalidArgumentException('请上传 TXT、DOCX、PDF 或 PPTX 文件');
        }
        $text = $ext === 'pptx' ? self::readPowerPoint($file->getPathname()) : AgentDocumentReader::extract($file->getPathname(), $name);
        return ['name' => $name, 'text' => PptDeck::text($text, PptDeck::MAX_SOURCE, true), 'file_id' => ''];
    }

    public static function readPowerPoint(string $path): string
    {
        $archive = new ZipArchive();
        if ($archive->open($path, ZipArchive::RDONLY) !== true) throw new InvalidArgumentException('PPTX 无法打开，请检查文件');
        try {
            if ($archive->numFiles > 4096 || $archive->locateName('ppt/presentation.xml') === false) {
                throw new InvalidArgumentException('不是可读取的 PPTX 文件');
            }
            $slideNames = [];
            for ($i = 0; $i < $archive->numFiles; $i++) {
                $name = $archive->getNameIndex($i);
                if (preg_match('~^ppt/slides/slide([1-9][0-9]*)\.xml$~D', (string)$name, $match)) $slideNames[(int)$match[1]] = $name;
            }
            ksort($slideNames, SORT_NUMERIC);
            $pages = [];
            $total = 0;
            foreach ($slideNames as $index => $name) {
                $max = 524288;
                $size = (int)($archive->statName($name)['size'] ?? 0);
                if ($size < 1 || $size > $max || ($total += $size) > 4194304) throw new InvalidArgumentException('PPTX 页面过大，请拆分后上传');
                $xml = $archive->getFromName($name, $max + 1);
                if (!is_string($xml) || stripos($xml, '<!DOCTYPE') !== false || stripos($xml, '<!ENTITY') !== false) throw new InvalidArgumentException('PPTX 页面格式有误');
                $document = new \DOMDocument();
                if (!@$document->loadXML($xml, LIBXML_NONET) || $document->doctype) throw new InvalidArgumentException('PPTX 页面格式有误');
                $xpath = new \DOMXPath($document);
                $xpath->registerNamespace('a', 'http://schemas.openxmlformats.org/drawingml/2006/main');
                $paragraphs = [];
                foreach ($xpath->query('//a:p') as $paragraph) {
                    $line = '';
                    foreach ($xpath->query('.//a:t', $paragraph) as $node) $line .= $node->textContent;
                    if (trim($line) !== '') $paragraphs[] = trim($line);
                }
                if ($paragraphs) $pages[] = '第 ' . $index . " 页\n" . implode("\n", $paragraphs);
            }
            if (!$pages) throw new InvalidArgumentException('PPTX 没有可读取的文字，请上传含文本的原稿');
            return implode("\n\n", $pages);
        } finally {
            $archive->close();
        }
    }
}
