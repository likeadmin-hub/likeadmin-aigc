<?php

namespace app\tenantapi\controller\setting;

use app\common\model\TenantConfig;
use app\common\model\tenant\Tenant;
use app\common\service\storage\StorageConfigService;
use app\common\service\storage\StorageSettingService;
use app\common\service\ai\AiTaskResultStorageService;
use app\tenantapi\controller\BaseAdminController;

class StorageController extends BaseAdminController
{
    private const ENGINES = ['local', 'qiniu', 'aliyun', 'qcloud'];

    public function lists()
    {
        // When tenant custom storage is disabled, the tenant still uses the
        // platform storage. The settings page must read the same effective
        // config as UploadService instead of the stale tenant config.
        $effective = StorageConfigService::getEffectiveConfig($this->tenantId);
        $default = (string)($effective['default'] ?? 'local');
        $enabled = $default !== 'local' || (int)$this->getConfig('enable', 0) === 1;
        $allowCustom = $this->allowCustomStorage();
        // A tenant-local restriction must not hide the platform's local
        // engine when the tenant is using platform storage.
        $allowLocalStorage = $allowCustom
            ? $this->allowLocalStorage()
            : $default === 'local';
        $lists = [
            ['name' => '七牛云存储', 'path' => '存储在七牛云，请前往七牛云开通存储服务', 'engine' => 'qiniu', 'status' => $enabled && $default === 'qiniu' ? 1 : 0],
            ['name' => '阿里云OSS', 'path' => '存储在阿里云，请前往阿里云开通存储服务', 'engine' => 'aliyun', 'status' => $enabled && $default === 'aliyun' ? 1 : 0],
            ['name' => '腾讯云COS', 'path' => '存储在腾讯云，请前往腾讯云开通存储服务', 'engine' => 'qcloud', 'status' => $enabled && $default === 'qcloud' ? 1 : 0],
        ];
        if ($allowLocalStorage) {
            array_unshift($lists, ['name' => '本地存储', 'path' => '存储在本地服务器', 'engine' => 'local', 'status' => $enabled && $default === 'local' ? 1 : 0]);
        }

        $transferDefault = strtolower(trim((string)$this->getConfig('default', '', 'storage_transfer')));
        $transferEnabled = (int)$this->getConfig('enable', 0, 'storage_transfer') === 1 && $transferDefault !== '';
        $transferAllowLocal = $allowCustom && $this->allowLocalStorage();
        $transferLists = [];
        $transferCandidates = [
            ['name' => '本地存储', 'path' => '任务结果转存至本地服务器', 'engine' => 'local'],
            ['name' => '七牛云存储', 'path' => '任务结果独立转存至七牛云存储空间', 'engine' => 'qiniu'],
            ['name' => '阿里云OSS', 'path' => '任务结果独立转存至阿里云OSS存储空间', 'engine' => 'aliyun'],
            ['name' => '腾讯云COS', 'path' => '任务结果独立转存至腾讯云COS存储空间', 'engine' => 'qcloud'],
        ];
        foreach ($transferCandidates as $item) {
            $engine = $item['engine'];
            if ($engine === 'local' && !$transferAllowLocal) {
                continue;
            }
            $engineConfig = $engine === 'local' ? [] : (array)$this->getConfig($engine, [], 'storage_transfer');
            $configured = $allowCustom && StorageConfigService::isTransferEngineConfigured($this->tenantId, $engine);
            $transferLists[] = $item + [
                'status' => $allowCustom && $transferEnabled && $transferDefault === $engine && $configured ? 1 : 0,
                'configured' => $configured ? 1 : 0,
                'domain' => $engine === 'local' ? '' : trim((string)($engineConfig['domain'] ?? '')),
                'bucket' => $engine === 'local' ? '' : trim((string)($engineConfig['bucket'] ?? '')),
            ];
        }

        $selectedTransferEngine = AiTaskResultStorageService::storageEngine($this->tenantId);
        if ($selectedTransferEngine === '' && $transferEnabled) {
            $selectedTransferEngine = $transferDefault;
        }

        return $this->success('获取成功', [
            'allow_custom_storage' => $allowCustom,
            'allow_local_storage' => $allowLocalStorage,
            'result_transfer_enabled' => AiTaskResultStorageService::transferEnabled($this->tenantId) ? 1 : 0,
            'result_transfer_storage_mode' => AiTaskResultStorageService::storageMode($this->tenantId),
            'result_transfer_storage_engine' => $selectedTransferEngine,
            'builtin_media' => \app\common\service\storage\TenantBuiltinMedia::status($this->tenantId),
            'lists' => $lists,
            'transfer_lists' => $transferLists,
        ]);
    }

