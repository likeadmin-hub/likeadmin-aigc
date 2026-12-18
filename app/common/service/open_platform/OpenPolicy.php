<?php
namespace app\common\service\open_platform;

/** Pure protocol/security rules; no DB or request globals. */
final class OpenPolicy
{
    /** Open Platform currently exposes Model APIs only; Tool and App APIs remain closed. */
    public const MODEL_API_ONLY = true;
    public const HIDDEN_TOOL_DOC_SLUGS = ['open-platform-image-tools', 'open-platform-music-tools'];

    public static function isToolOrAppPath(string $path): bool
    {
        return $path === '/api/v1/tools'
            || str_starts_with($path, '/api/v1/tools/')
            || $path === '/api/v1/apps'
            || str_starts_with($path, '/api/v1/apps/');
    }

    public static function isRestrictedContract(array $row, ?array $modelProductIds = null): bool
    {
        if (!self::MODEL_API_ONLY) return false;
        if (($row['kind'] ?? '') === 'tool') return true;
        if (self::isToolOrAppPath((string)($row['path'] ?? ''))) return true;
        $productId = (int)($row['product_id'] ?? 0);
        if ($modelProductIds !== null && ($row['kind'] ?? '') === 'market' && $productId > 0 && !isset($modelProductIds[$productId])) {
            return true;
        }
        return false;
    }

    public static function isHiddenDocumentSlug(string $slug): bool
    {
        return self::MODEL_API_ONLY && in_array($slug, self::HIDDEN_TOOL_DOC_SLUGS, true);
    }

