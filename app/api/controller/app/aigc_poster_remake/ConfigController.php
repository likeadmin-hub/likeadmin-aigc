<?php

namespace app\api\controller\app\aigc_poster_remake;

use app\api\controller\BaseApiController;
use app\common\service\app\aigc_poster_remake\PosterRemakeService as Service;

class ConfigController extends BaseApiController
{
    public array $notNeedLogin = ['detail'];

    public function detail()
    {
        return $this->success('获取成功', Service::config((int)$this->request->tenantId));
    }
}
