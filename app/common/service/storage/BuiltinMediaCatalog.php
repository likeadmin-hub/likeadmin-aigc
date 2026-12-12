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
    private static array $urls = [];

    private static bool $discovered = false;

    public static function entries(): array
    {
        self::base();
        if (!self::$discovered) {
            foreach (BuiltinMediaDefinitions::discover() as $key => $apps) {
                if (isset(self::$keys[$key])) continue;
                $id = hash('sha256', $key);
                self::$keys[$key] = $id;
                self::$entries[$id] = ['id' => $id, 'key' => $key, 'apps' => isset($apps['*']) ? [] : array_keys($apps)];
            }
            self::$discovered = true;
        }
        return self::$entries;
    }

    public static function byId(string $id): ?array
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $id)) return null;
        return self::base()[$id] ?? self::entries()[$id] ?? null;
    }

    private static function base(): array
    {
        if (self::$entries !== null) return self::$entries;
        $entries = [];
        foreach (json_decode(file_get_contents(__DIR__.'/builtin-media.json'), true, 512, JSON_THROW_ON_ERROR) as $key => $entry) {
            $id = hash('sha256', $key . ($entry['revision'] ?? ''));
            $entries[$id] = ['id' => $id, 'key' => $key] + $entry;
            self::$keys[$key] = $id;
            self::$urls[self::ORIGIN.'/'.$key] = $id;
            if (str_starts_with($entry['file'] ?? '', 'public/')) {
                self::$aliases[substr($entry['file'], 7)] = $id;
            }
        }
        $sources = json_decode(file_get_contents(__DIR__.'/builtin-media-local-sources.json'), true, 512, JSON_THROW_ON_ERROR);
        foreach (array_keys($sources) as $url) {
            $key = ltrim((string)parse_url($url, PHP_URL_PATH), '/');
            $origin = 'https://'.parse_url($url, PHP_URL_HOST);
            $id = $origin === self::ORIGIN ? hash('sha256', $key) : hash('sha256', $url);
            $entries[$id] = ['id' => $id, 'key' => $key, 'origin' => $origin, 'apps' => []];
            self::$urls[$url] = $id;
            if ($origin === self::ORIGIN) self::$keys[$key] = $id;
        }
        return self::$entries = $entries;
    }

    public static function identify(string $value): ?array
    {
        if (strpbrk($value, '?#') !== false || str_starts_with($value, '//')) return null;
        $base = self::base();
        if (isset(self::$urls[$value])) return $base[self::$urls[$value]];
        if (str_starts_with($value, self::ORIGIN.'/')) {
            $key = substr($value, strlen(self::ORIGIN) + 1);
        } elseif (str_starts_with(ltrim($value, '/'), 'uploads/builtin/') || str_starts_with(ltrim($value, '/'), 'uploads/aigc_canvas/builtin/')) {
            $key = ltrim($value, '/');
        } elseif (str_starts_with(ltrim($value, '/'), 'resource/')) {
            $entries = self::base();
            return $entries[self::$aliases[ltrim($value, '/')] ?? ''] ?? null;
        } else {
            return null;
        }
        $entries = self::base();
        if (isset(self::$keys[$key])) return $entries[self::$keys[$key]];
        if (!BuiltinMediaDefinitions::reserved($key)) return null;
        $entries = self::entries();
        // Old links to withdrawn factory definitions never fall back to the publisher's bucket.
        return $entries[self::$keys[$key] ?? ''] ?? ['id' => hash('sha256', $key), 'key' => $key, 'apps' => [], 'withdrawn' => true];
    }

    public static function fromReceipt(array $receipt): ?array
    {
        if (($receipt['storage_scope'] ?? '') !== 'platform') return null;
        $key = ltrim($receipt['uri'] ?? '', '/');
        $domain = rtrim($receipt['storage_domain'] ?? '', '/');
        if ($domain !== '') return self::identify($domain.'/'.$key);
        if ($domain === '' && ($receipt['storage_engine'] ?? '') === 'local') return self::identify($key);
        return null;
    }

    public static function platformBrand(string $uri): string
    {
        $asset = self::identify($uri);
        return $asset ? (BuiltinMediaSource::url($asset) ?? '') : \app\common\service\FileService::getFileUrl($uri);
    }

    /** An unchanged form must save the same path spelling that its configuration supplied. */
    private static function references(array $asset): array
    {
        $key = $asset['key'];
        $refs = ['url' => ($asset['origin'] ?? self::ORIGIN).'/'.$key, 'key' => $key, 'path' => '/'.$key];
        if (str_starts_with($asset['file'] ?? '', 'public/')) {
            $refs['file'] = substr($asset['file'], 7);
            $refs['public'] = '/'.$refs['file'];
        }
        return $refs;
    }

    public static function link(int $tenant, array $asset, ?string $original = null): string
    {
        $query = empty($asset['withdrawn']) ? ['asset' => $asset['id']] : ['key' => $asset['key']];
        $query['tenant_id'] = $tenant;
        $ref = array_search($original, self::references($asset), true);
        if ($ref !== false && $ref !== 'url') $query['ref'] = $ref;
        return rtrim(request()->domain(), '/').self::ROUTE.'?'.http_build_query($query);
    }

    private static function restoreLink(string $value, int $tenant): string
    {
        $prefix = rtrim(request()->domain(), '/').self::ROUTE.'?';
        if (!str_starts_with($value, $prefix)) return $value;
        parse_str(substr($value, strlen($prefix)), $params);
        $asset = self::byId(is_string($params['asset'] ?? null) ? $params['asset'] : '');
        if (!$asset && is_string($params['key'] ?? null) && BuiltinMediaDefinitions::reserved($params['key'])) {
            $asset = self::identify(self::ORIGIN.'/'.$params['key']);
        }
        $ref = $params['ref'] ?? 'url';
        if (!$asset || !is_string($ref)) return $value;
        $original = self::references($asset)[$ref] ?? null;
        return $original !== null && self::link($tenant, $asset, $original) === $value ? $original : $value;
    }

    public static function restoreSettings(array $data, int $tenant): array
    {
        return self::map($data, $tenant, true);
    }

    public static function present(array $data, int $tenant): array
    {
        return self::map($data, $tenant, false);
    }

    /** Canonical receipts are input to authorization and file readers; only their presentation URLs change. */
    private static function map(array $data, int $tenant, bool $restore): array
    {
        if (($data['storage_scope'] ?? '') === 'tenant' && (!empty($data['uri']) || !empty($data['video_uri']))) return $data;
        foreach ($data as $field => $value) {
            if (is_array($value)) {
                $data[$field] = self::map($value, $tenant, $restore);
                continue;
            }
            if (!is_string($value) || $value === '' || in_array($field, ['uri','video_uri','storage_domain'], true)) continue;
            $start = ltrim($value)[0] ?? '';
            if ($start === '{' || $start === '[') {
                if ($restore ? str_contains($value, 'builtinMedia') : preg_match('~myqcloud|aliyuncs|resource|uploads~', $value)) {
                    $data[$field] = self::mapJson($value, $tenant, $restore);
                }
            } elseif ($restore) {
                if (str_contains($value, self::ROUTE)) $data[$field] = self::restoreLink($value, $tenant);
            } elseif ($asset = self::identify($value)) {
                $data[$field] = self::link($tenant, $asset, $value);
            }
        }
        return $data;
    }

    /** Patch only string value tokens. Re-encoding the document changes objects, numbers and editor formatting. */
    private static function mapJson(string $json, int $tenant, bool $restore): string
    {
        $decoded = json_decode($json, true);
        if (!is_array($decoded)) return $json;
        $mapped = self::map($decoded, $tenant, $restore);
        if ($mapped === $decoded) return $json;

        $strings = [];
        array_walk_recursive($mapped, static function ($value) use (&$strings) {
            if (is_string($value)) $strings[] = $value;
        });
        $originals = [];
        array_walk_recursive($decoded, static function ($value) use (&$originals) {
            if (is_string($value)) $originals[] = $value;
        });
        $index = 0;
        $aligned = true;
        $result = preg_replace_callback('~"(?:[^"\\\\]++|\\\\.)*+"(\s*:)?~s', static function ($token) use (&$index, &$aligned, $strings, $originals) {
            if (isset($token[1])) return $token[0]; // Object member name.
            $i = $index++;
            if (($originals[$i] ?? null) !== json_decode($token[0])) {
                $aligned = false;
                return $token[0];
            }
            if ($strings[$i] === $originals[$i]) return $token[0];
            $flags = str_contains($token[0], '\/') ? 0 : JSON_UNESCAPED_SLASHES;
            return json_encode($strings[$i], $flags | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }, $json);
        return $aligned && $index === count($strings) && $result !== null ? $result : $json;
    }
}
