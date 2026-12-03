<?php

namespace app\api\controller\case_gallery;

use app\api\controller\BaseApiController;
use app\common\service\case_gallery\CaseGalleryService;
use app\common\service\case_gallery\CasePaletteService;
use app\common\service\case_gallery\CaseProductVision;
use app\common\service\case_gallery\CaseRemixTemplates;

class CaseController extends BaseApiController
{
    public array $notNeedLogin = ['lists', 'palette'];

    public function recognizeProduct()
    {
        try {
            return $this->success('识别完成', CaseProductVision::recognize((int)$this->request->tenantId, (int)$this->userId, $this->request->post()));
        } catch (\InvalidArgumentException $error) {
            return $this->fail($error->getMessage());
        } catch (\Throwable $error) {
            return $this->fail('商品图识别暂未完成，可手动填写或稍后重试');
        }
    }

    public function palette()
    {
        $tenantId = (int)($this->request->tenantId ?? 0);
        if ($tenantId <= 0) $tenantId = (int)$this->request->get('tenant_id', 0);
        return $this->success('获取成功', ['color' => CasePaletteService::color($tenantId, (int)$this->request->get('id', 0))]);
    }

    public function lists()
    {
        $tenantId = (int)($this->request->tenantId ?? 0);
        if ($tenantId <= 0) {
            $tenantId = (int)$this->request->get('tenant_id', 0);
        }
        if ($this->request->get('collection') === 'remix') {
            return $this->success('获取成功', ['lists' => CaseRemixTemplates::rows($tenantId, true)]);
        }
        return $this->success('获取成功', CaseGalleryService::lists(
            $tenantId,
            $this->request->get(),
            true
        ));
    }
}
