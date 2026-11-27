<?php
declare(strict_types=1);

namespace app\platformapi\controller\app\aigc_product_detail;

use app\common\service\app\aigc_product_detail\{AdminResponse, DetailAdministration};
use app\platformapi\controller\BaseAdminController;
use think\Response;

final class ConfigController extends BaseAdminController
{
    use AdminResponse;

    public function detail(): Response
    {
        return $this->respond(true, fn() => DetailAdministration::config(0));
    }
}
