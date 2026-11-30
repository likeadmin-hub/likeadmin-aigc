<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_product_detail;

use think\Response;
use think\facade\Log;

trait AdminResponse
{
    protected function respond(bool $platform, callable $operation): Response
    {
        $uri = strtolower($this->request->controller() . '/' . $this->request->action());
        if (!DetailAdministration::mayAccess((array)$this->request->adminInfo, $uri, $platform)) {
            return $this->fail('权限不足，无法访问或操作');
        }
        try {
            return $this->success('操作成功', $operation() ?? []);
        } catch (DetailError $error) {
            return $this->fail($error->getMessage(), ['error_code' => $error->errorCode]);
        } catch (\Throwable $error) {
            Log::error('Product detail administration: ' . get_class($error));
            return $this->fail('详情页管理服务暂不可用');
        }
    }
}
