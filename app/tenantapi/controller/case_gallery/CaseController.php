<?php

namespace app\tenantapi\controller\case_gallery;

use app\common\service\case_gallery\CaseGalleryService;
use app\tenantapi\controller\BaseAdminController;
use app\common\service\case_gallery\CaseRemixTemplates;
use app\common\service\case_gallery\CaseRemixCategories;
use Exception;

class CaseController extends BaseAdminController
{
    public function lists()
    {
        if ($this->request->get('collection') === 'remix') {
            return $this->success('获取成功', CaseRemixTemplates::listing($this->tenantId, false));
        }
        return $this->success('获取成功', CaseGalleryService::lists($this->tenantId, $this->request->get()));
    }

    public function apps()
    {
        return $this->success('获取成功', CaseGalleryService::appOptions($this->tenantId, (bool)$this->request->get('include_generation', false)));
    }

    public function detail()
    {
        try {
            return $this->success('获取成功', CaseGalleryService::detail(
                $this->tenantId,
                (int)$this->request->get('id', 0)
            ));
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function save()
    {
        try {
            if ($this->request->post('collection') === 'remix_category') {
                return $this->success('保存成功', ['id' => CaseRemixCategories::save($this->tenantId, $this->request->post())]);
            }
            if ($this->request->post('collection') === 'remix') {
                return $this->success('保存成功', ['id' => CaseRemixTemplates::save($this->tenantId, $this->request->post())]);
            }
            return $this->success('保存成功', CaseGalleryService::save(
                $this->tenantId,
                $this->request->post()
            ), 1, 1);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function fromTask()
    {
        try {
            return $this->success('设置成功', CaseGalleryService::fromTask(
                $this->tenantId,
                (int)$this->request->post('task_id', 0),
                $this->request->post()
            ), 1, 1);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function status()
    {
        try {
            CaseGalleryService::setStatus(
                $this->tenantId,
                (int)$this->request->post('id', 0),
                (int)$this->request->post('status', 1)
            );
            return $this->success('设置成功', [], 1, 1);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function delete()
    {
        try {
            if ($this->request->post('collection') === 'remix_category') {
                CaseRemixCategories::remove($this->tenantId, $this->request->post());
                return $this->success('删除成功');
            }
            if ($this->request->post('collection') === 'remix') {
                CaseRemixTemplates::remove($this->tenantId, $this->request->post(), CaseRemixTemplates::defaults());
                return $this->success('删除成功');
            }
            CaseGalleryService::delete($this->tenantId, (int)$this->request->post('id', 0));
            return $this->success('删除成功', [], 1, 1);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }
}
