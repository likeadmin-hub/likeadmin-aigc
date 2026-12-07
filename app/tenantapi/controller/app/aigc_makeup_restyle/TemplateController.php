<?php

namespace app\tenantapi\controller\app\aigc_makeup_restyle;

use app\common\service\app\aigc_makeup_restyle\MakeupRestyleService as Service;
use app\tenantapi\controller\BaseAdminController;
use InvalidArgumentException;

class TemplateController extends BaseAdminController
{
    public function lists()
    {
        return $this->success('获取成功', Service::templateConfig($this->tenantId));
    }

    public function save()
    {
        try {
            return $this->success('保存成功', ['id' => Service::saveTemplate($this->tenantId, $this->request->post())]);
        } catch (InvalidArgumentException $error) {
            return $this->fail($error->getMessage());
        }
    }

    public function delete()
    {
        try {
            Service::removeTemplate($this->tenantId, $this->request->post());
            return $this->success('删除成功');
        } catch (InvalidArgumentException $error) {
            return $this->fail($error->getMessage());
        }
    }
}
