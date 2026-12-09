<?php
declare(strict_types=1);
namespace app\common\service\storage;

/** Discover new factory objects in released app manifests and source-controlled template definitions. */
final class BuiltinMediaDefinitions
{
    public static function reserved(string $key): bool
    {
        return !str_contains($key, '..') && preg_match('~^(?:uploads/builtin/|uploads/aigc_canvas/builtin/)[a-zA-Z0-9_./-]+\.(?:png|jpe?g|webp|gif|svg|avif|mp4|webm|mov|mp3|wav|m4a|ogg)$~D', $key) === 1;
    }

    public static function discover(): array
    {
        $apps = dirname(__DIR__, 3).'/apps/';
        $paths = ['*/manifest.json', '*/data/*.json', '*/data/presets/*.json', '*/data/inspirations/*.json'];
        $found = [];
        foreach ($paths as $pattern) {
            foreach (glob($apps.$pattern) ?: [] as $file) {
                $app = explode('/', substr($file, strlen($apps)), 2)[0];
                self::collect($file, $app, $found);
            }
        }
        foreach (glob(dirname(__DIR__).'/case_gallery/templates/*.json') ?: [] as $file) {
            self::collect($file, '*', $found);
        }
        return $found;
    }

    private static function collect(string $file, string $app, array &$found): void
    {
        if (is_link($file) || !is_file($file) || filesize($file) > 4194304) return;
        $data = json_decode(file_get_contents($file), true);
        if (is_array($data)) self::collectValues($data, $app, $found);
    }

    private static function collectValues(array $values, string $app, array &$found): void
    {
        $ownedReceipt = ($values['storage_domain'] ?? '') === BuiltinMediaCatalog::ORIGIN
            && ($values['storage_scope'] ?? '') === 'platform';
        foreach ($values as $field => $value) {
            if (is_array($value)) {
                self::collectValues($value, $app, $found);
                continue;
            }
            if (!is_string($value)) continue;
            if (str_starts_with($value, BuiltinMediaCatalog::ORIGIN.'/')) {
                $key = substr($value, strlen(BuiltinMediaCatalog::ORIGIN) + 1);
            } elseif ($ownedReceipt && in_array($field, ['uri','video_uri'], true)) {
                $key = $value;
            } else {
                continue;
            }
            if (self::reserved($key)) $found[$key][$app] = true;
        }
    }
}
