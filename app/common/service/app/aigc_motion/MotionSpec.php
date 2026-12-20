<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_motion;

/**
 * Canonical output specification for aigc_motion V1.
 * Supports 1080P / 2K / 4K across 16:9 / 9:16 / 1:1, up to 5 minutes (300,000 ms).
 */
final class MotionSpec
{
    public const TIMELINE_SCHEMA_VERSION = 'timeline-v1';
    public const MAX_DURATION_MS = 300000; // 5 minutes
    public const MIN_DURATION_MS = 1000;   // 1 second
    public const SEGMENT_THRESHOLD_MS = 60000; // Split renders > 60s into chunks
    public const SEGMENT_LENGTH_MS = 30000;    // 30s per chunk for 2K/4K memory safety

    public const ASPECT_RATIOS = ['16:9', '9:16', '1:1'];
    public const RESOLUTIONS = ['1080p', '2k', '4k'];
    public const ALLOWED_FPS = [25, 30, 60];

    /**
     * Exact output dimensions and scale factor relative to the logical 1080p canvas.
     *
     * @var array<string, array<string, array{width: int, height: int, scale: float, crf: int}>>
     */
    private const MATRIX = [
        '16:9' => [
            '1080p' => ['width' => 1920, 'height' => 1080, 'scale' => 1.0, 'crf' => 20],
            '2k' => ['width' => 2560, 'height' => 1440, 'scale' => 1.3333, 'crf' => 19],
            '4k' => ['width' => 3840, 'height' => 2160, 'scale' => 2.0, 'crf' => 18],
        ],
        '9:16' => [
            '1080p' => ['width' => 1080, 'height' => 1920, 'scale' => 1.0, 'crf' => 20],
            '2k' => ['width' => 1440, 'height' => 2560, 'scale' => 1.3333, 'crf' => 19],
            '4k' => ['width' => 2160, 'height' => 3840, 'scale' => 2.0, 'crf' => 18],
        ],
        '1:1' => [
            '1080p' => ['width' => 1080, 'height' => 1080, 'scale' => 1.0, 'crf' => 20],
            '2k' => ['width' => 1440, 'height' => 1440, 'scale' => 1.3333, 'crf' => 19],
            '4k' => ['width' => 2160, 'height' => 2160, 'scale' => 2.0, 'crf' => 18],
        ],
    ];

    /**
     * Resolve exact pixel geometry and encoding profile for an aspect ratio + resolution tier.
     *
     * @return array{aspect_ratio: string, resolution: string, logical_width: int, logical_height: int, width: int, height: int, scale: float, crf: int}
     */
    public static function resolveGeometry(string $aspectRatio, string $resolution): array
    {
        $ratio = trim($aspectRatio);
        $res = strtolower(trim($resolution));

        if (!in_array($ratio, self::ASPECT_RATIOS, true)) {
            throw new \InvalidArgumentException('不支持的画幅比例，仅允许：16:9、9:16、1:1。');
        }
        if (!in_array($res, self::RESOLUTIONS, true)) {
            throw new \InvalidArgumentException('不支持的输出清晰度，仅允许：1080p、2k、4k。');
        }

        $logical = self::MATRIX[$ratio]['1080p'];
        $target = self::MATRIX[$ratio][$res];

        return [
            'aspect_ratio' => $ratio,
            'resolution' => $res,
            'logical_width' => $logical['width'],
            'logical_height' => $logical['height'],
            'width' => $target['width'],
            'height' => $target['height'],
            'scale' => $target['scale'],
            'crf' => $target['crf'],
        ];
    }

    public static function normalizeFps(int $fps): int
    {
        return in_array($fps, self::ALLOWED_FPS, true) ? $fps : 30;
    }

    /**
     * Build deterministic render segments so 2K/4K and long videos (up to 5 minutes)
     * never exceed single headless-Chromium memory budgets.
     *
     * @return array<int, array{index: int, start_ms: int, end_ms: int, duration_ms: int}>
     */
    public static function buildRenderSegments(int $durationMs, string $resolution = '1080p'): array
    {
        if ($durationMs <= 0) {
            throw new \InvalidArgumentException('视频总时长必须大于 0。');
        }
        if ($durationMs > self::MAX_DURATION_MS) {
            throw new \InvalidArgumentException('视频总时长超过上限（最长支持 5 分钟 / 300 秒）。');
        }

        $res = strtolower(trim($resolution));
        $forceChunk = ($res === '4k' && $durationMs > 30000)
            || ($res === '2k' && $durationMs > 45000)
            || $durationMs > self::SEGMENT_THRESHOLD_MS;

        if (!$forceChunk) {
            return [[
                'index' => 0,
                'start_ms' => 0,
                'end_ms' => $durationMs,
                'duration_ms' => $durationMs,
            ]];
        }

        $chunkLen = $res === '4k' ? 20000 : self::SEGMENT_LENGTH_MS;
        $segments = [];
        $index = 0;
        for ($start = 0; $start < $durationMs; $start += $chunkLen) {
            $end = min($durationMs, $start + $chunkLen);
            $segments[] = [
                'index' => $index++,
                'start_ms' => $start,
                'end_ms' => $end,
                'duration_ms' => $end - $start,
            ];
        }

        return $segments;
    }
}
