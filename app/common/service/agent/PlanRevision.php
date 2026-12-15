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

    public static function apply(array $state,string $content,array $choice,array $allowed): array
    {
        $changes=self::changes($state,$content);
        $quote=trim((string)($choice['replace']??''));
        if ($changes===''||$quote===''||!str_contains($changes,$quote)) {
            throw new InvalidArgumentException('无法确认这次调整的依据，已保留之前的作品。');
        }
        if ($choice['action']==='reply'&&!isset($choice['then'])) {
            $state['active']=null;
            $state['pending']=[];
            $state['state']='stopped';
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
