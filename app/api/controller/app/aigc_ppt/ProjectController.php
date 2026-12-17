<?php
declare(strict_types=1);
namespace app\api\controller\app\aigc_ppt;

use app\common\service\app\aigc_ppt\Projects;
use app\common\service\app\aigc_llm\agent\AgentPresentation;

final class ProjectController extends StudioEndpoint
{
    public function create()
    {
        return $this->handle('POST',fn($t,$u,$p,$id)=>array_key_exists('document',$p)
            ?AgentPresentation::importDeck($t,$u,$p):AgentPresentation::dispatch($t,$u,$p,true));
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
        return $this->handle('GET',fn($t,$u,$p,$id)=>Projects::lists($t,$u,(int)($p["page_no"]??1),!empty($p['covers']),trim((string)($p['search']??''))));
    }

    public function manage()
    {
        return $this->handle('POST',fn($t,$u,$p,$id)=>($p['action']??'')==='open_thread'
            ?AgentPresentation::openTemplateThread($t,$u,$id) : Projects::command($t,$u,$p,['rename','delete','pin']));
    }
}
