<?php

namespace app\api\controller\app\aigc_makeup_restyle;

use app\api\controller\BaseApiController;
use app\common\service\app\aigc_makeup_restyle\MakeupRestyleService as Service;

class ConfigController extends BaseApiController
{
    public array $notNeedLogin = ['detail'];

    public function detail()
    {
        return $this->success('获取成功', Service::config((int)$this->request->tenantId));
    }
}
