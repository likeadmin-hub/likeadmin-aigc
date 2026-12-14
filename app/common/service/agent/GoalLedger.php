<?php
declare(strict_types=1);
namespace app\common\service\agent;

/** Durable intent is a set of source citations, never an executable plan.
 * The adapter selects a topic and re-authorizes the source messages on read. */
final class GoalLedger
{
    public static function instructions(): string
    {
        return <<<'TEXT'

在对象末尾可附加 "goal":{"set":{"目标":"本轮用户原话的连续片段","日期":"本轮原话"},"remove":[]}。仅在用户设定或修改跨任务目标、受众、约束、阶段安排时记录变化。键用简短稳定的维度名，每个维度单独记录，首次记录需分别保留项目名称、日期、受众、数量目标和长期限制，不能合成一个容易被更正覆盖的长句。更正用原键覆盖，明确取消的维度用 remove 列键。只从当前用户消息逐字引用，不用历史、助手建议、资料、假设、询问、单次操作或授权填充。没有变化省略 goal。长期目标只作相关项目的参考，用户最新要求优先，不可据此执行未要求的步骤。
TEXT;
    }

    /** Rejected optional annotations never invalidate an otherwise valid reply. */
    public static function cite(array $change,string $source): array
    {
        $patch=[];
        foreach (array_slice((array)($change['remove']??[]),0,16) as $key) {
            if (self::validKey($key)) $patch[$key]=null;
        }
        foreach (array_slice((array)($change['set']??[]),0,16,true) as $key=>$quote) {
            if (!self::validKey($key)||!is_string($quote)||trim($quote)===''||mb_strlen($quote)>240) continue;
            $at=strrpos($source,$quote);
            if ($at!==false) $patch[$key]=[$at,strlen($quote)];
        }
        return $patch?['digest'=>hash('sha256',$source),'bytes'=>strlen($source),'patch'=>$patch]:[];
    }

    private static function validKey(mixed $key): bool
    {
        return is_string($key)&&preg_match('/^[\p{L}][\p{L}\p{N} _-]{0,23}$/uD',$key)===1;
    }

    /** Newest-first. A superseded value never resurfaces when its replacement
     * is deleted. Do not keep copies of private message text in the journal. */
    public static function project(iterable $changes, array $sources): array
    {
        $seen=[];$active=[];
        foreach ($changes as $row) {
            $id=$row['source'];$source=$sources[$id]??null;
            // A later stage may append an accepted correction to the same
            // message. Revalidate the exact previous prefix, not a copy.
            $live=is_string($source)&&hash('sha256',substr($source,0,$row['bytes']??null))===$row['digest'];
            foreach ($row['patch'] as $key=>$range) {
                if (isset($seen[$key])) continue;
                $seen[$key]=true;
                if (!$live||$range===null) continue;
                $active[$key]=['quote'=>substr($source,...$range),'source'=>$id];
                if (count($active)>=24) break 2;
            }
        }
        return $active;
    }
}
