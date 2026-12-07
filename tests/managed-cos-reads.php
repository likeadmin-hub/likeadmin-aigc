<?php
declare(strict_types=1);

namespace app\common\service\open_platform {
    function dns_get_record(string $host, int $type): array
    {
        $ip = match ($host) {
            'fixture-1234567890.cos.ap-guangzhou.myqcloud.com', 'foreign.example.test' => '169.254.0.47',
            'public.example.test' => '93.184.216.34',
            default => throw new \LogicException('Unexpected DNS lookup: ' . $host),
        };
        return $type === DNS_A ? [['ip' => $ip]] : [];
    }
}

namespace Qcloud\Cos {
    final class Client
    {
        public static array $objects = [];
        public static array $reads = [];
        public static array $objectSizes = [];

        public function __construct(array $config)
        {
            if ($config['region'] !== 'ap-guangzhou' || $config['scheme'] !== 'https') {
                throw new \LogicException('Unexpected COS configuration');
            }
        }

        public function getObject(array $request): array
        {
            if ($request['Bucket'] !== 'fixture-1234567890' || $request['@http']['allow_redirects']) {
                throw new \LogicException('Unexpected COS destination');
            }
            self::$reads[] = $request['Key'];
            if (!isset(self::$objects[$request['Key']])) {
                throw new \LogicException('Unexpected COS object');
            }
            if (isset(self::$objectSizes[$request['Key']])) {
                $request['@http']['progress'](self::$objectSizes[$request['Key']], 0);
            }
            return ['Body' => self::$objects[$request['Key']]];
        }
    }
}

namespace {
    use app\common\service\ai\StudioMediaInputService as Media;
    use app\common\service\ai\MediaToolUnavailable;
    use app\common\service\app\aigc_animate_replace\AnimateReplaceService;
    use app\common\service\app\aigc_canvas\CanvasTemplateMediaStorage as CanvasTemplate;
    use app\common\service\app\aigc_depth_replication\DepthJobs;
    use app\common\service\app\aigc_image_translate\AigcImageTranslateService;
    use app\common\service\app\aigc_llm\agent\{AgentDocumentReader, AgentMediaReader};
    use app\common\service\app\aigc_motion_sync\MotionSyncService;
    use app\common\service\app\aigc_music\AigcMusicExportDownload;
    use app\common\service\app\aigc_video_enhance\VideoEnhanceService;
    use app\common\service\AudioDurationService;
    use app\common\service\decorate\agent\DecorationAgentMediaService;
    use app\common\service\open_platform\{OpenException, OpenMaterials, OpenSafeHttp, OpenStore};
    use app\common\service\power\MarketGenerationMedia;
    use Qcloud\Cos\Client;
    use think\facade\Db;

    require dirname(__DIR__) . '/runtime-loader.php';
    (new AigcRuntimeApp(dirname(__DIR__)))->initialize();
    set_exception_handler(static function (Throwable $error): void {
        fwrite(STDERR, (string)$error . "\n");
        exit(1);
    });
    $db = config('database.connections.mysql');
    if (getenv('AIGC_COS_LOCAL_TEST') !== '1' || !in_array($db['hostname'], ['127.0.0.1', 'localhost'], true)
        || !in_array($db['database'], ['x_cn', 'z_cn'], true)) {
        throw new RuntimeException('Run only against the explicitly selected local fixture database');
    }

    function check(bool $condition, string $message): void
    {
        if (!$condition) throw new RuntimeException($message);
    }

    function blocked(callable $action): void
    {
        try {
            $action();
        } catch (OpenException $error) {
            if ($error->errorType === 'invalid_url') return;
            throw $error;
        }
        throw new RuntimeException('Expected public-network rejection');
    }

