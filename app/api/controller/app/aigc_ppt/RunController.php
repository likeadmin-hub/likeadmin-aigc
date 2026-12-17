<?php
declare(strict_types=1);
namespace app\api\controller\app\aigc_ppt;

use app\common\service\app\aigc_ppt\Projects;
use app\common\service\app\aigc_llm\agent\AgentPresentation;

final class RunController extends StudioEndpoint
{
    public function estimate()
    {
        // Only edits to an existing document have a client-supplied action.
        return $this->handle('POST',fn($t,$u,$p,$id)=>array_key_exists('agent_run_id',$p)||($p['action']??'create')==='create'
            ?AgentPresentation::dispatch($t,$u,$p,false):Projects::quote($t,$u,$p));
    }

    public function command()
    {
        return $this->handle('POST',fn($t,$u,$p,$id)=>Projects::command($t,$u,$p,['layout_check','layout_review','finish_review','memory','guide','ask_live','steer','collaborate','outline','answer','approve_plan','cancel','assist','redesign','review','edit_image','insert_image','retry']));
    }
}
