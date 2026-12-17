<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use app\common\service\agent\TaskPlanner;

/** Layout order and document order are different. At most two completed drafts may wait for an earlier page. */
final class PptPlanner
{
    public const BRIEF= '在 JSON 增加 layout_order（要先排的关键页码数组）和 depends（例如 [{"page":4,"after":3}]）。先确定开场，再优先解决数据、对照和密集内容。需要沿用前页结构的页可依赖前页。执行顺序可以不同于演示顺序。不要虚构任务、素材或页码。';

    public static function init(array &$c,array $out): void
    {
        $nodes=[];
        foreach ($c['plan'] as $i=>$p) {
            $n=$i+1;
            $nodes[$n]=['requires'=>$n===1?[]:[1],'priority'=>0];
        }
        $order=is_array($out['layout_order']??null)?array_values($out['layout_order']):[];
        foreach (array_slice($order,0,count($nodes)) as $rank=>$n) {
            if (is_int($n)&&isset($nodes[$n])) $nodes[$n]['priority']=count($nodes)-$rank;
        }
        $trial=$nodes;
        foreach (array_slice((array)($out['depends']??[]),0,count($nodes)*2) as $edge) {
            $n=$edge['page']??null;$prev=$edge['after']??null;
            if (is_int($n)&&is_int($prev)&&isset($nodes[$n],$nodes[$prev])&&$prev<$n&&$prev!==1) {
                $trial[$n]['requires'][]=$prev;
            }
        }
        $c['agenda']=['nodes'=>TaskPlanner::valid($trial)?$trial:$nodes,'held'=>[],'trail'=>[],'version'=>1];
    }

    public static function page(array $c): int
    {
        return $c['agenda']['target']??(($c['cursor']??0)+1);
    }

    public static function schedule(array &$c): void
    {
        if (empty($c['agenda'])||isset($c['correction'],$c['agenda']['target'])) return;
        $a=&$c['agenda'];
        $first=$c['cursor']+1;
        $done=$first>1?range(1,$first-1):[];
        $nodes=$a['nodes'];
        // A request may refer to the end of a long deck. First satisfy its real prerequisites.
        // Image slots are created only in publication order so a pause never strands a paid slot.
        $explicit=[];
        foreach ($nodes as $n=>$node) {
            if ($n<$first||isset($a['held'][$n])) continue;
            foreach (WorkPlan::task($c,$n)['layout_updates']??[] as $note) {
                if (self::prioritized($note)) $explicit[$n]=true;
            }
        }
        $needed=$explicit;
        foreach (array_reverse($nodes,true) as $n=>$node) {
            if (!isset($needed[$n])) continue;
            foreach ($node['requires'] as $prev) if ($prev>=$first&&!isset($a['held'][$prev])) $needed[$prev]=true;
        }
        $reasons=[];
        foreach ($nodes as $n=>&$node) {
            if ($n<$first||($n>$first+2&&!isset($needed[$n]))||($n!==$first&&count($a['held'])>=2)||isset($a['held'][$n])) {unset($nodes[$n]);continue;}
            $p=$c['plan'][$n-1];
            $reason='sequence';
            // Use the present slide as the visual reference for related pages.
            if (!empty($node['priority'])) $reason='direction';
            if (!empty($p['rows'])) { $node['priority']+=80;$reason='evidence'; }
            elseif (count($p['blocks']??[])>=4) { $node['priority']+=55;$reason='density'; }
            if (isset($explicit[$n])) { $node['priority']+=400;$reason='requested'; }
            elseif (isset($needed[$n])) { $node['priority']+=250;$reason='prerequisite'; }
            if ($n!==$first&&(!empty($c['design']['scenes'][$n])||!empty($c['design']['scenes'][$first]))) {
                unset($nodes[$n]);continue;
            }
            $reasons[$n]=$reason;
        }
        unset($node);
        $ready=TaskPlanner::ready($nodes,array_merge($done,array_keys($a['held'])));
        $target=$ready[0]??$first;
        $why=$target!==$first?($reasons[$target]??'direction'):($a['held']?'join':'sequence');
        if (($a['target']??0)!==$target||($a['reason']??'')!==$why) ++$a['version'];
        $a['target']=$target;
        $a['reason']=$why;
    }

    private static function prioritized(string $note): bool
    {
        return preg_match('/优先|先做|先排|先处理|先處理|優先|\bfirst\b|prioriti[sz]e/iu',$note)&&
            !preg_match('/(?:不(?:用|要|必|需)?|无须|無須|[别別]|不要再|不再|不用再|don.t|do not)\s*(?:优先|優先|先做|先排|先处理|先處理|prioriti[sz]e)/iu',$note);
    }

    /** Use failed layouts as a signal for subsequent pages of the same family. */
    public static function observe(array &$c,int $page,bool $retried): void
    {
        if (!isset($c['agenda'])) return;
        $family=$c['director'][$page]??'';
        if (!$family) return;
        if (($c['agenda']['strategy']??'')==='simplify') $c['agenda']['adapted'][$page]=true;
        $recent=$c['agenda']['attempts'][$family]??[];
        $recent[]=$retried?1:0;
        $c['agenda']['attempts'][$family]=array_slice($recent,-3);
    }