    public static function matches(string $template, string $path): ?array
    {
        $names = [];
        $pattern = preg_replace_callback('/\\\{([a-z_]+)\\\}/', static function ($m) use (&$names) { $names[] = $m[1]; return '([^/]+)'; }, preg_quote($template, '#'));
        if (!preg_match('#^' . $pattern . '$#D', $path, $m)) return null;
        array_shift($m);
        foreach ($m as $v) if (preg_match('/[%\\\\\x00-\x20]/', $v) || in_array($v, ['.', '..'], true)) return null;
        return array_combine($names, $m) ?: [];
    }
    public static function fingerprint(array $params): string
    {
        $sort = static function ($value) use (&$sort) { $object=$value instanceof \stdClass;if($object)$value=(array)$value;if (!is_array($value)) return $value; if (!array_is_list($value)) ksort($value); foreach ($value as &$v) $v = $sort($v); return $object?(object)$value:$value; };
        return hash('sha256', json_encode($sort($params), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }
    public static function ipAllowed(string $ip, array $ranges): bool
    {
        if (!$ranges) return true;
        $address = @inet_pton($ip); if ($address === false) return false;
        foreach ($ranges as $range) {
            [$network, $bits] = array_pad(explode('/', (string)$range, 2), 2, null);
            $packed = @inet_pton($network); if ($packed === false || strlen($packed) !== strlen($address)) continue;
            $bits = $bits === null ? strlen($packed) * 8 : (ctype_digit($bits) ? (int)$bits : -1);
            if ($bits < 0 || $bits > strlen($packed) * 8) continue;
            $bytes = intdiv($bits, 8); $tail = $bits % 8;
            if (substr($address, 0, $bytes) === substr($packed, 0, $bytes) && (!$tail || ((ord($address[$bytes]) ^ ord($packed[$bytes])) & (255 << (8-$tail))) === 0)) return true;
        }
        return false;
    }
    public static function isPublicIp(string $ip): bool
    {
        if (str_contains($ip, "\0")) return false;
        $packed = @inet_pton($ip);
        if ($packed === false) return false;
        // Compare binary identities: expanded and hexadecimal mapped forms must
        // inherit exactly the same restrictions as their embedded IPv4 address.
        if (strlen($packed) === 16 && substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff") {
            return self::isPublicIp(inet_ntop(substr($packed, 12)));
        }
        // Keep all existing PHP exclusions, then close its special-use gaps.
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) return false;
        if (strlen($packed) === 4) {
            return !self::ipAllowed($ip, [
                '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8',
                '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24',
                '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24',
                '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
                // Cloud platform virtual-service endpoint; not an ordinary remote asset host.
                '168.63.129.16/32',
            ]);
        }
        // Support native global unicast only (IANA special-purpose registries).
        // This also rejects local, multicast, discard and translation prefixes;
        // Teredo/6to4 cannot conceal an embedded private IPv4 destination.
        return self::ipAllowed($ip, ['2000::/3']) && !self::ipAllowed($ip, [
            '2001::/23', '2001:db8::/32', '2002::/16', '3fff::/20',
        ]);
    }
    public const CALLBACK_FIELDS = ['callback_url'=>true,'callbackUrl'=>true,'webhook_url'=>true,'webhookUrl'=>true];

    public static function assertCallbackHeader(array $params): void
    {
        if (array_intersect_key($params, self::CALLBACK_FIELDS)) {
            throw new OpenException('invalid_callback','请通过 X-Open-Callback-URL 设置客户通知地址');
        }
    }

    public static function validateInput(array $input, int $depth = 0): void
    {
        if ($depth > 32 || count($input) > 10000) throw new \InvalidArgumentException('请求结构超出限制');
        $blocked = ['tenant_id','user_id','admin_id','price_snapshot','billing_override','tenant_cost_points','user_charge_points','upstream_url','upstream_api_key','runtime_adapter','executor','provider_config','source_app_code','business_table','business_id','parent_task_id','tenantid','userid','app_code'];
        foreach ($input as $key => $value) {
            if($depth===0&&is_string($key)&&str_starts_with($key,'_'))throw new \InvalidArgumentException('请求包含内部控制字段');
            if($depth===0&&$key==='source_app'&&in_array($value,['aigc_short_drama','aigc_canvas','aigc_geo'],true))throw new \InvalidArgumentException('该工作室流程不对外开放');
            if (is_string($key) && ($depth === 0 && in_array(strtolower($key), $blocked, true) || str_starts_with($key, '_billing') || $key === '_user_id' || str_starts_with($key,'_open_platform'))) throw new \InvalidArgumentException('请求包含平台内部字段');
            if (is_array($value)||$value instanceof \stdClass) self::validateInput((array)$value, $depth + 1);
        }
    }
    public static function publicData(array $data): array
    {
        $hidden = ['config_json','prompt_template','system_prompt','tenant_id','user_id','tenant_override_id','cost_source_url','supply_markup','standard_price','pricing_rules','price_rule','tenant_price_rule','image_item_pricing','token_pricing','api_key','active_api_key','license_key','secret','secret_key','access_key','password','token','authorization','provider_params_json','pricing_snapshot','market_snapshot','price_snapshot','upstream_price','platform_price','platform_unit_cost','tenant_cost_points','tenant_cost','tenant_unit_points','tenant_unit_cost','cost_points','reserved_tenant_cost','actual_tenant_cost','point_balance','source_blob','key_hash','actual_tenant','budget_tenant','tenant_price','platform_sale_points','gross_margin_points','user_point_sn','tenant_point_sn'];
        foreach ($data as $key => &$value) {
            if (in_array(strtolower((string)$key), $hidden, true) || str_ends_with((string)$key, '_secret') || str_contains((string)$key, 'credential') || str_starts_with((string)$key,'_open_platform') || preg_match('/^(?:reserved_|actual_|estimated_)?tenant_(?:cost|price)|^(?:platform_|upstream_).*(?:price|cost|margin)|^tenant_.*(?:cost|margin)|^.*(?:api[_-]?key|access[_-]?token)$/i',(string)$key)) { unset($data[$key]); continue; }
            if ($value instanceof \stdClass) $value = (object)self::publicData((array)$value);
            elseif (is_array($value)) $value = self::publicData($value);
        }
        return $data;
    }
}
