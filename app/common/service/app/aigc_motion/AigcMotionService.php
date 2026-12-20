<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_motion;

use app\common\model\app\aigc_motion\AigcMotionAsset;
use app\common\model\app\aigc_motion\AigcMotionClip;
use app\common\model\app\aigc_motion\AigcMotionProject;
use app\common\service\skill\AiSkillService;

/**
 * Core backend service for aigc_motion V1.
 * Handles project/clip lifecycle, optimistic timeline updates, platform Skill lookup,
 * and render job payload construction for 1080P / 2K / 4K outputs up to 5 minutes.
 */
final class AigcMotionService
{
    /**
     * Create a new Motion project with an initialized default clip.
     *
     * @param array<string, mixed> $params
     * @return array{project: array<string, mixed>, clip: array<string, mixed>}
     */
    public static function createProject(int $tenantId, int $userId, array $params = []): array
    {
        $title = mb_substr(trim((string)($params['title'] ?? '未命名项目')), 0, 128, 'UTF-8');
        $aspectRatio = (string)($params['aspect_ratio'] ?? '16:9');
        $resolution = (string)($params['resolution'] ?? '1080p');
        $fps = MotionSpec::normalizeFps((int)($params['fps'] ?? 30));
        $skillCode = trim((string)($params['skill_code'] ?? ''));
        $geom = MotionSpec::resolveGeometry($aspectRatio, $resolution);
        $now = time();

        $project = new AigcMotionProject();
        $project->tenant_id = $tenantId;
        $project->user_id = $userId;
        $project->title = $title;
        $project->status = 1;
        $project->create_time = $now;
        $project->update_time = $now;
        $project->save();

        $clip = new AigcMotionClip();
        $clip->project_id = (int)$project->id;
        $clip->tenant_id = $tenantId;
        $clip->user_id = $userId;
        $clip->title = '未命名剪辑';
        $clip->skill_code = $skillCode;
        $clip->aspect_ratio = $geom['aspect_ratio'];
        $clip->resolution = $geom['resolution'];
        $clip->width = $geom['width'];
        $clip->height = $geom['height'];
        $clip->fps = $fps;
        $clip->duration_ms = 0;
        $clip->revision = 1;
        $clip->timeline_json = MotionTimelineValidator::emptyTimeline($geom['aspect_ratio'], $geom['resolution'], $fps);
        $clip->render_status = 'idle';
        $clip->render_progress = 0;
        $clip->create_time = $now;
        $clip->update_time = $now;
        $clip->save();

        $project->active_clip_id = (int)$clip->id;
        $project->save();

        return [
            'project' => $project->toArray(),
            'clip' => $clip->toArray(),
        ];
    }

    /**
     * Save a validated Timeline JSON with optimistic concurrency (`expected_revision`).
     *
     * @param array<string, mixed> $timeline
     * @return array<string, mixed>
     */
    public static function saveTimeline(
        int $clipId,
        int $tenantId,
        int $userId,
        array $timeline,
        ?int $expectedRevision = null
    ): array {
        $clip = AigcMotionClip::where([
            'id' => $clipId,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
        ])->find();
        if (!$clip) {
            throw new \InvalidArgumentException('剪辑工程不存在。');
        }
        if ($expectedRevision !== null && (int)$clip->revision !== $expectedRevision) {
            throw new \RuntimeException('时间轴已被更新，请刷新后重试。');
        }

        $normalized = MotionTimelineValidator::validateAndNormalize($timeline);
        $canvas = $normalized['canvas'];

        $clip->aspect_ratio = $canvas['aspect_ratio'];
        $clip->resolution = $canvas['resolution'];
        $clip->width = (int)$canvas['width'];
        $clip->height = (int)$canvas['height'];
        $clip->fps = (int)$canvas['fps'];
        $clip->duration_ms = (int)$normalized['duration_ms'];
        $clip->timeline_json = $normalized;
        $clip->revision = (int)$clip->revision + 1;
        $clip->update_time = time();
        $clip->save();

        return $clip->toArray();
    }

