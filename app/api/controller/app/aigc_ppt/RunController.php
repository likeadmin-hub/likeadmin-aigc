<?php
declare(strict_types=1);
namespace app\api\controller\app\aigc_ppt;

use app\common\service\app\aigc_ppt\Projects;

final class RunController extends StudioEndpoint
{
    public function estimate()
    {
        return $this->handle('POST',fn($t,$u,$p,$id)=>Projects::quote($t,$u,$p));
    }

    public function command()
    {
        return $this->handle('POST',fn($t,$u,$p,$id)=>Projects::command($t,$u,$p,['layout_check','finish_review','memory','guide','ask_live','steer','collaborate','outline','answer','approve_plan','cancel','assist','redesign','review','edit_image','retry']));
    }
}
