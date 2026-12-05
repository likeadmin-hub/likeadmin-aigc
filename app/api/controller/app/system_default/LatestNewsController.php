<?php
namespace app\api\controller\app\system_default;
use app\api\controller\BaseApiController;
use app\common\service\home\LatestNewsService;
use app\common\service\home\WorkspaceAnnouncementService;
class LatestNewsController extends BaseApiController
{
    public array $notNeedLogin = ['lists'];
    public function lists()
    {
        $tenantId = (int)$this->request->tenantId;
        return $this->success('获取成功', $this->request->get('section') === 'announcements'
            ? WorkspaceAnnouncementService::lists($tenantId, true)
            : LatestNewsService::lists($tenantId, true));
    }
}
