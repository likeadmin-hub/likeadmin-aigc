<?php
declare(strict_types=1);
namespace app\common\service\storage;

/** Published factory identities. Never infer that an arbitrary upload belongs to the catalogue from its host. */
final class BuiltinMediaCatalog
{
    public const ORIGIN = 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com';
    public const ROUTE = '/api/builtinMedia/file';
    private static ?array $entries = null;
    private static array $keys = [];
    private static array $aliases = [];

    public static function entries(): array
    {
        if (self::$entries !== null) return self::$entries;
        $entries = [];
        foreach (json_decode(file_get_contents(__DIR__.'/builtin-media.json'), true, 512, JSON_THROW_ON_ERROR) as $key => $entry) {
            $id = hash('sha256', $key . ($entry['revision'] ?? ''));
            $entries[$id] = ['id' => $id, 'key' => $key] + $entry;
            self::$keys[$key] = $id;
            if (str_starts_with($entry['file'] ?? '', 'public/')) {
                self::$aliases[substr($entry['file'], 7)] = $id;
            }
        }
        return self::$entries = $entries;
    }

    public static function identify(string $value): ?array
    {
        if (str_starts_with($value, self::ORIGIN.'/')) {
            $key = substr(explode('?', $value, 2)[0], strlen(self::ORIGIN) + 1);
        } elseif (str_starts_with(ltrim($value, '/'), 'uploads/builtin/') || str_starts_with(ltrim($value, '/'), 'uploads/aigc_canvas/builtin/')) {
            $key = ltrim($value, '/');
        } elseif (str_starts_with(ltrim($value, '/'), 'resource/')) {
            $entries = self::entries();
            return $entries[self::$aliases[ltrim($value, '/')] ?? ''] ?? null;
        } else {
            return null;
        }
        $entries = self::entries();
        return $entries[self::$keys[$key] ?? ''] ?? null;
    }

    public static function fromReceipt(array $receipt): ?array
    {
        if (($receipt['storage_scope'] ?? '') !== 'platform') return null;
        $key = ltrim($receipt['uri'] ?? '', '/');
        $domain = rtrim($receipt['storage_domain'] ?? '', '/');
        if ($domain === self::ORIGIN) return self::identify($domain.'/'.$key);
        if ($domain === '' && ($receipt['storage_engine'] ?? '') === 'local') return self::identify($key);
        if ($domain === 'https://opcaigclikeadmin.oss-cn-shenzhen.aliyuncs.com') {
            $url = \app\common\service\app\StudioBuiltinCatalog::mediaUrl($key, 'aliyun', $domain);
            return $url ? self::identify($url) : null;
        }
        return null;
    }

    public static function link(int $tenant, array $asset): string
    {
        return rtrim(request()->domain(), '/').self::ROUTE.'?asset='.$asset['id'].'&tenant_id='.$tenant;
    }

    public static function restoreSettings(array $data, int $tenant): array
    {
        $prefix = rtrim(request()->domain(), '/').self::ROUTE.'?';
        foreach ($data as $field => $value) {
            if (is_array($value)) {
                $data[$field] = self::restoreSettings($value, $tenant);
            } elseif (is_string($value) && str_starts_with($value, $prefix)) {
                parse_str(substr($value, strlen($prefix)), $params);
                $asset = self::entries()[(string)($params['asset'] ?? '')] ?? null;
                if ($asset && $value === self::link($tenant, $asset)) $data[$field] = self::ORIGIN.'/'.$asset['key'];
            } elseif (is_string($value) && str_contains($value, 'builtinMedia/file') && in_array($value[0] ?? '', ['{','['], true)) {
                $nested = json_decode($value, true);
                if (is_array($nested) && ($changed = self::restoreSettings($nested, $tenant)) !== $nested) {
                    $data[$field] = json_encode($changed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }
            }
        }
        return $data;
    }

    /** Canonical receipts are input to authorization and file readers; only their presentation URLs change. */
    public static function present(array $data, int $tenant): array
    {
        if (($data['storage_scope'] ?? '') === 'tenant' && !empty($data['uri'])) return $data;
        foreach ($data as $field => $value) {
            if (is_array($value)) {
                $data[$field] = self::present($value, $tenant);
            } elseif (is_string($value) && $value !== '' && !in_array($field, ['uri','video_uri','storage_domain'], true)) {
                $asset = self::identify($value);
                if ($asset) {
                    $data[$field] = self::link($tenant, $asset);
                } elseif (($value[0] === '[' || $value[0] === '{') && str_contains($value, 'myqcloud.com')) {
                    $nested = json_decode($value, true);
                    if (is_array($nested) && ($changed = self::present($nested, $tenant)) !== $nested) {
                        $data[$field] = json_encode($changed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                    }
                }
            }
        }
        return $data;
    }
}
