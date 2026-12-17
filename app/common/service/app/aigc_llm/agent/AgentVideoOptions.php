<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,TaskRequirements};
use app\common\service\app\aigc_video\AigcVideoService;
use app\common\service\power\MarketCatalogReadScope;
use InvalidArgumentException;

/** A replacement belongs to one proposed step. Never change saved model
 * preferences, authorize production or carry a quote across requests. */
final class AgentVideoOptions
{
    private const PAGE=6;
    private const STALE='规格或估价已变化，请重新查看可用规格。';

    /** Only server-owned saved settings can override the original selection.
     * Keep the full prompt, references, ratio and any fixed tool duration. */
    public static function prepare(array $run,string $code,array $inputs,array $previous): array
    {
        $option=$previous['_video_option']??null;
        if (!$option || $code!=='aigc_video') return AgentCapabilityCatalog::prepare($run,$code,$inputs);
        $prefs=AgentStore::json($run['preferences']);
        $prefs['models']['video']=$option['model'];
        $prefs['generation']=['mode'=>'custom','video'=>['duration'=>$option['duration']]];
        if ($option['resolution']!=='') $prefs['generation']['video']['resolution']=$option['resolution'];
        else unset($inputs['resolution']);
        $run['preferences']=AgentStore::encode($prefs);
        $fresh=AgentCapabilityCatalog::prepare($run,$code,$inputs);
        if ((int)$fresh['inputs']['duration']!==$option['duration']) throw new InvalidArgumentException(self::STALE);
        $fresh['_video_option']=$option;
        return $fresh;
    }

    /** Candidate enumeration is advisory. Derive all identifiers and allowed
     * settings from the current catalogue, never from a client payload. */
    public static function candidates(array $models,array $old,?int $fixedDuration): array
    {
        $inputs=$old['inputs'];
        $duration=$fixedDuration??(int)($inputs['duration']??0);
        $resolution=(string)($inputs['resolution']??'');
        $references=count($inputs['reference_images']??[]);
        $unique=[];
        foreach ($models as $model) {
            $id=(string)($model['value']??$model['id']??'');
            if ($id==='' || empty($model['name']) || !($model['available']??true)
                || ($model['billing_unit']??'')!=='per_call') continue;
            $modes=$model['generation_modes']??[];
            if (!$references && $modes && !in_array('text_to_video',$modes,true)) continue;
            if ($references && isset($model['max_reference_images']) && $references>(int)$model['max_reference_images']) continue;
            $default=(int)($model['default_duration']??0);
            $qualities=array_column($model['resolution_options']??[],'value')?:[''];
            foreach (($model['skus']??[])?:[[]] as $sku) {
                if (($sku['usage_unit']??'per_call')!=='per_call') continue;
                $times=(int)($sku['duration']??0)>0 ? [(int)$sku['duration']] :
                    (($sku['duration_options']??[])?:($model['duration_options']??[]));
                $times=array_values(array_filter(array_map('intval',$times?:[$duration?:$default]),static fn($n)=>$n>0 && $n<=60));
                if (!$times || ($fixedDuration && !in_array($fixedDuration,$times,true))) continue;
                // Within a fixed-price SKU prefer the exact length, then
                // the closest available one. Display any change before applying.
                $target=$duration?:$default;
                usort($times,static fn($a,$b)=>[abs($a-$target),$a]<=>[abs($b-$target),$b]);
                $seconds=$times[0];
                foreach (!empty($sku['resolution'])?[$sku['resolution']]:$qualities as $quality) {
                    $spec=['model'=>$id,'duration'=>$seconds,'resolution'=>(string)$quality];
                    $key=hash('sha256',AgentStore::encode($spec));
                    $unique[$key]=['spec'=>$spec,'name'=>(string)$model['name'],
                        'rank'=>[abs($seconds-$target),strcasecmp((string)$quality,$resolution)===0?0:1,
                            (float)($sku['tenant_unit_price']??INF)]];
                }
            }
        }
        uasort($unique,static fn($a,$b)=>$a['rank']<=>$b['rank']);
        return $unique;
    }

