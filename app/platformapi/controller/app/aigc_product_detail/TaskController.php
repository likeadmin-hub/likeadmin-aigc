<?php
declare(strict_types=1);

namespace app\platformapi\controller\app\aigc_product_detail;

use app\common\service\app\aigc_product_detail\{AdminResponse, DetailAdministration};
use app\platformapi\controller\BaseAdminController;
use think\Response;

final class TaskController extends BaseAdminController
{
    use AdminResponse;

    public function lists(): Response
    {
        return $this->respond(true, fn() => DetailAdministration::lists(
            ((int)$this->request->get('tenant_id', 0) ?: null), (int)$this->request->get('page_no', 1), (string)$this->request->get('status', '')
        ));
    }

    public function detail(): Response
    {
        return $this->respond(true, fn() => DetailAdministration::detail(
            ((int)$this->request->get('tenant_id', 0) ?: null), (int)$this->request->get('id', 0)
        ));
    }
}
