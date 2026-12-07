<?php

namespace app\api\controller\app\aigc_image;

use app\api\controller\BaseApiController;
use app\common\service\app\aigc_image\AigcImageService;
use app\common\service\case_gallery\CaseRemixGeneration;
use app\common\service\case_gallery\CaseRemixModelQuoteException;
use Exception;

class GenerateController extends BaseApiController
{
    public function estimate()
    {
        try {
            $result = CaseRemixGeneration::estimate((int)$this->request->tenantId, 'image', $this->request->post(), (int)$this->userId);
            return $this->success('估价成功', $result);
        } catch (CaseRemixModelQuoteException $e) {
            return $this->fail($e->getMessage(), ['retry_remix_model'=>true]);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function index()
    {
        try {
            $tenant = (int)$this->request->tenantId;
            $request = $this->request->post();
            $params = CaseRemixGeneration::prepareSubmission($tenant, 'image', $request, (int)$this->userId, $displayBrief);
            $result = AigcImageService::generate($tenant, $this->userId, $params, $displayBrief);
            return $this->success('生成成功', $result);
        } catch (CaseRemixModelQuoteException $e) {
            return $this->fail($e->getMessage(), ['retry_remix_model'=>true]);
        } catch (Exception $e) {
            return $this->fail($e->getMessage());
        }
    }
}
