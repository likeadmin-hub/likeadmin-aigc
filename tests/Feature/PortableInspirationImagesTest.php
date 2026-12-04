<?php
declare(strict_types=1);

use app\common\service\app\aigc_makeup_restyle\MakeupTemplateService;
use app\common\service\app\aigc_product_image\AigcProductImageService;
use PHPUnit\Framework\TestCase;

final class PortableInspirationImagesTest extends TestCase
{
    private const ORIGIN = 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/';

    public function testMakeupPreviewAndProviderResolveTheSameOriginalWithoutAFileId(): void
    {
        foreach (MakeupTemplateService::defaults() as $template) {
            $preview = MakeupTemplateService::media(2, [$template])[0];
            self::assertStringStartsWith(self::ORIGIN, $preview['reference_url']);
            self::assertSame($preview['cover_url'], $preview['reference_url']);
            self::assertSame($preview['reference_url'], MakeupTemplateService::providerReference(3, $template));
        }
    }

    public function testSavedSceneTemplatesResolveExactOldUrlsAndKeepTenantReplacements(): void
    {
        $defaults = new ReflectionMethod(AigcProductImageService::class, 'defaultTemplates');
        $format = new ReflectionMethod(AigcProductImageService::class, 'formatTemplate');
        foreach ($defaults->invoke(null) as $template) {
            $row = $format->invoke(null, ['image'=>$template['legacy_image'], 'name'=>'自定义名称']);
            self::assertStringStartsWith(self::ORIGIN, $template['image']);
            self::assertSame($template['image'], $row['image']);
            self::assertSame($row['image'], $row['image_url']);
            self::assertSame('自定义名称', $row['name']);
        }
        $custom = 'https://tenant.example/my-scene.jpg';
        self::assertSame($custom, $format->invoke(null, ['image'=>$custom])['image_url']);
    }
}
