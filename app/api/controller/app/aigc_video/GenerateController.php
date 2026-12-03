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
            $params = CaseRemixTemplates::generation((int)$this->request->tenantId, 'video', $this->request->post(), true);
            $result = AigcVideoService::generate((int)$this->request->tenantId, $this->userId, $params);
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
