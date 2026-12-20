<?php
declare(strict_types=1);

namespace app\common\model\app\aigc_motion;

use app\common\model\app\AppBaseModel;
use think\model\concern\SoftDelete;

class AigcMotionClip extends AppBaseModel
{
    use SoftDelete;

    protected $name = 'aigc_motion_clip';
    protected $deleteTime = 'delete_time';
    protected $json = ['timeline_json'];
    protected $jsonAssoc = true;
}
