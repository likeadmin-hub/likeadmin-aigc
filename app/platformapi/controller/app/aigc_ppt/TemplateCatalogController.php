<?php

declare(strict_types=1);

namespace app\platformapi\controller\app\aigc_ppt;

use app\common\service\app\aigc_ppt\{PptStudio, PptTemplateCatalog};
use app\platformapi\controller\BaseAdminController;

final class TemplateCatalogController extends BaseAdminController
{
    public function lists()
    {
        try {
            return $this->success('获取成功', PptTemplateCatalog::lists(true));
        } catch (\Throwable $error) {
            return $this->fail(PptStudio::publicError($error));
        }
    }

    public function setup()
    {
        try {
            return $this->success('保存成功', PptTemplateCatalog::setup(
                $this->request->post('key/s', ''), $this->request->post()
            ), 1, 1);
        } catch (\Throwable $error) {
            return $this->fail(PptStudio::publicError($error));
        }
    }
}
