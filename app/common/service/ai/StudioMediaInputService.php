<?php
declare(strict_types=1);

namespace app\common\service\ai;

use app\common\enum\FileEnum;
use app\common\service\app\aigc_video\AigcVideoAssetService;
use app\common\service\FileService;
use app\common\service\open_platform\OpenCallContext;
use app\common\service\open_platform\OpenSafeHttp;
use app\common\service\storage\ManagedStorageReader;
use app\common\service\storage\StorageConfigService;
use app\common\service\storage\StorageSignedUrlService;
use InvalidArgumentException;
use RuntimeException;
use think\facade\Cache;
use think\facade\Db;

/** Media input authority comes from owned upload receipts, never browser storage fields. */
final class StudioMediaInputService
{
    private const MAX_IMAGE_BYTES = 10485760;
    private const MAX_VIDEO_BYTES = 268435456;

    public static function validateImages(int $tenant, int $user, array $images, int $max, ?array $limits = null): array
    {
        if ($tenant <= 0 || $user <= 0 || $max < 1 || count($images) > $max) {
            throw new RuntimeException('参考图片数量或用户身份无效');
        }
        $result = [];
        foreach ($images as $image) {
            if (!is_array($image)) throw new RuntimeException('参考图片格式无效');
            $input = (string)($image['uri'] ?? $image['url'] ?? '');
            $uri = self::canonicalUri($input);
            $file = self::ownedFile($tenant, $user, $uri, FileEnum::IMAGE_TYPE);
            $storage = self::storage($file, $tenant);
            $url = self::managedUrl($uri, $storage, $tenant);
            // An absolute browser URL may identify an owned object only at its real origin.
            // Merely matching /uploads/... on an arbitrary host is never sufficient.
            if (preg_match('#^https?://#i', $input) && !self::sameObjectUrl($input, $url)
                && !($storage['storage_engine'] === 'local' && self::sameObjectUrl($input, FileService::format($storage['storage_domain'], $uri)))) {
                throw new RuntimeException('参考图片地址与所属素材不匹配');
            }
            if ($limits !== null) {
                $path = $storage['storage_engine'] === 'local' ? self::localPath($uri) : null;
                self::validateImageLimits($path, $url, ['uri' => $uri] + $storage, $tenant,
                    [$tenant, $user, $file['id'], $uri, $file['update_time'] ?? 0, $storage], $limits);
            } elseif ($storage['storage_engine'] === 'local') {
                self::imageData(self::localPath($uri));
            }
            $result[] = [
                'uri' => $uri, 'url' => $url,
                'name' => mb_substr((string)($image['name'] ?? $file['name'] ?? basename($uri)), 0, 200),
                'role' => mb_substr((string)($image['role'] ?? ''), 0, 100),
                'reference_slot_id' => \app\common\service\ai\ReferenceMaterialSlot::id($image),
                'mention_name' => mb_substr((string)($image['mention_name'] ?? ''),0,100),
                // Persist these internal identities so a later worker can revalidate ownership.
                'tenant_id' => $tenant, 'user_id' => $user, 'file_id' => (int)$file['id'],
            ] + $storage;
        }
        return $result;
    }

