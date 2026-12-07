<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use app\common\enum\FileEnum;
use app\common\service\WorkspaceMediaPickerService;
use InvalidArgumentException;

final class TopdownOutfitChangeRecipe
{
    public const ID = 'topdown-outfit-change';
    public const SUPPLEMENTAL_ROLES = ['outfit_1', 'outfit_2', 'outfit_3', 'outfit_4', 'motion'];

    public static function generation(int $tenant, int $user, array $row, array $params, callable $defaultUrl): array
    {
        $roles = ['character', ...self::SUPPLEMENTAL_ROLES];
        $ids = $params['case_remix']['asset_ids'] ?? [];
        if (!is_array($ids) || !array_is_list($ids) || count($ids) !== count($roles)) {
            throw new InvalidArgumentException('请选择主角图、四套穿搭和参考视频');
        }
        if (($params['generation_method'] ?? '') !== 'omni_reference'
            || ($params['ratio'] ?? $row['ratio']) !== $row['ratio']
            || !in_array($params['duration'] ?? $row['duration'], [$row['duration'], (string)$row['duration']], true)) {
            throw new InvalidArgumentException('请选择支持此模板规格的全能参考视频模型');
        }

        $assets = [];
        foreach ($roles as $index => $role) {
            $id = $ids[$index];
            if (!is_string($id) || $id === '') throw new InvalidArgumentException('请核对模板素材顺序');
            $type = $role === 'motion' ? 'video' : 'image';
            $isDefault = $id === 'template:'.$role;
            if (!$isDefault && str_starts_with($id, 'template:')) throw new InvalidArgumentException('请核对模板素材顺序');
            $asset = $isDefault
                ? ['type'=>$type, 'url'=>$defaultUrl($role), 'duration'=>$role === 'motion' ? $row['motion_duration'] : 0]
                : WorkspaceMediaPickerService::resolve($tenant, $user, $id);
            $expectedTypes = $type === 'video' ? ['video', FileEnum::VIDEO_TYPE] : ['image', FileEnum::IMAGE_TYPE];
            if (!in_array($asset['type'] ?? null, $expectedTypes, true) || empty($asset['url'])) {
                throw new InvalidArgumentException('素材类型与模板槽位不一致');
            }
            $reference = ['type'=>$type, 'role'=>'reference_'.$type, 'uri'=>$asset['url'], 'url'=>$asset['url'], 'reference_slot_id'=>$role];
            if ($type === 'video' && (float)($asset['duration'] ?? 0) > 0) $reference['duration'] = (float)$asset['duration'];
            $assets[] = $reference;
        }

        $params['prompt'] = $row['story'];
        $params['ratio'] = $row['ratio'];
        $params['duration'] = $row['duration'];
        $params['reference_images'] = array_column(array_slice($assets, 0, -1), 'url');
        $params['reference_assets'] = $assets;
        unset($params['case_remix']);
        return $params;
    }
}
