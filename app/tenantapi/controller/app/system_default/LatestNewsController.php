<?php
namespace app\tenantapi\controller\app\system_default;
use app\tenantapi\controller\BaseAdminController;
use app\common\service\home\LatestNewsService;
use app\common\service\home\HomeHighlightsService;
use app\common\service\home\WorkspaceAnnouncementService;
class LatestNewsController extends BaseAdminController
{
    public function lists()
    {
        $section = $this->request->get('section');
        if ($section === 'home_tools') { return $this->data(HomeHighlightsService::tools($this->tenantId)); }
        if ($section === 'announcements') { return $this->data(WorkspaceAnnouncementService::lists($this->tenantId)); }
        return $this->data(LatestNewsService::lists($this->tenantId, false, $section === 'home_banners'));
    }
    public function save()
    {
        try {
            if ($this->request->post('section') === 'announcements') {
                $announcement = $this->request->post('announcement');
                if (!is_array($announcement)) { return $this->fail('公告格式错误'); }
                WorkspaceAnnouncementService::save($this->tenantId, $this->request->post('page/s', ''), $announcement);
                return $this->success('保存成功');
            }
            $rows = $this->request->post('items');
            if (!is_array($rows)) { return $this->fail('动态列表格式错误'); }
            $section = $this->request->post('section');
            if ($section === 'home_tools') { HomeHighlightsService::saveTools($this->tenantId, $rows); }
            else { LatestNewsService::save($this->tenantId, $rows, $section === 'home_banners'); }
            return $this->success('保存成功');
        } catch (\RuntimeException $e) { return $this->fail($e->getMessage()); }
    }
}