    private static function validateImageLimits(?string $path, string $url, array $receipt, int $tenant, array $identity, array $limits): void
    {
        $maxBytes = $limits['max_mb'] * 1024 * 1024;
        $key = 'studio_image_probe_v1:' . hash('sha256', json_encode([$identity, $maxBytes], JSON_THROW_ON_ERROR));
        if ($path !== null) {
            $bytes = filesize($path);
            $info = @getimagesize($path);
        } else {
            try { $facts = Cache::get($key); } catch (\Throwable) { $facts = null; }
            if (!is_array($facts)) {
                try {
                    $body = ManagedStorageReader::readCloud($receipt, $tenant, $maxBytes, 20, $url);
                } catch (\RuntimeException $error) {
                    OpenCallContext::rethrowLostAuthority($error);
                    throw new InvalidArgumentException('参考图片读取失败或超过 '.$limits['max_mb'].' MB，请重新选择', 0, $error);
                }
                $facts = [strlen($body), @getimagesizefromstring($body)];
                try { Cache::set($key, $facts, 120); } catch (\Throwable) {}
            }
            [$bytes, $info] = $facts;
        }
        if ($bytes <= 0 || $bytes > $maxBytes) {
            throw new InvalidArgumentException('参考图片不可用或超过 '.$limits['max_mb'].' MB');
        }
        if (!$info || !in_array($info['mime'] ?? '', $limits['mimes'], true)) {
            throw new InvalidArgumentException('该模型仅支持有效的 JPEG 或 PNG 图片');
        }
        [$width, $height] = $info;
        $pixels = $width * $height;
        if ($pixels < $limits['min_pixels'] || $pixels > $limits['max_pixels']) {
            throw new InvalidArgumentException('图片总像素须在 262,144 至 36,000,000 之间');
        }
        if (max($width, $height) > $limits['max_ratio'] * min($width, $height)) {
            throw new InvalidArgumentException('图片长边与短边的比值不能超过 '.$limits['max_ratio'].':1');
        }
    }

    /** Optional display-only artwork for a custom creative genre. */
    public static function validateGenreCover(int $tenant, int $user, mixed $cover): ?array
    {
        if ($cover === null) return null;
        if (!is_array($cover) || !is_string($cover['uri'] ?? null) || $cover['uri'] === '') {
            throw new InvalidArgumentException('封面无效，请重新上传');
        }
        try {
            return self::validateImages($tenant, $user, [['uri' => $cover['uri']]], 1)[0];
        } catch (RuntimeException $e) {
            throw new InvalidArgumentException('封面已不可用，请重新上传或移除', 0, $e);
        }
    }

    public static function visionInputs(array $canonicalImages): array
    {
        $result = [];
        foreach ($canonicalImages as $image) {
            if (!is_array($image)) throw new RuntimeException('参考图片格式无效');
            $tenant = (int)($image['tenant_id'] ?? 0); $user = (int)($image['user_id'] ?? 0);
            $fresh = self::validateImages($tenant, $user, [$image], 1)[0];
            foreach (['file_id', 'storage_scope', 'storage_engine', 'storage_domain'] as $key) {
                if ((string)($image[$key] ?? '') !== (string)$fresh[$key]) throw new RuntimeException('参考图片已变化，请重新选择');
            }
            $result[] = $fresh['storage_engine'] === 'local'
                ? self::imageData(self::localPath($fresh['uri'])) : $fresh['url'];
        }
        return $result;
    }

    /** Reusable owned video input; browser supplied metadata never authorizes media. */
    public static function validateVideo(int $tenant, int $user, string $input, int $maxSeconds = 60, ?callable $readObject = null): array
    {
        $uri = self::canonicalUri($input);
        $file = self::ownedFile($tenant, $user, $uri, FileEnum::VIDEO_TYPE);
        $storage = self::storage($file, $tenant);
        $url = self::managedUrl($uri, $storage, $tenant);
        if (preg_match('#^https?://#i', $input) && !self::sameObjectUrl($input, $url)) throw new RuntimeException('视频地址与所属素材不匹配');
        $identity = [$tenant,$user,$file['id'],$uri,$file['update_time']??0,$storage];
        if ($storage['storage_engine'] === 'local') {
            $local = self::localPath($uri); $identity[] = [filemtime($local),filesize($local)];
        }
        $cacheKey = 'owned_video_probe_v2:'.hash('sha256', json_encode($identity));
        $facts = null;
        try { $facts = \think\facade\Cache::get($cacheKey); } catch (\Throwable) {}
        $workspace = self::workspace();
        try {
            if (!is_array($facts)) {
                $path = $workspace.'/reference.mp4';
                if ($readObject !== null && $storage['storage_engine'] !== 'local') {
                    $bytes=$readObject($file,$storage);
                    if(!is_string($bytes)||$bytes===''||strlen($bytes)>self::MAX_VIDEO_BYTES||file_put_contents($path,$bytes)!==strlen($bytes))throw new RuntimeException('托管视频读取失败');
                    unset($bytes);
                } else self::materialize($uri, $path, $tenant, $user);
                $facts = self::probe($path);
                try { \think\facade\Cache::set($cacheKey,$facts,120); } catch (\Throwable) {}
            }
            if ($facts['duration'] > $maxSeconds + 0.1) throw new \InvalidArgumentException('参考视频请控制在 '.$maxSeconds.' 秒以内');
            return $facts + ['uri'=>$uri,'url'=>$url,'file_id'=>(int)$file['id'],'name'=>(string)$file['name'],'tenant_id'=>$tenant,'user_id'=>$user] + $storage;
        } finally { self::cleanup($workspace); }
    }

