<?php

namespace app\common\service\ai;

use app\common\model\TenantConfig;
use app\common\service\storage\StorageConfigService;

/**
 * Result URLs are kept at the supplier by default. Workflow assets can pass
 * force=true because downstream generation must not depend on expiring URLs.
 */
class AiTaskResultStorageService
{
    public const CONFIG_TYPE = 'ai_task';
    public const CONFIG_NAME = 'result_transfer_enabled';
    public const CONFIG_STORAGE_MODE = 'result_transfer_storage_mode';
    public const CONFIG_STORAGE_ENGINE = 'result_transfer_storage_engine';

    public const MODE_DEFAULT = 'default';
    public const MODE_DEDICATED = 'dedicated';

    public static function transferEnabled(int $tenantId, bool $force = false): bool
    {
        if ($force) {
            return true;
        }
        $value = self::readTenantConfig($tenantId, self::CONFIG_NAME);
        if ($value === null) {
            return false;
        }
        $decoded = json_decode((string)$value, true);
        return $decoded === true || $decoded === 1 || $value === '1' || $value === 1;
    }

    public static function setTransferEnabled(int $tenantId, bool $enabled): void
    {
        self::writeTenantConfig($tenantId, self::CONFIG_NAME, $enabled ? '1' : '0');
    }

    public static function storageMode(int $tenantId): string
    {
        $value = trim((string)(self::readTenantConfig($tenantId, self::CONFIG_STORAGE_MODE) ?? ''));
        return $value === self::MODE_DEDICATED ? self::MODE_DEDICATED : self::MODE_DEFAULT;
    }

    public static function storageEngine(int $tenantId): string
    {
        $value = strtolower(trim((string)(self::readTenantConfig($tenantId, self::CONFIG_STORAGE_ENGINE) ?? '')));
        return in_array($value, ['local', 'qiniu', 'aliyun', 'qcloud'], true) ? $value : '';
    }

    public static function setStorageSelection(int $tenantId, string $mode, string $engine = ''): void
    {
        $normalizedMode = $mode === self::MODE_DEDICATED ? self::MODE_DEDICATED : self::MODE_DEFAULT;
        $normalizedEngine = $normalizedMode === self::MODE_DEDICATED
            ? strtolower(trim($engine))
            : '';
        self::writeTenantConfig($tenantId, self::CONFIG_STORAGE_MODE, $normalizedMode);
        self::writeTenantConfig($tenantId, self::CONFIG_STORAGE_ENGINE, $normalizedEngine);
    }

    /**
     * Resolves the storage configuration for AI task result transfers.
     * Uses the tenant's dedicated transfer storage when transfer is enabled
     * and configured to use dedicated storage; otherwise falls back cleanly to
     * the tenant's normal effective storage.
     */
    public static function resolveStorageConfig(int $tenantId): array
    {
        if ($tenantId > 0 && self::transferEnabled($tenantId) && self::storageMode($tenantId) === self::MODE_DEDICATED) {
            $engine = self::storageEngine($tenantId);
            if ($engine !== '') {
                try {
                    return StorageConfigService::getConfiguredTransferStorageConfig($tenantId, $engine);
                } catch (\Throwable) {
                    // Fall through to active dedicated transfer config or default storage.
                }
            }
            $dedicated = StorageConfigService::getTransferEffectiveConfig($tenantId);
            if ($dedicated !== null) {
                return $dedicated;
            }
        }
        return StorageConfigService::getEffectiveConfig($tenantId);
    }

    private static function readTenantConfig(int $tenantId, string $name): mixed
    {
        return TenantConfig::where([
            'tenant_id' => $tenantId,
            'type' => self::CONFIG_TYPE,
            'name' => $name,
        ])->value('value');
    }

    private static function writeTenantConfig(int $tenantId, string $name, string $value): void
    {
        $now = time();
        $row = TenantConfig::where([
            'tenant_id' => $tenantId,
            'type' => self::CONFIG_TYPE,
            'name' => $name,
        ])->findOrEmpty();
        if ($row->isEmpty()) {
            TenantConfig::create([
                'tenant_id' => $tenantId,
                'type' => self::CONFIG_TYPE,
                'name' => $name,
                'value' => $value,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            return;
        }
        $row->save(['value' => $value, 'update_time' => $now]);
    }
}
