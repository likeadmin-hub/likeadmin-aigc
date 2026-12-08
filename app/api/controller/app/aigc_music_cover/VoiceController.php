<?php

namespace app\api\controller\app\aigc_music_cover;

use app\api\controller\BaseApiController;
use app\common\service\app\aigc_music_cover\AigcMusicCoverVoiceService;
use InvalidArgumentException;

class VoiceController extends BaseApiController
{
    public function lists()
    {
        return $this->success('获取成功', AigcMusicCoverVoiceService::lists((int)$this->request->tenantId, $this->userId));
    }

    public function save()
    {
        try {
            return $this->success('保存成功', AigcMusicCoverVoiceService::save(
                (int)$this->request->tenantId, $this->userId, $this->request->post()
            ));
        } catch (InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function remove()
    {
        $id = (int)$this->request->post('id', 0);
        if ($id <= 0) {
            return $this->fail('请选择音色');
        }
        AigcMusicCoverVoiceService::remove((int)$this->request->tenantId, $this->userId, $id);
        return $this->success('已移除', []);
    }
}
