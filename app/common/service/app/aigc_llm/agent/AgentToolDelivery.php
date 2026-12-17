<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,TaskDelivery};
use app\common\service\open_platform\OpenException;
use think\facade\Db;

/** Map native business ids and stored outputs into a single turn. Never infer
 * ownership from prompts, times or supplier request ids. */
final class AgentToolDelivery
{
    private const MEDIA=['aigc_image','aigc_video','aigc_music'];

    public static function links(array $run,array $steps): array
    {
        $links=['aigc_llm_agent_run'=>[(int)$run['id']]];
        $fitting=[];
        foreach ($steps as $step) {
            $code=$step['tool_code'];$id=(int)$step['task_id'];
            if ($code===AgentSpeechTool::CODE||$code===AgentTranscriptionTool::CODE)
                $links['aigc_llm_agent_step'][]=(int)$step['id'];
            elseif ($id>0 && in_array($code,self::MEDIA,true)) $links[$code.'_task'][]=$id;
            elseif ($id>0 && $code==='aigc_fitting') $fitting[]=$id;
        }
        if ($fitting) {
            $parents=Db::name('aigc_fitting_task')->where(['tenant_id'=>$run['tenant_id'],'user_id'=>$run['user_id']])
                ->whereIn('id',$fitting)->field('image_task_id,image_task_ids')->select();
            foreach ($parents as $parent) {
                $links['aigc_image_task'][]=(int)$parent['image_task_id'];
                foreach (AgentStore::json($parent['image_task_ids']??'') as $id)
                    if (is_numeric($id)) $links['aigc_image_task'][]=(int)$id;
            }
        }
        return $links;
    }

    public static function snapshot(array $documents,array $views,array $steps): ?array
    {
        $files=[];
        foreach ($views as $index=>$view) {
            if ($view['tool_code']===AgentTranscriptionTool::CODE) continue;
            $files[]=$view+['saving'=>($view['status']==='running' &&
                !empty(AgentStore::json($steps[$index]['prepared'])['_execution']['collection_attempts']))];
        }
        return TaskDelivery::snapshot($files,$documents);
    }

    /** Automatic polling and manual reconciliation share identity, ownership,
     * file registration and failure policy. Caller holds the step lock. */
    public static function resolve(array $run,array $step,array &$prepared,array &$result,bool $manual=false): array
    {
        $task=(int)$step['task_id'];
        $reported=(int)($result['task_id']??$result['id']??$task);
        if ($task>0 && $reported!==$task) throw new \InvalidArgumentException('返回的任务与原任务不匹配');
        unset($result['_agent_artifact_ids'],$result['_agent_collection_pending'],$result['_agent_delivery_issue']);
        $state=TaskDelivery::status($result);
        if ($state==='failed') {
            $receipt=$result['generation_task']??$result;
            $refunded=AgentPlanService::retryReady($result)&&($receipt['billing_status']??'')==='refunded';
            return ['failed',$refunded?'生成未完成，预扣算力已退回。':'生成未完成，请查看原任务状态。'];
        }
        if ($state!=='success') {
            return $manual ? ['needs_review','原任务尚未确认完成，请稍后再核对'] : [$state,''];
        }
        if ($step['tool_code']===AgentTranscriptionTool::CODE) return ['success',''];
        try {
            $ids=Db::transaction(static fn()=>AgentArtifactService::collect($run,$step,$result));
            if ($ids) {
                $result['_agent_artifact_ids']=$ids;
                if (AgentPilot::creative(AgentStore::json($run['preferences']??''))) {
                    $issue=AgentMediaOptions::deliveryIssue($step['tool_code'],$prepared['params']??[],
                        (array)($result['results']??[]),count($ids));
                    if ($issue!=='') {
                        // Keep the successful supplier receipt to prevent an automatic retry.
                        $result['status']='partial_success';
                        $result['_agent_delivery_issue']=true;
                        return ['success',$issue];
                    }
                }
                $quantity=(int)($prepared['params']['quantity']??1);
                if (count($ids)<$quantity) $result['status']='partial_success';
                return ['success',''];
            }
        } catch (\Throwable $e) {
            // Retry only local storage on a valid receipt. Invalid ownership
            // and empty outputs must fetch the existing task again.
            if (!$e instanceof OpenException) $result['_agent_collection_pending']=true;
        }
        $count=(int)($prepared['_execution']['collection_attempts']??0)+1;
        $prepared['_execution']['collection_attempts']=$count;
        $state=TaskDelivery::missingOutput($count,$manual);
        return [$state,$state==='running'?'正在从原任务获取作品。':'尚未取得可用作品，请核对原任务。'];
    }
}