    $tenant = random_int(100000000, 1900000000);
    $user = 13;
    $prefix = 'uploads/cos-fixture-' . bin2hex(random_bytes(10)) . '/';
    $domain = 'https://fixture-1234567890.cos.ap-guangzhou.myqcloud.com';
    $storage = ['storage_scope' => 'tenant', 'storage_engine' => 'qcloud', 'storage_domain' => $domain];
    $wav = 'RIFF' . pack('V', 16036) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 16000, 2, 16)
        . 'data' . pack('V', 16000) . str_repeat("\0", 16000);
    $media = [
        'panel.png' => [10, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+X2i0AAAAASUVORK5CYII=')],
        'clip.mp4' => [20, file_get_contents(__DIR__ . '/open-platform/fixtures/music-export.mp4')],
        'voice.wav' => [30, $wav],
        'summary.txt' => [30, 'Owned material from the COS fixture.'],
    ];

    Db::startTrans();
    try {
        Db::name('tenant_config')->insert(['tenant_id' => $tenant, 'type' => 'storage', 'name' => 'qcloud', 'value' => json_encode([
            'bucket' => 'fixture-1234567890', 'region' => 'ap-guangzhou', 'domain' => $domain,
            'access_key' => 'fixture-id', 'secret_key' => 'fixture-secret',
        ], JSON_THROW_ON_ERROR)]);
        foreach ($media as $name => [$type, $bytes]) {
            Db::name('tenant_file')->insert(['tenant_id' => $tenant, 'source' => 1, 'source_id' => $user,
                'type' => $type, 'name' => $name, 'uri' => $prefix . $name, 'create_time' => time()] + $storage);
            Client::$objects[$prefix . $name] = $bytes;
        }
        $videoUrl = $domain . '/' . $prefix . 'clip.mp4';
        $motionInput = ['image' => ['uri' => $prefix . 'panel.png'], 'video' => ['uri' => $prefix . 'clip.mp4']];
        $animateInput = ['image_uri' => $prefix . 'panel.png', 'video_uri' => $prefix . 'clip.mp4'];
        if (in_array('--no-process', $argv, true)) {
            check(!function_exists('proc_open'), 'Disable proc_open for this test mode');
            $entryPoints = [
                'reference source' => fn() => Media::validateVideo($tenant, $user, $videoUrl),
                'depth replication' => fn() => DepthJobs::create($tenant, $user, ['kind' => 'analyze', 'uri' => $videoUrl,
                    'request_id' => 'no-process-fixture']),
                'motion sync' => fn() => MotionSyncService::validateMedia($tenant, $user, $motionInput),
                'animate replace' => fn() => AnimateReplaceService::media($tenant, $user, $animateInput),
            ];
            foreach ($entryPoints as $name => $entryPoint) {
                try {
                    $entryPoint();
                    throw new RuntimeException($name . ' silently accepted the unavailable media toolchain');
                } catch (MediaToolUnavailable $error) {
                    check(str_contains($error->getMessage(), 'proc_open'), $name . ' reported the wrong missing dependency');
                }
            }
            echo "PASS all four video entry points report the unavailable PHP process function\n";
            return;
        }
        blocked(fn() => OpenSafeHttp::resolve($videoUrl, false));
        check(OpenSafeHttp::resolve('https://public.example.test/clip.mp4', false)[1] === '93.184.216.34',
            'Public-only network checks changed');
        OpenMaterials::checkUrls($tenant, $user, ['reference_video_url' => $videoUrl]);
        OpenMaterials::checkUrls($tenant, $user, ['reference_video_url' => $videoUrl . '?sign=q-signature%3Dfixture&']);
        blocked(fn() => OpenMaterials::checkUrls($tenant, $user + 1, ['reference_video_url' => $videoUrl]));
        blocked(fn() => OpenMaterials::checkUrls($tenant + 1, $user, ['reference_video_url' => $videoUrl]));
        blocked(fn() => OpenMaterials::checkUrls($tenant, $user, ['webhook_url' => $videoUrl]));
        blocked(fn() => OpenMaterials::checkUrls($tenant, $user, ['webhook' => ['url' => $videoUrl]]));
        blocked(fn() => OpenMaterials::checkUrls($tenant, $user, ['reference_video_url' => $videoUrl . '?imageMogr2=thumbnail']));
        blocked(fn() => OpenMaterials::checkUrls($tenant, $user, ['reference_video_url' => 'https://foreign.example.test/' . $prefix . 'clip.mp4']));

        $facts = Media::validateVideo($tenant, $user, $prefix . 'clip.mp4', 15);
        check($facts['duration'] > 0, 'Managed source video could not be probed');
        check(MotionSyncService::validateMedia($tenant, $user, $motionInput)['video']['duration'] === $facts['duration'],
            'Motion sync did not measure tenant-owned COS media');
        check(AnimateReplaceService::media($tenant, $user, $animateInput)['video']['duration'] === $facts['duration'],
            'Animate replace did not measure tenant-owned COS media');
        foreach (['panel.png' => '目标角色图片', 'clip.mp4' => '原视频'] as $name => $label) {
            $key = $prefix . $name;
            Client::$objectSizes[$key] = 10 * 1024 * 1024 + 1;
            // Clear fixture metadata so the bounded read runs even after a successful quote.
            Db::name('tenant_file')->where(['tenant_id' => $tenant, 'uri' => $key])->update(['update_time' => time()]);
            try {
                AnimateReplaceService::media($tenant, $user, $animateInput);
                throw new RuntimeException('Animate replace accepted oversized COS media');
            } catch (InvalidArgumentException $error) {
                check(str_contains($error->getMessage(), $label) && str_contains($error->getMessage(), '10 MB'),
                    'Animate replace did not identify the oversized input');
            } finally {
                unset(Client::$objectSizes[$key]);
            }
        }
        $enhanceFacts = new ReflectionMethod(VideoEnhanceService::class, 'videoFacts');
        check(abs($enhanceFacts->invoke(null, $tenant, $user, '', $videoUrl, 30)['duration'] - $facts['duration']) < 0.01,
            'Video enhancement did not measure a pasted owned COS URL');
        $task = DepthJobs::create($tenant, $user, ['kind' => 'analyze', 'uri' => $prefix . 'clip.mp4', 'request_id' => 'cos-read-fixture']);
        check($task['status'] === 'queued', 'Deep replication did not accept an owned cloud file');
        $file = tmpfile();
        try {
            Media::copyOwnedVideo($tenant, $user, $prefix . 'clip.mp4', stream_get_meta_data($file)['uri']);
            check(file_get_contents(stream_get_meta_data($file)['uri']) === $media['clip.mp4'][1], 'Worker original changed');
        } finally {
            fclose($file);
        }
        $materialize = new ReflectionMethod(Media::class, 'materialize');
        $file = tmpfile();
        try {
            $destination = stream_get_meta_data($file)['uri'];
            $materialize->invoke(null, $videoUrl, $destination, $tenant, $user);
            check(file_get_contents($destination) === $media['clip.mp4'][1], 'Owned absolute video did not use COS storage');
            blocked(fn() => $materialize->invoke(null, $videoUrl, $destination, $tenant, $user + 1));
            blocked(fn() => $materialize->invoke(null, $videoUrl . '?ci-process=snapshot', $destination, $tenant, $user));
        } finally {
            fclose($file);
        }
        $duration = MarketGenerationMedia::withOwner($tenant, $user, fn() => MarketGenerationMedia::seconds(['video_url' => $videoUrl]));
        check(abs($duration - $facts['duration']) < 0.01, 'Market metering differs from measured source duration');
        blocked(fn() => MarketGenerationMedia::seconds(['video_url' => $videoUrl]));

        $resultUri = $prefix . 'open-result.mp4';
        $resultUrl = $domain . '/' . $resultUri;
        Client::$objects[$resultUri] = $media['clip.mp4'][1];
        OpenStore::table('file')->insert(['tenant_id' => $tenant, 'user_id' => $user, 'file_id' => 'of_' . bin2hex(random_bytes(16)),
            'uri' => $resultUri, 'name' => 'open-result.mp4', 'mime' => 'video/mp4', 'size' => strlen(Client::$objects[$resultUri])]
            + $storage + OpenStore::timestamp());
        OpenMaterials::checkUrls($tenant, $user, ['reference_video_url' => $resultUrl]);
        $resultDuration = MarketGenerationMedia::withOwner($tenant, $user, fn() => MarketGenerationMedia::seconds(['video_url' => $resultUrl]));
        check(abs($resultDuration - $duration) < 0.01, 'Open API result could not be reused as a measured reference');
        blocked(fn() => MarketGenerationMedia::withOwner($tenant, $user + 1, fn() => MarketGenerationMedia::seconds(['video_url' => $resultUrl])));

        Media::validateImages($tenant, $user, [['uri' => $prefix . 'panel.png']], 1, [
            'max_mb' => 1, 'mimes' => ['image/png'], 'min_pixels' => 1, 'max_pixels' => 100, 'max_ratio' => 1,
        ]);
        $image = $media['panel.png'][1];
        $imageUri = $prefix . 'panel.png';
        $imageSize = new ReflectionMethod(AigcImageTranslateService::class, 'sourceImageSize');
        check($imageSize->invoke(null, $imageUri, $tenant, $user) === [1, 1], 'Image translation did not read the PC upload key');
        check($imageSize->invoke(null, $imageUri, $tenant, $user + 1) === [0, 0], 'Image translation read another user’s key');
        $digest = hash('sha256', $image);
        Db::name('tenant_config')->insert(['tenant_id' => $tenant, 'type' => 'aigc_canvas_template',
            'name' => 'media_' . substr($digest, 0, 48), 'value' => json_encode([
                'uri' => $imageUri, 'checksum' => $digest, 'mime_type' => 'image/png', 'file_size' => strlen($image),
            ] + $storage, JSON_THROW_ON_ERROR)]);
        $template = (new CanvasTemplate($tenant))->copy($domain . '/' . $imageUri, 'image');
        check($template['file']['checksum'] === $digest, 'Template did not read and recognize its stored image');
        $readDecoration = new ReflectionMethod(DecorationAgentMediaService::class, 'readImage');
        check($readDecoration->invoke(null, $tenant, ['uri' => $imageUri] + $storage, $domain . '/' . $imageUri) === $image,
            'Decoration image bytes changed');
        check(abs(AudioDurationService::detect($prefix . 'voice.wav', $tenant) - 1) < 0.01, 'Owned audio duration not measured');

        $fileId = 'of_' . bin2hex(random_bytes(16));
        OpenStore::table('file')->insert(['tenant_id' => $tenant, 'user_id' => $user, 'file_id' => $fileId,
            'uri' => $prefix . 'summary.txt', 'name' => 'summary.txt', 'size' => strlen($media['summary.txt'][1])] + $storage);
        check(trim(AgentDocumentReader::read($tenant, $user, $fileId)) === $media['summary.txt'][1], 'Agent document bytes changed');
        check(AgentMediaReader::withFile($tenant, $user, $fileId, static fn($path) => file_get_contents($path)) === $media['summary.txt'][1],
            'Agent media staging failed');

        $exportId = Db::name('aigc_music_export')->insertGetId(['tenant_id' => $tenant, 'user_id' => $user, 'result_id' => 0,
            'export_type' => 'wav', 'status' => 'success', 'file_uri' => $prefix . 'voice.wav', 'result_json' => json_encode([
                'sha256' => hash('sha256', $wav), 'file_size' => strlen($wav), 'mime_type' => 'audio/wav',
            ], JSON_THROW_ON_ERROR)] + $storage);
        check(AigcMusicExportDownload::read($tenant, $user, $exportId)['body'] === $wav, 'Verified export bytes changed');
        check(in_array($prefix . 'clip.mp4', Client::$reads, true), 'Owned video skipped COS object reading');
        echo "PASS managed COS inputs, worker source, billing probes, Agent reads, export and external URL boundaries\n";
    } finally {
        Db::rollback();
    }
}