    /**
     * Build the deterministic job payload sent to the isolated HyperFrames Docker render worker.
     * Supports 1080P / 2K / 4K export and segmented rendering up to 5 minutes (300,000 ms).
     *
     * @return array<string, mixed>
     */
    public static function buildRenderJobPayload(
        int $clipId,
        int $tenantId,
        string $resolution = '1080p',
        ?int $fps = null
    ): array {
        $clip = AigcMotionClip::where([
            'id' => $clipId,
            'tenant_id' => $tenantId,
        ])->find();
        if (!$clip) {
            throw new \InvalidArgumentException('剪辑工程不存在。');
        }

        $timeline = is_array($clip->timeline_json) ? $clip->timeline_json : [];
        $normalized = MotionTimelineValidator::validateAndNormalize($timeline);
        $durationMs = (int)$normalized['duration_ms'];
        if ($durationMs < MotionSpec::MIN_DURATION_MS) {
            throw new \InvalidArgumentException('时间轴内容不足 1 秒，无法导出。');
        }

        $geom = MotionSpec::resolveGeometry($normalized['canvas']['aspect_ratio'], $resolution);
        $targetFps = MotionSpec::normalizeFps($fps ?? (int)$normalized['canvas']['fps']);
        $segments = MotionSpec::buildRenderSegments($durationMs, $geom['resolution']);

        $assetIds = [];
        foreach ($normalized['tracks'] as $track) {
            foreach ($track['items'] as $item) {
                if ((int)$item['asset_id'] > 0) {
                    $assetIds[] = (int)$item['asset_id'];
                }
            }
        }
        $assetIds = array_values(array_unique($assetIds));
        $assets = empty($assetIds) ? [] : AigcMotionAsset::where('clip_id', $clipId)
            ->where('tenant_id', $tenantId)
            ->whereIn('id', $assetIds)
            ->select()
            ->toArray();

        return [
            'schema_version' => MotionSpec::TIMELINE_SCHEMA_VERSION,
            'engine' => 'hyperframes-gsap',
            'clip_id' => (int)$clip->id,
            'tenant_id' => $tenantId,
            'revision' => (int)$clip->revision,
            'output' => [
                'format' => 'mp4',
                'codec' => 'h264',
                'pixel_format' => 'yuv420p',
                'aspect_ratio' => $geom['aspect_ratio'],
                'resolution' => $geom['resolution'],
                'width' => $geom['width'],
                'height' => $geom['height'],
                'scale' => $geom['scale'],
                'crf' => $geom['crf'],
                'fps' => $targetFps,
                'duration_ms' => $durationMs,
            ],
            'segments' => $segments,
            'timeline' => $normalized,
            'assets' => $assets,
        ];
    }

    /**
     * Paginated project list for the current tenant user.
     *
     * @return array<string, mixed>
     */
    public static function listProjects(int $tenantId, int $userId, int $page = 1, int $limit = 20): array
    {
        $page = max(1, $page);
        $limit = max(1, min(50, $limit));

        $query = AigcMotionProject::where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->where('status', 1);
        $total = (clone $query)->count();
        $projects = $query->order('update_time desc, id desc')
            ->page($page, $limit)
            ->select()
            ->toArray();

        $clipIds = array_values(array_filter(array_map(static fn(array $p): int => (int)($p['active_clip_id'] ?? 0), $projects)));
        $clipMap = [];
        if (!empty($clipIds)) {
            $clips = AigcMotionClip::field('id,project_id,title,skill_code,aspect_ratio,resolution,width,height,fps,duration_ms,cover_url,output_url,render_status,render_progress,update_time')
                ->where('tenant_id', $tenantId)
                ->whereIn('id', $clipIds)
                ->select()
                ->toArray();
            foreach ($clips as $c) {
                $clipMap[(int)$c['id']] = $c;
            }
        }

        foreach ($projects as &$project) {
            $project['active_clip'] = $clipMap[(int)($project['active_clip_id'] ?? 0)] ?? null;
        }
        unset($project);

        return [
            'lists' => $projects,
            'count' => $total,
            'page_no' => $page,
            'page_size' => $limit,
        ];
    }

