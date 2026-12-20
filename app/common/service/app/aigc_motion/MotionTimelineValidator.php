<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_motion;

/**
 * Validates and normalizes `timeline-v1` JSON documents shared between
 * frontend studio, Agent tools, and the isolated Docker render worker.
 */
final class MotionTimelineValidator
{
    public const TRACK_TYPES = ['motion', 'subtitle', 'video', 'audio'];

    /**
     * Create an empty `timeline-v1` skeleton.
     *
     * @return array<string, mixed>
     */
    public static function emptyTimeline(string $aspectRatio = '16:9', string $resolution = '1080p', int $fps = 30): array
    {
        $geom = MotionSpec::resolveGeometry($aspectRatio, $resolution);
        return [
            'schema_version' => MotionSpec::TIMELINE_SCHEMA_VERSION,
            'canvas' => [
                'aspect_ratio' => $geom['aspect_ratio'],
                'resolution' => $geom['resolution'],
                'width' => $geom['width'],
                'height' => $geom['height'],
                'logical_width' => $geom['logical_width'],
                'logical_height' => $geom['logical_height'],
                'fps' => MotionSpec::normalizeFps($fps),
                'background' => '#0A0A0D',
            ],
            'duration_ms' => 0,
            'tracks' => [
                ['id' => 'track_motion_1', 'type' => 'motion', 'name' => '动效字卡轨', 'z_index' => 30, 'muted' => false, 'items' => []],
                ['id' => 'track_subtitle_1', 'type' => 'subtitle', 'name' => '字幕轨', 'z_index' => 20, 'muted' => false, 'items' => []],
                ['id' => 'track_video_1', 'type' => 'video', 'name' => '视频轨', 'z_index' => 10, 'muted' => false, 'items' => []],
                ['id' => 'track_audio_1', 'type' => 'audio', 'name' => '音频轨', 'z_index' => 5, 'muted' => false, 'items' => []],
            ],
        ];
    }

