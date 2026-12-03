<?php

namespace app\api\controller\app\aigc_video;

use app\api\controller\BaseApiController;
use app\common\service\app\aigc_video\AigcVideoService;
use app\common\service\case_gallery\CaseRemixTemplates;
use Exception;
use think\facade\Log;
use Throwable;

class GenerateController extends BaseApiController
{
    public function estimate()
    {
        try {
            $params = CaseRemixTemplates::generation((int)$this->request->tenantId, 'video', $this->request->post());
            $result = AigcVideoService::estimate((int)$this->request->tenantId, $params);
            return $this->success('估价成功', $result);
        } catch (Throwable $e) {
            return $this->fail($this->formatSubmitError($e));
        }
    }

    public function index()
    {
        try {
            $tenant = (int)$this->request->tenantId;
            $request = $this->request->post();
            $params = CaseRemixTemplates::generation($tenant, 'video', $request, true, $displayBrief, $this->userId);
            if (isset($request['case_remix']['expected_points'])) {
                CaseRemixTemplates::checkDisplayedPrice($request['case_remix'], AigcVideoService::estimate($tenant, $params));
            }
            $result = AigcVideoService::generate($tenant, $this->userId, $params, null, $displayBrief);
            return $this->success('生成成功', $result);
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
