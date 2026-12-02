<?php
declare(strict_types=1);

namespace app\api\controller\app\aigc_product_detail;

use app\common\service\app\aigc_product_detail\DetailSettings;
use app\common\service\app\AppDisplayConfigService;
use think\Response;

final class ConfigController extends DetailController
{
    public function detail(): Response
    {
        return $this->execute(function () {
            $tenantId = (int)$this->request->tenantId;
            return AppDisplayConfigService::appendToConfig(
                $tenantId,
                'aigc_product_detail',
                DetailSettings::options($tenantId)
            );
        });
    }
}
