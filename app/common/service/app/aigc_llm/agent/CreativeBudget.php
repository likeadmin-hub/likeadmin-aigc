<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\{AgentPilot,CreativeAccess,TaskCharges};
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
        $text=strtr(CreativeAccess::unquoted($content),[
            '預算'=>'预算','總'=>'总','本輪'=>'本轮','點'=>'点','個'=>'个','費'=>'费','僅'=>'仅','過'=>'过','額'=>'额','對話'=>'对话',
        ]);
        if (preg_match('/(?:不花|不扣|不用|不能花|不要花)(?:一[点分]|任何|我的)?(?:算力)|(?:任何|一点|一分)算力(?:也|都)?(?:不|别)|\b(?:no credits|do not (?:spend|use) any credits|zero credits)\b/iu',$text)
            || preg_match('/(?:连|包括|包含)?(?:本次|本轮|这次|本条|任何|文字|文本|思考|推理|对话|回复|回答)(?:也|都)?(?:不要|不得|不能|禁止|不许|别|不准|不)(?:有任何|再|产生|进行)?(?:收费|扣费|付费|花费|扣除|消耗)(?!生成|制作|出图|媒体)|(?:不要|不许|禁止|不得|不能|不准|别|不)(?:再|额外)?(?:消耗|使用|扣除|扣|花费|花)(?:任何|一点|我的|一分)?算力|(?:^|[，,。；;\n])\s*(?:请)?(?:不要扣费|不要收费|不要花钱|不扣费|零费用|零算力|免费回答|no charge|do not spend any credits)\s*(?=$|[，,。！；;\n])/iu',$text)) {
            throw new InvalidArgumentException('文字推理也会消耗算力。本次未调用模型，也未提交制作。');
        }
        // A clearly stated cap must not disappear because of a unit word
        // ("点算力"), Chinese digits or an unsupported numeric format.
        $pattern='/(?:
            (?:总预算|本轮预算|本次预算|预算|最多(?:使用|花费|花|消耗|扣除|扣|用)?|上限|不超过|限额|封顶|控制在)
            \h*(?:为|是|不超过|最多|[：:=])?\h*
            ([+\-\d.,，零一二两三四五六七八九十百千万亿〇]+)\h*(?:点|个)?算力
            |\b(?:budget(?:\h+of)?|limit(?:ed)?\h+to|limit|at\h+most|no\h+more\h+than|up\h+to|max(?:imum)?)\h*[:=]?\h*
            ([+\-\d.,]+)\h*credits?\b
        )/iux';
        if (!preg_match_all($pattern,$text,$matches,PREG_SET_ORDER)) return null;
        $limit=10000.0;
        foreach ($matches as $m) {
            $raw=$m[1]!==''?$m[1]:$m[2];
            $amount=preg_match('/^\d+(?:\.\d+)?$/D',$raw)?(float)$raw
                :(float)\app\common\service\agent\CreativeOrder::number($raw);
            if (!AgentPilot::validLimit($amount)) throw new InvalidArgumentException('本轮算力上限需在 1 到 10000 之间，最多两位小数。未提交任务。');
            $limit=min($limit,$amount);
        }
        return $limit;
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
        if (!in_array($prepared['capability']['code']??'',['aigc_image','aigc_video'],true)
            || !in_array($unit,['per_call','per_image'],true)
            || ($snapshot['settlement_mode']??'')!=='reserved'
            || !is_array($market)||!empty($market['billing_meter'])||!empty($market['requires_actual_duration'])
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
