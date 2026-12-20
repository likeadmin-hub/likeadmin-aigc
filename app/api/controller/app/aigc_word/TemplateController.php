<?php
declare(strict_types=1);
namespace app\api\controller\app\aigc_word;

use app\api\controller\BaseApiController;
use app\common\service\app\aigc_word\Templates;

final class TemplateController extends BaseApiController
{
    public function lists()
    {
        if (!$this->request->isGet()) return $this->fail('请求方法错误');
        $tenant = (int)$this->request->tenantId;
        Templates::assertAccess($tenant,(int)$this->userId);
        return $this->success('', ['lists'=>Templates::catalogue($tenant)]);
    }
}
