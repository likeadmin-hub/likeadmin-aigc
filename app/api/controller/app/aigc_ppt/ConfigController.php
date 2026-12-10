<?php

declare(strict_types=1);

namespace app\api\controller\app\aigc_ppt;

use app\api\controller\BaseApiController;
use app\common\service\app\aigc_ppt\PptStudio;

final class ConfigController extends BaseApiController
{
    public array $notNeedLogin = ['detail'];

    public function detail()
    {
        try {
            return $this->success('获取成功', PptStudio::config((int)$this->request->tenantId));
        } catch (\Throwable $error) {
            return $this->fail(PptStudio::publicError($error));
        }
    }
}