    public static function validateAudio(int $tenant,int $user,string $input,int $maxSeconds=60,int $maxBytes=268435456): array
    {
        $uri=self::canonicalUri($input);$file=self::ownedFile($tenant,$user,$uri,FileEnum::FILE_TYPE);$storage=self::storage($file,$tenant);$url=self::managedUrl($uri,$storage,$tenant);
        if(preg_match('#^https?://#i',$input)&&!self::sameObjectUrl($input,$url))throw new RuntimeException('音频地址与所属素材不匹配');
        $identity=[$tenant,$user,$file['id'],$uri,$file['update_time']??0,$storage];
        if($storage['storage_engine']==='local'){$local=self::localPath($uri);$identity[]=[filemtime($local),filesize($local)];}
        $key='owned_audio_probe_v1:'.hash('sha256',json_encode($identity));$facts=null;
        try{$facts=\think\facade\Cache::get($key);}catch(\Throwable){}
        if(!is_array($facts)){
            $workspace=self::workspace();
            try{
                $path=$workspace.'/reference.audio';self::materialize($uri,$path,$tenant,$user,FileEnum::FILE_TYPE);
                $bytes=(int)filesize($path);if($bytes>$maxBytes)throw new \InvalidArgumentException('参考音频文件过大');
                $info=json_decode(self::run([self::binary('ffprobe'),'-v','error','-protocol_whitelist','file,pipe','-show_streams','-show_format','-of','json',$path],30),true);
                $audio=array_filter($info['streams']??[],static fn($s)=>($s['codec_type']??'')==='audio');$duration=(float)($info['format']['duration']??0);
                if(!$audio||!is_finite($duration)||$duration<=0)throw new \InvalidArgumentException('参考音频必须是有效的声音文件');
                $facts=['duration'=>$duration,'file_size'=>$bytes];
                try{\think\facade\Cache::set($key,$facts,300);}catch(\Throwable){}
            }finally{self::cleanup($workspace);}
        }
        if(!is_numeric($facts['duration']??null)||!is_finite((float)$facts['duration'])||$facts['duration']<=0||$facts['duration']>$maxSeconds+0.1)throw new \InvalidArgumentException('参考音频必须是有效音频，且不超过 '.$maxSeconds.' 秒');
        if((int)($facts['file_size']??PHP_INT_MAX)>$maxBytes)throw new \InvalidArgumentException('参考音频文件过大');
        return ['uri'=>$uri,'url'=>$url,'duration'=>(float)$facts['duration'],'file_size'=>(int)$facts['file_size'],'name'=>(string)$file['name'],'tenant_id'=>$tenant,'user_id'=>$user,'file_id'=>(int)$file['id']]+$storage;
    }

    /** Copy an owned managed video into a private worker directory, without re-encoding. */
    public static function copyOwnedVideo(int $tenant, int $user, string $uri, string $target): void
    {
        self::materialize(self::canonicalUri($uri), $target, $tenant, $user);
    }

