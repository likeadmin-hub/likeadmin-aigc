<?php
declare(strict_types=1);
namespace app\common\service\agent;

use InvalidArgumentException;

/**
 * A revision is scoped to the uncommitted tail of ONE run. Only user text
 * accepted after the preceding receipt may justify replacing or dropping work.
 * No prices, permissions, file IDs or executable inputs come from the model.
 */
final class PlanRevision
{
    public static function changes(array $state,string $content): string
    {
        $start=$state['revision_from']??null;
        if (!is_int($start)||$start<=0||$start>=strlen($content)||empty($state['active'])
            ||!TaskPlanner::started($state)||($state['state']??'')!=='continuing') return '';
        return trim(substr($content,$start));
    }

    /** Dropping the whole tail requires an unequivocal instruction. A
     * reference to a single step, a negation or a quote is not sufficient. */
    public static function stopsAll(string $text): bool
    {
        $text=preg_replace('/[。.!！\s]+$/u','',trim($text));
        $tail='(?:后面|后续|剩下|剩余|其余|接下来)(?:的)?(?:所有|全部)?(?:未完成的?)?(?:步骤|安排|工作|计划|任务|流程|部分)?';
        $tail='(?:'.$tail.'|(?:所有|全部)(?:未完成的?|剩余的?|后续的?)?(?:步骤|安排|工作|计划|任务|流程))';
        return (bool)preg_match('/^(?:请|麻烦|帮我|请帮我)?(?:把|将)?(?:(?:停止|取消|终止|不做|不要做)'.$tail.'|'.$tail.'(?:全部|都)?(?:停止|取消|终止|不做了|不用做了)|(?:stop|cancel) (?:all )?(?:remaining|subsequent) (?:steps|tasks|work))$/iuD',$text);
    }

    public static function stop(array $state,string $edit): array
    {
        if (!self::stopsAll($edit) || ($state['state']??'')!=='continuing' || !TaskPlanner::started($state)) {
            throw new InvalidArgumentException('原计划已保留，请确认需要取消的范围。');
        }
        $state['active']=null;
        $state['pending']=[];
        $state['state']='stopped';
        unset($state['revision_from'],$state['scope']);
        return $state;
    }

    /** An edit of the active step cannot delete, reorder or rewire other
     * stages. Targeted removals are applied by the host at handoff. */
    private static function checkReplacement(array $state,string $quote,array $stage,array $next): void
    {
        if (empty($state['extended'])) return;
        $old=$state['pending'];
        $changed=$stage['tool_code']!==$state['active']['tool_code'];
        if ($next!==$old || ($stage['tool_code']==='presentation' && $next)) {
            throw new InvalidArgumentException('这次修改涉及其他步骤，已保留原安排。请逐项说明需要调整的成品。');
        }
        if (!$changed) return;
        if ((self::replacement($quote)['tool']??'')!==$stage['tool_code']) {
            throw new InvalidArgumentException('未找到更换当前成品的明确要求，已保留原安排。');
        }
    }

    public static function replacement(string $quote): ?array
    {
        $parts=CreativeAccess::clauses(CreativeAccess::unquoted($quote));
        if (count($parts)!==1 || preg_match('/[?？]|如果|考虑|不要|不想|能否|别改|取消/u',$quote)) return null;
        if (!preg_match('/^(?:请|帮我)?(?:把.{1,16}|第.{1,3}步)?(?:换成|改成|改为|改做|改写)(.+)$/uD',$parts[0],$m)) return null;
        return CreativeOrder::order('制作'.$m[1]);
    }

    private static function citedChange(array $messages,string $quote): bool
    {
        // A second edit can refine the colour or date without repeating
        // the requested tool. A later conflicting direction supersedes it.
        foreach (array_reverse($messages) as $message) {
            if (TurnInput::containsClause($message,$quote) && !preg_match('/[?？]|如果|假设|例如/u',$message)) return true;
            if (preg_match('/取消|换成|改为|改成|改做|不要|算了|撤回|照旧做|恢复/u',CreativeAccess::unquoted($message))) break;
        }
        return false;
    }

    public static function apply(array $state,string $content,array $choice,array $allowed,?TurnInput $input=null): array
    {
        $changes=self::changes($state,$content);
        $quote=trim((string)($choice['replace']??''));
        if ($changes===''||$quote===''||!str_contains($changes,$quote)) {
            throw new InvalidArgumentException('无法确认这次调整的依据，已保留之前的作品。');
        }
        if ($choice['action']==='reply'&&!isset($choice['then'])) {
            $current=$input?->current()??$changes;
            if (!self::stopsAll($current) || !($input??TurnInput::fromEvents($current,null,''))->coversCurrent($quote)) {
                throw new InvalidArgumentException('没有明确要求停止全部后续步骤，已保留原安排。');
            }
            return self::stop($state,$current);
        } elseif (in_array($choice['action'],['draft','document'],true)) {
            $stage=TaskPlanner::continuations([[
                'tool_code'=>$choice['action']==='document'?'document':$choice['tool'],'title'=>$choice['title'],'instruction'=>$quote
            ]],$allowed)[0];
            // Unmentioned future work stays in place, even when its tool
            // isn't in this stage's menu. Only new instructions need admission.
            if (isset($state['active']['requires'])) $stage['requires']=$state['active']['requires'];
            $next=$state['pending'];
            if (isset($choice['then'])) {
                // Keep absolute stage numbers, never substitute the latest file for a missing source.
                $number=count($state['completed'])+2;
                $next=$choice['then']===[]?[]:TaskPlanner::continuations($choice['then'],$allowed,isset($state['receipts']),$number,!empty($state['extended']));
                foreach ($next as $item) {
                    foreach ($item['requires']??[] as $source) {
                        if ($source<$number && empty($state['receipts'][$source])) {
                            throw new InvalidArgumentException('找不到指定步骤的作品，已保留原计划。');
                        }
                    }
                }
            }
            if (count($state['completed'])+2+count($next)>(empty($state['extended'])?4:TaskPlanner::MAX_STAGES)) {
                throw new InvalidArgumentException('后续安排超出本次任务的步骤上限，已保留之前的作品。');
            }
            if (!empty($state['extended']) && $stage['tool_code']!==$state['active']['tool_code']
                && !self::citedChange($input?->changes(count($state['completed'])+2)??[$changes],$quote)) {
                throw new InvalidArgumentException('需要完整引用本轮的调整要求，已保留原安排。');
            }
            self::checkReplacement($state,$quote,$stage,$next);
            $state['active']=$stage;
            $state['pending']=$next;
        } else {
            throw new InvalidArgumentException('变更计划时只能准备待确认方案、保存文档或停止后续工作。');
        }
        if ($state['state']==='continuing') $state['spec_from']=$state['revision_from'];
        unset($state['revision_from'],$state['scope']);
        return $state;
    }
}
