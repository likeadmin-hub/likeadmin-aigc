<?php

namespace app\common\service\open_platform;

/** Moyin's native content body uses the same references when pricing and dispatching. */
final class OpenMoyinH3Request
{
    public static function supports(array $product): bool
    {
        return ($product['resource_type'] ?? '') === 'model'
            && ($product['upstream_channel_code'] ?? '') === 'moyin'
            && in_array($product['upstream_model_code'] ?? '', ['minimax-h3-768-ms', 'minimax-h3-1080p-c1'], true);
    }

    public static function schema(array $input): array
    {
        $content = $input['properties']['content'] ?? [];
        if (($content['type'] ?? '') !== 'array') return $input;
        $definitions = $content['items']['properties'] ?? [];
        $branches = [[
            'type'=>'object', 'additionalProperties'=>false, 'required'=>['type','text'],
            'properties'=>[
                'type'=>['type'=>'string','const'=>'text'],
                'text'=>['type'=>'string','minLength'=>1,'maxLength'=>5000,'pattern'=>'\\S'] + ($definitions['text'] ?? []),
            ],
        ]];
        foreach (['image', 'audio'] as $kind) {
            $field = $kind . '_url';
            $branches[] = [
                'type'=>'object', 'additionalProperties'=>false, 'required'=>['type','role',$field],
                'properties'=>[
                    'type'=>['type'=>'string','const'=>$field],
                    'role'=>['type'=>'string','const'=>'reference_' . $kind],
                    $field=>[
                        'type'=>'object', 'additionalProperties'=>false, 'required'=>['url'],
                        'properties'=>['url'=>['type'=>'string','format'=>'uri','pattern'=>'^[Hh][Tt][Tt][Pp][Ss]?://'] + ($definitions[$field]['properties']['url'] ?? [])],
                    ],
                ],
            ];
        }
        $content['items'] = ['type'=>'object','oneOf'=>$branches];
        $input['properties']['content'] = $content;
        $input['properties']['aigc_watermark'] = ['type'=>'boolean','const'=>false,'default'=>false] + ($input['properties']['aigc_watermark'] ?? []);
        $input['required'] = array_values(array_unique([...($input['required'] ?? []),'content']));
        $input['additionalProperties'] = false;
        return $input;
    }

    /** The business runtime needs prompt/assets to select and meter the SKU. The wire body keeps its native content. */
    public static function applyPricingSelection(array $selection, array $raw): array
    {
        if (!array_key_exists('content', $raw)) return $selection;
        foreach (['prompt','reference_images','image_urls','images','urls','reference_assets','reference_image_urls',
            'reference_audio_urls','audio_urls','video_urls','reference_video_urls','first_frame_image','last_frame_image'] as $field) {
            if (array_key_exists($field, $raw)) throw new OpenException('invalid_request', 'content 不可与其他提示词或素材字段混用');
        }
        if (!is_array($raw['content']) || !array_is_list($raw['content'])) {
            throw new OpenException('invalid_request', 'content 必须为非空数组');
        }
        $texts = [];
        $references = ['image'=>[], 'audio'=>[]];
        foreach ($raw['content'] as $item) {
            $item = (array)$item;
            $type = $item['type'] ?? '';
            if ($type === 'text' && !isset($item['role']) && is_string($item['text'] ?? null) && trim($item['text']) !== '') {
                $texts[] = trim($item['text']);
                continue;
            }
            $kind = match ($type) { 'image_url'=>'image', 'audio_url'=>'audio', default=>'' };
            $media = $kind !== '' ? (array)($item[$type] ?? []) : [];
            $url = $media['url'] ?? null;
            if ($kind === '' || ($item['role'] ?? '') !== 'reference_' . $kind || !is_string($url)
                || !preg_match('#^https?://#i', $url) || !filter_var($url, FILTER_VALIDATE_URL)) {
                throw new OpenException('invalid_request', 'content 素材需要对应的参考角色及有效 HTTP 或 HTTPS URL');
            }
            $references[$kind][] = ['type'=>$kind,'role'=>'reference_' . $kind,'url'=>$url];
        }
        if (!$texts || array_sum(array_map('mb_strlen', $texts)) > 5000) {
            throw new OpenException('invalid_request', 'content 至少需要一项非空文本，文本合计最多 5000 字符');
        }
        if (count($references['image']) > 9 || count($references['audio']) > 3 || ($references['audio'] && !$references['image'])) {
            throw new OpenException('invalid_request', '最多支持 9 张参考图和 3 段参考音频，音频需搭配参考图');
        }
        if (($selection['ratio'] ?? '') === 'adaptive' && !$references['image']) {
            throw new OpenException('invalid_request', '自适应画幅需要参考图');
        }
        unset($selection['provider_params']['content']);
        $selection['prompt'] = implode("\n", $texts);
        $selection['reference_assets'] = [...$references['image'], ...$references['audio']];
        $selection['duration'] ??= 6;
        return $selection;
    }
}
