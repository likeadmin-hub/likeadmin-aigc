<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_short_drama;

final class BuiltinVisualStyleCovers
{
    public static function uri(string $image, string $name): string
    {
        static $covers, $legacyFilenames;
        $directory = dirname(__DIR__, 4) . '/apps/aigc_short_drama/data/';
        $covers ??= json_decode(file_get_contents($directory . 'style-covers.json'), true, 64, JSON_THROW_ON_ERROR);
        if (!isset($covers[$name])) {
            return $image;
        }
        if ($image === '') {
            return $covers[$name];
        }
        $legacyFilenames ??= json_decode(file_get_contents($directory . 'style-cover-legacy-filenames.json'), true, 64, JSON_THROW_ON_ERROR);
        $legacyPath = 'static/aigc_short_drama/style_library/' . ($legacyFilenames[$name] ?? '');
        return $image === $legacyPath || $image === '/' . $legacyPath ? $covers[$name] : $image;
    }
}