    /** Resolve a stored key or exact preview URL against this user's active upload. */
    public static function ownedCosSource(int $tenant, int $user, string $source, array $types): ?array
    {
        if ($tenant <= 0 || $user <= 0 || !str_starts_with(ltrim((string)parse_url($source, PHP_URL_PATH), '/'), 'uploads/')) {
            return null;
        }
        $isUrl = preg_match('#^https?://#i', $source) === 1;
        if (($isUrl && !ManagedStorageReader::hasOnlyCosSigningParameters($source))
            || (!$isUrl && str_contains($source, '?'))) return null;
        try {
            if ($isUrl) self::assertStoredCloudUrl($source);
            $uri = self::canonicalUri($source);
        } catch (RuntimeException) {
            return null;
        }
        $file = Db::name('tenant_file')->where([
            'tenant_id' => $tenant, 'source_id' => $user, 'source' => FileEnum::SOURCE_USER,
            'uri' => $uri, 'storage_engine' => 'qcloud',
        ])->whereIn('type', $types)->whereRaw('(delete_time IS NULL OR delete_time = 0)')->order('id', 'desc')->find();
        if (!$file) return null;
        $storage = self::storage($file, $tenant);
        if ($isUrl && !self::sameObjectUrl($source, self::managedUrl($uri, $storage, $tenant))) return null;
        return ['uri' => $uri] + $storage;
    }

    public static function videoInput(array $asset): string
    {
        $fresh = self::validateVideo((int)$asset['tenant_id'], (int)$asset['user_id'], (string)$asset['uri']);
        if ($fresh['storage_engine'] !== 'local') return $fresh['url'];
        return self::localVideoInput(self::localPath($fresh['uri']));
    }

    public static function videoClipInput(array $asset): string
    {
        $tenant = (int)$asset['tenant_id'];
        $user = (int)$asset['user_id'];
        $fresh = self::validateVideo($tenant, $user, $asset['uri'], 3600);
        $start = (float)$asset['clip']['start'];
        $length = (float)$asset['clip']['end'] - $start;
        if (!is_finite($start) || !is_finite($length) || $start < 0 || $length < 5 || $length > 30
            || $start + $length > $fresh['duration'] + 0.01 || $fresh['file_size'] > 104857600) {
            throw new InvalidArgumentException('请选择有效的 5～30 秒视频片段');
        }
        if ($fresh['storage_engine'] === 'local') return self::localVideoInput(self::localPath($fresh['uri']), $start, $length);
        $workspace = self::workspace();
        try {
            $path = $workspace.'/reference.mp4';
            self::materialize($fresh['uri'], $path, $tenant, $user);
            return self::localVideoInput($path, $start, $length);
        } finally { self::cleanup($workspace); }
    }

    /** Store a seek-accurate render input at source quality, independently of the small analysis proxy. */
    public static function storeVideoSegment(int $tenant, int $user, string $uri, float $start, float $end): string
    {
        $source = self::validateVideo($tenant, $user, $uri, 3600);
        $length = round($end - $start, 3);
        if (!is_finite($start) || !is_finite($length) || $start < 0 || $length < 5 || $length > 30
            || $end > $source['duration'] + 0.01 || $source['file_size'] > 104857600) {
            throw new InvalidArgumentException('请选择有效的 5～30 秒视频片段');
        }
        if ($start === 0.0 && $end === (float)$source['duration'] && strtolower(pathinfo($uri, PATHINFO_EXTENSION)) === 'mp4') {
            return $uri;
        }
        $ffmpeg = self::binary('ffmpeg');
        $workspace = self::workspace();
        try {
            if ($source['storage_engine'] === 'local') {
                $input = self::localPath($uri);
            } else {
                $input = $workspace.'/source.mp4';
                self::materialize($uri, $input, $tenant, $user);
            }
            $output = $workspace.'/segment.mp4';
            // Fit whole frames to the selected duration (e.g. 29.97 fps would encode 15 s as 15.015 s).
            $filters = "fps=max(1\\,round(source_fps*$length))/$length,pad=ceil(iw/2)*2:ceil(ih/2)*2";
            self::run([$ffmpeg, '-v', 'error', '-protocol_whitelist', 'file,pipe',
                '-ss', (string)$start, '-i', $input, '-t', (string)$length, '-map', '0:v:0', '-map', '0:a:0?',
                '-vf', $filters, '-c:v', 'libx264', '-pix_fmt', 'yuv420p',
                '-preset', 'veryfast', '-crf', '18', '-c:a', 'aac', '-movflags', '+faststart', $output], 120);
            $facts = self::probe($output);
            if (abs($facts['duration'] - $length) > 0.25 || ($source['has_audio'] && !$facts['has_audio'])) {
                throw new RuntimeException('参考片段裁剪失败，请重新选择片段');
            }
            $storage = StorageConfigService::getStoredFileConfig($tenant, $source['storage_scope'], $source['storage_engine']);
            return AigcVideoAssetService::persistGeneratedVideoFile($output, $tenant, $user, $storage)['uri'];
        } finally {
            self::cleanup($workspace);
        }
    }

