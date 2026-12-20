<?php
declare(strict_types=1);

namespace app\api\controller\app\aigc_motion;

use app\common\service\app\aigc_motion\AigcMotionService;
use app\common\service\app\aigc_motion\MotionRenderQueueService;

final class ProjectController extends MotionEndpoint
{
    public function lists()
    {
        return $this->handle('GET', static fn(int $t, int $u, array $p): array => AigcMotionService::listProjects(
            $t,
            $u,
            (int)($p['page_no'] ?? 1),
            (int)($p['page_size'] ?? 20)
        ));
    }

    public function create()
    {
        return $this->handle('POST', static fn(int $t, int $u, array $p): array => AigcMotionService::createProject($t, $u, $p));
    }

    public function detail()
    {
        return $this->handle('GET', static fn(int $t, int $u, array $p): array => AigcMotionService::getProjectDetail(
            (int)($p['project_id'] ?? 0),
            $t,
            $u
        ));
    }

    public function saveTimeline()
    {
        return $this->handle('POST', static function (int $t, int $u, array $p): array {
            $clipId = (int)($p['clip_id'] ?? 0);
            $timeline = is_array($p['timeline'] ?? null) ? $p['timeline'] : [];
            $expectedRev = isset($p['expected_revision']) ? (int)$p['expected_revision'] : null;
            return AigcMotionService::saveTimeline($clipId, $t, $u, $timeline, $expectedRev);
        });
    }

    public function exportPayload()
    {
        return $this->handle('POST', static function (int $t, int $u, array $p): array {
            $clipId = (int)($p['clip_id'] ?? 0);
            $resolution = (string)($p['resolution'] ?? '1080p');
            $fps = isset($p['fps']) ? (int)$p['fps'] : null;
            return AigcMotionService::buildRenderJobPayload($clipId, $t, $resolution, $fps);
        });
    }

    public function render()
    {
        return $this->handle('POST', static function (int $t, int $u, array $p): array {
            $clipId = (int)($p['clip_id'] ?? 0);
            $resolution = (string)($p['resolution'] ?? '1080p');
            $fps = isset($p['fps']) ? (int)$p['fps'] : null;
            return MotionRenderQueueService::enqueue($clipId, $t, $u, $resolution, $fps);
        });
    }

    public function renderStatus()
    {
        return $this->handle('GET', static fn(int $t, int $u, array $p): array => MotionRenderQueueService::status(
            (int)($p['clip_id'] ?? 0),
            $t,
            $u
        ));
    }

    public function rename()
    {
        return $this->handle('POST', static fn(int $t, int $u, array $p): array => AigcMotionService::renameProject(
            (int)($p['project_id'] ?? 0),
            $t,
            $u,
            (string)($p['title'] ?? '')
        ));
    }

    public function delete()
    {
        return $this->handle('POST', static function (int $t, int $u, array $p): array {
            AigcMotionService::deleteProject((int)($p['project_id'] ?? 0), $t, $u);
            return ['deleted' => true];
        });
    }

    public function addAsset()
    {
        return $this->handle('POST', static fn(int $t, int $u, array $p): array => AigcMotionService::addProjectAsset(
            (int)($p['clip_id'] ?? 0),
            $t,
            $u,
            (string)($p['kind'] ?? 'file'),
            (string)($p['name'] ?? '素材'),
            (string)($p['file_url'] ?? ''),
            (int)($p['duration_ms'] ?? 0)
        ));
    }
}
