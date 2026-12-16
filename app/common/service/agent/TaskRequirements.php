<?php
declare(strict_types=1);

namespace app\common\service\agent;

/** The user's outputs live in the run, not in the model's proposed stages.
 * Local IDs survive reordering and are never file or billing identifiers. */
final class TaskRequirements
{
    public static function identify(array &$prefs): void
    {
        $prefs['_requirements_version']=1;
        $revision=(int)($prefs['_guide_version']??0);
        foreach ($prefs['_deliverables'] as $i=>&$item) {
            $item['target_id']??='r'.$revision.'-'.($i+1);
        }
        unset($item);
    }

    /** Compare a proposed plan with user-owned goals, without granting
     * tool access. Future nodes have no order quantity yet. A matching node
     * covers one output group, never two independent deliverables. */
    public static function gaps(array $prefs,string $first,array $later=[],array $writing=[],int $units=1): array
    {
        if (!AgentPilot::orchestrated($prefs) || empty($prefs['_requires_receipt'])) return [];
        $state=$prefs['_sequence']??[];
        if (!empty($state['active']) && $first!=='presentation') return [];
        $slots=[];
        if (!empty($state['active'])) {
            foreach ([$state['first'],...array_column($state['completed'],'tool_code')] as $tool) $slots[$tool][]=null;
        }
        $slots[$first][]=max(1,$units);
        foreach (($later?:($state['pending']??[])) as $item) {
            if (!empty($item['tool_code'])) $slots[$item['tool_code']][]=null;
        }
        $copies=array_count_values(array_column($prefs['_delivered_writing']??$writing,'kind'));
        $missing=[];
        foreach ($prefs['_deliverables']??[] as $item) {
            $tool=$item['tool'];
            $left=(int)$item['count'];
            if ($tool==='text') {
                $name=$item['kind'];
                $n=min($left,$copies[$name]??0);
                $copies[$name]=($copies[$name]??0)-$n;
                $left-=$n;
            } else {
                while ($left>0 && !empty($slots[$tool])) {
                    $left-=array_shift($slots[$tool])??$left;
                }
            }
            if ($left>0) $missing[]=array_replace($item,['count'=>$left]);
        }
        return $missing;
    }

    public static function notice(array $gaps): string
    {
        $labels=array_map(static fn($item)=>$item['label'].($item['count']>1?' × '.$item['count']:''),$gaps);
        return '当前方案还缺'.implode('、',$labels).'。';
    }

    /** Only a freestanding removal of a named output can shrink the list.
     * A slogan, a question, a conditional or a double negative must not. */
    public static function removal(string $edit): ?string
    {
        $text=trim($edit);
        if (preg_match('/[?？]|如果|除非|假如|只要|要是|是否|能否|能不能|考虑|假设|例如|比如|或者|还是|\b(?:if|unless|maybe|whether)\b/iu',$text)) return null;
        $kind=null;
        foreach (CreativeAccess::clauses($text) as $part) {
            $part=trim(preg_replace('/^(?:请帮我|请|帮我|麻烦)?(?:把|将)?\h*/u','',$part));
            if (preg_match('/^(?:保留|继续做|其他|其它|其余|后面|后续|剩下|keep\b)/iu',$part)
                && !preg_match('/取消|不做|不要|删|去掉|放弃|改为|改成/u',$part)) continue;
            if (preg_match('/^(?:取消|不再做|不要|不做|去掉|删掉|不用做|跳过|取消制作|不要再做|cancel\h+|skip\h+)(?:制作|生成)?\h*(.+)$/iuD',$part,$m)
                || preg_match('/^(.+?)\h*(?:不做了|取消|不要了|不用做了|先不做)$/uD',$part,$m)) {
                $name=preg_replace('/^(?:这张|这条|这个|这份|后续的|最后的|the\h+)?(?:宣传(?=视频)|招商(?= *ppt))?/iu','',$m[1]);
                $found=CreativeOrder::namedOutput($name);
                if (!$found || $kind!==null) return null;
                $kind=$found;
                continue;
            }
            return null;
        }
        return $kind;
    }

    /** Bind a unique open output to a unique remaining stage before editing
     * either. Unknown matches keep both intact. Never remove a receipt. */
    public static function remove(array &$prefs,string $kind): bool
    {
        $matches=array_keys(array_column($prefs['_deliverables'],'kind'),$kind,true);
        if (count($matches)!==1) return false;
        $index=$matches[0];
        $item=$prefs['_deliverables'][$index];
        $state=$prefs['_sequence']??[];
        if ($state && $item['tool']!=='text') {
            if (empty($state['extended']) || ($state['state']??'')!=='continuing' || !TaskPlanner::started($state)) return false;
            $tools=array_column([$state['active'],...$state['pending']],'tool_code');
            $indices=array_keys($tools,$item['tool'],true);
            if (count($indices)!==1 || in_array($item['tool'],[$state['first'],...array_column($state['completed'],'tool_code')],true)
                || count(array_keys(array_column($prefs['_deliverables'],'tool'),$item['tool'],true))!==1) return false;
            $prefs['_sequence']=TaskPlanner::without($state,$indices[0]);
        }
        array_splice($prefs['_deliverables'],$index,1);
        return true;
    }
}
