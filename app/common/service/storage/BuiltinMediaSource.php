<?php
declare(strict_types=1);
namespace app\common\service\storage;

use app\common\service\open_platform\OpenSafeHttp;
use RuntimeException;

/** A site downloads a published revision once; concurrent tenants reuse the verified file. */
final class BuiltinMediaSource
{
    public static function file(array $asset): array
    {
        $expected = $asset['sha256'] ?? '';
        $local = isset($asset['file']) ? root_path().$asset['file'] : '';
        $ext = pathinfo($asset['key'], PATHINFO_EXTENSION);
        $hasOriginal = $local && is_file($local) && $expected !== '' && hash_file('sha256', $local) === $expected;
        if ($hasOriginal && strtolower(pathinfo($local, PATHINFO_EXTENSION)) === $ext) return [$local, $expected];
        $siteRoot = $GLOBALS['AIGC_RUNTIME_SITE_ROOT'] ?? app()->getRootPath();
        $dir = rtrim($siteRoot, '/').'/runtime/builtin-media/'.$asset['id'];
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) throw new RuntimeException('无法建立素材缓存');
        $lock = fopen($dir.'/lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX)) throw new RuntimeException('无法锁定素材缓存');
        $tmp = null;
        try {
            foreach (glob($dir.'/*.'.$ext) ?: [] as $file) {
                $sha = pathinfo($file, PATHINFO_FILENAME);
                if (($expected === '' || $expected === $sha) && hash_file('sha256', $file) === $sha) return [$file, $sha];
            }
            if ($hasOriginal) {
                $body = file_get_contents($local);
                if ($body === false) throw new RuntimeException('无法读取随包素材');
            } else {
                try {
                    $body = OpenSafeHttp::get(BuiltinMediaCatalog::ORIGIN.'/'.$asset['key'], 134217728, 75)['body'];
                } catch (\app\common\service\open_platform\OpenException $error) {
                    if (preg_match('/HTTP (404|410)$/D', $error->getMessage())) throw new BuiltinSourceMissing('原素材不存在');
                    throw $error;
                }
            }
            $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($body);
            if ($body === '' || preg_match('~^(text/|application/(?:json|xml|xhtml))~', (string)$mime)) {
                throw new RuntimeException('源文件格式异常');
            }
            $sha = hash('sha256', $body);
            if ($expected !== '' && !hash_equals($expected, $sha)) throw new RuntimeException('源文件校验失败');
            $file = $dir.'/'.$sha.'.'.$ext;
            $tmp = tempnam($dir, 'part-');
            if (!$tmp || file_put_contents($tmp, $body) !== strlen($body) || !rename($tmp, $file)) {
                throw new RuntimeException('写入素材缓存失败');
            }
            return [$file, $sha];
        } finally {
            if ($tmp && is_file($tmp)) unlink($tmp);
            fclose($lock);
        }
    }
}