    /**
     * Load a project with all its clips and assets (tenant + user isolated).
     *
     * @return array<string, mixed>
     */
    public static function getProjectDetail(int $projectId, int $tenantId, int $userId): array
    {
        $project = AigcMotionProject::where([
            'id' => $projectId,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
        ])->find();
        if (!$project) {
            throw new \InvalidArgumentException('项目不存在或无权访问。');
        }

        $clips = AigcMotionClip::where([
            'project_id' => $projectId,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
        ])->order('id asc')->select()->toArray();

        $clipIds = array_column($clips, 'id');
        $assets = empty($clipIds) ? [] : AigcMotionAsset::where('tenant_id', $tenantId)
            ->where('user_id', $userId)
            ->whereIn('clip_id', $clipIds)
            ->order('id desc')
            ->select()
            ->toArray();

        return [
            'project' => $project->toArray(),
            'clips' => $clips,
            'assets' => $assets,
        ];
    }

    /**
     * Rename a project owned by the current user.
     *
     * @return array<string, mixed>
     */
    public static function renameProject(int $projectId, int $tenantId, int $userId, string $title): array
    {
        $project = AigcMotionProject::where([
            'id' => $projectId,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
        ])->find();
        if (!$project) {
            throw new \InvalidArgumentException('项目不存在。');
        }
        $cleanTitle = mb_substr(trim($title), 0, 128, 'UTF-8');
        if ($cleanTitle === '') {
            throw new \InvalidArgumentException('项目标题不能为空。');
        }
        $project->title = $cleanTitle;
        $project->update_time = time();
        $project->save();
        return $project->toArray();
    }

    /**
     * Soft-delete a project owned by the current user.
     */
    public static function deleteProject(int $projectId, int $tenantId, int $userId): void
    {
        $project = AigcMotionProject::where([
            'id' => $projectId,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
        ])->find();
        if (!$project) {
            throw new \InvalidArgumentException('项目不存在。');
        }
        $project->delete();
    }

    /**
     * Persist an imported image/video/audio asset into the clip's project asset library.
     *
     * @return array<string, mixed>
     */
    public static function addProjectAsset(
        int $clipId,
        int $tenantId,
        int $userId,
        string $kind,
        string $name,
        string $fileUrl,
        int $durationMs = 0
    ): array {
        $clip = AigcMotionClip::where([
            'id' => $clipId,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
        ])->find();
        if (!$clip) {
            throw new \InvalidArgumentException('剪辑工程不存在。');
        }
        $fileUrl = trim($fileUrl);
        if ($fileUrl === '') {
            throw new \InvalidArgumentException('素材地址不能为空。');
        }
        $kind = strtolower(trim($kind));
        if (!in_array($kind, ['video', 'image', 'audio', 'file'], true)) {
            $kind = 'file';
        }
        $existing = AigcMotionAsset::where([
            'clip_id' => $clipId,
            'tenant_id' => $tenantId,
            'file_url' => $fileUrl,
        ])->find();
        if ($existing) {
            return $existing->toArray();
        }
        $asset = AigcMotionAsset::create([
            'clip_id' => $clipId,
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'kind' => $kind,
            'name' => mb_substr(trim($name) ?: '参考素材', 0, 128, 'UTF-8'),
            'file_url' => mb_substr($fileUrl, 0, 500, 'UTF-8'),
            'duration_ms' => max(0, $durationMs),
            'meta_json' => ['source' => 'studio_import'],
            'status' => 1,
        ]);
        return $asset->toArray();
    }

    /**
     * Convenience wrapper to list enabled platform Skills for aigc_motion.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function availableSkills(int $tenantId, string $category = ''): array
    {
        return AiSkillService::listForAgent($tenantId, 'aigc_motion', $category);
    }
}
