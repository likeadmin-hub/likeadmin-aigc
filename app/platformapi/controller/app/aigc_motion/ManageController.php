<?php
declare(strict_types=1);

namespace app\platformapi\controller\app\aigc_motion;

use app\common\model\app\aigc_motion\AigcMotionClip;
use app\common\model\app\aigc_motion\AigcMotionProject;
use app\common\model\ai\AiSkill;
use app\common\service\app\aigc_motion\MotionConfigService;
use app\common\service\app\aigc_motion\MotionRenderQueueService;
use app\common\service\app\aigc_motion\MotionSpec;
use app\common\service\skill\AiSkillService;
use app\platformapi\controller\BaseAdminController;

final class ManageController extends BaseAdminController
{
    public function detail()
    {
        $platformCfg = MotionConfigService::getPlatformConfig();
        $workerHealth = MotionConfigService::checkWorkerHealth();

        // List all platform skills (enabled + disabled) so admin can toggle & sort
        $dbSkills = AiSkill::where('app_code', 'aigc_motion')
            ->where('tenant_id', 0)
            ->order('sort asc, id asc')
            ->field('id,code,name,category,version,summary,status,sort,update_time')
            ->select()
            ->toArray();
        if (empty($dbSkills)) {
            $dbSkills = array_map(static function (array $s): array {
                $s['id'] = (int)($s['id'] ?? 0);
                $s['status'] = (int)($s['status'] ?? 1);
                $s['sort'] = (int)($s['sort'] ?? 100);
                return $s;
            }, AiSkillService::listForAgent(0, 'aigc_motion'));
        }

        return $this->success('获取成功', [
            'app_code' => 'aigc_motion',
            'app_name' => 'Motion动画',
            'specs' => [
                'aspect_ratios' => MotionSpec::ASPECT_RATIOS,
                'resolutions' => MotionSpec::RESOLUTIONS,
                'fps_options' => MotionSpec::ALLOWED_FPS,
                'max_duration_ms' => (int)$platformCfg['max_duration_sec'] * 1000,
                'max_duration_sec' => (int)$platformCfg['max_duration_sec'],
            ],
            'config' => $platformCfg,
            'worker_health' => $workerHealth,
            'skill_count' => count(array_filter($dbSkills, static fn($s) => (int)($s['status'] ?? 1) === 1)),
            'skills' => $dbSkills,
            'project_count' => AigcMotionProject::count(),
            'clip_count' => AigcMotionClip::count(),
            'rendered_count' => AigcMotionClip::where('render_status', 'success')->count(),
            'failed_count' => AigcMotionClip::where('render_status', 'failed')->count(),
        ]);
    }

    public function saveConfig()
    {
        try {
            $saved = MotionConfigService::savePlatformConfig($this->request->post());
            return $this->success('平台配置已保存', ['config' => $saved]);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function toggleSkill()
    {
        $id = (int)$this->request->post('id', 0);
        $code = trim((string)$this->request->post('code', ''));
        $status = $this->request->post('status', null);
        $sort = $this->request->post('sort', null);

        $query = AiSkill::where('app_code', 'aigc_motion')->where('tenant_id', 0);
        if ($id > 0) {
            $query->where('id', $id);
        } elseif ($code !== '') {
            $query->where('code', $code);
        } else {
            return $this->fail('请指定技能 ID 或编码');
        }

        $skill = $query->find();
        if (!$skill) {
            return $this->fail('未找到对应平台技能记录');
        }
        if ($status !== null) {
            $skill->status = (int)$status === 1 ? 1 : 0;
        }
        if ($sort !== null) {
            $skill->sort = max(0, min(9999, (int)$sort));
        }
        $skill->update_time = time();
        $skill->save();

        return $this->success('技能状态已更新', [
            'id' => (int)$skill->id,
            'code' => (string)$skill->code,
            'status' => (int)$skill->status,
            'sort' => (int)$skill->sort,
        ]);
    }

    public function lists()
    {
        $page = max(1, (int)$this->request->get('page_no', 1));
        $limit = max(1, min(100, (int)$this->request->get('page_size', 20)));
        $tenantId = trim((string)$this->request->get('tenant_id', ''));
        $renderStatus = trim((string)$this->request->get('render_status', ''));
        $keyword = trim((string)$this->request->get('keyword', ''));

        $query = AigcMotionClip::field('id,project_id,tenant_id,user_id,title,skill_code,aspect_ratio,resolution,width,height,fps,duration_ms,render_status,render_progress,render_error,output_url,create_time,update_time');
        if ($tenantId !== '') {
            $query->where('tenant_id', (int)$tenantId);
        }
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
        $clip = AigcMotionClip::where('id', $clipId)->find();
        if (!$clip) {
            return $this->fail('剪辑记录不存在');
        }
        try {
            $queued = MotionRenderQueueService::enqueue(
                (int)$clip->id,
                (int)$clip->tenant_id,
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
        $clip = AigcMotionClip::where('id', $clipId)->find();
        if (!$clip) {
            return $this->fail('剪辑记录不存在');
        }
        $clip->delete();
        return $this->success('已删除');
    }
}
