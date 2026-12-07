<?php

namespace app\api\controller\app\aigc_video;

use app\api\controller\BaseApiController;
use app\common\service\app\aigc_video\AigcVideoService;
use app\common\service\case_gallery\CaseRemixGeneration;
use app\common\service\case_gallery\CaseRemixModelQuoteException;
use Exception;
use think\facade\Log;
use Throwable;

class GenerateController extends BaseApiController
{
    public function estimate()
    {
        try {
            $result = CaseRemixGeneration::estimate((int)$this->request->tenantId, 'video', $this->request->post(), (int)$this->userId);
            return $this->success('估价成功', $result);
        } catch (CaseRemixModelQuoteException $e) {
            return $this->fail($e->getMessage(), ['retry_remix_model'=>true]);
        } catch (Throwable $e) {
            return $this->fail($this->formatSubmitError($e));
        }
    }

    public function index()
    {
        try {
            $tenant = (int)$this->request->tenantId;
            $request = $this->request->post();
            $params = CaseRemixGeneration::prepareSubmission($tenant, 'video', $request, (int)$this->userId, $displayBrief);
            $result = AigcVideoService::generate($tenant, $this->userId, $params, null, $displayBrief);
            return $this->success('生成成功', $result);
        } catch (CaseRemixModelQuoteException $e) {
            return $this->fail($e->getMessage(), ['retry_remix_model'=>true]);
        } catch (Throwable $e) {
            return $this->fail($this->formatSubmitError($e));
        }
    }

    private function formatSubmitError(Throwable $e): string
    {
        if ($e instanceof Exception) {
            return $e->getMessage();
        }
        Log::write('视频生成提交异常：' . $e->getMessage());
        return '提交视频生成任务失败，请稍后重试';
    }
}