    public function detail()
    {
        $scene = $this->resolveScene((string)$this->request->get('scene', 'default'));
        $engine = strtolower(trim((string)$this->request->get('engine', 'local')));
        if (!in_array($engine, self::ENGINES, true)) {
            return $this->fail('不支持的存储方式');
        }

        if ($scene === 'transfer') {
            if ($engine === 'local' && $this->allowCustomStorage() && !$this->allowLocalStorage()) {
                return $this->fail('平台未允许该租户使用本地存储');
            }
            $default = strtolower(trim((string)$this->getConfig('default', '', 'storage_transfer')));
            $enabled = (int)$this->getConfig('enable', 0, 'storage_transfer') === 1;
            $config = $engine === 'local' ? [] : (array)$this->getConfig($engine, [], 'storage_transfer');
            $config['status'] = $enabled && $engine === $default ? 1 : 0;
            $config['enable'] = $enabled ? 1 : 0;
            $config['allow_custom_storage'] = $this->allowCustomStorage();
            $config['allow_local_storage'] = $this->allowLocalStorage();
            $config['scene'] = 'transfer';
            return $this->success('获取成功', $config);
        }

        $effective = StorageConfigService::getEffectiveConfig($this->tenantId);
        if (!$this->allowCustomStorage()) {
            $effectiveEngine = (string)($effective['default'] ?? 'local');
            if ($engine !== $effectiveEngine) {
                $engine = $effectiveEngine;
            }
        }
        if ($engine === 'local' && $this->allowCustomStorage() && !$this->allowLocalStorage()) {
            return $this->fail('平台未允许该租户使用本地存储');
        }
        $default = (string)($effective['default'] ?? 'local');
        $enabled = $default !== 'local' || (int)$this->getConfig('enable', 0) === 1;
        $config = $engine === 'local'
            ? []
            : (array)(($effective['engine'][$engine] ?? null) ?: ($this->allowCustomStorage() ? $this->getConfig($engine, [], 'storage') : []));
        $config['status'] = $enabled && $engine === $default ? 1 : 0;
        $config['enable'] = $enabled ? 1 : 0;
        $config['allow_custom_storage'] = $this->allowCustomStorage();
        $config['allow_local_storage'] = $this->allowLocalStorage();
        $config['scene'] = 'default';
        return $this->success('获取成功', $config);
    }

    public function setup()
    {
        $params = $this->request->post();
        if (
            array_key_exists('result_transfer_enabled', $params)
            || array_key_exists('result_transfer_storage_mode', $params)
            || array_key_exists('result_transfer_storage_engine', $params)
        ) {
            return $this->setupResultTransfer($params);
        }

        if (!$this->allowCustomStorage()) {
            return $this->fail('平台未允许该租户自定义存储');
        }

        $scene = $this->resolveScene((string)($params['scene'] ?? 'default'));
        $engine = strtolower(trim((string)($params['engine'] ?? 'local')));
        if (!in_array($engine, self::ENGINES, true)) {
            return $this->fail('不支持的存储方式');
        }
        $enabled = (int)($params['status'] ?? 0) === 1;
        if ($engine === 'local' && $enabled && !$this->allowLocalStorage()) {
            return $this->fail('平台未允许该租户使用本地存储');
        }

        if ($scene === 'transfer') {
            return $this->setupTransferStorageEngine($engine, $enabled, $params);
        }

        StorageSettingService::set(StorageConfigService::SCOPE_TENANT, $this->tenantId, 'enable', $enabled ? 1 : 0);
        StorageSettingService::set(StorageConfigService::SCOPE_TENANT, $this->tenantId, 'default', $enabled ? $engine : 'local');
        if ($engine !== 'local') {
            StorageSettingService::set(StorageConfigService::SCOPE_TENANT, $this->tenantId, $engine, [
                'bucket' => trim((string)($params['bucket'] ?? '')),
                'region' => trim((string)($params['region'] ?? '')),
                'access_key' => trim((string)($params['access_key'] ?? '')),
                'secret_key' => trim((string)($params['secret_key'] ?? '')),
                'domain' => trim((string)($params['domain'] ?? '')),
                'private_access' => !empty($params['private_access']),
            ]);
        }
        StorageConfigService::clearCache($this->tenantId);
        return $this->success('配置成功', [], 1, 1);
    }