    /** Keep local uploads inside the video-understanding API's encoded 10 MB limit. */
    private static function localVideoInput(string $path, float $start = 0, ?float $length = null): string
    {
        $workspace = self::workspace();
        try {
            $source = self::probe($path);
            if ($length === null && $source['duration'] > 60.1) throw new RuntimeException('参考视频请控制在 60 秒以内');
            $output = $workspace.'/analysis.mp4';
            self::run([self::binary('ffmpeg'), '-hide_banner', '-loglevel', 'error', '-y', '-protocol_whitelist', 'file,pipe', ...($length === null ? [] : ['-ss', (string)$start]), '-i', $path,
                ...($length === null ? [] : ['-t', (string)$length]), '-map', '0:v:0', '-map', '0:a:0?', '-vf', 'scale=640:640:force_original_aspect_ratio=decrease:force_divisible_by=2',
                '-c:v', 'libx264', '-preset', 'veryfast', '-b:v', '600k', '-maxrate', '650k', '-bufsize', '1300k', '-r', '12',
                '-c:a', 'aac', '-b:a', '48k', '-ac', '1', '-movflags', '+faststart', $output], 120);
            $normalized = self::probe($output);
            if (abs($normalized['duration']-($length ?? $source['duration'])) > 0.25 || ($source['has_audio'] && !$normalized['has_audio'])) {
                throw new RuntimeException('参考视频转码未完成，请重新上传');
            }
            $encoded = base64_encode(file_get_contents($output));
            if (strlen($encoded) >= 10000000) throw new RuntimeException('参考视频过大，请缩短后再分析');
            return 'data:video/mp4;base64,'.$encoded;
        } finally { self::cleanup($workspace); }
    }

    private static function canonicalUri(string $input): string
    {
        if ($input === '' || str_contains($input, '\\') || preg_match('/[\x00-\x20\x7f]/', $input)) throw new RuntimeException('素材路径无效');
        $parts = parse_url($input);
        if ($parts === false || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || (isset($parts['scheme']) && !in_array(strtolower($parts['scheme']), ['http', 'https'], true))
            || (!isset($parts['scheme']) && isset($parts['host']))) throw new RuntimeException('素材路径无效');
        $path = (string)($parts['path'] ?? '');
        for ($i = 0; $i < 3; $i++) { $decoded = rawurldecode($path); if ($decoded === $path) break; $path = $decoded; }
        $path = ltrim($path, '/');
        if (!str_starts_with($path, 'uploads/') || preg_match('#(^|/)\.{1,2}(/|$)#', $path)
            || str_contains($path, '\\') || str_contains($path, '%') || preg_match('/[\x00-\x20\x7f?#]/', $path)) throw new RuntimeException('素材路径无效');
        return $path;
    }

    private static function ownedFile(int $tenant, int $user, string $uri, int $type): array
    {
        if ($tenant <= 0 || $user <= 0) throw new RuntimeException('素材所属身份无效');
        $row = Db::name('tenant_file')->where(['tenant_id' => $tenant, 'source' => FileEnum::SOURCE_USER, 'source_id' => $user, 'type' => $type, 'uri' => $uri])
            ->whereRaw('(delete_time IS NULL OR delete_time = 0)')->order('id', 'desc')->find();
        self::assertOwnedFile($row ?: [], $tenant, $user, $uri, $type);
        return $row;
    }

