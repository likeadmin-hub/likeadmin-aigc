<?php

declare(strict_types=1);

require dirname(__DIR__, 2).'/vendor/autoload.php';

use app\common\service\app\aigc_ppt\{PptCommunity, PptContents, PptInput, PptSmartHtml};
use think\file\UploadedFile;

function checkReference(bool $ok, string $message): void
{
    if (!$ok) throw new RuntimeException($message);
}

$raw = '<section class="grid bg-[#222222]" onclick="external()"><div style="color:#ffaabb; background:url(https://invalid.example/pixel)">Unrelated claim 99%</div><script>forbidden()</script><img src="https://invalid.example/pixel"></section>';
$reference = PptCommunity::snapshot(['id'=>31, 'title'=>'Collection 31', 'slides'=>array_fill(0, 8, $raw)]);
checkReference(count($reference['slides']) === 6, 'Reference limit');
$options = ['language'=>'English','include_title'=>false,'include_toc'=>false,'community_reference'=>$reference];
$prompt = PptSmartHtml::messages('Make a report', 4, $options, 'Original source', [])['content'];
checkReference(str_contains($prompt, 'bg-[#222222]') && str_contains($prompt, 'color:#ffaabb') && str_contains($prompt, 'Original source'), 'Lost reference styling or user source');
foreach (['Unrelated claim','99%','forbidden()', 'invalid.example', 'Collection 31', 'onclick='] as $removed) {
    checkReference(!str_contains($prompt, $removed), 'Public content or active markup used as evidence: '.$removed);
}
checkReference(!str_contains(PptSmartHtml::messages('Create', 1, array_diff_key($options, ['community_reference'=>true]), '', [])['content'], 'End design reference'), 'Unselected reference injected');

foreach ([false,true] as $cover) {
    foreach (range(3,50) as $total) {
        $reserved = PptContents::reserved($total, $cover);
        $items = array_map(static fn(int $i): array => ['title'=>'Reviewed item '.$i], range(1, $total - $reserved));
        $toc = PptContents::prepare($items, $cover, $total, 'English');
        checkReference(count($toc) === $reserved, 'Wrong number of contents slides');
        $lines = explode("\n", implode("\n", array_column($toc, 'summary')));
        checkReference(count($lines) === count($items) - (int)$cover, 'Missing contents entries');
        checkReference(end($lines) === $total.'. '.end($items)['title'], 'Final contents page number or title is wrong');
    }
}
function readParts(array $parts, string $filename): string
{
    $path = tempnam(sys_get_temp_dir(), 'ppt-sheet-');
    try {
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::OVERWRITE);
        foreach ($parts as $part=>$content) $zip->addFromString($part, $content);
        $zip->close();
        return PptInput::upload(1, 1, new UploadedFile($path, $filename, null, null, true), 'English')['text'];
    } finally {
        unlink($path);
    }
}
$sheet = '<worksheet><sheetData><row><c r="A1" t="inlineStr"><is><t>Conversion</t></is></c><c r="C1" s="1"><v>0.125</v></c></row><row><c r="C2"><f>1+2</f><v>3</v></c></row></sheetData></worksheet>';
$styles = '<styleSheet><cellXfs><xf numFmtId="0"/><xf numFmtId="10"/></cellXfs></styleSheet>';
$table = readParts(['xl/worksheets/sheet1.xml'=>$sheet,'xl/styles.xml'=>$styles], 'report.xlsx');
checkReference($table === "Conversion\t\t12.50%\n\t\t3", 'Displayed percentages, cached formula or blank columns changed: '.$table);
$ods = '<office:document-content xmlns:office="urn:oasis:names:tc:opendocument:xmlns:office:1.0" xmlns:table="urn:oasis:names:tc:opendocument:xmlns:table:1.0" xmlns:text="urn:oasis:names:tc:opendocument:xmlns:text:1.0"><table:table><table:table-row><table:table-cell><text:p>Conversion</text:p></table:table-cell><table:table-cell/><table:table-cell><text:p>12.50%</text:p></table:table-cell></table:table-row></table:table></office:document-content>';
checkReference(readParts(['content.xml'=>$ods], 'report.ods') === "Conversion\t\t12.50%", 'OpenDocument lost cell boundaries');
echo "Style snapshot, TOC numbering for 3–50 slides, XLSX and ODS source fidelity passed.\n";
