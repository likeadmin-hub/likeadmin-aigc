<?php
declare(strict_types=1);
namespace app\platformapi\controller\app\aigc_ppt;

use app\platformapi\controller\BaseAdminController;
use app\common\service\app\aigc_ppt\AdminStudio;

final class ManageController extends BaseAdminController
{
    use AdminStudio;
    private function scope(): int { return 0; }
}
