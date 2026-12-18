<?php

namespace app\common\service\storage;

use app\common\model\Config;
use app\common\model\TenantConfig;

class StorageSettingService
{
    public static function set(string $scope, ?int $tenantId, string $name, mixed $value): void
    {
        $payload = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : $value;
        $isTenantScope = $scope === StorageConfigService::SCOPE_TENANT || $scope === StorageConfigService::SCOPE_TENANT_TRANSFER;
        $type = $scope === StorageConfigService::SCOPE_TENANT_TRANSFER ? 'storage_transfer' : 'storage';
        $query = ['type' => $type, 'name' => $name];
        $data = ['type' => $type, 'name' => $name, 'value' => $payload];
        $model = $isTenantScope ? new TenantConfig() : new Config();
        if ($isTenantScope) {
            $query['tenant_id'] = $tenantId;
            $data['tenant_id'] = $tenantId;
        }
        $row = $model->where($query)->findOrEmpty();
        if ($row->isEmpty()) {
            $model->create($data);
        } else {
            $row->save(['value' => $payload]);
        }
        StorageConfigService::clearCache($tenantId);
    }
}