    /**
     * Validate and normalize an incoming timeline payload.
     *
     * @param array<string, mixed> $timeline
     * @return array<string, mixed>
     */
    public static function validateAndNormalize(array $timeline): array
    {
        $canvas = is_array($timeline['canvas'] ?? null) ? $timeline['canvas'] : [];
        $geom = MotionSpec::resolveGeometry(
            (string)($canvas['aspect_ratio'] ?? '16:9'),
            (string)($canvas['resolution'] ?? '1080p')
        );
        $fps = MotionSpec::normalizeFps((int)($canvas['fps'] ?? 30));
        $background = (string)($canvas['background'] ?? '#0A0A0D');
        if (!preg_match('/^#[0-9a-fA-F]{6,8}$/', $background)) {
            $background = '#0A0A0D';
        }

        $rawTracks = $timeline['tracks'] ?? [];
        if (!is_array($rawTracks)) {
            throw new \InvalidArgumentException('timeline.tracks 必须是数组。');
        }

        $tracks = [];
        $computedDuration = 0;

        foreach ($rawTracks as $tIdx => $track) {
            if (!is_array($track)) {
                throw new \InvalidArgumentException("tracks[{$tIdx}] 格式非法。");
            }
            $type = strtolower(trim((string)($track['type'] ?? '')));
            if (!in_array($type, self::TRACK_TYPES, true)) {
                throw new \InvalidArgumentException("不支持的轨道类型：{$type}。");
            }

            $trackId = trim((string)($track['id'] ?? "track_{$type}_{$tIdx}"));
            $items = [];
            $rawItems = is_array($track['items'] ?? null) ? $track['items'] : [];

            foreach ($rawItems as $iIdx => $item) {
                if (!is_array($item)) {
                    continue;
                }
                $startMs = max(0, (int)($item['start_ms'] ?? 0));
                $durationMs = (int)($item['duration_ms'] ?? 0);
                // Auto-compute duration_ms when an LLM provides start_ms + end_ms
                if ($durationMs <= 0 && isset($item['end_ms'])) {
                    $durationMs = (int)$item['end_ms'] - $startMs;
                }
                if ($durationMs <= 0) {
                    // Safe minimum floor only if start_ms is valid and label/text exists, otherwise reject
                    if (trim((string)($item['label'] ?? $item['text'] ?? '')) !== '') {
                        $durationMs = 3000;
                    } else {
                        throw new \InvalidArgumentException("轨道 {$trackId} 的第 {$iIdx} 个片段时长必须大于 0。");
                    }
                }
                $endMs = $startMs + $durationMs;
                if ($endMs > MotionSpec::MAX_DURATION_MS) {
                    throw new \InvalidArgumentException('时间轴片段超出最长 5 分钟（300,000 ms）限制。');
                }
                $computedDuration = max($computedDuration, $endMs);

                $normalizedItem = [
                    'id' => trim((string)($item['id'] ?? "{$trackId}_item_{$iIdx}")),
                    'label' => mb_substr(trim((string)($item['label'] ?? '')), 0, 120, 'UTF-8'),
                    'start_ms' => $startMs,
                    'duration_ms' => $durationMs,
                    'src_in_ms' => max(0, (int)($item['src_in_ms'] ?? 0)),
                    'src_out_ms' => isset($item['src_out_ms']) ? max(0, (int)$item['src_out_ms']) : null,
                    'asset_id' => max(0, (int)($item['asset_id'] ?? 0)),
                    'volume' => max(0, min(200, (int)($item['volume'] ?? 100))),
                    'filter' => mb_substr(trim((string)($item['filter'] ?? '')), 0, 64, 'UTF-8'),
                    'transform' => self::normalizeTransform(is_array($item['transform'] ?? null) ? $item['transform'] : []),
                ];

                if (!empty($item['src_url'])) {
                    $normalizedItem['src_url'] = mb_substr(trim((string)$item['src_url']), 0, 500, 'UTF-8');
                }
                if (!empty($item['animation'])) {
                    $normalizedItem['animation'] = mb_substr(trim((string)$item['animation']), 0, 48, 'UTF-8');
                }
                if (!empty($item['sticker'])) {
                    $normalizedItem['sticker'] = mb_substr(trim((string)$item['sticker']), 0, 48, 'UTF-8');
                }
                if ($type === 'subtitle') {
                    $subText = trim((string)($item['text'] ?? ''));
                    if ($subText === '') {
                        $subText = $normalizedItem['label'];
                    }
                    $normalizedItem['text'] = mb_substr($subText, 0, 500, 'UTF-8');
                    if ($normalizedItem['label'] === '' && $normalizedItem['text'] !== '') {
                        $normalizedItem['label'] = mb_substr($normalizedItem['text'], 0, 120, 'UTF-8');
                    }
                    $normalizedItem['font_size'] = max(16, min(160, (int)($item['font_size'] ?? 42)));
                    if (!empty($item['font_family'])) {
                        $normalizedItem['font_family'] = mb_substr(trim((string)$item['font_family']), 0, 48, 'UTF-8');
                    }
                    if (!empty($item['color'])) {
                        $normalizedItem['color'] = mb_substr(trim((string)$item['color']), 0, 32, 'UTF-8');
                    }
                    if (!empty($item['bg_color'])) {
                        $normalizedItem['bg_color'] = mb_substr(trim((string)$item['bg_color']), 0, 48, 'UTF-8');
                    }
                    if (!empty($item['stroke_color'])) {
                        $normalizedItem['stroke_color'] = mb_substr(trim((string)$item['stroke_color']), 0, 32, 'UTF-8');
                    }
                    if (isset($item['bold'])) {
                        $normalizedItem['bold'] = (bool)$item['bold'];
                    }
                }
                if ($type === 'motion' && isset($item['props']) && is_array($item['props'])) {
                    $normalizedItem['props'] = $item['props'];
                }
                if (!empty($item['anchor_ref']) && is_array($item['anchor_ref'])) {
                    $audioId = trim((string)($item['anchor_ref']['audio_item_id'] ?? ''));
                    if ($audioId !== '') {
                        $edge = strtolower(trim((string)($item['anchor_ref']['edge'] ?? 'start')));
                        if (!in_array($edge, ['start', 'end', 'span'], true)) {
                            $edge = 'start';
                        }
                        $normalizedItem['anchor_ref'] = [
                            'audio_item_id' => mb_substr($audioId, 0, 64, 'UTF-8'),
                            'edge' => $edge,
                            'offset_ms' => max(-60000, min(60000, (int)($item['anchor_ref']['offset_ms'] ?? 0))),
                            'keyword' => mb_substr(trim((string)($item['anchor_ref']['keyword'] ?? '')), 0, 48, 'UTF-8'),
                        ];
                    }
                }
                if ($type === 'audio') {
                    if (!empty($item['audio_role'])) {
                        $normalizedItem['audio_role'] = mb_substr(trim((string)$item['audio_role']), 0, 24, 'UTF-8');
                    }
                    if (!empty($item['audio_status'])) {
                        $normalizedItem['audio_status'] = mb_substr(trim((string)$item['audio_status']), 0, 24, 'UTF-8');
                    }
                    if (!empty($item['audio_task_id'])) {
                        $normalizedItem['audio_task_id'] = (int)$item['audio_task_id'];
                    }
                }

                $items[] = $normalizedItem;
            }

            // Guarantee subtitle clips are strictly sequential and never overlap
            if ($type === 'subtitle' && count($items) > 1) {
                usort($items, static fn($a, $b) => ((int)$a['start_ms']) <=> ((int)$b['start_ms']));
                for ($si = 0; $si < count($items) - 1; $si++) {
                    $curStart = (int)$items[$si]['start_ms'];
                    $nextStart = (int)$items[$si + 1]['start_ms'];
                    if ($nextStart <= $curStart) {
                        $nextStart = $curStart + 500;
                        $items[$si + 1]['start_ms'] = min(MotionSpec::MAX_DURATION_MS - 500, $nextStart);
                    }
                    $maxDur = $nextStart - $curStart;
                    if ((int)$items[$si]['duration_ms'] > $maxDur) {
                        $items[$si]['duration_ms'] = max(300, $maxDur);
                    }
                }
            }

            $tracks[] = [
                'id' => $trackId,
                'type' => $type,
                'name' => mb_substr(trim((string)($track['name'] ?? $type)), 0, 64, 'UTF-8'),
                'z_index' => (int)($track['z_index'] ?? match ($type) {
                    'motion' => 30,
                    'subtitle' => 20,
                    'video' => 10,
                    default => 5,
                }),
                'muted' => (bool)($track['muted'] ?? false),
                'items' => $items,
            ];
        }

        $declaredDuration = isset($timeline['duration_ms']) ? (int)$timeline['duration_ms'] : 0;
        $finalDuration = max($computedDuration, min(MotionSpec::MAX_DURATION_MS, max(0, $declaredDuration)));
        if ($finalDuration > MotionSpec::MAX_DURATION_MS) {
            throw new \InvalidArgumentException('时间轴总时长不能超过 5 分钟（300 秒）。');
        }

        $normalized = [
            'schema_version' => MotionSpec::TIMELINE_SCHEMA_VERSION,
            'canvas' => [
                'aspect_ratio' => $geom['aspect_ratio'],
                'resolution' => $geom['resolution'],
                'width' => $geom['width'],
                'height' => $geom['height'],
                'logical_width' => $geom['logical_width'],
                'logical_height' => $geom['logical_height'],
                'fps' => $fps,
                'background' => $background,
            ],
            'duration_ms' => $finalDuration,
            'tracks' => $tracks,
        ];

        return self::reflowAnchoredItems($normalized);
    }

