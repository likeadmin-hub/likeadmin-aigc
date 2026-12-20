<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_motion;

use app\common\model\app\aigc_motion\AigcMotionAsset;
use app\common\service\app\aigc_image\AigcImageService;
use app\common\service\point\UserPointService;
use app\common\service\power\MarketImageModelRuntimeService;
use app\common\service\update\UpdateSourceClient;

/**
 * V2 Multimodal Asset Pipeline for aigc_motion.
 *
 * Bridges real platform capabilities into Motion Studio storyboards:
 * - AI Image Generation (MarketImageModelRuntimeService + AigcImageService)
 * - Real Sync TTS Voiceover (voice_tts/tts via UpdateSourceClient)
 * Gracefully degrades per-asset on upstream errors without breaking the storyboard run.
 */
final class MotionMediaPipelineService
{
    /**
     * Generate a real illustration/photo for a storyboard beat using tenant's active image models.
     *
     * @return array{asset_id: int, url: string, model_code: string}|null
     */
    public static function generateSceneImage(
        int $tenantId,
        int $userId,
        int $clipId,
        string $prompt,
        string $aspectRatio = '16:9',
        string $name = '分镜配图',
        string $preferredModelId = ''
    ): ?array {
        $prompt = trim($prompt);
        $preferredModelId = trim($preferredModelId);
        if ($prompt === '' || strtolower($preferredModelId) === 'none') {
            return null;
        }
        try {
            $options = MarketImageModelRuntimeService::options($tenantId);
            if (empty($options)) {
                return null;
            }
            $chosen = null;
            if ($preferredModelId !== '') {
                foreach ($options as $opt) {
                    $oid = (string)($opt['id'] ?? $opt['model_id'] ?? '');
                    $ocode = (string)($opt['model_code'] ?? $opt['code'] ?? '');
                    if ($oid === $preferredModelId || $ocode === $preferredModelId) {
                        $chosen = $opt;
                        break;
                    }
                }
            }
            if ($chosen === null) {
                $chosen = self::pickFastImageModel($options);
            }
            $modelId = (string)($chosen['id'] ?? $chosen['model_id'] ?? '');
            $modelCode = (string)($chosen['model_code'] ?? $chosen['code'] ?? '');
            if ($modelId === '') {
                return null;
            }

            $res = AigcImageService::generate($tenantId, $userId, [
                'prompt' => $prompt,
                'model_id' => $modelId,
                'ratio' => in_array($aspectRatio, ['16:9', '9:16', '1:1'], true) ? $aspectRatio : '16:9',
                'quantity' => 1,
            ]);

            $url = self::extractImageUrl($res);
            $taskId = (int)($res['task_id'] ?? $res['id'] ?? 0);

            if ($url === '' && $taskId > 0) {
                $deadline = time() + 90;
                while (time() < $deadline) {
                    usleep(1500000);
                    try {
                        AigcImageService::refreshMarketTask($tenantId, $taskId, $userId);
                    } catch (\Throwable) {
                        // Ignore transient refresh warning
                    }
                    $detail = AigcImageService::taskDetail($tenantId, $taskId, $userId);
                    $status = strtolower((string)($detail['status'] ?? $detail['task']['status'] ?? ''));
                    $url = self::extractImageUrl($detail);
                    if ($url !== '' || in_array($status, ['success', 'succeeded', 'failed', 'error', 'canceled'], true)) {
                        break;
                    }
                }
            }

            if ($url === '') {
                return null;
            }

            $asset = AigcMotionAsset::create([
                'clip_id' => $clipId,
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'kind' => 'image',
                'name' => mb_substr($name, 0, 128, 'UTF-8'),
                'file_url' => mb_substr($url, 0, 500, 'UTF-8'),
                'meta_json' => ['source' => 'v2_image_pipeline', 'model_code' => $modelCode, 'prompt' => mb_substr($prompt, 0, 240, 'UTF-8')],
                'status' => 1,
            ]);

            return [
                'asset_id' => (int)$asset->id,
                'url' => $url,
                'model_code' => $modelCode,
            ];
        } catch (\Throwable $e) {
            \think\facade\Log::warning('aigc_motion V2 image gen skipped: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * List available trained TTS voices from upstream voice_tts/list_voices (cached 10 min).
     *
     * @return array<int, array{id: string, name: string}>
     */
    public static function listVoices(): array
    {
        $cacheKey = 'aigc_motion:tts_voices_list_v1';
        try {
            $cached = \think\facade\Cache::get($cacheKey);
            if (is_array($cached) && !empty($cached)) {
                return $cached;
            }
        } catch (\Throwable) {
        }

        $voices = [];
        try {
            $source = UpdateSourceClient::getSource();
            $key = trim((string)($source['active_api_key'] ?? $source['api_key'] ?? $source['license_key'] ?? ''));
            $baseRaw = (string)($source['active_base_url'] ?? $source['base_url'] ?? '');
            $parts = parse_url($baseRaw);
            if ($key === '' || empty($parts['host'])) {
                return [];
            }
            $base = ($parts['scheme'] ?? 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
            $ch = curl_init($base . '/api/v1/apps/voice_tts/list_voices');
            if ($ch === false) {
                return [];
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 8,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_HTTPHEADER => [
                    'Authorization: Bearer ' . $key,
                    'X-Api-Key: ' . $key,
                ],
            ]);
            $raw = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if (is_string($raw) && $code >= 200 && $code < 300) {
                $decoded = json_decode($raw, true);
                $items = $decoded['data']['items'] ?? $decoded['items'] ?? [];
                $seenNames = [];
                if (is_array($items)) {
                    foreach ($items as $it) {
                        $id = trim((string)($it['id'] ?? $it['model_id'] ?? ''));
                        $state = strtolower((string)($it['state'] ?? 'trained'));
                        $title = trim((string)($it['title'] ?? $it['name'] ?? ''));
                        if ($id === '' || ($state !== '' && $state !== 'trained')) {
                            continue;
                        }
                        if ($title === '') {
                            $title = '音色 ' . substr($id, 0, 6);
                        }
                        if (isset($seenNames[$title])) {
                            continue;
                        }
                        $seenNames[$title] = true;
                        $voices[] = ['id' => $id, 'name' => mb_substr($title, 0, 24, 'UTF-8')];
                        if (count($voices) >= 24) {
                            break;
                        }
                    }
                }
            }
            if (!empty($voices)) {
                try {
                    \think\facade\Cache::set($cacheKey, $voices, 600);
                } catch (\Throwable) {
                }
            }
        } catch (\Throwable) {
        }
        return $voices;
    }

    /**
     * Resolve a single stable TTS voice `reference_id` so every beat in a storyboard
     * speaks with the exact same voice timbre (never randomizing per sentence).
     */
    public static function resolveDefaultVoiceId(string $preferredVoiceId = ''): string
    {
        $preferred = trim($preferredVoiceId);
        if (strtolower($preferred) === 'none') {
            return 'none';
        }
        if ($preferred !== '') {
            return $preferred;
        }
        $voices = self::listVoices();
        return (string)($voices[0]['id'] ?? '');
    }

    /**
     * Synthesize real MP3 voiceover via platform voice_tts/tts endpoint.
     *
     * @return array{asset_id: int, url: string, duration_ms: int, voice_id: string}|null
     */
    public static function synthesizeVoiceover(
        int $tenantId,
        int $userId,
        int $clipId,
        string $text,
        string $name = '旁白配音',
        string $voiceId = ''
    ): ?array {
        $text = trim(preg_replace('/（[^）]{0,20}）|\([^)]{0,20}\)|【[^】]{0,20}】/u', '', $text) ?? $text);
        if ($text === '' || strtolower(trim($voiceId)) === 'none') {
            return null;
        }
        // Sync TTS supports up to 500 characters cleanly
        $text = mb_substr($text, 0, 480, 'UTF-8');
        $charCount = mb_strlen($text, 'UTF-8');
        $chargePoints = 0.0;
        $chargeSn = '';
        try {
            $source = UpdateSourceClient::getSource();
            $key = trim((string)($source['active_api_key'] ?? $source['api_key'] ?? $source['license_key'] ?? ''));
            $baseRaw = (string)($source['active_base_url'] ?? $source['base_url'] ?? '');
            $parts = parse_url($baseRaw);
            if ($key === '' || empty($parts['host'])) {
                return null;
            }

            // User pays TTS synthesis cost (per 100 chars, auto-refunded if upstream fails)
            $ttsQuote = MotionConfigService::quoteTtsPoints($tenantId, $charCount);
            if (!empty($ttsQuote['billing_enabled']) && (float)$ttsQuote['total_points'] > 0 && $userId > 0) {
                $chargePoints = (float)$ttsQuote['total_points'];
                $chargeSn = 'motion_tts_' . $tenantId . '_' . $clipId . '_' . substr(bin2hex(random_bytes(4)), 0, 8);
                UserPointService::assertEnough($userId, $chargePoints);
                UserPointService::consume(
                    $userId,
                    $chargePoints,
                    $chargeSn,
                    sprintf('Motion动画配音合成 (%d字)', $charCount),
                    ['app_code' => 'aigc_motion', 'clip_id' => $clipId, 'chars' => $charCount, 'unit_price' => $ttsQuote['unit_price']]
                );
            }

            $base = ($parts['scheme'] ?? 'https') . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
            $endpoint = $base . '/api/v1/apps/voice_tts/tts';

            $ch = curl_init($endpoint);
            if ($ch === false) {
                if ($chargePoints > 0 && $chargeSn !== '' && $userId > 0) {
                    UserPointService::refund($userId, $chargePoints, $chargeSn . '_refund', 'Motion动画配音失败退款');
                }
                return null;
            }
            $resolvedVoiceId = self::resolveDefaultVoiceId($voiceId);
            $payload = [
                'text' => $text,
                'format' => 'mp3',
                'model' => 's2-pro',
                'normalize' => true,
            ];
            if ($resolvedVoiceId !== '' && $resolvedVoiceId !== 'none') {
                $payload['reference_id'] = $resolvedVoiceId;
            }
            $body = json_encode($payload, JSON_UNESCAPED_UNICODE);
            curl_setopt_array($ch, [
                CURLOPT_POST => true,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 25,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_HTTPHEADER => [
                    'Content-Type: application/json',
                    'Authorization: Bearer ' . $key,
                    'X-Api-Key: ' . $key,
                ],
                CURLOPT_POSTFIELDS => $body,
            ]);
            $respRaw = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);

            if (!is_string($respRaw) || $httpCode < 200 || $httpCode >= 300) {
                if ($chargePoints > 0 && $chargeSn !== '' && $userId > 0) {
                    UserPointService::refund($userId, $chargePoints, $chargeSn . '_refund', 'Motion动画配音失败退款');
                }
                return null;
            }
            $data = json_decode($respRaw, true);
            $audioUrl = (string)($data['data']['audio_url'] ?? $data['data']['result']['audio_url'] ?? $data['audio_url'] ?? '');
            if ($audioUrl === '' || !preg_match('~^https?://~i', $audioUrl)) {
                if ($chargePoints > 0 && $chargeSn !== '' && $userId > 0) {
                    UserPointService::refund($userId, $chargePoints, $chargeSn . '_refund', 'Motion动画配音失败退款');
                }
                return null;
            }

            $durationMs = (int)($data['data']['duration_ms'] ?? 0);
            if ($durationMs <= 0 && !empty($data['data']['duration'])) {
                $durationMs = (int)round((float)$data['data']['duration'] * 1000);
            }
            if ($durationMs <= 0) {
                $durationMs = self::probeRemoteMp3DurationMs($audioUrl);
            }
            if ($durationMs <= 0) {
                // Conservative fallback Chinese speech pace (~3.3 chars/sec) so audio is never cut short
                $durationMs = max(2500, (int)round((mb_strlen($text, 'UTF-8') / 3.3) * 1000));
            }

            $asset = AigcMotionAsset::create([
                'clip_id' => $clipId,
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'kind' => 'audio',
                'name' => mb_substr($name, 0, 128, 'UTF-8'),
                'file_url' => mb_substr($audioUrl, 0, 500, 'UTF-8'),
                'duration_ms' => $durationMs,
                'meta_json' => ['source' => 'v2_tts_pipeline', 'voice_id' => $resolvedVoiceId, 'chars' => mb_strlen($text, 'UTF-8')],
                'status' => 1,
            ]);

            return [
                'asset_id' => (int)$asset->id,
                'url' => $audioUrl,
                'duration_ms' => $durationMs,
                'voice_id' => $resolvedVoiceId,
                'charged_points' => $chargePoints,
            ];
        } catch (\Throwable $e) {
            if ($chargePoints > 0 && $chargeSn !== '' && $userId > 0) {
                try {
                    UserPointService::refund($userId, $chargePoints, $chargeSn . '_refund', 'Motion动画配音异常退款');
                } catch (\Throwable) {
                }
            }
            \think\facade\Log::warning('aigc_motion V2 TTS skipped: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Accurately measure remote MP3 duration in milliseconds by parsing MPEG Layer-III frames
     * (pure PHP, zero external binary dependency, handles both CBR & VBR).
     */
    public static function probeRemoteMp3DurationMs(string $url): int
    {
        if (!preg_match('~^https?://~i', $url)) {
            return 0;
        }
        try {
            $ch = curl_init($url);
            if ($ch === false) {
                return 0;
            }
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_TIMEOUT => 12,
                CURLOPT_CONNECTTIMEOUT => 5,
            ]);
            $bytes = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if (!is_string($bytes) || $code < 200 || $code >= 300 || strlen($bytes) < 128) {
                return 0;
            }

            return self::parseMp3BytesDurationMs($bytes);
        } catch (\Throwable) {
            return 0;
        }
    }

    private static function parseMp3BytesDurationMs(string $data): int
    {
        $len = strlen($data);
        $offset = 0;
        // Skip ID3v2 tag if present
        if ($len >= 10 && substr($data, 0, 3) === 'ID3') {
            $size = ((ord($data[6]) & 0x7F) << 21)
                | ((ord($data[7]) & 0x7F) << 14)
                | ((ord($data[8]) & 0x7F) << 7)
                | (ord($data[9]) & 0x7F);
            $offset = 10 + $size;
            if ((ord($data[5]) & 0x10) !== 0) {
                $offset += 10; // footer
            }
        }

        $bitratesV1 = [0, 32, 40, 48, 56, 64, 80, 96, 112, 128, 160, 192, 224, 256, 320, 0];
        $bitratesV2 = [0, 8, 16, 24, 32, 40, 48, 56, 64, 80, 96, 112, 128, 144, 160, 0];
        $sampleRates = [
            3 => [44100, 48000, 32000], // MPEG 1
            2 => [22050, 24000, 16000], // MPEG 2
            0 => [11025, 12000, 8000],  // MPEG 2.5
        ];

        $totalSec = 0.0;
        $frames = 0;
        while ($offset + 4 <= $len) {
            $b1 = ord($data[$offset]);
            $b2 = ord($data[$offset + 1]);
            if ($b1 !== 0xFF || ($b2 & 0xE0) !== 0xE0) {
                $offset++;
                continue;
            }
            $verBits = ($b2 >> 3) & 0x03;
            $layerBits = ($b2 >> 1) & 0x03;
            if ($verBits === 1 || $layerBits !== 1) { // Only Layer III
                $offset++;
                continue;
            }
            $b3 = ord($data[$offset + 2]);
            $brIdx = ($b3 >> 4) & 0x0F;
            $srIdx = ($b3 >> 2) & 0x03;
            $pad = ($b3 >> 1) & 0x01;
            if ($brIdx === 0 || $brIdx === 15 || $srIdx === 3) {
                $offset++;
                continue;
            }
            $sr = $sampleRates[$verBits][$srIdx] ?? 0;
            $br = ($verBits === 3 ? $bitratesV1[$brIdx] : $bitratesV2[$brIdx]) * 1000;
            if ($sr <= 0 || $br <= 0) {
                $offset++;
                continue;
            }
            $samplesPerFrame = $verBits === 3 ? 1152 : 576;
            $frameLen = (int)floor(($samplesPerFrame / 8.0) * ($br / $sr)) + $pad;
            if ($frameLen < 4 || $offset + $frameLen > $len) {
                break;
            }
            $totalSec += $samplesPerFrame / $sr;
            $frames++;
            $offset += $frameLen;
        }

        return $frames > 0 ? (int)round($totalSec * 1000) : 0;
    }

    /**
     * @param array<int, array<string, mixed>> $options
     * @return array<string, mixed>
     */
    private static function pickFastImageModel(array $options): array
    {
        $preferred = ['seedream-5-0-flash', 'flux-3-klein', 'nano-banana-2-1', 'qwen-image-2-1'];
        foreach ($preferred as $want) {
            foreach ($options as $opt) {
                $code = strtolower((string)($opt['model_code'] ?? $opt['code'] ?? ''));
                if ($code === $want) {
                    return $opt;
                }
            }
        }
        return $options[0];
    }

    /** @param array<string, mixed> $res */
    private static function extractImageUrl(array $res): string
    {
        $candidates = [
            $res['image_url'] ?? null,
            $res['url'] ?? null,
            $res['images'][0]['url'] ?? null,
            $res['images'][0]['image_url'] ?? null,
            $res['results'][0]['image_url'] ?? null,
            $res['results'][0]['url'] ?? null,
            is_string($res['images'][0] ?? null) ? $res['images'][0] : null,
            $res['result_urls'][0] ?? null,
            $res['data']['images'][0]['url'] ?? null,
        ];
        foreach ($candidates as $c) {
            if (is_string($c) && trim($c) !== '') {
                return trim($c);
            }
        }
        return '';
    }
}
