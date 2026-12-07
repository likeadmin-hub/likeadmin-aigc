<?php
namespace app\common\service\power;

use InvalidArgumentException;

/** The creator offers Generate and Remix for Ideogram V3. The original provider contract stays intact. */
final class IdeogramV3Generation
{
    public const MODES = ['text_to_image', 'image_to_image'];
    public const EDIT_ERROR = 'Ideogram V3 仅支持文生图和单张参考图生成，请选择其他模型进行图片编辑';

    public static function matches(string $modelCode): bool
    {
        return in_array($modelCode, ['ideogram-v3', 'official-33-a89cf866c234f6089d'], true);
    }

    public static function modeForInputs(array $request): string
    {
        $assets = MarketGenerationMaterials::assets($request);
        $hasImage = $assets !== [];
        foreach ([$request, (array)($request['provider_params'] ?? []), (array)($request['advanced_params'] ?? [])] as $values) {
            $mode = explode(':', (string)($values['material_mode'] ?? ''))[0];
            if ((!empty($values['generation_type']) && !in_array($values['generation_type'], self::MODES, true))
                || ($mode !== '' && !in_array($mode, self::MODES, true))
                || !empty($values['mask_url']) || !empty($values['mask_image'])) {
                throw new InvalidArgumentException(self::EDIT_ERROR);
            }
            $hasImage = $hasImage || !empty($values['image_url']);
        }
        foreach ($assets as $asset) {
            if (($asset['field'] ?? '') === 'mask_url' || in_array($asset['role'] ?? '', ['mask', 'mask_image'], true)) {
                throw new InvalidArgumentException(self::EDIT_ERROR);
            }
        }
        if (count($assets) > 1 || count(array_filter((array)($request['reference_images'] ?? []))) > 1) {
            throw new InvalidArgumentException('Ideogram V3 最多支持 1 张参考图');
        }
        return $hasImage ? 'image_to_image' : 'text_to_image';
    }
}
