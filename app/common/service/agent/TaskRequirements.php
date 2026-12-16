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
        $used=array_fill_keys(array_column($prefs['_deliverables'],'target_id'),true);
        foreach ($prefs['_deliverables'] as $i=>&$item) {
            if (isset($item['target_id'])) continue;
            $slot=$i+1;
            while (isset($used['r'.$revision.'-'.$slot])) ++$slot;
            $item['target_id']='r'.$revision.'-'.$slot;
            $used[$item['target_id']]=true;
        }
        unset($item);
    }

    /** Public, compact snapshots ride the existing admission and revision
     * events. Link to the accepted guide event instead of repeating raw
     * instructions, file references, billing details or provider data. */
    public static function journal(array $prefs): array
    {
        if (!isset($prefs['_requirements_version'])) return [];
        $items=[];
        foreach ($prefs['_deliverables']??[] as $item) {
            $items[]=array_intersect_key($item,array_flip(['target_id','kind','tool','count']));
        }
        return ['requirements'=>['revision'=>(int)($prefs['_guide_version']??0),
            'requires_receipt'=>!empty($prefs['_requires_receipt']),'items'=>$items]];
    }

    /** Only immutable inputs and saved requirements belong in this digest.
     * In particular, signed preview URLs, stream position, worker state and
     * manual review progress must not invalidate a valid checkpoint. */
    public static function fingerprint(array $prefs): string
    {
        $scope=[];
        foreach (['_requirements_version','_decision_version','_decision_channel','_task_mode','_workspace','_turn',
            'mode','models','generation','_guide_version','_plan_revision','_prior_plan','_requires_receipt',
            '_deliverables','_delivered_writing','_pilot_limit','_task_limit','_creative_project','_project_inputs',
            '_image_input','_ppt_options','_creative_skill','_skill_menu','_writing_skill'] as $key) {
            $scope[$key]=$prefs[$key]??null;
        }
        return hash('sha256',json_encode(self::stable($scope),JSON_THROW_ON_ERROR));
    }

    private static function stable(array $values): array
    {
        unset($values['url'],$values['preview_url'],$values['thumbnail_url'],$values['expires_at']);
        if (!array_is_list($values)) ksort($values);
        foreach ($values as $key=>$value) if (is_array($value)) $values[$key]=self::stable($value);
        return $values;
    }

    private static function approvalScope(array $prefs): string
    {
        $stages=array_intersect_key($prefs['_sequence']??[],array_flip(['first','original','active','pending','completed','receipts','input_ids']));
        return hash('sha256',self::fingerprint($prefs).json_encode(self::stable($stages),JSON_THROW_ON_ERROR));
    }

    /** A requote starts a fresh confirmation. Legacy proposals and tasks
     * accepted before versioning retain their stored approval format. */
    public static function seal(array &$prefs,string $priceHash): string
    {
        if (!isset($prefs['_requirements_version'])) return $priceHash;
        $prefs['_approval_scope']=self::approvalScope($prefs);
        return hash('sha256',$priceHash.':'.$prefs['_approval_scope']);
    }

    public static function assertApproved(array $prefs): void
    {
        if (isset($prefs['_approval_scope']) && !hash_equals($prefs['_approval_scope'],self::approvalScope($prefs))) {
            throw new \InvalidArgumentException('创作要求或原件已变化，请重新确认方案。');
        }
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
        $preserve=[];
        foreach (CreativeAccess::clauses($text) as $part) {
            $part=trim(preg_replace('/^(?:请帮我|请|帮我|麻烦)?(?:把|将)?\h*/u','',$part));
            if (preg_match('/^(?:保留|继续做|其他|其它|其余|后面|后续|剩下|keep\b)/iu',$part)
                && !preg_match('/取消|不做|不要|删|去掉|放弃|改为|改成/u',$part)) {
                $preserve[]=$part;
                continue;
            }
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
        if ($kind!==null) {
            foreach ($preserve as $part) if (CreativeOrder::mentions($part,$kind)) return null;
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
