<?php
declare(strict_types=1);

namespace app\common\service\agent\tools\providers;

use app\common\service\agent\contract\AbstractAgentToolProvider;
use app\common\service\app\aigc_motion\AigcMotionService;
use app\common\service\app\aigc_motion\MotionRenderQueueService;
use app\common\service\app\aigc_motion\MotionSpec;
use app\common\service\app\AppRegistryService;
use app\common\service\skill\AiSkillService;

/**
 * Standard Home/Workspace Agent tool provider for aigc_motion.
 * Allows the general Agent to discover `aigc_motion`, inspect available specs/skills,
 * create Motion studio projects, and query render progress.
 */
final class MotionStudioToolProvider extends AbstractAgentToolProvider
{
    public function descriptor(): array
    {
        return [
            'code' => 'aigc_motion',
            'name' => 'AI 动效视频',
            'description' => '创建可编辑的 Motion 动效视频或口播包装工程，支持 1080P/2K/4K 导出与最长 5 分钟时长。',
            'category' => 'studio',
            'model_type' => '',
            'execution_mode' => 'sync',
            'billing_mode' => 'free',
            'output_kind' => 'video',
            'input_types' => ['text'],
            'version' => 'motion-1',
            'prompt_hint' => '适合产品快闪、数据动画、科普解说与口播字卡包装；创建项目后会返回工作室链接 /app/aigc_motion/{project_id}。',
            'supports_cancel' => false,
        ];
    }

    public function isAvailable(int $tenantId, int $userId, array $context = []): bool
    {
        return AppRegistryService::isInstalled('aigc_motion');
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'title' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 128],
                'aspect_ratio' => ['type' => 'string', 'enum' => MotionSpec::ASPECT_RATIOS],
                'resolution' => ['type' => 'string', 'enum' => MotionSpec::RESOLUTIONS],
                'fps' => ['type' => 'integer', 'enum' => MotionSpec::ALLOWED_FPS],
                'skill_code' => ['type' => 'string', 'maxLength' => 64],
            ],
            'required' => ['title'],
            'additionalProperties' => false,
        ];
    }

    public function constraints(): array
    {
        return [
            'aspect_ratios' => MotionSpec::ASPECT_RATIOS,
            'resolutions' => MotionSpec::RESOLUTIONS,
            'fps_options' => MotionSpec::ALLOWED_FPS,
            'max_duration_ms' => MotionSpec::MAX_DURATION_MS,
        ];
    }

    public function describe(array $run): array
    {
        $tenantId = (int)($run['tenant_id'] ?? 0);
        return [
            'descriptor' => $this->descriptor(),
            'schema' => $this->schema(),
            'constraints' => $this->constraints(),
            'skills' => AiSkillService::listForAgent($tenantId, 'aigc_motion'),
        ];
    }

    public function prepare(array $run, array $params): array
    {
        $tenantId = (int)($run['tenant_id'] ?? 0);
        $userId = (int)($run['user_id'] ?? 0);
        $title = trim((string)($params['title'] ?? ''));
        if ($title === '') {
            throw new \InvalidArgumentException('请提供动效视频项目标题。');
        }
        $aspectRatio = (string)($params['aspect_ratio'] ?? '16:9');
        $resolution = (string)($params['resolution'] ?? '1080p');
        $geom = MotionSpec::resolveGeometry($aspectRatio, $resolution);
        $fps = MotionSpec::normalizeFps((int)($params['fps'] ?? 30));
        $skillCode = trim((string)($params['skill_code'] ?? ''));

        if ($skillCode !== '' && AiSkillService::readForAgent($tenantId, $skillCode, 'aigc_motion') === null) {
            throw new \InvalidArgumentException("指定的平台风格技能不存在或未启用：{$skillCode}");
        }

        return [
            'run_id' => (int)($run['id'] ?? 0),
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'capability' => 'aigc_motion',
            'inputs' => ['title' => $title],
            'params' => [
                'title' => $title,
                'aspect_ratio' => $geom['aspect_ratio'],
                'resolution' => $geom['resolution'],
                'fps' => $fps,
                'skill_code' => $skillCode,
            ],
            'quote' => ['tenant' => 0.0, 'user' => 0.0, 'snapshot' => []],
            'constraints' => $this->constraints(),
        ];
    }

    public function execute(array $prepared): array
    {
        $tenantId = (int)($prepared['tenant_id'] ?? 0);
        $userId = (int)($prepared['user_id'] ?? 0);
        $params = is_array($prepared['params'] ?? null) ? $prepared['params'] : [];
        $created = AigcMotionService::createProject($tenantId, $userId, $params);
        $projectId = (int)($created['project']['id'] ?? 0);
        $clipId = (int)($created['clip']['id'] ?? 0);

        return [
            'task_id' => $clipId,
            'status' => 'success',
            'result' => [
                'project_id' => $projectId,
                'clip_id' => $clipId,
                'studio_url' => "/app/aigc_motion/{$projectId}",
                'title' => (string)($created['project']['title'] ?? ''),
                'aspect_ratio' => (string)($created['clip']['aspect_ratio'] ?? '16:9'),
                'resolution' => (string)($created['clip']['resolution'] ?? '1080p'),
            ],
        ];
    }

    public function query(array $run, int $taskId): array
    {
        $tenantId = (int)($run['tenant_id'] ?? 0);
        $userId = (int)($run['user_id'] ?? 0);
        $status = MotionRenderQueueService::status($taskId, $tenantId, $userId);
        return array_merge($status, self::summarizeJobProgress([
            'status' => $status['render_status'] ?? 'idle',
            'progress' => $status['render_progress'] ?? 0,
            'error' => $status['render_error'] ?? '',
        ]));
    }
}
