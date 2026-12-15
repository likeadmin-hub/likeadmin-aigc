<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,TaskCharges};
use app\common\service\power\MarketTextModelProviderException;
use app\common\service\power\{MarketTextModelRuntimeService,MarketUsageSettlementService};
use think\facade\Db;

final class AgentRequestNotSent extends \InvalidArgumentException {}

/** Optional, request-local pilot budget. Does not read or revive the retired user preference. */
final class AgentTextAdmission
{
    private static function dispatch(array $run,array $params,?callable $listen): array
    {
        $t=(int)$run['tenant_id'];$u=(int)$run['user_id'];
        if (!AgentPilot::active(AgentStore::json($run['preferences']))) {
            return MarketTextModelRuntimeService::generate($t,$u,$params,$listen);
        }
        // This path owns recovery. A second generic retry or model swap
        // could repeat a request already accepted upstream.
        $params['_disable_compatibility_retry']=true;
        $params['_disable_model_fallback']=true;
        $prefs=AgentStore::json($run['preferences']);
        $params['_agent_native_options']=($prefs['_decision_channel']??'')==='native'
            && ($prefs['_decision_version']??0)>=10 && empty($prefs['_workspace']);
        $reconnect=static function()use($run,$t,$u): bool {
            AgentStore::access($t,$u);
            return Db::transaction(static function()use($run,$t,$u){
                $current=AgentStore::owner('run',$t,$u)->where('id',$run['id'])->lock(true)->find();
                if (!$current||!$run['lease_token']||$current['lease_token']!==$run['lease_token']
                    ||$current['status']!=='running'||(int)$current['lease_until']<=time()||$current['cancel_requested']
                    ||$current['content']!==$run['content']||!empty(AgentGuidance::view($current)['guide_pending'])) return false;
                AgentStore::event($current,'model.reconnecting',[]);
                return true;
            });
        };
        try {
            return MarketTextModelRuntimeService::generate($t,$u,$params,$listen,false,null,null,$reconnect);
        } catch (MarketTextModelProviderException $e) {
            if (!$e->requestNotSent()) throw $e;
            // The gateway closed the unsent receipt before this handoff.
            // A newer instruction takes precedence over repeating the old one.
            $current=AgentStore::run($t,$u,(int)$run['id']);
            if (!empty(AgentGuidance::view($current)['guide_pending'])&&AgentGuidance::handoff($run,false)) {
                throw new AgentPlanRequeued();
            }
            throw new AgentRequestNotSent('暂时连不上模型，本次请求未发出。请稍后再试。',0,$e);
        }
    }

    public static function generate(array $run,array $params,?callable $listen=null): array
    {
        $t=(int)$run['tenant_id'];$u=(int)$run['user_id'];
        $prefs=AgentStore::json($run['preferences']);
        if (!isset($prefs['_pilot_limit'])) return self::dispatch($run,$params,$listen);
        if (!empty($params['requires_vision'])||!empty($params['reference_images'])) throw new \InvalidArgumentException('当前限额仅支持文字对话');
        $model=MarketTextModelRuntimeService::resolveAgentModel($t,$params['model_selection'],false);
        $count=0;
        $cap=Db::transaction(static function()use($run,$t,$u,$prefs,$params,$model,&$count){
            $current=AgentStore::owner('run',$t,$u)->where('id',$run['id'])->lock(true)->find();
            if (!$current||empty($run['lease_token'])||$run['lease_token']!==$current['lease_token']||$current['cancel_requested'])
                throw new \InvalidArgumentException('执行状态已变化');
            $ledger=TaskCharges::read($t,$u,['aigc_llm_agent_run'=>[$run['id']]]);
            $remaining=TaskCharges::remaining($ledger,(float)$prefs['_pilot_limit']);
            $count=AgentStore::owner('event',$t,$u)->where(['run_id'=>$run['id'],'event_type'=>'task.reserved'])->count();
            // A prior lease may have stopped after handoff but before the receipt became visible.
            if ($count!==$ledger['calls']) throw new \InvalidArgumentException('上一次调用结果待核对');
            $in=$model['input'];$out=$model['output'];
            if (!isset($in['tenant_price'],$out['tenant_price'])) throw new \InvalidArgumentException('模型缺少文本计价信息');
            $bytes=strlen(AgentStore::encode($params))+4096;
            $input=$bytes*max((float)$in['tenant_price'],(float)($in['cached_tenant_price']??0))/MarketUsageSettlementService::unitSize($in);
            $rate=(float)$out['tenant_price']/MarketUsageSettlementService::unitSize($out);
            $tokens=min(2048,(int)($params['max_tokens']??2048),$rate>0?(int)floor(($remaining-$input-0.01)/$rate):2048);
            if ($tokens<256||$remaining<$input) throw new \InvalidArgumentException('当前限额不足以执行下一次模型调用');
            AgentStore::event($run,'task.reserved',['ordinal'=>$count+1,'upper'=>ceil(100*($input+$rate*$tokens))/100]);
            return $tokens;
        });
        $params['max_tokens']=$cap;
        $params['_strict_output_budget']=true;
        $params['_disable_model_fallback']=true;
        $params['_disable_transient_retry']=true;
        $result=self::dispatch($run,$params,$listen);
        $receipt=TaskCharges::read($t,$u,['aigc_llm_agent_run'=>[$run['id']]]);
        if ($receipt['calls']!==$count+1||$receipt['pending']||$receipt['points']>$prefs['_pilot_limit'])
            throw new \InvalidArgumentException('费用待核对或已达到任务上限，请检查账单');
        return $result;
    }
}