    private static function assertOwnedFile(array $row, int $tenant, int $user, string $uri, int $type): void
    {
        if (!$row || (int)($row['tenant_id'] ?? 0) !== $tenant || (int)($row['source_id'] ?? 0) !== $user
            || (int)($row['source'] ?? -1) !== FileEnum::SOURCE_USER || (int)($row['type'] ?? 0) !== $type
            || (string)($row['uri'] ?? '') !== $uri || !empty($row['delete_time'])) throw new StudioMediaOwnershipException('素材不存在或不属于当前用户');
    }

    private static function storage(array $row, int $tenant): array
    {
        $storage = self::storageFields($row);
        $config = StorageConfigService::getStoredFileConfig($tenant, $storage['storage_scope'], $storage['storage_engine']);
        if ($storage['storage_scope'] === '') $storage['storage_scope'] = (string)$config['scope'];
        if ($storage['storage_engine'] === '') $storage['storage_engine'] = (string)$config['default'];
        // A local legacy row can have no domain. Do not freeze a request-dependent
        // host into its identity: a queue worker has a different HTTP context.
        if ($storage['storage_domain'] === '' && $storage['storage_engine'] !== 'local') $storage['storage_domain'] = StorageConfigService::getStorageDomain($config);
        if (!in_array($storage['storage_scope'], ['platform', 'tenant'], true) || !in_array($storage['storage_engine'], ['local', 'aliyun', 'qcloud', 'qiniu'], true)) throw new RuntimeException('素材存储配置无效');
        return $storage;
    }

    private static function storageFields(array $row): array
    {
        return ['storage_scope' => (string)($row['storage_scope'] ?? ''), 'storage_engine' => (string)($row['storage_engine'] ?? ''), 'storage_domain' => (string)($row['storage_domain'] ?? '')];
    }

    private static function managedUrl(string $uri, array $storage, int $tenant): string
    {
        if (($storage['storage_engine'] ?? '') === 'local') {
            $domain = (string)request()->domain();
            if (!parse_url($domain, PHP_URL_HOST)) $domain = (string)($storage['storage_domain'] ?? '');
            // CLI workers can have no host at all. A managed relative URI remains
            // correct until the authenticated read endpoint resolves the URL.
            return parse_url($domain, PHP_URL_HOST) ? FileService::format($domain, $uri) : '/' . ltrim($uri, '/');
        }
        $signed = StorageSignedUrlService::resolve($uri, (string)($storage['storage_scope'] ?? ''), (string)($storage['storage_engine'] ?? ''), (string)($storage['storage_domain'] ?? ''), $tenant);
        $url = $signed ?? FileService::format((string)($storage['storage_domain'] ?? ''), $uri);
        self::assertStoredCloudUrl($url);
        return $url;
    }

