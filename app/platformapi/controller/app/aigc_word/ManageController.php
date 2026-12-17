<?php
declare(strict_types=1);
namespace app\platformapi\controller\app\aigc_word;

use app\common\service\app\aigc_word\AdminDocuments;
use app\platformapi\controller\BaseAdminController;

final class ManageController extends BaseAdminController
{
    use AdminDocuments;
    protected function wordScope(): int { return 0; }
}
