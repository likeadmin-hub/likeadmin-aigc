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
            $tenant = (int)$this->request->tenantId;
            $request = $this->request->post();
            $params = CaseRemixTemplates::generation($tenant, 'image', $request, true, $displayBrief, $this->userId);
            if (isset($request['case_remix']['expected_points'])) {
                CaseRemixTemplates::checkDisplayedPrice($request['case_remix'], AigcImageService::estimate($tenant, $params));
            }
            $result = AigcImageService::generate($tenant, $this->userId, $params, $displayBrief);
            return $this->success('生成成功', $result);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }
}