    /**
     * This URL was rebuilt from an owned tenant_file receipt and server storage
     * configuration. Constructing a reference is not an outbound HTTP request:
     * resolving DNS here makes a draft save depend on a workstation proxy's
     * fake-IP answers. Downloads use the storage receipt or the guarded HTTP reader.
     */
    private static function assertStoredCloudUrl(string $url): void
    {
        $parts = parse_url($url);
        $scheme = strtolower((string)($parts['scheme'] ?? ''));
        if (!is_array($parts) || !in_array($scheme, ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20\x7f\\\\]/', $url)
            || (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80)) !== ($scheme === 'https' ? 443 : 80)) {
            throw new RuntimeException('素材存储地址无效');
        }
        $host = trim((string)$parts['host'], '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)
            && !\app\common\service\open_platform\OpenPolicy::isPublicIp($host)) {
            throw new RuntimeException('素材存储地址不能使用内部网络 IP');
        }
    }

    private static function sameObjectUrl(string $a, string $b): bool
    {
        $left = parse_url($a); $right = parse_url($b);
        if (!is_array($left) || !is_array($right)) return false;
        foreach (['scheme', 'host', 'port'] as $key) if (strtolower((string)($left[$key] ?? '')) !== strtolower((string)($right[$key] ?? ''))) return false;
        return rawurldecode((string)($left['path'] ?? '')) === rawurldecode((string)($right['path'] ?? ''));
    }

    private static function localPath(string $uri): string
    {
        $public = rtrim(app()->getRootPath(), '/\\') . '/public/';
        $root = realpath($public . 'uploads');
        $path = realpath($public . self::canonicalUri($uri));
        if (!$root || !$path || !str_starts_with($path, $root . DIRECTORY_SEPARATOR) || !is_file($path)) throw new RuntimeException('本地素材不可用');
        return $path;
    }

    private static function imageData(string $path): string
    {
        if (!is_file($path) || filesize($path) <= 0 || filesize($path) > self::MAX_IMAGE_BYTES) throw new RuntimeException('参考图片不可用或超过10MB');
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true) || !@getimagesize($path)) throw new RuntimeException('仅支持有效的JPEG、PNG或WebP图片');
        $bytes = file_get_contents($path);
        if ($bytes === false) throw new RuntimeException('参考图片读取失败');
        return 'data:' . $mime . ';base64,' . base64_encode($bytes);
    }

    private static function materialize(string $uri, string $target, int $tenant, int $user, int $fileType = FileEnum::VIDEO_TYPE): void
    {
        if (str_starts_with($uri, 'data:video/')) {
            if (strlen($uri) > (int)(self::MAX_VIDEO_BYTES * 1.4) || !preg_match('#^data:video/[a-zA-Z0-9.+-]+;base64,(.+)$#s', $uri, $match)) throw new RuntimeException('视频数据无效或过大');
            $bytes = base64_decode($match[1], true);
            if ($bytes === false) throw new RuntimeException('视频数据解析失败');
        } elseif (preg_match('#^https?://#i', $uri)) {
            // Some runtimes return an already managed local result as an absolute
            // web URL. Resolve only an exact owned origin/object before applying
            // the public-network downloader; never fetch a private network URL.
            $local = null;
            try {
                $canonical = self::canonicalUri($uri);
                $file = self::ownedFile($tenant, $user, $canonical, $fileType);
                $storage = self::storage($file, $tenant);
                if ($storage['storage_engine'] === 'local' && (self::sameObjectUrl($uri, self::managedUrl($canonical, $storage, $tenant))
                    || self::sameObjectUrl($uri, FileService::format($storage['storage_domain'], $canonical)))) $local = self::localPath($canonical);
            } catch (RuntimeException) { /* Unmanaged provider URLs continue through safe public HTTP. */ }
            if ($local !== null) {
                if (filesize($local) > self::MAX_VIDEO_BYTES || !copy($local, $target)) throw new RuntimeException('视频片段读取失败或过大');
                return;
            }
            $receipt = self::ownedCosSource($tenant, $user, $uri, [$fileType]);
            $bytes = $receipt
                ? ManagedStorageReader::readCloud($receipt, $tenant, self::MAX_VIDEO_BYTES, 120, $uri)
                : OpenSafeHttp::get($uri, self::MAX_VIDEO_BYTES, 120)['body'];
        } else {
            $canonical = self::canonicalUri($uri);
            $file = self::ownedFile($tenant, $user, $canonical, $fileType);
            $storage = self::storage($file, $tenant);
            if ($storage['storage_engine'] !== 'local') {
                $bytes = ManagedStorageReader::readCloud(['uri' => $canonical] + $storage, $tenant, self::MAX_VIDEO_BYTES, 120,
                    self::managedUrl($canonical, $storage, $tenant));
            } else {
                $path = self::localPath($canonical);
                if (filesize($path) > self::MAX_VIDEO_BYTES || !copy($path, $target)) throw new RuntimeException('视频片段读取失败或过大');
                return;
            }
        }
        if ($bytes === '' || strlen($bytes) > self::MAX_VIDEO_BYTES || file_put_contents($target, $bytes) !== strlen($bytes)) throw new RuntimeException('视频片段下载失败或过大');
    }

    private static function probe(string $path): array
    {
        $output = self::run([self::binary('ffprobe'), '-v', 'error', '-protocol_whitelist', 'file,pipe', '-show_streams', '-show_format', '-of', 'json', $path], 60);
        $info = json_decode($output, true, 512, JSON_THROW_ON_ERROR); $video = null; $hasAudio = false;
        foreach ($info['streams'] ?? [] as $stream) {
            if (($stream['codec_type'] ?? '') === 'video' && empty($stream['disposition']['attached_pic']) && $video === null) $video = $stream;
            if (($stream['codec_type'] ?? '') === 'audio') $hasAudio = true;
        }
        $duration = (float)($info['format']['duration'] ?? $video['duration'] ?? 0);
        if (!$video || (int)($video['width'] ?? 0) <= 0 || (int)($video['height'] ?? 0) <= 0 || !is_finite($duration) || $duration <= 0) throw new RuntimeException('视频文件损坏或没有有效视频轨道');
        return ['file_size'=>(int)filesize($path),'mime_type'=>(string)mime_content_type($path),'duration' => $duration, 'video_duration' => (float)($video['duration'] ?? $duration), 'width' => (int)$video['width'], 'height' => (int)$video['height'], 'has_audio' => $hasAudio, 'format' => (string)($info['format']['format_name'] ?? '')];
    }

    private static function binary(string $name): string
    {
        $configured = getenv('STUDIO_MEDIA_' . strtoupper($name)) ?: getenv('MICRO_VIDEO_' . strtoupper($name));
        $binary = \app\common\service\MediaBinaryService::resolve($name, $configured ? [$configured] : []);
        if ($binary !== '') return $binary;
        throw new MediaToolUnavailable($name);
    }

    private static function run(array $command, int $timeout): string
    {
        foreach (['proc_open', 'proc_get_status', 'proc_terminate', 'proc_close'] as $function) {
            if (!function_exists($function)) throw new MediaToolUnavailable($function);
        }
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, null, ['bypass_shell' => true]);
        if (!is_resource($process)) throw new MediaToolUnavailable('FFmpeg/FFprobe 执行权限');
        fclose($pipes[0]); stream_set_blocking($pipes[1], false); stream_set_blocking($pipes[2], false);
        $started = microtime(true); $output = ''; $error = ''; $code = -1;
        try {
            do {
                $output .= (string)stream_get_contents($pipes[1]); $error .= (string)stream_get_contents($pipes[2]);
                if (strlen($output) > 2097152 || strlen($error) > 262144) throw new RuntimeException('视频处理输出异常');
                $status = proc_get_status($process);
                if (!$status['running']) { $code = (int)$status['exitcode']; break; }
                if (microtime(true) - $started > $timeout) throw new RuntimeException('视频处理超时');
                usleep(20000);
            } while (true);
            $output .= (string)stream_get_contents($pipes[1]); $error .= (string)stream_get_contents($pipes[2]);
        } finally {
            if ($code < 0) { proc_terminate($process); usleep(100000); $status = proc_get_status($process); if ($status['running']) proc_terminate($process, 9); }
            fclose($pipes[1]); fclose($pipes[2]); $closed = proc_close($process); if ($code < 0) $code = $closed;
        }
        if (in_array($code, [126, 127], true)) throw new MediaToolUnavailable('FFmpeg/FFprobe 执行环境');
        if ($code !== 0) throw new RuntimeException('视频处理失败：' . mb_substr(trim($error), 0, 1000));
        return $output;
    }

    private static function workspace(): string
    {
        $path = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . '/studio-media-' . bin2hex(random_bytes(16));
        if (!mkdir($path, 0700)) throw new RuntimeException('视频临时目录创建失败');
        return $path;
    }

    private static function cleanup(string $workspace): void
    {
        foreach (glob($workspace . '/*') ?: [] as $file) if (is_file($file) || is_link($file)) @unlink($file);
        @rmdir($workspace);
    }
}
