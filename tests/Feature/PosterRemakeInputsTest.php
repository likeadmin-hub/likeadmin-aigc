<?php
declare(strict_types=1);

namespace Tests\Feature;

use app\common\service\app\aigc_poster_remake\PosterRemakeService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class PosterRemakeInputsTest extends TestCase
{
    public function testBothCreationModesRejectMultipleProductImagesBeforeQuoting(): void
    {
        foreach (['reference', 'preset'] as $mode) {
            try {
                PosterRemakeService::estimate(1, 1, [
                    'mode' => $mode,
                    'reference_image' => 'uploads/original.png',
                    'product_images' => ['uploads/first.png', 'uploads/second.png'],
                ]);
                self::fail('Accepted more than one product image in '.$mode.' mode');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('商品图只支持上传一张', $exception->getMessage());
            }
        }
    }

    public function testReferencePromptEnforcesInPlaceReplacementAroundCustomInstructions(): void
    {
        $compose = new ReflectionMethod(PosterRemakeService::class, 'prompt');
        $prompt = $compose->invoke(null, [
            'ratio' => '3:4', 'mode' => 'reference', 'title' => '', 'selling_points' => '',
            'requirements' => '保留左下角的排版位置',
        ], '用暖色重排标题');
        self::assertStringContainsString('图2是唯一的新商品来源', $prompt);
        self::assertStringContainsString('原位替换', $prompt);
        self::assertStringContainsString('不得移到旁边当陪衬', $prompt);
        self::assertStringContainsString('清除图1原广告的所有品牌字样、标志、商品文案', $prompt);
        self::assertStringContainsString('用暖色重排标题', $prompt);
        self::assertStringContainsString('保留左下角的排版位置', $prompt);
        self::assertGreaterThan(strpos($prompt, '保留左下角的排版位置'), strpos($prompt, '最终检查'));
    }

    public function testTemplatePromptKeepsItsOneImageMeaning(): void
    {
        $compose = new ReflectionMethod(PosterRemakeService::class, 'prompt');
        $prompt = $compose->invoke(null, [
            'ratio' => '3:4', 'mode' => 'preset', 'title' => '', 'selling_points' => '',
        ], '用暖色重排标题');
        self::assertStringContainsString('图1是主商品', $prompt);
        self::assertStringNotContainsString('图2', $prompt);
    }
}
