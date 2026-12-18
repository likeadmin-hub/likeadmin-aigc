<?php
namespace app\api\controller\app\aigc_story_commerce;
use app\api\controller\BaseApiController;
use app\common\service\ai\ScriptAnalysisStreamFormatter;
use app\common\service\app\aigc_story_commerce\StoryCommerceService as S;
use app\common\service\app\aigc_story_commerce\StoryCommerceJobs as J;
use app\common\service\app\aigc_story_commerce\StoryCommerceWorker as W;
class JobController extends BaseApiController
{
    private function respond(callable $call) {try{return $this->success('操作成功',$call());}catch(\InvalidArgumentException $e){return $this->fail($e->getMessage());}catch(\Throwable $e){\think\facade\Log::warning('Story commerce API: '.get_class($e));return $this->fail('操作暂未完成，请稍后重试');}}
    public function estimate(){return $this->respond(fn()=>J::estimate((int)$this->request->tenantId,$this->userId,$this->request->post()));}
    public function create(){return $this->respond(fn()=>J::create((int)$this->request->tenantId,$this->userId,$this->request->post()));}
    public function detail(){return $this->respond(fn()=>J::dto(J::owned((int)$this->request->tenantId,$this->userId,(int)$this->request->get('id',0))));}
    public function lists(){return $this->respond(fn()=>J::lists((int)$this->request->tenantId,$this->userId,$this->request->get()));}
    public function recover(){return $this->respond(fn()=>J::recover((int)$this->request->tenantId,$this->userId,(int)$this->request->post('id',0)));}
    public function delete(){return $this->respond(function(){J::delete((int)$this->request->tenantId,$this->userId,(int)$this->request->post('id',0));return [];});}
    public function stream()
    {
        try {
            $id = (int)$this->request->param('id', 0);
            $row = J::owned((int)$this->request->tenantId, $this->userId, $id);
            if ($row['action'] !== 'analysis') {
                return $this->fail('仅支持脚本分析任务的实时流式输出');
            }
        } catch (\InvalidArgumentException $e) {
            return $this->fail($e->getMessage());
        }
        ScriptAnalysisStreamFormatter::startSseHeaders();
        try {
            W::stream($row);
        } catch (\Throwable $e) {
            \think\facade\Log::warning('Story commerce stream: ' . get_class($e));
            ScriptAnalysisStreamFormatter::sendSse('error', ['message' => '分析连接中断，请稍候自动同步结果']);
        }
        exit;
    }
}
