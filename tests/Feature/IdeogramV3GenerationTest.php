<?php
namespace Tests\Feature;

use app\common\service\power\IdeogramV3Generation;
use app\common\service\power\MarketGenerationMaterials;
use app\common\service\power\MarketImageModelRuntimeService;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

class IdeogramV3GenerationTest extends TestCase
{
    private function metadata(): array
    {
        $image = ['field'=>'image_url', 'role'=>'reference', 'kind'=>'image', 'required'=>true, 'maximum'=>1];
        $mask = array_replace($image, ['field'=>'mask_url', 'role'=>'mask']);
        return ['material_capabilities'=>['modes'=>[
            ['code'=>'text_to_image', 'fields'=>[]],
            ['code'=>'image_to_image', 'fields'=>[$image]],
            ['code'=>'image_edit', 'fields'=>[$image, $mask]],
        ]]];
    }

    public function testNewAndHistoricalSelections(): void
    {
        $read = new ReflectionMethod(MarketImageModelRuntimeService::class, 'metadata');
        $original = $this->metadata();
        foreach (['ideogram-v3', 'official-33-a89cf866c234f6089d'] as $code) {
            $live = $read->invoke(null, ['upstream_model_code'=>$code, 'source_payload'=>['market_metadata'=>$original]]);
            self::assertSame(IdeogramV3Generation::MODES, array_column(MarketGenerationMaterials::modes($live), 'native_mode'));
            self::assertSame(1, MarketImageModelRuntimeService::referenceImageLimitFromSnapshot(['market_metadata'=>$live]));
            self::assertSame('text_to_image', MarketGenerationMaterials::select($live, [])['native_mode']);
            self::assertSame('image_to_image', MarketGenerationMaterials::select($live, ['reference_images'=>['one.png']])['native_mode']);
            self::assertSame('image_to_image', MarketGenerationMaterials::select($live, ['provider_params'=>['image_url'=>'one.png']])['native_mode']);
        }
        $old = $read->invoke(null, ['model_code'=>'ideogram-v3', 'market_metadata'=>$original]);
        $other = $read->invoke(null, ['upstream_model_code'=>'ideogram-character', 'source_payload'=>['market_metadata'=>$original]]);
        foreach ([$old, $other] as $unrestricted) {
            self::assertSame('image_edit', MarketGenerationMaterials::select($unrestricted, ['material_mode'=>'image_edit:2'])['native_mode']);
            self::assertSame(2, MarketGenerationMaterials::limit($unrestricted, 'image'));
        }
    }

    /** @dataProvider editInputs */
    public function testNewEditRequestsAreRejected(array $input): void
    {
        $this->expectException(InvalidArgumentException::class);
        MarketGenerationMaterials::select($this->metadata() + ['_ideogram_generate_remix'=>true], $input);
    }

    public static function editInputs(): array
    {
        return [
            [['material_mode'=>'image_edit:2']],
            [['provider_params'=>['generation_type'=>'image_edit']]],
            [['advanced_params'=>['mask_url'=>'mask.png']]],
            [['mask_url'=>'mask.png']],
            [['reference_assets'=>[['field'=>'mask_url', 'url'=>'mask.png']]]],
            [['reference_images'=>['one.png','two.png']]],
        ];
    }
}
