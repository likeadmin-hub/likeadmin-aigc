<?php
declare(strict_types=1);

namespace app\common\service\power;

use app\common\model\TenantConfig;
use Exception;

/**
 * Per-tenant visibility and execution policy for third-party channel models.
 *
 * When disabled for a tenant, third-party models (channel_source === 'third_party')
 * are excluded from every tenant catalog, selector, official showcase, Open API
 * listing, and runtime execution without mutating saved tenant SKU prices.
 */
final class TenantModelPolicyService
{
    public const CONFIG_TYPE = 'power_market';
    public const CONFIG_KEY_THIRD_PARTY = 'third_party_models_enabled';

    public static function isThirdPartyEnabled(int $tenantId): bool
    {
        if ($tenantId <= 0) {
            return true;
        }
        $state = MarketCatalogReadScope::remember(
            'tenant_third_party_models:' . $tenantId,
            static function () use ($tenantId): array {
                $value = TenantConfig::where([
                    'tenant_id' => $tenantId,
                    'type' => self::CONFIG_TYPE,
                    'name' => self::CONFIG_KEY_THIRD_PARTY,
                ])->value('value');
                $enabled = $value === null || !in_array($value, ['0', 0, false, 'false'], true);
                return ['enabled' => $enabled];
            }
        );
        return (bool)($state['enabled'] ?? true);
    }

    /** @return array{third_party_models_enabled:int} */
    public static function settings(int $tenantId): array
    {
        return [
            self::CONFIG_KEY_THIRD_PARTY => self::isThirdPartyEnabled($tenantId) ? 1 : 0,
        ];
    }

    /** @return array{third_party_models_enabled:int} */
    public static function setThirdPartyEnabled(int $tenantId, bool $enabled): array
    {
        if ($tenantId <= 0) {
            throw new Exception('租户信息无效');
        }
        $value = $enabled ? '1' : '0';
        $row = TenantConfig::where([
            'tenant_id' => $tenantId,
            'type' => self::CONFIG_TYPE,
            'name' => self::CONFIG_KEY_THIRD_PARTY,
        ])->findOrEmpty();
        if ($row->isEmpty()) {
            TenantConfig::create([
                'tenant_id' => $tenantId,
                'type' => self::CONFIG_TYPE,
                'name' => self::CONFIG_KEY_THIRD_PARTY,
                'value' => $value,
            ]);
        } else {
            $row->value = $value;
            $row->save();
        }
        MarketCatalogReadScope::forget('tenant_third_party_models:' . $tenantId);
        return [
            self::CONFIG_KEY_THIRD_PARTY => $enabled ? 1 : 0,
        ];
    }

    public static function isThirdPartyProduct(array $product): bool
    {
        if (($product['resource_type'] ?? PowerMarketService::TYPE_MODEL) !== PowerMarketService::TYPE_MODEL) {
            return false;
        }
        if (isset($product['channel_source']) && in_array($product['channel_source'], ['official', 'third_party', 'unknown'], true)) {
            return $product['channel_source'] === 'third_party';
        }
        return MarketModelSource::product($product)['channel_source'] === 'third_party';
    }

    public static function isAllowedForTenant(int $tenantId, array $product): bool
    {
        if (self::isThirdPartyEnabled($tenantId)) {
            return true;
        }
        return !self::isThirdPartyProduct($product);
    }

    /**
     * @param array<int, array<string, mixed>> $products
     * @return array<int, array<string, mixed>>
     */
    public static function filterProducts(int $tenantId, array $products): array
    {
        if ($products === [] || self::isThirdPartyEnabled($tenantId)) {
            return $products;
        }
        return array_values(array_filter(
            $products,
            static fn(array $product): bool => !self::isThirdPartyProduct($product)
        ));
    }

    public static function assertAllowedForTenant(int $tenantId, array $product, string $message = '当前租户已关闭三方模型'): void
    {
        if (!self::isAllowedForTenant($tenantId, $product)) {
            throw new Exception($message);
        }
    }
}