    public function change()
    {
        if (!$this->allowCustomStorage()) {
            return $this->fail('平台未允许该租户自定义存储');
        }
        $scene = $this->resolveScene((string)$this->request->post('scene', 'default'));
        $engine = strtolower(trim((string)$this->request->post('engine', 'local')));
        if (!in_array($engine, self::ENGINES, true)) {
            return $this->fail('不支持的存储方式');
        }
        if ($engine === 'local' && !$this->allowLocalStorage()) {
            return $this->fail('平台未允许该租户使用本地存储');
        }

        if ($scene === 'transfer') {
            $default = strtolower(trim((string)$this->getConfig('default', '', 'storage_transfer')));
            $currentlyEnabled = (int)$this->getConfig('enable', 0, 'storage_transfer') === 1;
            $turnOff = $currentlyEnabled && $default === $engine;
            if (!$turnOff) {
                try {
                    StorageConfigService::getConfiguredTransferStorageConfig($this->tenantId, $engine);
                } catch (\InvalidArgumentException $e) {
                    return $this->fail($e->getMessage());
                }
                StorageSettingService::set(StorageConfigService::SCOPE_TENANT_TRANSFER, $this->tenantId, 'enable', 1);
                StorageSettingService::set(StorageConfigService::SCOPE_TENANT_TRANSFER, $this->tenantId, 'default', $engine);
                if (AiTaskResultStorageService::storageMode($this->tenantId) === AiTaskResultStorageService::MODE_DEDICATED) {
                    AiTaskResultStorageService::setStorageSelection($this->tenantId, AiTaskResultStorageService::MODE_DEDICATED, $engine);
                }
            } else {
                StorageSettingService::set(StorageConfigService::SCOPE_TENANT_TRANSFER, $this->tenantId, 'enable', 0);
                StorageSettingService::set(StorageConfigService::SCOPE_TENANT_TRANSFER, $this->tenantId, 'default', '');
                if (AiTaskResultStorageService::storageMode($this->tenantId) === AiTaskResultStorageService::MODE_DEDICATED) {
                    AiTaskResultStorageService::setStorageSelection($this->tenantId, AiTaskResultStorageService::MODE_DEFAULT, '');
                }
            }
            StorageConfigService::clearCache($this->tenantId);
            return $this->success('切换成功', [], 1, 1);
        }

        $default = $this->getConfig('default', 'local');
        $turnOff = $default === $engine;
        StorageSettingService::set(StorageConfigService::SCOPE_TENANT, $this->tenantId, 'enable', $turnOff && !$this->allowLocalStorage() ? 0 : 1);
        StorageSettingService::set(StorageConfigService::SCOPE_TENANT, $this->tenantId, 'default', $turnOff ? 'local' : $engine);
        StorageConfigService::clearCache($this->tenantId);
        return $this->success('切换成功', [], 1, 1);
    }

