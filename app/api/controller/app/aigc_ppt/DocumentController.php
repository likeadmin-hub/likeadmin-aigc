<?php
declare(strict_types=1);
namespace app\api\controller\app\aigc_ppt;

use app\common\service\app\aigc_ppt\Projects;

final class DocumentController extends StudioEndpoint
{
    public function commit()
    {
        return $this->handle('POST',fn($t,$u,$p,$id)=>Projects::command($t,$u,$p,['patch','restore','apply_proposal']));
    }

    public function history()
    {
        return $this->handle('GET',fn($t,$u,$p,$id)=>Projects::history($t,$u,$id,$p));
    }
}
