<?php
declare(strict_types=1);

namespace app\platformapi\controller;

use app\common\service\skill\AiSkillService;

/**
 * Platform admin controller for standardized AI Skills.
 */
class AiSkillController extends BaseAdminController
{
    public function lists()
    {
        return $this->data(AiSkillService::lists($this->request->get(), 0));
    }

    public function detail()
    {
        $id = (int)$this->request->get('id', 0);
        $detail = AiSkillService::detail($id, 0);
        return $detail ? $this->success('获取成功', $detail) : $this->fail('Skill 不存在');
    }

    public function save()
    {
        try {
            $data = AiSkillService::save($this->request->post(), 0);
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
            $data = AiSkillService::toggleStatus($id, $status, 0);
            return $this->success('操作成功', $data);
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function delete()
    {
        try {
            AiSkillService::delete((int)$this->request->post('id', 0), 0);
            return $this->success('删除成功');
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function syncBuiltin()
    {
        try {
            $appCode = trim((string)$this->request->post('app_code', ''));
            $data = AiSkillService::syncBuiltinToDb($appCode !== '' ? $appCode : null);
            return $this->success('同步完成', $data);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function importMarkdown()
    {
        try {
            $raw = (string)$this->request->post('content', '');
            $overrides = $this->request->post(['app_code', 'code', 'name', 'category', 'summary', 'source_url', 'status']);
            $data = AiSkillService::importMarkdown($raw, is_array($overrides) ? $overrides : [], 0);
            return $this->success('导入成功', $data);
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
            $overrides = $this->request->post(['app_code', 'code', 'name', 'category', 'summary', 'source_url', 'status']);
            $data = AiSkillService::importZip($file->getPathname(), is_array($overrides) ? $overrides : [], 0);
            return $this->success('导入成功', $data);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->fail($e->getMessage());
        }
    }
}