    private static function context(array $run,array $step): array
    {
        $prefs=AgentStore::json($run['preferences']);
        if ($step['tool_code']!=='aigc_video' || !isset($prefs['_task_limit']) || !AgentPilot::orchestrated($prefs)
            || !AgentPlanService::actions($run,$step)['editable']) throw new InvalidArgumentException(self::STALE);
        TaskRequirements::assertApproved($prefs);
        CreativeProjectHistory::recheck($run);
        AgentPresentation::assertSource($run);
        $batch=AgentStore::owner('step',(int)$run['tenant_id'],(int)$run['user_id'])
            ->where(['run_id'=>$run['id'],'status'=>'proposed'])->field('id,prepared')->select()->toArray();
        $budget=CreativeBudget::review($run,$batch);
        if (!in_array($budget['task_limit_issue']??'',['unbounded','insufficient'],true)) throw new InvalidArgumentException(self::STALE);
        $remaining=$budget['task_limit_remaining'];
        foreach ($batch as $other) {
            if ((int)$other['id']===(int)$step['id']) continue;
            try { $remaining-=CreativeBudget::fixed(AgentStore::json($other['prepared'])); }
            catch (InvalidArgumentException) { return [[],0]; }
        }
        if ($remaining<0) return [[],0];
        $options=AigcVideoService::creationConfig((int)$run['tenant_id'])['option_config']??[];
        $fixed=AgentTurn::parameters($prefs['_turn']??[],'aigc_video')['duration']??null;
        $old=AgentStore::json($step['prepared']);
        return [self::candidates($options['channels']??$options['models']??[],$old,$fixed),round($remaining,6)];
    }

    private static function quote(array $run,array $step,string $key,array $item,float $remaining): array
    {
        $old=AgentStore::json($step['prepared']);
        $inputs=AgentSequenceService::bindInputs($run,'aigc_video',$old['inputs']);
        $fresh=self::prepare($run,'aigc_video',$inputs,['_video_option'=>$item['spec']]);
        $points=CreativeBudget::fixed($fresh);
        if ($points>$remaining) throw new InvalidArgumentException(self::STALE);
        $token=$key.'.'.hash('sha256',AgentStore::encode([$run['approval_hash'],(int)$step['id'],$key,$points]));
        $view=['token'=>$token,'name'=>$item['name'],'duration'=>$item['spec']['duration'],
            'resolution'=>$item['spec']['resolution'],'ratio'=>$inputs['ratio']??'','points'=>$points];
        return [$view,$fresh];
    }

    /** No repricing on timeline or detail reads. Limit native quote work
     * per explicit editor request. Failed/ineligible quotes never appear. */
    public static function page(array $run,array $step,int $offset): array
    {
        return MarketCatalogReadScope::run(static function()use($run,$step,$offset){
            [$all,$remaining]=self::context($run,$step);
            $rows=[];
            foreach (array_slice($all,$offset,self::PAGE,true) as $key=>$item) {
                try { $rows[]=self::quote($run,$step,$key,$item,$remaining)[0]; }
                catch (\Exception) { continue; }
            }
            $next=$offset+self::PAGE;
            return ['items'=>$rows,'next'=>$next<count($all)?$next:null];
        });
    }

    public static function select(array $run,array $step,mixed $token): array
    {
        if (!is_string($token) || !preg_match('/^([a-f0-9]{64})\.[a-f0-9]{64}$/D',$token,$m)) throw new InvalidArgumentException(self::STALE);
        [$all,$remaining]=self::context($run,$step);
        $key=$m[1];
        if (!isset($all[$key])) throw new InvalidArgumentException(self::STALE);
        [$view,$fresh]=self::quote($run,$step,$key,$all[$key],$remaining);
        if (!hash_equals($view['token'],$token)) throw new InvalidArgumentException(self::STALE);
        return $fresh;
    }
}
