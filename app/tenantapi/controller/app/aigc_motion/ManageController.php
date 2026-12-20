<?php
declare(strict_types=1);

namespace app\tenantapi\controller\app\aigc_motion;

use app\common\model\app\aigc_motion\AigcMotionClip;
use app\common\model\app\aigc_motion\AigcMotionProject;
use app\common\service\app\aigc_motion\MotionConfigService;
use app\common\service\app\aigc_motion\MotionRenderQueueService;
use app\common\service\app\aigc_motion\MotionSpec;
use app\common\service\skill\AiSkillService;
use app\tenantapi\controller\BaseAdminController;

final class ManageController extends BaseAdminController
{
    public function detail()
    {
        $tenantCfg = MotionConfigService::getTenantConfig($this->tenantId);
        $skills = AiSkillService::listForAgent($this->tenantId, 'aigc_motion');

        return $this->success('获取成功', [
            'app_code' => 'aigc_motion',
            'app_name' => 'Motion动画',
            'specs' => [
                'aspect_ratios' => MotionSpec::ASPECT_RATIOS,
                'resolutions' => $tenantCfg['enabled_resolutions'],
                'platform_resolutions' => $tenantCfg['platform_enabled_resolutions'],
                'fps_options' => MotionSpec::ALLOWED_FPS,
                'max_duration_ms' => (int)$tenantCfg['max_duration_sec'] * 1000,
                'max_duration_sec' => (int)$tenantCfg['max_duration_sec'],
            ],
            'config' => $tenantCfg,
            'skill_count' => count($skills),
            'skills' => $skills,
            'project_count' => AigcMotionProject::where('tenant_id', $this->tenantId)->count(),
            'clip_count' => AigcMotionClip::where('tenant_id', $this->tenantId)->count(),
            'rendered_count' => AigcMotionClip::where('tenant_id', $this->tenantId)->where('render_status', 'success')->count(),
            'failed_count' => AigcMotionClip::where('tenant_id', $this->tenantId)->where('render_status', 'failed')->count(),
        ]);
    }

    public function saveConfig()
    {
        try {
            $saved = MotionConfigService::saveTenantConfig($this->tenantId, $this->request->post());
            return $this->success('租户配置与按秒计费已保存', ['config' => $saved]);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function lists()
    {
        $page = max(1, (int)$this->request->get('page_no', 1));
        $limit = max(1, min(100, (int)$this->request->get('page_size', 20)));
        $renderStatus = trim((string)$this->request->get('render_status', ''));
        $keyword = trim((string)$this->request->get('keyword', ''));

        $query = AigcMotionClip::field('id,project_id,tenant_id,user_id,title,skill_code,aspect_ratio,resolution,width,height,fps,duration_ms,render_status,render_progress,render_error,output_url,create_time,update_time')
            ->where('tenant_id', $this->tenantId);
        if ($renderStatus !== '') {
            $query->where('render_status', $renderStatus);
        }
        if ($keyword !== '') {
            $query->whereLike('title', '%' . $keyword . '%');
        }
        $total = (clone $query)->count();
        $lists = $query->order('id desc')->page($page, $limit)->select()->toArray();

        return $this->data([
            'lists' => $lists,
            'count' => $total,
            'page_no' => $page,
            'page_size' => $limit,
        ]);
    }

    public function retryRender()
    {
        $clipId = (int)$this->request->post('clip_id', 0);
        if ($clipId <= 0) {
            return $this->fail('缺少 clip_id');
        }
        $clip = AigcMotionClip::where('id', $clipId)
            ->where('tenant_id', $this->tenantId)
            ->find();
        if (!$clip) {
            return $this->fail('剪辑记录不存在');
        }
        try {
            $queued = MotionRenderQueueService::enqueue(
                (int)$clip->id,
                $this->tenantId,
                0,
                (string)($clip->resolution ?: '1080p'),
                (int)($clip->fps ?: 30)
            );
            return $this->success('已重新提交渲染队列', $queued);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function deleteClip()
    {
        $clipId = (int)$this->request->post('clip_id', 0);
        if ($clipId <= 0) {
            return $this->fail('缺少 clip_id');
        }
        $clip = AigcMotionClip::where('id', $clipId)
            ->where('tenant_id', $this->tenantId)
            ->find();
        if (!$clip) {
            return $this->fail('剪辑记录不存在');
        }
        $clip->delete();
        return $this->success('已删除');
    }
}
