<?php
declare(strict_types=1);
namespace app\api\controller\app\aigc_ppt;

use app\api\controller\BaseApiController;

abstract class StudioEndpoint extends BaseApiController
{
    protected function handle(string $method,callable $call)
    {
        try {
            if ($this->request->method()!==$method) return $this->fail('请求方法错误');
            $p=$method==='POST'?$this->request->post('',[],null):$this->request->get();
            if (array_intersect(['tenant_id','user_id','policy','model','model_id','models','model_selection','sku_id','price','points','storage','url'],array_keys($p))) {
                return $this->fail('不允许指定身份、模型、价格或存储路径');
            }
            $value=$call((int)$this->request->tenantId,(int)($this->userId??0),$p,(int)($p['project_id']??0));
            if (is_string($value)) return response($value,200,['Content-Type'=>getimagesizefromstring($value)['mime'],
                'Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff']);
            return $this->success('操作成功',$value);
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            \think\facade\Log::error('ppt studio endpoint '.get_class($e).' '.basename($e->getFile()).':'.$e->getLine());
            return $this->fail('操作未完成，请刷新后重试');
        }
    }
}
