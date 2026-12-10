<?php

namespace app\api\controller\case_gallery;

use app\api\controller\BaseApiController;
use app\common\service\case_gallery\CaseGalleryService;
use app\common\service\case_gallery\CasePaletteService;
use app\common\service\home\HomeCoverThumbnail;
use app\common\service\case_gallery\CaseProductVision;
use app\common\service\case_gallery\CaseRemixTemplates;

class CaseController extends BaseApiController
{
    public array $notNeedLogin = ['lists', 'palette', 'thumbnail', 'mobileRemixes', 'mobileRemix'];

    public function mobileRemixes()
    {
        return $this->success('获取成功', CaseRemixTemplates::mobileCards(
            (int)$this->request->tenantId,
            $this->request->get()
        ));
    }

    public function mobileRemix()
    {
        try {
            return $this->success('获取成功', CaseRemixTemplates::mobileDetail(
                (int)$this->request->tenantId,
                (string)$this->request->get('id/s', '')
            ));
        } catch (\InvalidArgumentException $error) {
            return $this->fail($error->getMessage());
        }
    }

    public function recognizeProduct()
    {
        try {
            return $this->success('识别完成', CaseProductVision::recognize((int)$this->request->tenantId, (int)$this->userId, $this->request->post()));
        } catch (\InvalidArgumentException $error) {
            return $this->fail($error->getMessage());
        } catch (\Throwable $error) {
            return $this->fail('本次分析未完成，请重新提交');
        }
    }

    public function palette()
    {
        $tenantId = (int)($this->request->tenantId ?? 0);
        if ($tenantId <= 0) $tenantId = (int)$this->request->get('tenant_id', 0);
        return $this->success('获取成功', ['color' => CasePaletteService::color($tenantId, (int)$this->request->get('id', 0))]);
    }

    public function thumbnail()
    {
        $tenant = (int)($this->request->tenantId ?: $this->request->get('tenant_id', 0));
        return HomeCoverThumbnail::response($tenant, (string)$this->request->get('collection'),
            (string)$this->request->get('id'), (string)$this->request->get('v'));
    }

    public function lists()
    {
        $tenantId = (int)($this->request->tenantId ?? 0);
        if ($tenantId <= 0) {
            $tenantId = (int)$this->request->get('tenant_id', 0);
        }
        $remix = $this->request->get('collection') === 'remix';
        $data = $remix ? CaseRemixTemplates::listing($tenantId, true)
            : CaseGalleryService::lists($tenantId, $this->request->get(), true);
        if ($this->request->get('home_thumbnails')) {
            $withThumbnail = static function (array $row) use ($tenantId, $remix): array {
                $row['thumbnail_url'] = HomeCoverThumbnail::url($row, $remix ? 'remix' : 'case', $tenantId);
                return $row;
            };
            if (isset($data['lists'])) {
                $data['lists'] = array_map($withThumbnail, $data['lists']);
            } else {
                $data = array_map($withThumbnail, $data);
            }
        }
        if ($remix && (int)$this->request->get('reference_format', 1) < 2) {
            foreach ($data['lists'] as &$row) {
                // The original PC editor builds image slots from the legacy URLs.
                if ($row['kind'] === 'image') unset($row['default_references'], $row['fixed_reference_url']);
            }
            unset($row);
        }
        return $this->success('获取成功', $data);
    }
}
