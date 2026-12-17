<?php
declare(strict_types=1);
namespace app\tenantapi\controller\app\aigc_ppt;

use app\tenantapi\controller\BaseAdminController;
use app\common\service\app\aigc_ppt\{AdminStudio,SlideTemplates};

final class ManageController extends BaseAdminController
{
    use AdminStudio;
    private function scope(): int { return $this->tenantId; }

    public function templates()
    {
        if ($this->request->method()!=='GET' || $this->scope()<1) return $this->fail('请求无效');
        return $this->respond('templates',static fn($t)=>['lists'=>SlideTemplates::catalogue($t,true)]);
    }

    public function saveTemplate()
    {
        if ($this->request->method()!=='POST' || $this->scope()<1) return $this->fail('请求无效');
        return $this->respond('savetemplate',fn($t)=>SlideTemplates::change($t,$this->request->post('',[],null)));
    }

    public function templateStatus()
    {
        if ($this->request->method()!=='POST' || $this->scope()<1) return $this->fail('请求无效');
        return $this->respond('templatestatus',fn($t)=>SlideTemplates::change($t,$this->request->post(),true));
    }
}
