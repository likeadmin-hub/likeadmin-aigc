<?php
declare(strict_types=1);

namespace app\api\controller\app\aigc_product_detail;

use app\api\controller\BaseApiController;
use app\common\service\app\AppAccessService;
use app\common\service\app\aigc_product_detail\{DetailError, Projects};
use think\Response;
use think\facade\Log;

abstract class DetailController extends BaseApiController
{
    protected function execute(callable $action): Response
    {
        $tenant = (int)$this->request->tenantId;
        if ($denied = AppAccessService::assertTenantCanUse($tenant, Projects::APP, $this->userId)) {
            return $denied;
        }
        try {
            $result = $action(new Projects($tenant, $this->userId));
            return $result instanceof Response ? $result : $this->success('操作成功', $result ?? []);
        } catch (DetailError $error) {
            return $this->fail($error->getMessage(), ['error_code' => $error->errorCode]);
        } catch (\Throwable $error) {
            Log::error('Product detail API: ' . get_class($error) . ' (' . (string)$error->getCode() . ')');
            return $this->fail('详情页服务暂不可用，请稍后再试', ['error_code' => 'APP_UNAVAILABLE']);
        }
    }

    protected function projectId(): int
    {
        return (int)$this->request->param('project_id', 0);
    }

    protected function revision(): int
    {
        return (int)$this->request->post('expected_revision', 0);
    }
}
