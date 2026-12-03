<?php

namespace app\api\controller\app\aigc_image;

use app\api\controller\BaseApiController;
use app\common\service\app\aigc_image\AigcImageService;
use app\common\service\case_gallery\CaseRemixTemplates;
use Exception;

class GenerateController extends BaseApiController
{
    public function estimate()
    {
        try {
            $params = CaseRemixTemplates::generation((int)$this->request->tenantId, 'image', $this->request->post());
            $result = AigcImageService::estimate((int)$this->request->tenantId, $params);
            return $this->success('估价成功', $result);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function index()
    {
        try {
            $params = CaseRemixTemplates::generation((int)$this->request->tenantId, 'image', $this->request->post(), true);
            $result = AigcImageService::generate((int)$this->request->tenantId, $this->userId, $params);
            return $this->success('生成成功', $result);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }
}
