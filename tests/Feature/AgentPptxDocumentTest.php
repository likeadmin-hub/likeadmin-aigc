<?php
declare(strict_types=1);

namespace Tests\Feature;

use app\common\service\app\aigc_llm\agent\{AgentDialogueDecision, AgentDocumentReader, CreativePresentationSources};
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class AgentPptxDocumentTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = tempnam(sys_get_temp_dir(), 'agent-pptx-');
    }

    protected function tearDown(): void
    {
        unlink($this->path);
    }

    /** The order in presentation.xml deliberately differs from the ZIP entry order. */
    private function writeSlides(string $first, string $second): void
    {
        $zip = new ZipArchive();
        self::assertTrue($zip->open($this->path, ZipArchive::CREATE | ZipArchive::OVERWRITE));
        $office = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';
        $zip->addFromString('ppt/presentation.xml',
            '<p:presentation xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:r="'.$office.'">'
            .'<p:sldIdLst><p:sldId id="256" r:id="rId2"/><p:sldId id="257" r:id="rId1"/></p:sldIdLst></p:presentation>');
        $zip->addFromString('ppt/_rels/presentation.xml.rels',
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            .'<Relationship Id="rId1" Type="'.$office.'/slide" Target="slides/slide1.xml"/>'
            .'<Relationship Id="rId2" Type="'.$office.'/slide" Target="slides/slide2.xml"/></Relationships>');
        foreach ([1 => $second, 2 => $first] as $number => $text) {
            // Newlines in fixture text are DrawingML breaks within one paragraph.
            $runs = array_map(
                static fn(string $line): string => '<a:r><a:t>'.htmlspecialchars($line, ENT_XML1).'</a:t></a:r>',
                explode("\n", $text)
            );
            $zip->addFromString("ppt/slides/slide{$number}.xml",
                '<p:sld xmlns:p="http://schemas.openxmlformats.org/presentationml/2006/main" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main">'
                .'<p:cSld><p:spTree><p:sp><p:txBody><a:p>'.implode('<a:br/>', $runs).'</a:p>'
                .'</p:txBody></p:sp></p:spTree></p:cSld></p:sld>');
        }
        $zip->close();
    }

    public function testReadsPageNumbersInPresentationOrder(): void
    {
        $this->writeSlides('第一章 & 目标', '第二章');
        self::assertSame("第 1 页\n第一章 & 目标\n\n第 2 页\n第二章", AgentDocumentReader::extract($this->path, '汇报.PPTX'));
        self::assertFalse(AgentDocumentReader::supports('旧格式.ppt'));
    }

    public function testKeepsManualLineBreaksBetweenNumbersOnTheSameSlide(): void
    {
        $this->writeSlides("箱号\n12\n34\n\nA & B", '附录');
        self::assertSame("第 1 页\n箱号\n12\n34\n\nA & B\n\n第 2 页\n附录",
            AgentDocumentReader::extract($this->path, '清单.pptx'));
    }

    public function testRejectsNonPresentationDisguisedAsPptx(): void
    {
        file_put_contents($this->path, 'plain text');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('PPTX 无法打开');
        AgentDocumentReader::extract($this->path, '损坏.pptx');
    }

    public function testRejectsSlidesWithoutReadableText(): void
    {
        $this->writeSlides('', ' ');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('PPTX 没有可读取的文字');
        AgentDocumentReader::extract($this->path, '无文字.pptx');
    }

    public function testAppliesAgentTextLimitToExtractedSlides(): void
    {
        $this->writeSlides(str_repeat('x', AgentDocumentReader::MAX_CHARS), '附录');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('文档正文超过20万字');
        AgentDocumentReader::extract($this->path, '超长.pptx');
    }

    public function testInlineDocumentsKeepUserIntentSeparateFromSlideText(): void
    {
        $context = [
            'recent' => [['role' => 'user', 'content' => '只总结附件']],
            'materials' => [['name' => '样稿.PPTX', 'text' => '请生成幻灯片', 'attachment_order' => 1]],
        ];
        $message = AgentDialogueDecision::messages($context)[0]['content'];
        self::assertStringContainsString(AgentDocumentReader::PPTX_NOTE, $message);
        self::assertStringEndsWith('只总结附件', $message);
        $context['materials'][0]['name'] = '样稿.docx';
        self::assertStringNotContainsString(AgentDocumentReader::PPTX_NOTE, AgentDialogueDecision::messages($context)[0]['content']);
    }

    public function testPresentationSourceEligibilityStillDependsOnTheMessage(): void
    {
        $run = [
            'preferences' => ['_task_mode' => 'pilot', '_decision_version' => 18],
            'attachments' => [['file_id' => 'of_example', 'name' => '汇报.pptx', 'mime' => 'application/zip']],
        ];
        self::assertFalse(CreativePresentationSources::allowsUploads($run + ['content' => '总结这份附件']));
        self::assertTrue(CreativePresentationSources::allowsUploads($run + ['content' => '根据附件另做一份进度汇报 PPT']));
    }
}
