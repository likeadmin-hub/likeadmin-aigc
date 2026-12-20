<?php
declare(strict_types=1);

namespace app\common\model\ai;

use app\common\model\app\AppBaseModel;
use think\model\concern\SoftDelete;

class AiSkill extends AppBaseModel
{
    use SoftDelete;

    protected $name = 'ai_skill';
    protected $deleteTime = 'delete_time';
    protected $json = ['meta_json'];
    protected $jsonAssoc = true;
}
