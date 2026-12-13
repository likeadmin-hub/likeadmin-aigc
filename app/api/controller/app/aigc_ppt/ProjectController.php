<?php
declare(strict_types=1);
namespace app\api\controller\app\aigc_ppt;

use app\common\service\app\aigc_ppt\Projects;

final class ProjectController extends StudioEndpoint
{
    public function create()
    {
        return $this->handle('POST',fn($t,$u,$p,$id)=>Projects::create($t,$u,$p));
    }

    public function detail()
    {
        return $this->handle('GET',fn($t,$u,$p,$id)=>Projects::detail($t,$u,$id));
    }

    public function events()
    {
        return $this->handle('GET',fn($t,$u,$p,$id)=>Projects::events($t,$u,$id,$p));
    }

    public function lists()
    {
        return $this->handle('GET',fn($t,$u,$p,$id)=>Projects::lists($t,$u,(int)($p["page_no"]??1)));
    }

    public function manage()
    {
        return $this->handle('POST',fn($t,$u,$p,$id)=>Projects::command($t,$u,$p,['rename','delete']));
    }
}