    public static function strategy(array &$c,int $page): string
    {
        $family=$c['director'][$page]??'';
        $strategy=array_sum($c['agenda']['attempts'][$family]??[])>=2?'simplify':'';
        if (isset($c['agenda'])&&!isset($c['correction'])) {
            $c['agenda']['strategy']=$strategy;
        }
        return $strategy;
    }

    /** Buffer an ahead-of-order draft inside the run checkpoint. Drain a contiguous prefix atomically. */
    public static function complete(array &$c): void
    {
        $n=self::page($c);
        if (!isset($c['agenda'])) {
            $c['publish']=[$c['append']];
            unset($c['append']);++$c['cursor'];return;
        }
        $a=&$c['agenda'];
        $a['held'][$n]=$c['append'];unset($c['append']);
        $a['trail'][]=['page'=>$n,'reason'=>$a['reason']];
        $c['publish']=[];
        while (isset($a['held'][$c['cursor']+1])) {
            $c['publish'][]=$a['held'][++$c['cursor']];
            unset($a['held'][$c['cursor']]);
        }
        unset($a['target'],$a['strategy']);
        ++$a['version'];
    }

    /** Spend exactly the original number of review batches, with the riskiest pages first. */
    public static function review(array $book,array &$c): void
    {
        if (!isset($c['agenda'])) return;
        $slides=array_column($book['document']['slides'],null,'slide_id');
        $priority=[];
        foreach ($c['generated'] as $i=>$id) {
            if (!isset($slides[$id])) continue;
            $priority[$i+1]=DesignReview::priority($slides[$id],$c['page_constraints'][$id]??[])*100+
                min(30,(int)($c['local_repairs'][$id]??0))+(!empty($c['plan'][$i]['rows'])?8:0);
        }
        arsort($priority,SORT_NUMERIC);
        // Prioritize high-risk batches, but present each set to vision in reading order.
        $c['agenda']['checks']=[];
        $c['agenda']['review_queue']=[];
        foreach (array_chunk(array_keys($priority),VisualCheck::BATCH) as $batch) {
            sort($batch,SORT_NUMERIC);
            array_push($c['agenda']['checks'],...$batch);
        }
        ++$c['agenda']['version'];
    }

    /** Defer expensive redesign until every review batch has had a chance to see the deck. */
    public static function defer(array &$c,array $queue,string $note): void
    {
        foreach ($queue as $id=>$cost) {
            $page=array_search($id,$c['generated'],true);
            if ($page===false) continue;
            $c['agenda']['review_queue'][$id]=['page'=>$page+1,'cost'=>$cost,'note'=>$note];
        }
        ++$c['agenda']['version'];
    }

    // One design and the corresponding comparison share a planning slot.
    private const REVIEW_SLOT=24;

    public static function reviewWindow(int $seconds,int $pending): array
    {
        return TaskPlanner::window($seconds,self::REVIEW_SLOT,$pending);
    }

    public static function dispatch(array &$c,int $seconds,bool $adaptive=false): string
    {
        $pending=$c['agenda']['review_queue']??[];
        if (!$pending) return 'done';
        $c['agenda']['review_queue']=[];
        uasort($pending,static fn($a,$b)=>$b['cost']<=>$a['cost']?:$a['page']<=>$b['page']);
        // A redesign needs a new layout and a verdict. Keep time for both.
        $keep=self::reviewWindow($seconds,count($pending))['capacity'];
        // In the long-form pilot re-evaluate the actual time before each new page.
        // An early verdict may free time for another already-approved comparison.
        if ($adaptive&&$keep>0) $keep=count($pending);
        $c['reflow']=array_slice(array_keys($pending),0,$keep);
        $skipped=array_column(array_slice($pending,$keep),'page');
        if ($skipped) {
            $c['agenda']['deferred']=array_values(array_unique(array_merge($c['agenda']['deferred']??[],$skipped)));
            $c['warnings'][]='剩余审稿时间有限，第'.implode('、',$skipped).'页保留原稿，建议复看';
        }
        ++$c['agenda']['version'];
        if (!$c['reflow']) return 'done';
        $c['agenda']['review_notes']=array_map(static fn($row)=>$row['note'],$pending);
        $c['after_reflow']='done';
        return 'reflow';
    }

    public static function summary(array $c): ?array
    {
        if (empty($c['agenda'])) return null;
        $a=$c['agenda'];
        return ['version'=>$a['version'],'target'=>$a['target']??0,'reason'=>$a['reason']??'',
            'strategy'=>$a['strategy']??'','adapted'=>array_keys($a['adapted']??[]),
            'reviewed'=>array_values(array_unique(array_merge([], ...array_column(array_filter($c['audits']??[],static fn($audit)=>($audit['stage']??'')==='proof'),'pages')))),
            'pending_review'=>array_column($a['review_queue']??[],'page'),'deferred'=>$a['deferred']??[],
            'held'=>array_keys($a['held']),'trail'=>$a['trail'],'checks'=>$a['checks']??[]];
    }
}
