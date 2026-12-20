<?php
declare(strict_types=1);

namespace app\api\controller\app\aigc_motion;

use app\api\controller\BaseApiController;

abstract class MotionEndpoint extends BaseApiController
{
    protected function handle(string $method, callable $call)
    {
        try {
            if ($this->request->method() !== $method) {
                return $this->fail('请求方法错误');
            }
            $params = $method === 'POST' ? $this->request->post('', [], null) : $this->request->get();
            if (!is_array($params)) {
                $params = [];
            }
            $tenantId = (int)($this->request->tenantId ?? 0);
            $userId = (int)($this->userId ?? 0);
            if ($userId <= 0) {
                return $this->fail('请先登录', [], 0, 0);
            }
            $result = $call($tenantId, $userId, $params);
            return $this->success('操作成功', $result);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            \think\facade\Log::error('aigc_motion endpoint ' . get_class($e) . ' ' . basename($e->getFile()) . ':' . $e->getLine());
            return $this->fail('操作未完成，请稍后重试');
        }
    }
}
