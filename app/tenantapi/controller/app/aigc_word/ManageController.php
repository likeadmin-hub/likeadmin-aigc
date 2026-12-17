<?php
declare(strict_types=1);
namespace app\tenantapi\controller\app\aigc_word;

use app\common\service\app\aigc_word\{AdminDocuments,Templates};
use app\tenantapi\controller\BaseAdminController;

final class ManageController extends BaseAdminController
{
    use AdminDocuments;
    protected function wordScope(): int { return $this->tenantId; }

    public function upload()
    {
        return $this->respond('upload','POST',function($tenant){
            $file = $this->request->file('file');
            if (!$file || strtolower($file->getOriginalExtension())!=='docx') throw new \InvalidArgumentException('请选择 DOCX 文件');
            return Templates::upload($tenant,(string)$this->request->post('name'),$file->getRealPath());
        });
    }

    public function withdraw()
    {
        return $this->respond('withdraw','POST',function($tenant){
            Templates::withdraw($tenant,(string)$this->request->post('key'));
            return [];
        });
    }
}
