<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use app\common\enum\FileEnum;
use app\common\service\FileService;
use InvalidArgumentException;
use think\facade\Db;

final class CaseRemixReferences
{
    private const MAX_REFERENCES = 100;
    private const PURPOSES = [
        'product' => '商品或服装外观',
        'wardrobe' => '服装款式、材质和颜色',
        'model' => '模特或人物外观',
        'character' => '主角外观',
        'second_model' => '第二个角色',
        'detail' => '主体细节',
        'source' => '用于继续编辑的底图',
    ];
    private const LEGACY_ROLES = [
        'product' => 'reference_file_id',
        'model' => 'model_reference_file_id',
        'second_model' => 'second_model_reference_file_id',
    ];

    public static function fileIds(array $keys): array
    {
        $ids = [];
        foreach ($keys as $key) {
            if (is_string($key) && preg_match('/^file:([1-9]\d*)$/D', $key, $match)) {
                $ids[] = (int)$match[1];
            }
        }
        return $ids;
    }

    public static function files(int $tenant, array $ids): array
    {
        return $ids ? Db::name('tenant_file')->where(['tenant_id' => $tenant, 'source' => FileEnum::SOURCE_ADMIN])
            ->whereIn('id', $ids)->whereRaw('(delete_time IS NULL OR delete_time = 0)')
            ->column('uri,type,name,storage_scope,storage_engine,storage_domain', 'id') : [];
    }

    public static function save(int $tenant, mixed $keys, array $builtin, string $kind): array
    {
        if (!is_array($keys) || !array_is_list($keys) || count($keys) > self::MAX_REFERENCES) {
            throw new InvalidArgumentException('请核对默认参考素材');
        }
        foreach ($keys as $key) {
            if (!is_string($key) || strlen($key) > 50) throw new InvalidArgumentException('请核对默认参考素材');
        }
        if (count(array_unique($keys)) !== count($keys)) throw new InvalidArgumentException('默认参考素材重复');
        $files = self::files($tenant, self::fileIds($keys));
        foreach ($keys as $key) {
            $media = self::media($key, $builtin, $files);
            if ($media === null || ($kind === 'image' && $media['type'] !== 'image')) {
                throw new InvalidArgumentException($kind === 'image' ? '请选择本站素材库中的图片' : '请选择本站素材库中的图片、视频或音频');
            }
        }
        return $keys;
    }

    public static function savedPurposes(mixed $roles, array $keys): array
    {
        if (!is_array($roles)) throw new InvalidArgumentException('请核对素材用途');
        foreach ($roles as $key => $role) {
            if (!in_array($key, $keys, true) || !self::validPurpose($role)) {
                throw new InvalidArgumentException('请核对素材用途');
            }
        }
        return $roles;
    }

    public static function validPurpose(mixed $role): bool
    {
        return is_string($role) && ($role === '' || isset(self::PURPOSES[$role]));
    }

    public static function purposeGuidance(array $roles, array $assets, int $fixedImages): string
    {
        $counts = ['image' => $fixedImages, 'video' => 0, 'audio' => 0];
        $labels = ['image' => '图', 'video' => '视频', 'audio' => '音频'];
        $lines = $fixedImages ? ['图1：模板固定底图'] : [];
        foreach ($assets as $index => $asset) {
            $type = $asset['type'];
            $counts[$type]++;
            $role = $roles[$index];
            $lines[] = $labels[$type].$counts[$type].'：'.(self::PURPOSES[$role] ?? '通用参考');
        }
        return "\n\n本次实际提交的素材与用户描述优先。按下列对应关系解释分镜中的素材编号。缺少特定用途的素材时，按本次描述和已有素材调整。".($lines ? "\n".implode("\n", $lines) : '');
    }

