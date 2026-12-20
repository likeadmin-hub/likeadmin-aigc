<?php
declare(strict_types=1);

namespace app\tenantapi\controller;

use app\common\service\skill\AiSkillService;

/**
 * Tenant admin controller for viewing public platform Skills and managing tenant custom Skills.
 */
class AiSkillController extends BaseAdminController
{
    public function lists()
    {
        return $this->data(AiSkillService::lists($this->request->get(), $this->tenantId));
    }

    public function detail()
    {
        $id = (int)$this->request->get('id', 0);
        $detail = AiSkillService::detail($id, $this->tenantId);
        return $detail ? $this->success('获取成功', $detail) : $this->fail('Skill 不存在');
    }

    public function save()
    {
        try {
            $data = AiSkillService::save($this->request->post(), $this->tenantId);
            return $this->success('保存成功', $data);
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function status()
    {
        try {
            $id = (int)$this->request->post('id', 0);
            $status = (int)$this->request->post('status', 0);
            $data = AiSkillService::toggleStatus($id, $status, $this->tenantId);
            return $this->success('操作成功', $data);
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function delete()
    {
        try {
            AiSkillService::delete((int)$this->request->post('id', 0), $this->tenantId);
            return $this->success('删除成功');
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function fork()
    {
        try {
            $id = (int)$this->request->post('id', 0);
            $data = AiSkillService::forkToTenant($id, $this->tenantId);
            return $this->success('已复制为租户自定义 Skill', $data);
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function importMarkdown()
    {
        try {
            $raw = (string)$this->request->post('content', '');
            $overrides = $this->request->post(['app_code', 'code', 'name', 'category', 'summary', 'source_url']);
            $data = AiSkillService::importMarkdown($raw, is_array($overrides) ? $overrides : [], $this->tenantId);
            return $this->success('导入成功（默认待审核）', $data);
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function importZip()
    {
        try {
            $file = $this->request->file('file');
            if (!$file) {
                return $this->fail('请上传 .zip 格式的 Skill 压缩包');
            }
            $ext = strtolower((string)$file->getOriginalExtension());
            if ($ext !== 'zip') {
                return $this->fail('仅支持导入 .zip 压缩包');
            }
            $overrides = $this->request->post(['app_code', 'code', 'name', 'category', 'summary', 'source_url']);
            $data = AiSkillService::importZip($file->getPathname(), is_array($overrides) ? $overrides : [], $this->tenantId);
            return $this->success('导入成功（默认待审核）', $data);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }
    }
}
