<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,TaskCharges};
use app\common\service\point\PointService;
use app\common\service\power\TextAdmissionRejected;
use app\common\service\power\MarketTextModelProviderException;
use app\common\service\power\{MarketTextModelRuntimeService,MarketUsageSettlementService};
use think\facade\Db;

final class AgentRequestNotSent extends \InvalidArgumentException {}
final class AgentAdmissionSuperseded extends \RuntimeException {}

/** Optional, request-local pilot budget. Does not read or revive the retired user preference. */
final class AgentTextAdmission
{
    /** Runs in the same short transaction as the first text task. A change
     * accepted before this point must not consume an attempt or a budget slot. */
    private static function admit(array $run,int $id,?array $reservation): void
    {
        $t=(int)$run['tenant_id'];$u=(int)$run['user_id'];
        $current=AgentStore::owner('run',$t,$u)->where('id',$id)->lock(true)->find();
        if ($id!==(int)$run['id'] || !$current || empty($run['lease_token']) || $current['lease_token']!==$run['lease_token']
            || $current['status']!=='running' || (int)$current['lease_until']<=time() || $current['cancel_requested']
            || $current['content']!==$run['content'] || $current['phase']!==$run['phase']) {
            throw new \InvalidArgumentException('执行状态已变化，未发送本次请求。');
        }
        if (!empty(AgentGuidance::view($current)['guide_pending'])) throw new AgentAdmissionSuperseded();
        if ($reservation!==null) {
            $count=AgentStore::owner('event',$t,$u)->where(['run_id'=>$id,'event_type'=>'task.reserved'])->count();
            if ($count+1!==$reservation['ordinal']) throw new \InvalidArgumentException('上一次调用结果待核对');
            AgentStore::event($current,'task.reserved',$reservation);
        }
    }

    private static function dispatch(array $run,array $params,?callable $listen,?array $reservation=null): array
    {
        $t=(int)$run['tenant_id'];$u=(int)$run['user_id'];
        $prefs=AgentStore::json($run['preferences']);
        if (!AgentPilot::active($prefs)) {
            try {
                return MarketTextModelRuntimeService::generate($t,$u,$params,$listen);
            } catch (MarketTextModelProviderException $e) {
                if ($e->requestNotSent()) {
                    throw new AgentRequestNotSent('暂时连不上模型，本次请求未发出。请稍后再试。',0,$e);
                }
                throw $e;
            }
        }
        // This path owns recovery. A second generic retry or model swap
        // could repeat a request already accepted upstream.
        $params['_disable_compatibility_retry']=true;
        $params['_disable_model_fallback']=true;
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
        $admit=($prefs['_decision_version']??0)>=14
            ? static fn(int $id)=>self::admit($run,$id,$reservation) : null;
        try {
            return MarketTextModelRuntimeService::generate($t,$u,$params,$listen,false,null,null,$reconnect,$admit);
        } catch (AgentAdmissionSuperseded $e) {
            // The admission transaction rolled back; commit the newer work
            // separately so an old response can never be replayed for it.
            if (AgentGuidance::handoff($run,false)) throw new AgentPlanRequeued();
            throw new \InvalidArgumentException('要求已变化，未发送本次请求。',0,$e);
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
        $limit=CreativeBudget::textLimit($prefs);
        if ($limit===null) return self::dispatch($run,$params,$listen);
        $vision=!empty($params['requires_vision'])||!empty($params['reference_images']);
        if ($vision && isset($prefs['_pilot_limit'])) throw new \InvalidArgumentException('当前限额仅支持文字对话');
        $model=MarketTextModelRuntimeService::resolveAgentModel($t,$params['model_selection'],$vision);
        $count=0;
        [$cap,$reservation]=Db::transaction(static function()use($run,$t,$u,$prefs,$params,$model,$vision,&$count){
            $current=AgentStore::owner('run',$t,$u)->where('id',$run['id'])->lock(true)->find();
            if (!$current||empty($run['lease_token'])||$run['lease_token']!==$current['lease_token']||$current['cancel_requested'])
                throw new \InvalidArgumentException('执行状态已变化');
            $ledger=TaskCharges::read($t,$u,['aigc_llm_agent_run'=>[$run['id']]]);
            $locked=AgentStore::json($current['preferences']);
            if (CreativeBudget::textLimit($locked)!==CreativeBudget::textLimit($prefs))
                throw new \InvalidArgumentException('本轮算力上限已变更，未继续提交。');
            $remaining=CreativeBudget::remaining($current,$locked,$ledger);
            $count=AgentStore::owner('event',$t,$u)->where(['run_id'=>$run['id'],'event_type'=>'task.reserved'])->count();
            // A prior lease may have stopped after handoff but before the receipt became visible.
            if ($count!==$ledger['calls']) throw new \InvalidArgumentException('上一次调用结果待核对');
            $in=$model['input'];$out=$model['output'];
            if (!isset($in['tenant_price'],$out['tenant_price'])) throw new \InvalidArgumentException('模型缺少文本计价信息');
            $bytes=strlen(AgentStore::encode($params))+4096;
            if ($vision) {
                // URLs are not an upper bound on visual token usage.
                $capacity=(int)($model['capabilities']['max_input_tokens']??$model['capabilities']['context_window']??0);
                if ($capacity<1) throw new \InvalidArgumentException('视觉输入缺少可核实的算力上限。');
                $bytes=max($bytes,$capacity);
            }
            $input=$bytes*max((float)$in['tenant_price'],(float)($in['cached_tenant_price']??0))/MarketUsageSettlementService::unitSize($in);
            $rate=(float)$out['tenant_price']/MarketUsageSettlementService::unitSize($out);
            $tokens=min(2048,(int)($params['max_tokens']??2048),$rate>0?(int)floor(($remaining-$input-0.01)/$rate):2048);
            if ($tokens<256||$remaining<$input) throw new \InvalidArgumentException('当前限额不足以执行下一次模型调用');
            $reservation=['ordinal'=>$count+1,'upper'=>ceil(100*($input+$rate*$tokens))/100];
            if (AgentPilot::creative($prefs)) {
                // The ordinary text entry check only proves a positive balance.
                // For a capped trial we already have conservative input and
                // output bounds. Check both payers before provider admission.
                $tenantInput=$bytes*max((float)$in['platform_price'],(float)($in['cached_platform_price']??0))
                    / MarketUsageSettlementService::unitSize($in);
                $tenantOutput=$tokens*(float)$out['platform_price']/MarketUsageSettlementService::unitSize($out);
                try {
                    PointService::assertCanConsumeAmounts($t,$u,ceil(100*($tenantInput+$tenantOutput))/100,$reservation['upper']);
                } catch (\RuntimeException $e) {
                    throw new TextAdmissionRejected($e->getMessage(),0,$e);
                }
            }
            if (($prefs['_decision_version']??0)<14) AgentStore::event($run,'task.reserved',$reservation);
            return [$tokens,$reservation];
        });
        $params['max_tokens']=$cap;
        $params['_strict_output_budget']=true;
        $params['_disable_model_fallback']=true;
        $params['_disable_transient_retry']=true;
        $result=self::dispatch($run,$params,$listen,$reservation);
        $receipt=TaskCharges::read($t,$u,['aigc_llm_agent_run'=>[$run['id']]]);
        if ($receipt['calls']!==$count+1||$receipt['pending']||$receipt['points']>$limit)
            throw new \InvalidArgumentException('费用待核对或已达到任务上限，请检查账单');
        return $result;
    }
}
