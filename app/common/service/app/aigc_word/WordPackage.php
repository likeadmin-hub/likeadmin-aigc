<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_word;

use DOMDocument;
use DOMXPath;
use InvalidArgumentException;
use ZipArchive;

/** Fill labelled positions without rebuilding the package or flattening paragraph formatting. */
final class WordPackage
{
    private const W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    private const MARKER = '/\{\{([\p{L}\p{N}_-]{1,32})\}\}/u';
    public const MAX_BYTES = 4194304;

    private static function document(string $xml): DOMDocument
    {
        $doc = new DOMDocument();
        if (stripos($xml, '<!DOCTYPE') !== false || !$doc->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING) || $doc->doctype) {
            throw new InvalidArgumentException('DOCX 中的 XML 无效');
        }
        $doc->encoding = 'UTF-8';
        return $doc;
    }

    /** Only standard Word parts and embedded raster artwork are accepted for tenant distribution. */
    public static function inspect(string $path): array
    {
        $zip = new ZipArchive();
        if (filesize($path) > self::MAX_BYTES || $zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new InvalidArgumentException('请选择 4 MB 以内的 DOCX 文件');
        }
        try {
            $bytes = 0;
            $fields = [];
            if ($zip->numFiles > 400 || $zip->locateName('word/document.xml') === false || $zip->locateName('_rels/.rels') === false) {
                throw new InvalidArgumentException('DOCX 结构不受支持');
            }
            $seen = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $stat = $zip->statIndex($i);
                $name = $stat['name'];
                $bytes += $stat['size'];
                if ($bytes > 24 * 1024 * 1024 || isset($seen[$name]) || str_contains($name,'..') || str_contains($name,'\\')) {
                    throw new InvalidArgumentException('DOCX 结构或大小不受支持');
                }
                $seen[$name] = true;
                if (str_ends_with($name,'/')) continue;
                if (!preg_match('~^(?:\[Content_Types\]\.xml|_rels/\.rels|customXml/(?:item(?:Props)?\d+\.xml|_rels/item\d+\.xml\.rels)|docProps/(?:app|core|custom)\.xml|docProps/thumbnail\.(?:jpeg|png)|word/(?:document|header\d+|footer\d+|styles(?:WithEffects)?|settings|numbering|fontTable|webSettings|endnotes|footnotes|theme/theme\d+)\.xml|word/_rels/(?:document|header\d+|footer\d+)\.xml\.rels|word/media/[\w.-]+\.(?:png|jpe?g|gif))$~iD',$name)) {
                    throw new InvalidArgumentException('模板仅支持普通 DOCX 正文、页眉页脚、表格和内嵌图片');
                }
                if (!preg_match('/\.(?:xml|rels)$/iD',$name)) continue;
                $xml = $zip->getFromIndex($i);
                if (!is_string($xml)) throw new InvalidArgumentException('无法读取 DOCX 部件');
                $doc = self::document($xml);
                if ($name==='[Content_Types].xml' && !str_contains($xml,'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml')) {
                    throw new InvalidArgumentException('请选择普通 DOCX 文档');
                }
                $x = new DOMXPath($doc);
                $x->registerNamespace('w',self::W);
                if ($x->query('//*[local-name()="Relationship" and (@TargetMode="External" or contains(@Target,":"))] | //w:object | //w:altChunk')->length) {
                    throw new InvalidArgumentException('请移除外部链接、动态域和嵌入对象后上传');
                }
                // Word commonly uses PAGE/NUMPAGES in headers and footers.
                foreach ($x->query('//w:fldSimple/@w:instr | //w:instrText') as $fieldCode) {
                    if (!preg_match('/^\s*(?:PAGE|NUMPAGES)(?:\s+\\\\\*\s+(?:MERGEFORMAT|ARABIC|ROMAN))?\s*$/iD',$fieldCode->nodeValue)) {
                        throw new InvalidArgumentException('模板动态域仅支持页码与总页数');
                    }
                }
                if ($name==='word/document.xml') {
                    foreach ($x->query('//w:body//w:p') as $p) {
                        $text = self::paragraphText($x,$p);
                        preg_match_all(self::MARKER,$text,$matches);
                        foreach ($matches[1] as $field) $fields[$field] = true;
                    }
                }
            }
            if (!isset($seen['[Content_Types].xml']) || !$fields || count($fields)>40) {
                throw new InvalidArgumentException('请在 Word 正文或表格中设置 1 至 40 个 {{字段名}}');
            }
            return array_map('strval',array_keys($fields));
        } finally {
            $zip->close();
        }
    }

    private static function paragraphText(DOMXPath $x,\DOMNode $p): string
    {
        $text = '';
        foreach ($x->query('.//w:t | .//w:br',$p) as $node) $text .= $node->localName==='br' ? "\n" : $node->textContent;
        return $text;
    }

    public static function fill(string $path, array $values): array
    {
        $zip = new ZipArchive();
        if ($zip->open($path)!==true) throw new InvalidArgumentException('无法打开模板');
        try {
            $doc = self::document($zip->getFromName('word/document.xml'));
            $x = new DOMXPath($doc);
            $x->registerNamespace('w',self::W);
            foreach ($x->query('//w:body//w:p') as $p) {
                $text = self::paragraphText($x,$p);
                if (!preg_match_all(self::MARKER,$text,$matches,PREG_OFFSET_CAPTURE)) continue;
                $nodes = iterator_to_array($x->query('.//w:t | .//w:br',$p));
                // Reverse byte offsets remain valid when Word splits a marker into several runs.
                foreach (array_reverse(array_keys($matches[0])) as $i) {
                    [$marker,$start] = $matches[0][$i];
                    $end = $start + strlen($marker);
                    $offset = 0;
                    foreach ($nodes as $node) {
                        $old = $node->localName==='br' ? "\n" : $node->textContent;
                        $next = $offset + strlen($old);
                        if ($offset<$end && $next>$start) {
                            $prefix = substr($old,0,max(0,$start-$offset));
                            $value = $offset<=$start ? ($values[$matches[1][$i][0]] ?? '') : '';
                            $suffix = substr($old,max(0,$end-$offset));
                            $node->textContent = $prefix.$value.$suffix;
                            $node->setAttributeNS('http://www.w3.org/XML/1998/namespace','xml:space','preserve');
                        }
                        $offset = $next;
                    }
                }
            }
            foreach (iterator_to_array($x->query('//w:body//w:t')) as $node) {
                $lines = preg_split('/\R/u',$node->textContent);
                if (count($lines)<2) continue;
                $node->textContent = array_shift($lines);
                $next = $node->nextSibling;
                foreach ($lines as $line) {
                    $node->parentNode->insertBefore($doc->createElementNS(self::W,'w:br'),$next);
                    $part = $node->cloneNode(false);
                    $part->textContent = $line;
                    $node->parentNode->insertBefore($part,$next);
                }
            }
            $blocks = [];
            foreach ($x->query('//w:body/*') as $node) {
                if ($node->localName==='tbl') {
                    $rows = [];
                    foreach ($x->query('./w:tr',$node) as $row) {
                        $cells = [];
                        foreach ($x->query('./w:tc',$row) as $cell) $cells[] = self::paragraphText($x,$cell);
                        $rows[] = $cells;
                    }
                    $blocks[] = ['role'=>'table','rows'=>$rows];
                } elseif ($node->localName==='p') {
                    $blocks[] = ['role'=>$x->query('./w:pPr/w:jc[@w:val="right"]',$node)->length ? 'signature' : 'body','text'=>self::paragraphText($x,$node)];
                }
            }
            if (!$zip->addFromString('word/document.xml',$doc->saveXML())) throw new \RuntimeException('模板写入失败');
        } finally {
            if (!$zip->close()) throw new \RuntimeException('模板保存失败');
        }
        return ['genre'=>'general','markup'=>false,'blocks'=>$blocks];
    }
}
