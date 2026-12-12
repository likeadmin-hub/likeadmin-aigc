<?php

namespace app\tenantapi\controller\app\aigc_ppt;

use app\tenantapi\controller\BaseAdminController;
use app\common\service\app\aigc_ppt\PptPolicy;

final class ManageController extends BaseAdminController
{
    public function detail()
    {
        return $this->success('获取成功', PptPolicy::management((int)$this->tenantId));
    }

    public function setup()
    {
        try {
            PptPolicy::save((int)$this->tenantId, $this->request->post());
            return $this->success('保存成功', [], 1, 1);
        } catch (\InvalidArgumentException $error) {
            return $this->fail($error->getMessage());
        }
    }

    public function lists()
    {
        return $this->success('获取成功', PptPolicy::records((int)$this->tenantId, $this->request->get()));
    }
}
