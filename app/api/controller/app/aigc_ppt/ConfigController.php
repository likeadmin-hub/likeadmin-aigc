<?php
declare(strict_types=1);
namespace app\api\controller\app\aigc_ppt;

use app\common\service\app\AppAccessService;
use app\common\service\app\aigc_ppt\{Projects,GoogleSlides,SlideTemplates};

final class ConfigController extends StudioEndpoint
{
    public array $notNeedLogin=['detail'];
    public function detail()
    {
        return $this->handle('GET',static function($tenant,$user,$params){
            $config=Projects::config($tenant)+GoogleSlides::settings(
                $params['web_origin']??null,env('ppt.google_slides_client_id',''),env('ppt.google_slides_origins','')
            );
            if (!empty($params['include_templates'])) {
                $config['templates']=[];
                if (!AppAccessService::assertTenantCanUse($tenant,'aigc_ppt',$user,true,false)) {
                    $config['templates']=SlideTemplates::catalogue($tenant,builtinOnly:$user<=0);
                }
            }
            return $config;
        });
    }
}
