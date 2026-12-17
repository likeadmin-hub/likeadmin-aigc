<?php
declare(strict_types=1);
namespace app\api\controller\app\aigc_ppt;

use app\common\service\app\aigc_ppt\{Projects,GoogleSlides,SlideTemplates};

final class ConfigController extends StudioEndpoint
{
    public array $notNeedLogin=['detail'];
    public function detail()
    {
        return $this->handle('GET',fn($t,$u,$p,$id)=>Projects::config($t)+['templates'=>SlideTemplates::catalogue($t)]+GoogleSlides::settings(
            $p['web_origin']??null,env('ppt.google_slides_client_id',''),env('ppt.google_slides_origins','')
        ));
    }
}
