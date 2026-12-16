<?php
declare(strict_types=1);

use app\common\service\agent\TaskPlanner;

// Exhaust all ordered dependency graphs up to five stages. For longer
// plans include a fixed sample of explicit, implicit and independent edges.
// Stage titles and file IDs deliberately track the *original* numbering.
return static function (): void {
    $plans=$cases=$paused=$completed=$stopped=0;
    mt_srand(17015);
    for ($size=2;$size<=8;++$size) {
        $variants=$size<=5 ? 1<<intdiv($size*($size-1),2) : 160;
        for ($mask=0;$mask<$variants;++$mask) {
            ++$plans;
            $dependencies=$stages=[];
            $bit=0;
            for ($stage=2;$stage<=$size;++$stage) {
                $sources=[];
                for ($source=1;$source<$stage;++$source) {
                    $edge=$size<=5 ? $mask & (1<<$bit) : mt_rand(0,1);
                    if ($edge) $sources[]=$source;
                    ++$bit;
                }
                $node=['tool_code'=>'aigc_image','title'=>(string)$stage,'instruction'=>'测试原件顺序'];
                if ($size>5 && mt_rand(0,4)===0) $sources=[$stage-1];
                else $node['requires']=$sources;
                $dependencies[$stage]=$sources;
                $stages[]=$node;
            }

            $plan=['first'=>'document','state'=>'planned','active'=>null,'completed'=>[],
                'pending'=>$stages,'original'=>$stages,'receipts'=>[],'extended'=>true];
            for ($current=2;$current<=$size;++$current) {
                $plan=TaskPlanner::advance($plan,[100+$current-1]);
                for ($cancel=$current;$cancel<=$size;++$cancel) {
                    ++$cases;
                    $case="graph $size/$mask at $current removing $cancel";
                    $next=TaskPlanner::without($plan,$cancel-$current);
                    checkRevision($plan['receipts']===$next['receipts'] && $plan['completed']===$next['completed']
                        && $plan['original']===$next['original'],$case.' changed history');
                    if ($current===$size) {
                        checkRevision($next['state']==='stopped' && !$next['active'] && !$next['pending'],$case.' missing stop');
                        ++$stopped;
                        continue;
                    }
                    // The oracle uses only the original inputs, never a
                    // recalculated dependency from the edited graph.
                    for ($i=$current;$i<=$size;++$i) {
                        if ($i===$cancel) continue;
                        $progress=TaskPlanner::progress($next);
                        checkRevision((int)$next['active']['title']===$i && $progress['current']===$i-($i>$cancel?1:0)
                            && $progress['total']===$size-1,$case.' changed order');
                        if (in_array($cancel,$dependencies[$i],true)) {
                            checkRevision($next['state']==='needs_input' && $next['input_ids']===[]
                                && TaskPlanner::advance($next,[888])===$next,$case.' silently replaced a lost input');
                            ++$paused;
                            continue 2;
                        }
                        $expected=array_map(static fn($n)=>100+$n,$dependencies[$i]);
                        checkRevision($next['state']==='continuing' && $next['input_ids']===$expected,$case.' wrong inputs');
                        $next=TaskPlanner::advance($next,[100+$i]);
                    }
                    checkRevision($next['state']==='completed' && !$next['active'] && !$next['pending'],$case.' unfinished');
                    ++$completed;
                }
            }
        }
    }
    checkRevision($plans===1578 && $cases===20890 && $completed+$paused+$stopped===$cases,'graph coverage');
    echo "PASS $plans plans, $cases removals, $completed completed, $paused paused, $stopped stopped\n";
};
