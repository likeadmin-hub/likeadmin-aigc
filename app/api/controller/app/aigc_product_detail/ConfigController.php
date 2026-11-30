<?php
declare(strict_types=1);

namespace app\api\controller\app\aigc_product_detail;

use app\common\service\app\aigc_product_detail\DetailSettings;
use think\Response;

final class ConfigController extends DetailController
{
    public function detail(): Response
    {
        return $this->execute(fn() => DetailSettings::options((int)$this->request->tenantId));
    }
}
