<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\app\AppCaseService;
use app\common\service\open_platform\OpenAssets;
use app\common\service\open_platform\OpenCallContext;
use app\common\service\storage\Driver;
use app\common\service\storage\StorageConfigService;
use app\common\service\storage\UploadExtension;
use app\common\service\WorkspaceAssetService;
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
        $request=self::published($tenant,$turn['id'],$selection['id'],$selection['revision']);
        return self::snapshot($turn['id'], $request, $selection['slots'], $assets);
    }

    private static function published(int $tenant,string $kind,int $id,int $revision): array
    {
        $row=AppCaseService::detail($tenant, 'aigc_'.$kind, $id);
        if ((int)$row['status'] !== 1 || $row['media_type'] !== $kind || ($revision && $revision !== $row['generation_revision'])) {
            throw new InvalidArgumentException('模板已更新或下架，请重新选择');
        }
        return $row['generation_request'];
    }

    /** Load only the published slot identified by the client, never a caller-supplied URL. */
    public static function reference(int $tenant,int $user,string $key): array
    {
        if (!preg_match('/^case:(image|video):([1-9][0-9]{0,12}):([0-9]{1,12}):([0-7])$/D',$key,$match)) {
            throw new InvalidArgumentException('请重新选择模板素材');
        }
        [, $kind, $id, $revision, $index]=$match;
        AgentCapabilityCatalog::assertEntry($tenant,$user,'aigc_'.$kind);
        $request=self::published($tenant,$kind,(int)$id,(int)$revision);
        $asset=!empty($request['reference_assets']) ? ($request['reference_assets'][$index] ?? []) :
            ['uri'=>$request['reference_images'][$index] ?? '', 'type'=>'image'];
        if (empty($asset['uri']) || !in_array($asset['type'] ?? '', ['image','video','audio'],true)
            || !preg_match('~^(?:https?://|/?(?:uploads|resource|static)/)~i',$asset['uri'])
            || str_contains($asset['uri'],'..')) throw new InvalidArgumentException('模板原始素材不可用，请替换后再发送');
        if (empty($asset['storage_engine']) && !preg_match('~^https?://~i',$asset['uri'])) {
            $config=StorageConfigService::getEffectiveConfig($tenant);
            $asset['storage_scope']=$config['scope'];
            $asset['storage_engine']=is_file(public_path().ltrim($asset['uri'],'/')) ? 'local' : $config['default'];
            if ($asset['storage_engine']!=='local') $asset['storage_domain']=StorageConfigService::getStorageDomain($config);
        }
        if (!WorkspaceAssetService::isFileVisible($tenant,$user,$asset)) {
            // A published slot can outlive the publisher's personal library entry.
            // Keep the private receipt deleted and register a distinct, verified template object.
            try {
                $asset = self::copyPublishedSlot($tenant, (int)$id, $asset);
            } catch (\Exception $error) {
                OpenCallContext::rethrowLostAuthority($error);
                throw new InvalidArgumentException('模板素材读取失败，请重试或替换素材', 0, $error);
            }
        }
        return OpenAssets::registerReference($tenant,$user,$key,$asset);
    }

    private static function copyPublishedSlot(int $tenant, int $caseId, array $asset): array
    {
        return AgentMediaReader::withStorage($tenant, $asset, static function (string $path) use ($tenant, $caseId, $asset): array {
            $extensions = [
                'image' => ['jpg','png','gif','webp'],
                'video' => ['mp4','mov','webm'],
                'audio' => ['mp3','wav','ogg','flac','aac','m4a','opus'],
            ];
            $extension = UploadExtension::fromContent($path);
            if (!in_array($extension, $extensions[$asset['type']], true)) {
                throw new InvalidArgumentException('模板素材的内容与类型不符，请替换后再发送');
            }
            $source = $path . '.' . $extension;
            if (!rename($path, $source)) throw new \RuntimeException('模板素材读取失败，请重试');
            $checksum = hash_file('sha256', $source);
            $size = filesize($source);
            $config = StorageConfigService::getEffectiveConfig($tenant);
            $directory = 'uploads/agent_case/' . $tenant . '/' . $caseId;
            $name = 'asset-' . $caseId . '-' . $checksum . '.' . $extension;
            $driver = new Driver($config);
            $driver->setUploadFileByReal($source, $name);
            if (!$driver->uploadManaged($directory, $checksum, $size)) throw new \RuntimeException('模板素材保存失败，请重试');
            return [
                'uri' => $directory . '/' . $name, 'type' => $asset['type'],
                'name' => ($asset['name'] ?? '') ?: basename(parse_url($asset['uri'], PHP_URL_PATH)),
                'size' => $size, 'storage_scope' => $config['scope'], 'storage_engine' => $config['default'],
                'storage_domain' => StorageConfigService::getStorageDomain($config),
            ];
        });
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
        foreach (['ratio','duration','resolution','quality'] as $key) {
            $saved=$controls[$key] ?? ($key === 'resolution' ? $controls['quality'] ?? null : null);
            if (isset($inputs[$key], $saved) && strcasecmp((string)$saved,(string)$inputs[$key]) !== 0) $sameSpec=false;
        }
        if (!$sameSpec) unset($controls['market_sku_id']);
        unset($controls['ratio'],$controls['quality'],$controls['resolution'],$controls['duration']);
        if ($template['style'] !== '') $controls['style']=$template['style'];
        if ($template['tool'] === 'aigc_video') $controls['reference_assets']=$template['references'];
        return $controls;
    }
}
