<?php

namespace app\common\service\app\aigc_music_cover;

use app\common\model\app\aigc_music\AigcMusicAsset;
use app\common\service\app\aigc_music\AigcMusicAssetService;
use app\common\service\FileService;
use app\common\service\WorkspaceMediaPickerService;
use InvalidArgumentException;
use think\facade\Db;

final class AigcMusicCoverVoiceService
{
    private const TABLE = 'aigc_music_cover_voice';
    private const LIMIT = 3;

    public static function lists(int $tenantId, int $userId): array
    {
        $scope = self::owner($tenantId, $userId);
        $rows = Db::name(self::TABLE)->where($scope)->where('delete_time', 0)
            ->order('id', 'asc')->limit(self::LIMIT)->select()->toArray();
        return ['lists' => array_map(self::present(...), $rows), 'limit' => self::LIMIT];
    }

    public static function save(int $tenantId, int $userId, array $params): array
    {
        $scope = self::owner($tenantId, $userId);
        $name = trim((string)($params['name'] ?? ''));
        $description = trim((string)($params['description'] ?? ''));
        $requestId = (string)($params['request_id'] ?? '');
        $audioId = (int)($params['reference_asset_id'] ?? 0);
        $audioLibraryId = (string)($params['audio_library_id'] ?? '');
        $avatarLibraryId = (string)($params['avatar_library_id'] ?? '');
        if ($name === '' || mb_strlen($name) > 40 || mb_strlen($description) > 120) {
            throw new InvalidArgumentException('请填写有效的音色名称和描述');
        }
        if (!preg_match('/^[a-zA-Z0-9-]{1,64}$/D', $requestId)) {
            throw new InvalidArgumentException('音色保存请求无效');
        }
        if (($audioId > 0) === ($audioLibraryId !== '')) {
            throw new InvalidArgumentException('请选择一个参考音频');
        }

        return Db::transaction(function () use ($scope, $tenantId, $userId, $requestId, $name, $description, $audioId, $audioLibraryId, $avatarLibraryId) {
            // Serialize inserts for this account, including when the voice list is empty.
            if (!Db::name('user')->where(['tenant_id' => $tenantId, 'id' => $userId])->lock(true)->find()) {
                throw new InvalidArgumentException('请先登录');
            }
            $query = Db::name(self::TABLE)->where($scope);
            $existing = (clone $query)->where('request_id', $requestId)->find();
            if ($existing) {
                if ((int)$existing['delete_time'] > 0) {
                    throw new InvalidArgumentException('音色已移除');
                }
                return self::present($existing);
            }
            if ((clone $query)->where('delete_time', 0)->count() >= self::LIMIT) {
                throw new InvalidArgumentException('最多保存三个音色，请先移除一个音色');
            }
            $avatar = self::avatar($tenantId, $userId, $avatarLibraryId);
            if ($audioLibraryId !== '') {
                $audioId = (int)AigcMusicAssetService::referenceWorkspaceAudio(
                    $tenantId, $userId, $audioLibraryId, 'cover_reference'
                )['id'];
            }
            self::ownedAudio($scope, $audioId);

            $row = $scope + [
                'request_id' => $requestId,
                'name' => $name,
                'description' => $description,
                'reference_asset_id' => $audioId,
                'avatar_uri' => (string)($avatar['uri'] ?? ''),
                'avatar_storage_scope' => (string)($avatar['storage_scope'] ?? ''),
                'avatar_storage_engine' => (string)($avatar['storage_engine'] ?? ''),
                'avatar_storage_domain' => (string)($avatar['storage_domain'] ?? ''),
                'create_time' => time(),
                'delete_time' => 0,
            ];
            $row['id'] = Db::name(self::TABLE)->insertGetId($row);
            return self::present($row);
        });
    }

    public static function remove(int $tenantId, int $userId, int $id): void
    {
        Db::name(self::TABLE)->where(self::owner($tenantId, $userId))
            ->where('id', $id)->where('delete_time', 0)->update(['delete_time' => time()]);
    }

    public static function clearRecords(): void
    {
        Db::name(self::TABLE)->where('delete_time', 0)->update(['delete_time' => time()]);
    }

    public static function reference(int $tenantId, int $userId, int $id): array
    {
        $scope = self::owner($tenantId, $userId);
        $row = Db::name(self::TABLE)->where($scope)->where('id', $id)->where('delete_time', 0)->find();
        if (!$row) {
            throw new InvalidArgumentException('音色不存在或已移除');
        }
        return self::ownedAudio($scope, (int)$row['reference_asset_id']);
    }

    private static function owner(int $tenantId, int $userId): array
    {
        if ($tenantId < 1 || $userId < 1) {
            throw new InvalidArgumentException('请先登录');
        }
        return ['tenant_id' => $tenantId, 'user_id' => $userId];
    }

    private static function ownedAudio(array $scope, int $id): array
    {
        $asset = AigcMusicAsset::where($scope + [
            'id' => $id, 'asset_type' => 'cover_reference', 'status' => 1, 'delete_time' => 0,
        ])->findOrEmpty();
        if ($asset->isEmpty() || !$asset['uri'] || !$asset['storage_engine']) {
            throw new InvalidArgumentException('参考音频不存在或不可用');
        }
        if ((int)$asset['file_size'] > 50 * 1024 * 1024) {
            throw new InvalidArgumentException('请选择50MB以内的音频');
        }
        return $asset->toArray();
    }

    private static function avatar(int $tenantId, int $userId, string $id): array
    {
        if ($id === '') {
            return [];
        }
        $avatar = WorkspaceMediaPickerService::resolve($tenantId, $userId, $id);
        if ($avatar['type'] !== 'image' || !$avatar['uri'] || empty($avatar['storage_engine'])) {
            throw new InvalidArgumentException('请选择图片作为音色头像');
        }
        return $avatar;
    }

    private static function present(array $row): array
    {
        return [
            'id' => (int)$row['id'],
            'name' => $row['name'],
            'description' => $row['description'],
            'avatar_url' => $row['avatar_uri'] === '' ? '' : FileService::getFileUrlByStorage(
                $row['avatar_uri'], $row['avatar_storage_scope'], $row['avatar_storage_engine'], $row['avatar_storage_domain']
            ),
        ];
    }
}