    /**
     * Word/Voiceover-Anchored reflow (inspired by hypit SVML).
     * Automatically re-times any clip carrying `anchor_ref` whenever its target
     * audio/voiceover segment moves or changes duration.
     *
     * @param array<string, mixed> $timeline
     * @return array<string, mixed>
     */
    public static function reflowAnchoredItems(array $timeline): array
    {
        /** @var array<string, array{start_ms: int, duration_ms: int, end_ms: int}> $anchors */
        $anchors = [];
        foreach ((array)($timeline['tracks'] ?? []) as $track) {
            if (($track['type'] ?? '') !== 'audio') {
                continue;
            }
            foreach ((array)($track['items'] ?? []) as $item) {
                $id = (string)($item['id'] ?? '');
                if ($id === '') {
                    continue;
                }
                $start = max(0, (int)($item['start_ms'] ?? 0));
                $dur = max(1, (int)($item['duration_ms'] ?? 1));
                $anchors[$id] = [
                    'start_ms' => $start,
                    'duration_ms' => $dur,
                    'end_ms' => $start + $dur,
                ];
            }
        }

        if (empty($anchors)) {
            return $timeline;
        }

        $maxEnd = (int)($timeline['duration_ms'] ?? 0);
        foreach ($timeline['tracks'] as &$track) {
            $trackType = (string)($track['type'] ?? '');
            if ($trackType === 'audio') {
                foreach ($track['items'] as $aItem) {
                    $maxEnd = max($maxEnd, (int)$aItem['start_ms'] + (int)$aItem['duration_ms']);
                }
                continue;
            }

            // Pre-group multiple items on subtitle/motion tracks that share the same audio_item_id with edge=span
            // so they are distributed sequentially across the voiceover span instead of piling up at 00:00.
            $spanGroups = [];
            if ($trackType === 'subtitle' || $trackType === 'motion') {
                foreach ($track['items'] as $idx => $it) {
                    $ref = $it['anchor_ref'] ?? null;
                    if (is_array($ref) && ($ref['edge'] ?? '') === 'span') {
                        $tid = (string)($ref['audio_item_id'] ?? '');
                        if ($tid !== '' && isset($anchors[$tid])) {
                            $spanGroups[$tid][] = $idx;
                        }
                    }
                }
            }
            $spanCursor = [];

            foreach ($track['items'] as $idx => &$item) {
                $ref = $item['anchor_ref'] ?? null;
                if (!is_array($ref)) {
                    $maxEnd = max($maxEnd, (int)$item['start_ms'] + (int)$item['duration_ms']);
                    continue;
                }
                $targetId = (string)($ref['audio_item_id'] ?? '');
                if (!isset($anchors[$targetId])) {
                    $maxEnd = max($maxEnd, (int)$item['start_ms'] + (int)$item['duration_ms']);
                    continue;
                }
                $anchor = $anchors[$targetId];
                $edge = (string)($ref['edge'] ?? 'start');
                $offset = (int)($ref['offset_ms'] ?? 0);

                if ($edge === 'span') {
                    $groupIndices = $spanGroups[$targetId] ?? [];
                    if (count($groupIndices) > 1) {
                        $pos = $spanCursor[$targetId] ?? 0;
                        $spanCursor[$targetId] = $pos + 1;
                        $count = count($groupIndices);
                        $sliceDur = max(500, (int)floor($anchor['duration_ms'] / $count));
                        $newStart = max(0, min(MotionSpec::MAX_DURATION_MS - 500, $anchor['start_ms'] + $pos * $sliceDur + $offset));
                        $newDur = ($pos === $count - 1)
                            ? max(500, min(MotionSpec::MAX_DURATION_MS - $newStart, $anchor['end_ms'] - $newStart))
                            : max(500, min(MotionSpec::MAX_DURATION_MS - $newStart, $sliceDur));
                        $item['start_ms'] = $newStart;
                        $item['duration_ms'] = $newDur;
                    } else {
                        $newStart = max(0, min(MotionSpec::MAX_DURATION_MS - 500, $anchor['start_ms'] + $offset));
                        $newDur = max(500, min(MotionSpec::MAX_DURATION_MS - $newStart, $anchor['duration_ms']));
                        $item['start_ms'] = $newStart;
                        $item['duration_ms'] = $newDur;
                    }
                } elseif ($edge === 'end') {
                    $dur = max(500, (int)($item['duration_ms'] ?? 500));
                    $item['start_ms'] = max(0, min(MotionSpec::MAX_DURATION_MS - $dur, $anchor['end_ms'] + $offset));
                } else {
                    $dur = max(500, (int)($item['duration_ms'] ?? 500));
                    $item['start_ms'] = max(0, min(MotionSpec::MAX_DURATION_MS - $dur, $anchor['start_ms'] + $offset));
                }

                $maxEnd = max($maxEnd, (int)$item['start_ms'] + (int)$item['duration_ms']);
            }
            unset($item);
        }
        unset($track);

        $timeline['duration_ms'] = min(MotionSpec::MAX_DURATION_MS, $maxEnd);
        return $timeline;
    }

    /**
     * @param array<string, mixed> $transform
     * @return array{width_pct: float, x_pct: float, y_pct: float, rotation_deg: float}
     */
    private static function normalizeTransform(array $transform): array
    {
        return [
            'width_pct' => max(10.0, min(300.0, (float)($transform['width_pct'] ?? 100.0))),
            'x_pct' => max(-50.0, min(150.0, (float)($transform['x_pct'] ?? 50.0))),
            'y_pct' => max(-50.0, min(150.0, (float)($transform['y_pct'] ?? 50.0))),
            'rotation_deg' => max(-360.0, min(360.0, (float)($transform['rotation_deg'] ?? 0.0))),
        ];
    }
}
