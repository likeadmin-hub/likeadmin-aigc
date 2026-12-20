<?php
declare(strict_types=1);

namespace app\common\model\app\aigc_motion;

use app\common\model\app\AppBaseModel;
use think\model\concern\SoftDelete;

class AigcMotionProject extends AppBaseModel
{
    use SoftDelete;

    protected $name = 'aigc_motion_project';
    protected $deleteTime = 'delete_time';
}
