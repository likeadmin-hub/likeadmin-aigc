<?php
declare(strict_types=1);

namespace app\tenantapi\controller\app\aigc_product_detail;

use app\common\service\app\aigc_product_detail\{AdminResponse, DetailAdministration};
use app\tenantapi\controller\BaseAdminController;
use think\Response;

final class TaskController extends BaseAdminController
{
    use AdminResponse;

    public function lists(): Response
    {
        return $this->respond(false, fn() => DetailAdministration::lists(
            $this->tenantId, (int)$this->request->get('page_no', 1), (string)$this->request->get('status', '')
        ));
    }

    public function detail(): Response
    {
        return $this->respond(false, fn() => DetailAdministration::detail(
            $this->tenantId, (int)$this->request->get('id', 0)
        ));
    }
}
