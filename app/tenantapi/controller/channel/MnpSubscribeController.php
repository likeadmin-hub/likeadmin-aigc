<?php

namespace app\tenantapi\controller\channel;

use app\common\service\wechat\MnpSubscribeService;
use app\common\service\wechat\MnpSubscribeWechatClient;
use app\tenantapi\controller\BaseAdminController;

/**
 * 租户微信小程序订阅消息管理
 */
class MnpSubscribeController extends BaseAdminController
{
    public function overview()
    {
        try {
            return $this->data(MnpSubscribeService::overview($this->tenantId));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function saveSettings()
    {
        try {
            $res = MnpSubscribeService::saveSettings($this->tenantId, (array)$this->request->post());
            return $this->success('订阅通知设置已保存', $res, 1, 1);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function save()
    {
        try {
            $res = MnpSubscribeService::saveScene($this->tenantId, (array)$this->request->post());
            return $this->success('模板配置已保存', $res, 1, 1);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function wechatCategories()
    {
        try {
            return $this->data(['lists' => MnpSubscribeWechatClient::getCategory($this->tenantId)]);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function wechatTemplates()
    {
        try {
            return $this->data(['lists' => MnpSubscribeWechatClient::getMyTemplates($this->tenantId)]);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function publicTemplates()
    {
        try {
            $keyword = trim((string)$this->request->param('keyword', ''));
            $page = max(1, (int)$this->request->param('page', 1));
            $limit = max(1, min(30, (int)$this->request->param('limit', 30)));
            return $this->data(MnpSubscribeService::searchPublicTemplates($this->tenantId, $keyword, $page, $limit));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function publicTemplateKeywords()
    {
        try {
            $tid = trim((string)$this->request->param('tid', ''));
            if ($tid === '') {
                return $this->fail('请提供公共模板编号 tid');
            }
            return $this->data(['lists' => MnpSubscribeWechatClient::getPubTemplateKeywords($this->tenantId, $tid)]);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function autoSetup()
    {
        try {
            $sceneKeys = $this->request->post('scene_keys', []);
            if (is_string($sceneKeys)) {
                $sceneKeys = array_filter(array_map('trim', explode(',', $sceneKeys)));
            }
            $res = MnpSubscribeService::autoSetup($this->tenantId, is_array($sceneKeys) ? $sceneKeys : []);
            return $this->data($res);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function createFromPublic()
    {
        try {
            $sceneKey = trim((string)$this->request->post('scene_key', ''));
            $tid = trim((string)$this->request->post('tid', ''));
            $kidList = (array)$this->request->post('kid_list', []);
            $sceneDesc = trim((string)$this->request->post('scene_desc', ''));
            $res = MnpSubscribeService::createFromPublic($this->tenantId, $sceneKey, $tid, $kidList, $sceneDesc);
            return $this->success('模板创建并绑定成功', $res, 1, 1);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function bindMyTemplate()
    {
        try {
            $sceneKey = trim((string)$this->request->post('scene_key', ''));
            $priTmplId = trim((string)$this->request->post('pri_tmpl_id', ''));
            $res = MnpSubscribeService::bindFromMyTemplate($this->tenantId, $sceneKey, $priTmplId);
            return $this->success('已绑定所选模板', $res, 1, 1);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function deleteWechatTemplate()
    {
        try {
            $priTmplId = trim((string)$this->request->post('pri_tmpl_id', ''));
            MnpSubscribeWechatClient::deleteTemplate($this->tenantId, $priTmplId);
            return $this->success('已从微信后台删除模板', [], 1, 1);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function sendTest()
    {
        try {
            $sceneKey = trim((string)$this->request->post('scene_key', ''));
            $target = trim((string)$this->request->post('target', ''));
            $vars = (array)$this->request->post('vars', []);
            $res = MnpSubscribeService::sendTest($this->tenantId, $sceneKey, $target, $vars);
            return $this->success('测试消息已发送', $res, 1, 1);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function logs()
    {
        try {
            return $this->data(MnpSubscribeService::logs($this->tenantId, (array)$this->request->param()));
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }

    public function retryLog()
    {
        try {
            $id = (int)$this->request->post('id', 0);
            $res = MnpSubscribeService::retryLog($this->tenantId, $id);
            return $this->success('已重新触发发送', $res, 1, 1);
        } catch (\Throwable $e) {
            return $this->fail($e->getMessage());
        }
    }
}
