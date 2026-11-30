<?php
declare(strict_types=1);

namespace app\tenantapi\controller\app\aigc_product_detail;

use app\common\service\app\aigc_product_detail\{AdminResponse, DetailAdministration, DetailMarketConfig};
use app\tenantapi\controller\BaseAdminController;
use think\Response;

final class ConfigController extends BaseAdminController
{
    use AdminResponse;

    public function detail(): Response
    {
        return $this->respond(false, fn() => DetailAdministration::config($this->tenantId));
    }

    public function setup(): Response
    {
        return $this->respond(false, fn() => DetailAdministration::saveDisplay($this->tenantId, $this->request->post('display_config')));
    }

    public function generation(): Response
    {
        return $this->respond(false, fn() => DetailMarketConfig::save($this->tenantId, $this->request->post('generation_config')));
    }
}