    private function setupResultTransfer(array $params)
    {
        $hasMode = array_key_exists('result_transfer_storage_mode', $params);
        $hasEngine = array_key_exists('result_transfer_storage_engine', $params);
        if ($hasMode || $hasEngine) {
            $mode = $hasMode
                ? trim((string)$params['result_transfer_storage_mode'])
                : AiTaskResultStorageService::storageMode($this->tenantId);
            if (!in_array($mode, [AiTaskResultStorageService::MODE_DEFAULT, AiTaskResultStorageService::MODE_DEDICATED], true)) {
                return $this->fail('不支持的转存存储模式');
            }
            if ($mode === AiTaskResultStorageService::MODE_DEDICATED) {
                if (!$this->allowCustomStorage()) {
                    return $this->fail('平台未允许该租户自定义存储');
                }
                $engine = $hasEngine
                    ? strtolower(trim((string)$params['result_transfer_storage_engine']))
                    : AiTaskResultStorageService::storageEngine($this->tenantId);
                if ($engine === '') {
                    $engine = strtolower(trim((string)$this->getConfig('default', '', 'storage_transfer')));
                }
                if ($engine === '') {
                    return $this->fail('请先配置并选择一个专属转存存储');
                }
                try {
                    StorageConfigService::getConfiguredTransferStorageConfig($this->tenantId, $engine);
                } catch (\InvalidArgumentException $e) {
                    return $this->fail($e->getMessage());
                }
                StorageSettingService::set(StorageConfigService::SCOPE_TENANT_TRANSFER, $this->tenantId, 'enable', 1);
                StorageSettingService::set(StorageConfigService::SCOPE_TENANT_TRANSFER, $this->tenantId, 'default', $engine);
                AiTaskResultStorageService::setStorageSelection($this->tenantId, AiTaskResultStorageService::MODE_DEDICATED, $engine);
            } else {
                AiTaskResultStorageService::setStorageSelection($this->tenantId, AiTaskResultStorageService::MODE_DEFAULT, '');
            }
        }

        if (array_key_exists('result_transfer_enabled', $params)) {
            AiTaskResultStorageService::setTransferEnabled(
                $this->tenantId,
                (int)$params['result_transfer_enabled'] === 1
            );
        }

        StorageConfigService::clearCache($this->tenantId);
        return $this->success('配置成功', [], 1, 1);
    }

    private function setupTransferStorageEngine(string $engine, bool $enabled, array $params)
    {
        if ($engine !== 'local') {
            $payload = [
                'bucket' => trim((string)($params['bucket'] ?? '')),
                'region' => trim((string)($params['region'] ?? '')),
                'access_key' => trim((string)($params['access_key'] ?? '')),
                'secret_key' => trim((string)($params['secret_key'] ?? '')),
                'domain' => trim((string)($params['domain'] ?? '')),
                'private_access' => !empty($params['private_access']),
            ];
            if ($enabled && !StorageConfigService::validateEngineConfig($engine, $payload)) {
                return $this->fail('请填写完整的专属转存存储参数');
            }
            StorageSettingService::set(StorageConfigService::SCOPE_TENANT_TRANSFER, $this->tenantId, $engine, $payload);
        }

        $currentDefault = strtolower(trim((string)$this->getConfig('default', '', 'storage_transfer')));
        if ($enabled) {
            StorageSettingService::set(StorageConfigService::SCOPE_TENANT_TRANSFER, $this->tenantId, 'enable', 1);
            StorageSettingService::set(StorageConfigService::SCOPE_TENANT_TRANSFER, $this->tenantId, 'default', $engine);
            if (AiTaskResultStorageService::storageMode($this->tenantId) === AiTaskResultStorageService::MODE_DEDICATED) {
                AiTaskResultStorageService::setStorageSelection($this->tenantId, AiTaskResultStorageService::MODE_DEDICATED, $engine);
            }
        } elseif ($currentDefault === $engine) {
            StorageSettingService::set(StorageConfigService::SCOPE_TENANT_TRANSFER, $this->tenantId, 'enable', 0);
            StorageSettingService::set(StorageConfigService::SCOPE_TENANT_TRANSFER, $this->tenantId, 'default', '');
            if (
                AiTaskResultStorageService::storageMode($this->tenantId) === AiTaskResultStorageService::MODE_DEDICATED
                && AiTaskResultStorageService::storageEngine($this->tenantId) === $engine
            ) {
                AiTaskResultStorageService::setStorageSelection($this->tenantId, AiTaskResultStorageService::MODE_DEFAULT, '');
            }
        }

        StorageConfigService::clearCache($this->tenantId);
        return $this->success('配置成功', [], 1, 1);
    }

    private function resolveScene(string $scene): string
    {
        return strtolower(trim($scene)) === 'transfer' ? 'transfer' : 'default';
    }

    private function allowCustomStorage(): bool
    {
        return (int)Tenant::where('id', $this->tenantId)->value('allow_custom_storage') === 1;
    }

    private function allowLocalStorage(): bool
    {
        return (int)Tenant::where('id', $this->tenantId)->value('allow_local_storage') === 1;
    }

    private function getConfig(string $name, mixed $default, string $type = 'storage')
    {
        $value = TenantConfig::where(['tenant_id' => $this->tenantId, 'type' => $type, 'name' => $name])->value('value');
        if ($value === null) {
            return $default;
        }
        $json = json_decode($value, true);
        return json_last_error() === JSON_ERROR_NONE ? $json : $value;
    }
}
