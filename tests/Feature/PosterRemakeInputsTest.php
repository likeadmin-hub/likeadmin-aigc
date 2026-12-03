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

    public function testReferencePromptClassifiesTheSubjectBeforeReplacingAndPreservesPosterText(): void
    {
        $compose = new ReflectionMethod(PosterRemakeService::class, 'prompt');
        $prompt = $compose->invoke(null, [
            'ratio' => '3:4', 'mode' => 'reference', 'title' => '', 'selling_points' => '',
            'requirements' => '保留左下角的排版位置',
        ], '用暖色重排标题');
        self::assertStringContainsString('图2是替换主体的唯一来源', $prompt);
        self::assertStringContainsString('先判断图1的广告主体是什么', $prompt);
        self::assertStringContainsString('将背景路人、虚化或局部入镜的人、道具与真正的广告主体区分开', $prompt);
        self::assertStringContainsString('移除图1主体的完整人物', $prompt);
        self::assertStringContainsString('使用图2的整个人物', $prompt);
        self::assertStringContainsString('图2只有物品时，用该物品占据原主体区域', $prompt);
        self::assertStringContainsString('原位替换', $prompt);
        self::assertStringContainsString('完整移除图1的原物品', $prompt);
        self::assertStringContainsString('可读文字默认原样保留', $prompt);
        self::assertStringContainsString('未指定修改的原海报文案继续保留', $prompt);
        self::assertStringContainsString('用暖色重排标题', $prompt);
        self::assertStringContainsString('保留左下角的排版位置', $prompt);
        self::assertGreaterThan(strpos($prompt, '保留左下角的排版位置'), strpos($prompt, '最终检查'));
    }

    public function testPreviouslySavedDefaultsUpgradeWithoutOverwritingTenantInstructions(): void
    {
        $decode = new ReflectionMethod(PosterRemakeService::class, 'decodeSettings');
        $previousDefault = '延续参考海报的画面层级、标题区和正文区的位置、字体层级、对齐方式、留白、光影与背景质感。按新商品的形状和比例适配原主体区域，保持文字安全区。用户没有提供新文案时，可保留留白，或只使用从新商品图可确认的简短文字。';
        $default = $decode->invoke(null, '{}')['reference_prompt'];
        self::assertNotSame($previousDefault, $default);
        self::assertSame($default, $decode->invoke(null, json_encode(['reference_prompt' => $previousDefault]))['reference_prompt']);
        $custom = '沿用参考图的手绘线条';
        self::assertSame($custom, $decode->invoke(null, json_encode(['reference_prompt' => $custom]))['reference_prompt']);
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
