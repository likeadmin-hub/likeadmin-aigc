<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use think\facade\Db;

trait AdminStudio
{
    private function respond(string $action, callable $callback, array $also=[])
    {
        $tenant=$this->scope();
        if (!($this->adminInfo['root']??false)) {
            $auth=$tenant?new \app\common\cache\TenantAdminAuthCache($this->adminId):new \app\common\cache\AdminAuthCache($this->adminId);
            $allowed=array_map('strtolower',$auth->getAdminUri()??[]);
            foreach ([$action,...$also] as $permission) {
                if (!in_array("app.aigc_ppt.manage/$permission",$allowed,true)) return $this->fail('权限不足');
            }
        }
        try {
            return $this->success('操作成功',$callback($tenant));
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        } catch (\Throwable $e) {
            return $this->fail('AI 幻灯片数据暂不可用，请检查安装和算力市场配置');
        }
    }

    public function detail()
    {
        return $this->respond('detail',fn($t)=>ModelPolicy::detail($t));
    }

    public function models()
    {
        return $this->respond('models',static fn($t)=>ModelPolicy::adminModels($t),['detail']);
    }

    public function preview()
    {
        return $this->respond('preview',function($t){
            $policy=ModelPolicy::resolve($t,$this->request->post());
            $policy['creative_retry']=$policy['allow_reflow']=$policy['auto_review']=$policy['review_rounds']>0&&isset($policy['models']['vision'])&&SlideProof::available();
            $pages=min(6,$policy['max_pages']);
            $images=isset($policy['models']['image'])?min(3,$pages,$policy['max_new_images']):0;
            return ModelPolicy::estimate($policy,$pages,$images)+['sample'=>[
                'pages'=>$pages,'images'=>$images,'review_rounds'=>$policy['auto_review']?$policy['review_rounds']:0,
            ]];
        },['models','setup']);
    }

    public function setup()
    {
        return $this->respond('setup',fn($t)=>ModelPolicy::save($t,$this->adminId,$this->request->post()),['models','detail']);
    }

    public function lists()
    {
        return $this->respond('lists',function($tenant){
            $p=$this->request->get();
            if (!$tenant) $tenant=max(0,(int)($p['tenant_id']??0));
            $q=Db::name('aigc_ppt_run')->alias('r')->join('aigc_ppt_book b','r.project_id=b.id AND r.tenant_id=b.tenant_id AND r.user_id=b.user_id')->where('b.delete_time',0);
            if ($tenant) $q->where('r.tenant_id',$tenant);
            if (!empty($p['user_id'])) $q->where('r.user_id',(int)$p['user_id']);
            if (!empty($p['state'])) $q->where('r.state',(string)$p['state']);
            if (!empty($p['keyword'])) {
                $word=trim((string)$p['keyword']);
                if (ctype_digit($word)) $q->where('r.id',(int)$word);
                else $q->whereLike('b.title','%'.$word.'%');
            }
            foreach (['start_time'=>'>=','end_time'=>'<='] as $field=>$op) if (!empty($p[$field])) $q->where('r.create_time',$op,(int)$p[$field]);
            $count=(clone $q)->count();
            $rows=$q->field('r.id,r.project_id,r.tenant_id,r.user_id,r.state,r.create_time,r.error,b.title,b.page_count')
                ->order('r.id','desc')->page(max(1,(int)($p['page_no']??1)),20)->select()->toArray();
            foreach ($rows as &$row) {
                $row['points']=round(array_sum(array_column(self::receipts($row),'sale')),6);
            }
            return ['lists'=>$rows,'count'=>$count];
        });
    }

    private static function receipts(array $run): array
    {
        return Db::name('ai_app_task')->alias('a')->join('ai_consumption_log l','a.id=l.app_task_id AND a.tenant_id=l.tenant_id AND a.user_id=l.user_id AND a.app_code=l.app_code')
            ->where(['a.business_table'=>'aigc_ppt_run','a.business_id'=>$run['id'],'a.app_code'=>'aigc_ppt','a.tenant_id'=>$run['tenant_id'],'a.user_id'=>$run['user_id']])
            ->field("a.id,a.action_code,l.model_code,l.billing_status,IF(l.billing_status='settled',l.actual_user_price,NULL) AS sale,IF(l.billing_status='settled',l.actual_tenant_cost,NULL) AS cost")
            ->select()->toArray();
    }

    public function record()
    {
        return $this->respond('record',function($tenant){
            $q=Db::name('aigc_ppt_run')->where('id',(int)$this->request->get('id'));
            if ($tenant) $q->where('tenant_id',$tenant);
            $run=$q->find();
            if (!$run) throw new \InvalidArgumentException('记录不存在');
            return ['lines'=>self::receipts($run),'error'=>$run['error'],'events'=>array_column(json_decode($run['events'],true),'stage')];
        },['lists']);
    }
}
