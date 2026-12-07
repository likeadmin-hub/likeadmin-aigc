<?php
namespace app\api\controller\app\system_default;
use app\api\controller\BaseApiController;
use app\common\service\home\LatestNewsService;
use app\common\service\home\HomeHighlightsService;
use app\common\service\home\HomeCoverThumbnail;
use app\common\service\home\WorkspaceAnnouncementService;
class LatestNewsController extends BaseApiController
{
    public array $notNeedLogin = ['lists'];
    public function lists()
    {
        $tenantId = (int)$this->request->tenantId;
        if ($this->request->get('section') === 'home') {
            return $this->success('获取成功', [
                'banners' => LatestNewsService::lists($tenantId, true, true),
                'tools' => HomeHighlightsService::tools($tenantId, true),
            ]);
        }
        if ($this->request->get('section') === 'announcements') {
            return $this->success('获取成功', WorkspaceAnnouncementService::lists($tenantId, true));
        }
        $rows = LatestNewsService::lists($tenantId, true);
        if ($this->request->get('home_thumbnails')) {
            foreach ($rows as $index => $row) {
                $rows[$index]['thumbnail_url'] = HomeCoverThumbnail::url($row, 'news', $tenantId);
            }
        }
        return $this->success('获取成功', $rows);
    }
}
