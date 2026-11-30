<?php
declare(strict_types=1);

namespace app\platformapi\controller\app\aigc_product_detail;

use app\common\service\app\aigc_product_detail\{AdminResponse, DetailAdministration, DetailMarketConfig};
use app\platformapi\controller\BaseAdminController;
use think\Response;

final class ConfigController extends BaseAdminController
{
    use AdminResponse;

    public function detail(): Response
    {
        return $this->respond(true, fn() => DetailAdministration::config(0));
    }

    public function setup(): Response
    {
        return $this->respond(true, fn() => DetailMarketConfig::save(0, $this->request->post('generation_config')));
    }
}
