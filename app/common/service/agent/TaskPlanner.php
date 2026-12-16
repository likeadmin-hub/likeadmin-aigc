<?php
declare(strict_types=1);
namespace app\common\service\agent;

/** Pick a ready task from trusted nodes. Provider hints never introduce work or bypass dependencies. */
final class TaskPlanner
{
    // A single approval already supports at most eight production jobs.
    public const MAX_STAGES=8;

    /** A continuation is an intention only. Never carry executable parameters,
     * identifiers, quotes or permissions from one stage to another. */
    public static function continuations(array $items,array $allowed,bool $dependencies=false,int $preceding=1,bool $extended=false): array
    {
        $limit=$extended?self::MAX_STAGES:4;
        if (!array_is_list($items)||!$items||$preceding<1||$preceding+count($items)>$limit) {
            if ($extended) throw new \InvalidArgumentException('单次任务最多安排八步，请在本次作品完成后继续。');
            throw new \InvalidArgumentException('请安排一至三个依赖上一步作品的后续步骤。');
        }
        $stages=[];
        foreach ($items as $item) {
            $item=(array)$item;
            $requires=null;
            if ($dependencies && array_key_exists('requires',$item)) {
                $requires=$item['requires'];
                unset($item['requires']);
                // Only earlier stages (numbered from 1) can be dependencies.
                if (!is_array($requires)||!array_is_list($requires)||(!$extended&&!$requires)||count($requires)>=$limit
                    ||array_filter($requires,static fn($n)=>!is_int($n)||$n<1||$n>count($stages)+$preceding)
                    ||count(array_unique($requires))!==count($requires)) {
                    throw new \InvalidArgumentException('后续步骤只能引用已排在前面的作品。');
                }
            }
            if (count($item)!==3||!in_array($item['tool_code']??null,$allowed,true)) {
                throw new \InvalidArgumentException('此工具不在后续步骤的可用范围内。');
            }
            $stage=['tool_code'=>$item['tool_code']];
            foreach (['title'=>120,'instruction'=>2000] as $key=>$max) {
                if (!is_string($item[$key]??null)||trim($item[$key])===''||mb_strlen($item[$key])>$max) {
                    throw new \InvalidArgumentException('请提供简洁且完整的后续步骤说明。');
                }
                $stage[$key]=trim($item[$key]);
            }
            if ($extended && $stage['tool_code']==='presentation' && count($stages)!==count($items)-1) {
                throw new \InvalidArgumentException('请把需要独立报价和审稿的演示文稿放在最后一步。');
            }
            if ($requires!==null) $stage['requires']=$requires;
            $stages[]=$stage;
        }
        return $stages;
    }

    /** An explicit independent node has no source files. Only a recorded
     * successful predecessor, not a blank model suggestion, can start it. */
    public static function started(array $state): bool
    {
        return !empty($state['input_ids']) || (!empty($state['extended']) && !empty($state['receipts'][1])
            && (($state['active']['requires']??null)===[] || !empty($state['active']['missing_source']) || ($state['state']??'')==='stopped'));
    }

    /** The original brief can describe just one follow-up. Never project
     * its settings across a replacement or a plan with multiple outputs. */
    public static function soleContinuation(array $state,string $after): bool
    {
        return ($state['state']??'')==='continuing' && ($state['first']??'')===$after
            && !empty($state['active']) && ($state['original']??[])===[$state['active']]
            && empty($state['completed']) && empty($state['pending'])
            && !isset($state['revision_from']) && !isset($state['spec_from'])
            && count($state['input_ids']??[])===1;
    }

    /** Remove a known, unstarted node. Dependencies use absolute stage
     * numbers, so the new occupant of a slot must never stand in for the
     * deleted output. The original proposal and prior receipts stay intact. */
    public static function without(array $state,int $offset): array
    {
        $open=[$state['active'],...$state['pending']];
        $first=count($state['completed'])+2;
        $removed=$first+$offset;
        if (!self::started($state) || $state['state']!=='continuing' || empty($open[$offset]) || isset($state['receipts'][$removed])) {
            throw new \InvalidArgumentException('无法确认取消的步骤，已保留原计划。');
        }
        unset($open[$offset],$state['scope'],$state['revision_from'],$state['spec_from']);
        foreach ($open as $i=>&$item) {
            if ($i<=$offset) continue;
            $sources=$item['requires']??[$first+$i-1];
            if (in_array($removed,$sources,true)) $item['missing_source']=true;
            $item['requires']=array_values(array_map(static fn($n)=>$n>$removed?$n-1:$n,
                array_filter($sources,static fn($n)=>$n!==$removed)));
        }
        unset($item);
        $state['active']=array_shift($open);
        $state['pending']=array_values($open);
        if (!$state['active']) {
            $state['state']='stopped';
            $state['input_ids']=[];
        } elseif ($offset===0) {
            $ids=[];
            foreach ($state['active']['requires'] as $n) {
                if (empty($state['receipts'][$n])) $state['active']['missing_source']=true;
                array_push($ids,...($state['receipts'][$n]??[]));
            }
            if (count(array_unique($ids))>16) $state['active']['missing_source']=true;
            if (!empty($state['active']['missing_source'])) $state['state']='needs_input';
            $state['input_ids']=$state['state']==='needs_input'?[]:array_values(array_unique($ids));
        }
        return $state;
    }

