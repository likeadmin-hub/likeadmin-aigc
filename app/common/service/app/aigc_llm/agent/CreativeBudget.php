<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,CreativeLimit,TaskCharges};
use InvalidArgumentException;

/**
 * A per-request ceiling is neither payment consent nor a stored preference.
 * Only the existing native services can reserve or settle funds.
 */
final class CreativeBudget
{
    public static function capture(array &$prefs,string $content,?float $requested): void
    {
        if (!AgentPilot::orchestrated($prefs)) {
            if ($requested!==null) throw new InvalidArgumentException('当前对话不支持本轮算力上限。');
            return;
        }
        $limit=self::instruction($content);
        // A spoken spending constraint always leaves a reviewable plan.
        // This only narrows the admitted turn, never the saved user setting.
        if ($limit!==null) $prefs['mode']='ask';
        if ($requested!==null) $limit=min($requested,$limit??$requested);
        if ($limit===null) return;
        if (isset($prefs['_pilot_limit'])) {
            // A text preview can only become more restrictive.
            $prefs['_pilot_limit']=min($prefs['_pilot_limit'],$limit);
            return;
        }
        $prefs['_task_limit']=$limit;
    }

    /** Only an explicit compute limit counts. A creative brief may itself
     * discuss a marketing budget, a free offer or a price printed on a poster. */
    public static function instruction(string $content): ?float
    {
        return CreativeLimit::read($content);
    }

    public static function textLimit(array $prefs): ?float
    {
        return $prefs['_pilot_limit']??$prefs['_task_limit']??null;
    }

    /** A reservation on a metered video may be settled for a longer output.
     * Require an actual fixed-call price, not just a positive estimate. */
    public static function fixed(array $prepared): float
    {
        $q=$prepared['quote']??[];
        $snapshot=$q['snapshot']['quote']??[];
        $market=$snapshot['market_snapshot']??[];
        $unit=$snapshot['billing_unit']??'';
        $value=$q['user']??null;
        // An explicit step replacement is always confirmed again. Accept
        // only the market's single-call contract. Tokens, output duration,
        // unknown meters and legacy automatic proposals stay blocked.
        $meter=$market['billing_meter']??[];
        $singleCall=isset($prepared['_video_option']) && ($prepared['capability']['code']??'')==='aigc_video'
            && $unit==='per_call' && ($market['usage_unit']??'')==='per_call'
            && (float)($snapshot['quantity']??0)===1.0 && (float)($market['quantity']??0)===1.0
            && ($meter['version']??0)===1 && ($meter['unit']??'')==='per_call' && ($meter['basis']??'')==='call';
        if (!in_array($prepared['capability']['code']??'',['aigc_image','aigc_video'],true)
            || !in_array($unit,['per_call','per_image'],true)
            || ($snapshot['settlement_mode']??'')!=='reserved'
            || !is_array($market)||(!$singleCall&&!empty($market['billing_meter']))||!empty($market['requires_actual_duration'])
            || !in_array($market['usage_unit']??$unit,['per_call','per_image'],true)
            || !is_numeric($value)||!is_finite((float)$value)||$value<0
            || !is_numeric($snapshot['user_charge_points']??null) || (float)$snapshot['user_charge_points']!==(float)$value) {
            throw new InvalidArgumentException('无法确定该规格的费用上限。请改用按次计费的图片或视频规格。');
        }
        return (float)$value;
    }

    public static function remaining(array $run,array $prefs,?array $textLedger=null): float
    {
        $t=(int)$run['tenant_id'];$u=(int)$run['user_id'];$id=(int)$run['id'];
        $textLedger??=TaskCharges::read($t,$u,['aigc_llm_agent_run'=>[$id]]);
        $balance=TaskCharges::remaining($textLedger,(float)self::textLimit($prefs));
        if (!isset($prefs['_task_limit'])) return $balance;
        // Include even superseded attempts. Never release an in-flight quote
        // until a matching native settlement (including a refund) is visible.
        foreach (AgentStore::owner('step',$t,$u)->where('run_id',$id)->where('status','<>','proposed')
            ->field('id,task_id,tool_code,prepared,status')->select() as $step) {
            $prepared=AgentStore::json($step['prepared']);
            if (empty($prepared['_execution']['started_at']) && !(int)$step['task_id']) continue;
            $price=self::fixed($prepared);
            if ((int)$step['task_id']) {
                $ledger=TaskCharges::read($t,$u,[$step['tool_code'].'_task'=>[(int)$step['task_id']]]);
                if ($ledger['calls'] && !$ledger['pending']) $price=(float)$ledger['points'];
            }
            $balance=round($balance-$price,6);
        }
        if ($balance<=0) throw new InvalidArgumentException('本轮算力已用完，未继续提交。');
        return $balance;
    }

    /**
     * Shared by the approval card and the transactional submission check.
     * Read only our own ledger and the captured quote. Never reprice, reserve
     * or change the plan while rendering a conversation.
     */
    public static function review(array $run,array $steps): array
    {
        $prefs=AgentStore::json($run['preferences']);
        if (!isset($prefs['_task_limit'])) return [];
        try {
            $remaining=self::remaining($run,$prefs);
        } catch (InvalidArgumentException) {
            return ['task_limit_issue'=>'unavailable'];
        }
        $view=['task_limit_remaining'=>$remaining];
        $required=0;
        foreach ($steps as $step) {
            $prepared=AgentStore::json($step['prepared']);
            if (!empty($prepared['_removed'])||!empty($prepared['_superseded_by'])) continue;
            try {
                $required+=self::fixed($prepared);
            } catch (InvalidArgumentException) {
                return $view+['task_limit_issue'=>'unbounded'];
            }
        }
        if (round($required,6)>$remaining) $view['task_limit_issue']='insufficient';
        return $view;
    }

    public static function checkMedia(array $run,array $proposed): void
    {
        $issue=self::review($run,$proposed)['task_limit_issue']??null;
        if ($issue!==null) throw new InvalidArgumentException(match ($issue) {
            'unbounded'=>'无法确定该规格的费用上限。请改用按次计费的图片或视频规格。',
            'insufficient'=>'当前方案超过本轮剩余算力，未提交。请调整规格或减少数量。',
            default=>'费用待核对或已达到任务上限，请检查账单',
        });
    }
}
