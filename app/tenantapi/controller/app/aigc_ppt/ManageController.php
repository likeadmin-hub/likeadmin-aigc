<?php
declare(strict_types=1);
namespace app\tenantapi\controller\app\aigc_ppt;

use app\tenantapi\controller\BaseAdminController;
use app\common\service\app\aigc_ppt\AdminStudio;

final class ManageController extends BaseAdminController
{
    use AdminStudio;
    private function scope(): int { return $this->tenantId; }
}
