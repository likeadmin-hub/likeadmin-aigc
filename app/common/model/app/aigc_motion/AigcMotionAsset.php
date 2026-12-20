<?php
declare(strict_types=1);

namespace app\common\model\app\aigc_motion;

use app\common\model\app\AppBaseModel;
use think\model\concern\SoftDelete;

class AigcMotionAsset extends AppBaseModel
{
    use SoftDelete;

    protected $name = 'aigc_motion_asset';
    protected $deleteTime = 'delete_time';
    protected $json = ['editable_props_json', 'meta_json'];
    protected $jsonAssoc = true;
}
