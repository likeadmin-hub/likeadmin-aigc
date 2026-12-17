<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\app\AppCaseService;
use InvalidArgumentException;

final class AgentMediaTemplate
{
    public static function selection(mixed $value, string $kind): array
    {
        if (!in_array($kind, ['image', 'video'], true) || !is_array($value)
            || array_diff(array_keys($value), ['id','revision','slots'])
            || !is_int($value['id'] ?? null) || $value['id'] < 1
            || !is_int($value['revision'] ?? null) || $value['revision'] < 0
            || !is_array($value['slots'] ?? null) || !array_is_list($value['slots']) || count($value['slots']) > 8) {
            throw new InvalidArgumentException('请重新选择创作模板');
        }
        $seen=[];
        foreach ($value['slots'] as $slot) {
            if (!is_array($slot) || array_diff(array_keys($slot), ['index','file_id'])
                || !is_int($slot['index'] ?? null) || $slot['index'] < 0 || $slot['index'] > 7
                || !is_string($slot['file_id'] ?? null) || !preg_match('/^of_[a-f0-9]{32}$/D', $slot['file_id'])
                || isset($seen[$slot['index']]) || isset($seen[$slot['file_id']])) {
                throw new InvalidArgumentException('模板素材位置无效');
            }
            $seen[$slot['index']]=$seen[$slot['file_id']]=true;
        }
        return $value;
    }

    public static function capture(int $tenant, array $turn, array $assets): array
    {
        $selection=$turn['template'];
        $row=AppCaseService::detail($tenant, 'aigc_'.$turn['id'], $selection['id']);
        if ((int)$row['status'] !== 1 || $row['media_type'] !== $turn['id']
            || ($selection['revision'] && $selection['revision'] !== (int)$row['update_time'])) {
            throw new InvalidArgumentException('模板已更新或下架，请重新选择');
        }
        return self::snapshot($turn['id'], $row['generation_request'], $selection['slots'], $assets);
    }

    /** Copy declared controls from the published case, and bind roles only to this turn's owned uploads. */
    public static function snapshot(string $kind, array $request, array $slots, array $assets): array
    {
        $original=$request['reference_assets'] ?? [];
        if (!$original) $original=array_fill(0, count($request['reference_images'] ?? []), ['type'=>'image']);
        $selected=array_column($slots, 'index', 'file_id');
        if (array_diff(array_keys($selected), array_column($assets, 'file_id'))) {
            throw new InvalidArgumentException('模板引用的素材不在当前草稿中');
        }
        $references=[];
        foreach ($assets as $asset) {
            $id=$asset['file_id'];
            $type=strtok($asset['mime'], '/');
            $source=[];
            if (isset($selected[$id])) {
                $source=$original[$selected[$id]] ?? null;
                if (!$source || ($source['type'] ?? 'image') !== $type) throw new InvalidArgumentException('模板素材位置或类型已变化');
            }
            if (!in_array($type, $kind === 'image' ? ['image'] : ['image','audio','video'], true)) continue;
            $references[]=array_intersect_key($source, array_flip(['field','role','reference_slot_id']))
                + ['type'=>$type,'role'=>'reference_'.$type,'uri'=>$id,'name'=>$asset['name']];
        }
        $controls=array_intersect_key($request, array_flip(['variant','resource_type','market_sku_id','quality','resolution','ratio','duration','mode',
            'material_mode','generation_method','advanced_params','provider_params','effect_id','effect_prompt','audio','is_rec','watermark','seed','wm_position','wm_url']));
        return ['tool'=>'aigc_'.$kind,'model'=>$request['model_id'] ?? $request['channel'] ?? '',
            'negative_prompt'=>$request['negative_prompt'] ?? '', 'style'=>$request['style'] ?? '', 'controls'=>$controls,
            'references'=>$references,'source_count'=>count($original)];
    }

    /** Resolve the current model/spec again when preparing the native quote, including edited plans. */
    public static function parameters(array $template, string $model, array $inputs): array
    {
        $controls=$model === $template['model'] ? $template['controls'] : [];
        $sameSpec=count($template['references']) === $template['source_count'];
        foreach (['ratio'=>'ratio','duration'=>'duration','resolution'=>'resolution','quality'=>'quality'] as $key=>$field) {
            $saved=$controls[$key] ?? ($key === 'resolution' ? $controls['quality'] ?? null : null);
            if (isset($inputs[$field], $saved) && strcasecmp((string)$saved,(string)$inputs[$field]) !== 0) $sameSpec=false;
        }
        if (!$sameSpec) unset($controls['market_sku_id']);
        unset($controls['ratio'],$controls['quality'],$controls['resolution'],$controls['duration']);
        if ($template['style'] !== '') $controls['style']=$template['style'];
        if ($template['tool'] === 'aigc_video') $controls['reference_assets']=$template['references'];
        return $controls;
    }
}
