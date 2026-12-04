<?php
use PHPUnit\Framework\TestCase;
use app\common\service\app\aigc_video\VideoEffectService as Effects;
use app\common\service\app\aigc_video\VideoEffectMediaService as Media;

final class VideoEffectMediaTest extends TestCase
{
    public function testAbsentConfigurationEnablesDefaultsButExplicitDecisionsSurvive(): void
    {
        self::assertCount(90, Effects::publicCatalog(Effects::configuredCatalog([])));
        self::assertSame([], Effects::configuredCatalog(['video_effects'=>[]]));
        $saved = array_slice(Effects::defaults(), 0, 2);
        $saved[0]['enabled'] = false;
        $saved[1]['name'] = 'Tenant custom name';
        self::assertEquals($saved, Effects::configuredCatalog(['video_effects'=>$saved]));
    }

    public function testOnlyDefaultPreviewUrlsAreReplacedWithoutChangingTenantContent(): void
    {
        $defaults = array_slice(Effects::defaults(), 0, 1);
        $id = $defaults[0]['id'];
        $file = ['uri'=>'uploads/video-effects/platform-defaults/demo.webp','storage_scope'=>'platform','storage_engine'=>'local','storage_domain'=>''];
        $registry = [$id=>['poster'=>$file,'video'=>$file]];
        $url = static fn($file)=>'/'.$file['uri'];
        $result = Media::resolve($defaults, $defaults, $registry, $url);
        self::assertSame($defaults[0]['poster'], $result[0]['poster']);
        self::assertSame($defaults[0]['instruction'], $result[0]['instruction']);
        $custom = $defaults;
        $custom[0]['poster'] = 'https://tenant.example/custom.webp';
        $custom[0]['video'] = '';
        $custom[0]['enabled'] = false;
        self::assertSame($custom, Media::resolve($custom, $defaults, $registry, $url));
        self::assertSame($defaults, Media::resolve($defaults, $defaults, [], $url));
        $registry[$id]['poster']['storage_scope'] = 'tenant';
        self::assertSame($defaults[0]['poster'], Media::resolve($defaults, $defaults, $registry, $url)[0]['poster']);
    }

    public function testSavedManagedCloudPreviewUsesPortableDefaultAndForeignHostIsPreserved(): void
    {
        $defaults = array_slice(Effects::defaults(), 0, 1);
        $saved = $defaults;
        $saved[0]['poster'] = 'https://storage.example/previews/demo.webp?expired-signature=old';
        $registry = [$saved[0]['id']=>['poster'=>['uri'=>'previews/demo.webp','storage_scope'=>'platform','storage_engine'=>'qcloud','storage_domain'=>'https://storage.example']]];
        $result = Media::resolve($saved, $defaults, $registry, static fn($file)=>'https://storage.example/'.$file['uri'].'?signature=new');
        self::assertSame($defaults[0]['poster'], $result[0]['poster']);
        $saved[0]['poster'] = 'https://tenant.example/previews/demo.webp';
        self::assertSame($saved, Media::resolve($saved, $defaults, $registry, static fn()=>'/unexpected'));
    }

    public function testLegacyDefaultUrlsBecomeManagedPreviewsWithoutARegistry(): void
    {
        $defaults = array_slice(Effects::defaults(), 0, 1);
        $saved = $defaults;
        $saved[0]['poster'] = 'https://imagine.animagic.art/remote-config/assets/video_effects/thumbnail/push_in.webp';
        $saved[0]['video'] = 'https://imagine.animagic.art/remote-config/assets/video_effects/sd/push_in.mp4';
        $saved[0]['name'] = '租户自己的名称';
        $saved[0]['enabled'] = false;
        $expected = $saved;
        $expected[0]['poster'] = $defaults[0]['poster'];
        $expected[0]['video'] = $defaults[0]['video'];
        self::assertSame($expected, Media::resolve($saved, $defaults, [], static fn()=>'/unused'));
        self::assertSame($expected, Media::resolve($expected, $defaults, [], static fn()=>'/unused'));

        $previousOss = $saved;
        $previousOss[0]['poster'] = 'https://opcaigclikeadmin.oss-cn-shenzhen.aliyuncs.com/uploads/images/20261012/20261012042036ec46d2128.webp';
        self::assertSame($expected, Media::resolve($previousOss, $defaults, [], static fn()=>'/unused'));

        $saved[0]['poster'] .= '?tenant-edit=1';
        $saved[0]['video'] = '';
        self::assertSame($saved, Media::resolve($saved, $defaults, [], static fn()=>'/unused'));
        $custom = $saved;
        $custom[0]['id'] = 'tenant_custom';
        self::assertSame($custom, Media::resolve($custom, $defaults, [], static fn()=>'/unused'));
    }

    public function testLocalRegistryDoesNotShadowPortablePublicPreviews(): void
    {
        $defaults = array_slice(Effects::defaults(), 0, 1);
        $saved = $defaults;
        $saved[0]['poster'] = 'https://imagine.animagic.art/remote-config/assets/video_effects/thumbnail/push_in.webp';
        $file = ['uri'=>'platform/poster.webp','storage_scope'=>'platform','storage_engine'=>'local','storage_domain'=>''];
        $registry = [$saved[0]['id']=>['poster'=>$file]];
        $result = Media::resolve($saved, $defaults, $registry, static fn($file)=>'/'.$file['uri']);
        self::assertSame($defaults[0]['poster'], $result[0]['poster']);
        self::assertSame($defaults[0]['video'], $result[0]['video']);
    }
}
