<?php
declare(strict_types=1);
namespace app\tenantapi\controller\app\aigc_word;

use app\common\service\app\aigc_word\Templates;
use InvalidArgumentException;
use think\facade\Db;
use app\tenantapi\controller\BaseAdminController;

final class ManageController extends BaseAdminController
{
    private function respond(string $action, string $method, callable $callback)
    {
        if ($this->request->method()!==$method) return $this->fail('请求方法错误');
        $tenant = (int)$this->tenantId;
        if ($tenant<1) return $this->fail('租户不可用');
        if (empty($this->adminInfo['root'])) {
            $auth = new \app\common\cache\TenantAdminAuthCache($this->adminId);
            if (!in_array('app.aigc_word.manage/'.$action,array_map('strtolower',$auth->getAdminUri()??[]),true)) return $this->fail('权限不足');
        }
        try {
            return $this->success('', $callback($tenant));
        } catch (InvalidArgumentException $error) {
            return $this->fail($error->getMessage());
        }
    }

    public function templates()
    {
        return $this->respond('templates','GET',static fn($t)=>['lists'=>Templates::catalogue($t,true)]);
    }

    public function detail()
    {
        return $this->respond('detail','GET',static fn($t)=>[
            'status'=>(int)(Db::name('aigc_word_config')->where('tenant_id',$t)->value('status')??1),
        ]);
    }

    public function setup()
    {
        return $this->respond('setup','POST',function($tenant){
            $status = $this->request->post('status');
            if (!in_array($status,[0,1,'0','1'],true)) throw new InvalidArgumentException('状态无效');
            Db::name('aigc_word_config')->duplicate(['status'=>(int)$status])->insert(['tenant_id'=>$tenant,'status'=>(int)$status]);
            return [];
        });
    }

    public function lists()
    {
        return $this->respond('lists','GET',function($tenant){
            $q = Db::name('aigc_llm_agent_artifact')->where('kind','document')
                ->whereRaw("COALESCE(JSON_UNQUOTE(JSON_EXTRACT(data,'$.format')),'docx')='docx'");
            $q->where('tenant_id',$tenant);
            $count = (clone $q)->count();
            $rows = $q->fieldRaw("id,tenant_id,user_id,session_id,title,create_time,JSON_UNQUOTE(JSON_EXTRACT(data,'$.word_template.name')) AS template_name,JSON_EXTRACT(data,'$.word_template.revision') AS revision,JSON_EXTRACT(data,'$.word_template.base_id') AS base_id")
                ->order('id','desc')->page(max(1,(int)$this->request->get('page_no')),20)->select()->toArray();
            return ['lists'=>$rows,'count'=>$count];
        });
    }

    public function upload()
    {
        return $this->respond('upload','POST',function($tenant){
            $file = $this->request->file('file');
            $key=(string)$this->request->post('key','');
            if ((!$file && !$key) || ($file && strtolower($file->getOriginalExtension())!=='docx')) throw new \InvalidArgumentException('请选择 DOCX 文件');
            return Templates::save($tenant,$key,(string)$this->request->post('name'),$file ? $file->getRealPath() : null);
        });
    }

    public function withdraw()
    {
        return $this->respond('withdraw','POST',function($tenant){
            $state=(string)$this->request->post('state','withdrawn');
            if (!in_array($state,['withdrawn','published'],true)) throw new InvalidArgumentException('模板状态无效');
            Templates::status($tenant,(string)$this->request->post('key'),$state);
            return [];
        });
    }

    public function remove()
    {
        return $this->respond('remove','POST',function($tenant){
            Templates::status($tenant,(string)$this->request->post('key'),'deleted');
            return [];
        });
    }
}
