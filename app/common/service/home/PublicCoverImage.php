<?php

namespace app\common\service\home;

/** Read an image selected from a published record, with bounded size and a pinned public address. */
final class PublicCoverImage
{
    public const MAX_BYTES = 16 * 1024 * 1024;

    public static function read(string $uri, string $url): string
    {
        // Local files stay inside public/uploads, including after resolving symlinks.
        if (str_starts_with(ltrim($uri, '/'), 'uploads/') || str_starts_with(ltrim($uri, '/'), 'resource/')) {
            $root = realpath(public_path() . strtok(ltrim($uri, '/'), '/'));
            $path = realpath(public_path() . ltrim($uri, '/'));
            if ($root && $path && str_starts_with($path, $root . DIRECTORY_SEPARATOR) && is_file($path)) {
                return filesize($path) <= self::MAX_BYTES ? (string)file_get_contents($path) : '';
            }
        }
        $parts = parse_url($url);
        if (!$parts || !in_array($parts['scheme'] ?? '', ['https', 'http'], true) || isset($parts['user']) || isset($parts['pass'])) return '';
        $host = $parts['host'] ?? '';
        $port = (int)($parts['port'] ?? ($parts['scheme'] === 'https' ? 443 : 80));
        if (!in_array($port, [80, 443], true)) return '';
        $ips = gethostbynamel($host) ?: [];
        if (!$ips) return '';
        foreach ($ips as $ip) {
            if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return '';
        }
        $body = '';
        $curl = curl_init($url);
        curl_setopt_array($curl, [
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 8,
            // Pin the validated public address: no DNS rebinding or redirect to internal services.
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $ips[0]],
            CURLOPT_PROXY => '',
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > self::MAX_BYTES) return 0;
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        $ok = curl_exec($curl);
        $status = curl_getinfo($curl, CURLINFO_HTTP_CODE);
        curl_close($curl);
        return $ok !== false && $status === 200 ? $body : '';
    }
}
