<?php

declare(strict_types=1);

namespace app\platformapi\controller\app\aigc_ppt;

use app\common\cache\AdminAuthCache;
use app\common\service\app\aigc_ppt\{PptStudio, PptTemplateCatalog};
use app\platformapi\controller\BaseAdminController;

final class TemplateCatalogController extends BaseAdminController
{
    public function lists()
    {
        if (!$this->canManage('lists')) return $this->fail('权限不足，无法访问或操作');
        try {
            return $this->success('获取成功', PptTemplateCatalog::lists(true));
        } catch (\Throwable $error) {
            return $this->fail(PptStudio::publicError($error));
        }
    }

    public function setup()
    {
        if (!$this->canManage('setup')) return $this->fail('权限不足，无法访问或操作');
        try {
            return $this->success('保存成功', PptTemplateCatalog::setup(
                $this->request->post('key/s', ''), $this->request->post()
            ), 1, 1);
        } catch (\Throwable $error) {
            return $this->fail(PptStudio::publicError($error));
        }
    }

    private function canManage(string $action): bool
    {
        if ((int)($this->request->adminInfo['root'] ?? 0) === 1) return true;
        $routes = (new AdminAuthCache($this->adminId))->getAdminUri() ?? [];
        return in_array('app.aigc_ppt.template_catalog/'.$action, array_map('strtolower', $routes), true);
    }
}