    public static function resolve(int $tenant, array $row, array $builtin, ?array $files = null): array
    {
        // An explicitly empty list means the tenant has removed all sample inputs.
        $legacy = self::legacyPurposes($row, $builtin);
        $keys = $row['default_reference_keys'] ?? array_keys($legacy);
        $roles = ($row['default_reference_roles'] ?? []) + $legacy;
        $files ??= self::files($tenant, self::fileIds($keys));
        $result = [];
        foreach ($keys as $key) {
            $asset = self::media($key, $builtin, $files);
            if ($asset === null || ($row['kind'] === 'image' && $asset['type'] !== 'image')) continue;
            $url = FileService::getFileUrlByStorage($asset['uri'], $asset['storage_scope'], $asset['storage_engine'], $asset['storage_domain'], $tenant);
            $result[] = ['key' => $key, 'type' => $asset['type'], 'url' => $url, 'name' => $asset['name'] ?? '', 'role' => $roles[$key] ?? ''];
        }
        return $result;
    }

    public static function bind(int $tenant, array $row, array $builtin, mixed $assets, mixed $keys): array
    {
        if (!is_array($assets) || !array_is_list($assets) || !is_array($keys) || !array_is_list($keys)
            || count($assets) !== count($keys) || count($assets) > self::MAX_REFERENCES) {
            throw new InvalidArgumentException('请核对参考素材');
        }
        $defaults = array_filter($keys, static fn($key) => $key !== '');
        $available = $defaults ? array_column(self::resolve($tenant, $row, $builtin), null, 'key') : [];
        foreach ($assets as $index => &$asset) {
            $key = $keys[$index];
            if (!is_array($asset) || !is_string($key) || !in_array($asset['type'] ?? '', ['image', 'video', 'audio'], true)) {
                throw new InvalidArgumentException('请核对参考素材');
            }
            if ($key === '') continue;
            $media = $available[$key] ?? null;
            if ($media === null || ($asset['type'] ?? '') !== $media['type']) {
                throw new InvalidArgumentException('模板参考素材已更新或失效，请重新选择');
            }
            $asset['uri'] = $asset['url'] = $media['url'];
        }
        return $assets;
    }

    private static function legacyPurposes(array $row, array $builtin): array
    {
        $keys = [];
        $profile = $row['reference_profile'] ?? '';
        foreach (self::LEGACY_ROLES as $role => $field) {
            if ($role === 'second_model' && $profile !== TwoCatsRecipe::PROFILE) continue;
            $builtinRole = $role === 'model' && $profile === ProductDetailReferences::PROFILE ? 'detail' : $role;
            if ($builtinRole === 'detail' && !empty($row['reference_file_id']) && empty($row[$field])) continue;
            $purpose = $role === 'product' ? match (true) {
                !empty($row['uses_original_photo']) => 'source',
                $profile === CaseRemixReferenceRecipe::CHARACTER_PROFILE => 'character',
                $profile === CaseRemixReferenceRecipe::OUTFIT_POSTER_PROFILE,
                $row['id'] === GarmentTryOnRecipe::UNBOXING_ID => 'wardrobe',
                default => 'product',
            } : $builtinRole;
            if (!empty($row[$field])) $keys['file:'.$row[$field]] ??= $purpose;
            elseif (isset($builtin[$builtinRole])) $keys['builtin:'.$builtinRole] = $purpose;
        }
        return $keys;
    }

    private static function media(string $key, array $builtin, array $files): ?array
    {
        if (preg_match('/^file:([1-9]\d*)$/D', $key, $match)) {
            $file = $files[(int)$match[1]] ?? null;
            if ($file === null) return null;
            $extension = strtolower(pathinfo((string)parse_url($file['uri'], PHP_URL_PATH), PATHINFO_EXTENSION));
            $file['type'] = match ((int)$file['type']) {
                FileEnum::IMAGE_TYPE => 'image',
                FileEnum::VIDEO_TYPE => 'video',
                FileEnum::FILE_TYPE => match ($extension) {
                    'mp3', 'wav', 'm4a', 'ogg', 'opus', 'aac', 'flac' => 'audio',
                    'webm', 'mov', 'm4v' => 'video',
                    default => '',
                },
                default => '',
            };
            return $file['type'] === '' ? null : $file;
        }
        if (str_starts_with($key, 'builtin:')) {
            $role = substr($key, 8);
            if ($role === 'detail' || isset(self::LEGACY_ROLES[$role])) return $builtin[$role] ?? null;
        }
        return null;
    }
}