    /** Record only actual receipts. A stage number is never an asset ID. */
    public static function advance(array $state,array $artifactIds): array
    {
        if (($state['state']??'')==='stopped' || !empty($state['active']['missing_source'])) return $state;
        unset($state['revision_from'],$state['spec_from']);
        $receipts=array_values(array_unique(array_filter(array_map('intval',$artifactIds),static fn($id)=>$id>0)));
        if (!$receipts) {
            $state['state']='needs_input';
            return $state;
        }
        $number=$state['active']?count($state['completed'])+2:1;
        $next=$state['pending'][0]??null;
        if (isset($state['receipts']) || array_column($state['pending'],'requires')) {
            $state['receipts'][$number]=$receipts;
        }
        if (isset($next['requires'])) {
            $receipts=[];
            foreach ($next['requires'] as $source) {
                $ids=$state['receipts'][$source]??[];
                if (!$ids) throw new \InvalidArgumentException('缺少前序作品，已停止后续执行。');
                array_push($receipts,...$ids);
            }
            $receipts=array_values(array_unique($receipts));
            if (count($receipts)>16) throw new \InvalidArgumentException('引用作品过多，请缩小范围。');
        }
        $state['input_ids']=$receipts;
        if ($state['active']) $state['completed'][]=$state['active'];
        $state['active']=array_shift($state['pending']);
        $state['state']=$state['active']?'continuing':'completed';
        if (!empty($state['active']['missing_source'])) {
            $state['input_ids']=[];
            $state['state']='needs_input';
        }
        return $state;
    }

    /** The first deliverable is not part of the follow-up list. Count
     * completed stages only when the executor has recorded an actual output. */
    public static function progress(array $state): array
    {
        $done = !self::started($state) ? 0 : count($state['completed']) + 1;
        $ended = in_array($state['state'], ['completed','stopped'], true);
        $current = $ended ? null : $done + 1;
        return ['completed'=>$done, 'current'=>$current,
            'total'=>$ended ? $done : $current + count($state['pending'])];
    }

    /** A later turn can use this as context after a question. Deliberately
     * exclude executable fields, model settings, quote IDs and old permissions. */
    public static function openWork(array $state, string $status): array
    {
        $stage = $state['state']??'';
        if ($status==='success' && $stage==='needs_input') {
            $pending = 'needs_input';
        } elseif ($status==='awaiting_confirmation' && in_array($stage,['planned','continuing'],true)) {
            $pending = 'awaiting_confirmation';
        } else {
            return [];
        }
        if (!empty($state['active']) && (!self::started($state)||!empty($state['active']['missing_source']))) return [];
        $hint = static fn(array $item)=>array_intersect_key($item,array_flip(['tool_code','title','instruction']));
        return [
            'state'=>$pending,
            'finished'=>self::progress($state)['completed'],
            'next'=>!empty($state['active'])?$hint($state['active']):['tool_code'=>$state['first']??''],
            'later'=>array_map($hint,$state['pending']),
        ];
    }

    public static function ready(array $nodes,array $finished): array
    {
        $done=array_fill_keys($finished,true);
        $ready=[];
        foreach ($nodes as $id=>$node) {
            if (isset($done[$id])||array_diff_key(array_fill_keys($node['requires']??[],true),$done)) continue;
            $ready[$id]=(int)($node['priority']??0);
        }
        arsort($ready,SORT_NUMERIC);
        return array_keys($ready);
    }

    /**
     * Plan the next operation against a bounded window. A second attempt must
     * leave room for all the remaining first attempts. Estimates never
     * authorize an extra call, extend a deadline or replace the billing gate.
     *
     * @return array{capacity:int,remaining:int,spare:bool}
     */
    public static function window(int $seconds,int $stepSeconds,int $pending): array
    {
        if ($stepSeconds<1||$pending<0) throw new \InvalidArgumentException('Invalid work estimate');
        $slots=intdiv(max(0,$seconds),$stepSeconds);
        return ['capacity'=>min($slots,$pending),'remaining'=>max(0,$pending-$slots),'spare'=>$slots>$pending];
    }

    /** Validate a complete dependency proposal first. A cyclic plan must not partially execute. */
    public static function valid(array $nodes): bool
    {
        $done=[];
        while (count($done)<count($nodes)) {
            $ready=self::ready($nodes,$done);
            if (!$ready) return false;
            array_push($done,...$ready);
        }
        return true;
    }
}
