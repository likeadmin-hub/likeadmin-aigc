<?php

namespace app\tenantapi\controller\app\aigc_makeup_restyle;

use app\tenantapi\controller\BaseAdminController;
use app\common\service\app\aigc_makeup_restyle\MakeupRestyleService as Service;

class TaskController extends BaseAdminController
{
    public function lists()
    {
        try {
            return $this->success('操作成功', Service::tasks($this->tenantId, 0, $this->request->get(), includeUpstreamTaskId: true));
        } catch (\Exception $error) {
            return $this->fail($error->getMessage());
        }
    }

    public function detail()
    {
        try {
            return $this->success('操作成功', Service::detail($this->tenantId, 0, (int)$this->request->get('id', 0), includeUpstreamTaskId: true));
        } catch (\Exception $error) {
            return $this->fail($error->getMessage());
        }
    }
}
