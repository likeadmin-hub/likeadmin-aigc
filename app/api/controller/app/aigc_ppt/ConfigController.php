<?php
declare(strict_types=1);
namespace app\api\controller\app\aigc_ppt;

use app\common\service\app\aigc_ppt\Projects;

final class ConfigController extends StudioEndpoint
{
    public array $notNeedLogin=['detail'];
    public function detail()
    {
        return $this->handle('GET',fn($t,$u,$p,$id)=>Projects::config($t));
    }
}
