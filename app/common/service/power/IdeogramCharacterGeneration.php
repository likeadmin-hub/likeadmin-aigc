<?php
namespace app\common\service\power;

use InvalidArgumentException;

final class IdeogramCharacterGeneration
{
    public const MODES = ['reference_to_image', 'image_to_image'];
    public const EDIT_ERROR = 'Ideogram Character 不支持局部重绘，请选择其他模型';
    public const CHARACTER = 'reference_image_urls';
    public const SOURCE = 'image_url';

    /** Keep named inputs from older drafts. Unassigned uploads fill character, then source. */
    public static function inputs(array $request): array
    {
        $slots = [];
        foreach ([$request, (array)($request['provider_params'] ?? []), (array)($request['advanced_params'] ?? [])] as $values) {
            foreach (['material_mode', 'generation_type'] as $key) {
                $mode = explode(':', (string)($values[$key] ?? ''))[0];
                if ($mode !== '' && !in_array($mode, self::MODES, true)) throw new InvalidArgumentException(self::EDIT_ERROR);
            }
            if (!empty($values['mask_url']) || !empty($values['mask_image']) || !empty($values['reference_mask_urls'])) {
                throw new InvalidArgumentException(self::EDIT_ERROR);
            }
            if (!empty($values['image_urls'])) throw new InvalidArgumentException('请分别提供一张角色参考图和一张原图');
            foreach ([self::CHARACTER, self::SOURCE] as $field) {
                foreach ((array)($values[$field] ?? []) as $url) {
                    if (!is_string($url)) throw new InvalidArgumentException('参考图片格式不正确');
                    if ($url !== '') self::put($slots, $field, $url);
                }
            }
        }
        $assets = MarketGenerationMaterials::assets($request);
        if (count($assets) > 2 || count((array)($request['reference_images'] ?? [])) > 2) {
            throw new InvalidArgumentException('Ideogram Character 最多支持一张角色参考图和一张原图');
        }
        $unassigned = [];
        foreach ($assets as $asset) {
            $field = $asset['field'] ?? '';
            if (in_array($field, ['mask_url', 'reference_mask_urls'], true) || in_array($asset['role'] ?? '', ['mask','mask_image'], true)) {
                throw new InvalidArgumentException(self::EDIT_ERROR);
            }
            if (($asset['type'] ?? 'image') !== 'image' || !in_array($field, ['', self::CHARACTER, self::SOURCE], true)) {
                throw new InvalidArgumentException('请上传角色参考图或原图');
            }
            if ($field === '') $unassigned[] = $asset['url'];
            else self::put($slots, $field, $asset['url']);
        }
        // A native field and the upload list can describe the same input.
        $bound = array_values($slots);
        foreach ($unassigned as $url) {
            $alias = array_search($url, $bound, true);
            if ($alias !== false) { unset($bound[$alias]); continue; }
            if (!isset($slots[self::CHARACTER])) $slots[self::CHARACTER] = $url;
            elseif (!isset($slots[self::SOURCE])) $slots[self::SOURCE] = $url;
            else throw new InvalidArgumentException('Ideogram Character 最多支持一张角色参考图和一张原图');
        }
        return $slots;
    }

    private static function put(array &$slots, string $field, string $url): void
    {
        if (isset($slots[$field]) && $slots[$field] !== $url) throw new InvalidArgumentException('每个素材位置只支持一张图片');
        $slots[$field] = $url;
    }

    public static function modeForInputs(array $request): string
    {
        return isset(self::inputs($request)[self::SOURCE]) ? 'image_to_image' : 'reference_to_image';
    }

    public static function normalizeRequest(array $request): array
    {
        $inputs = self::inputs($request);
        if (empty($inputs[self::CHARACTER])) throw new InvalidArgumentException('请上传一张角色参考图');
        $request['reference_assets'] = [];
        foreach ($inputs as $field => $url) $request['reference_assets'][] = ['field'=>$field, 'type'=>'image', 'url'=>$url];
        return $request;
    }
}
