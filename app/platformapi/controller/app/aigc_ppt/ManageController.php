<?php

namespace app\platformapi\controller\app\aigc_ppt;

use app\platformapi\controller\BaseAdminController;
use app\common\service\app\aigc_ppt\PptPolicy;

final class ManageController extends BaseAdminController
{
    public function detail()
    {
        return $this->success('获取成功', PptPolicy::management(0));
    }

    public function setup()
    {
        try {
            PptPolicy::save(0, $this->request->post());
            return $this->success('保存成功', [], 1, 1);
        } catch (\InvalidArgumentException $error) {
            return $this->fail($error->getMessage());
        }
    }

    public function lists()
    {
        return $this->success('获取成功', PptPolicy::records(max(0,(int)$this->request->get('tenant_id', 0)), $this->request->get()));
    }
}
