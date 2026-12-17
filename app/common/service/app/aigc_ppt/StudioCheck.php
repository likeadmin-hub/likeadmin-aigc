<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Native checks run without a browser, a vision provider or a new bill. */
final class StudioCheck
{
    private static function editable(array $o): bool
    {
        return empty($o['locked'])&&empty($o['manual_fields'])&&empty($o['rotation'])&&empty($o['group']);
    }

    /** Enlarge type within its own column and backing surface. */
    private static function enlargeText(array $slide,int $index,array &$o,array $signals): void
    {
        [$x,$y,$w,$h]=$o['box'];
        $size=$o['fontSize']??28;
        if (($o['name']??'')==='heading'&&$size<38&&in_array('主次文字都偏小',$signals,true)) {
            $minimum=38;
            $target=min(44,(int)floor($size*1.3));
            $limit=$h+24;
        } elseif ($size<Composition::MIN_BODY_SIZE&&in_array('多处正文过小',$signals,true)) {
            $minimum=Composition::MIN_BODY_SIZE;
            $target=24;
            $limit=max($h,ArtDirection::textExtent($o['text'],$target,max(1,(int)$w))['height']+4);
        } else return;
        if ($target<$minimum) return;
        $limit=min(720-$y,$limit);
        foreach ($slide['objects'] as $j=>$other) {
            if ($j===$index) continue;
            [$a,$b,$c,$d]=$other['box'];
            if ($a+$c<=$x||$a>=$x+$w||$b+$d<=$y+$h) continue;
            // A panel behind the text bounds the available height.
            if ($j<$index&&$other['kind']==='shape'&&!isset($other['points'])&&($other['geometry']??'rect')==='rect'&&
                ($other['name']??'')!=='配图'&&$a<=$x&&$b<=$y&&$a+$c>=$x+$w&&$b+$d>=$y+$h) {
                $limit=min($limit,$b+$d-$y-8);
                continue;
            }
            if ($b<$y+$h) { $limit=$h;break; }
            $limit=min($limit,$b-$y-4);
        }
        $trial=$o;
        $trial['fontSize']=$target;
        $trial['box'][3]=max($h,$limit);
        ArtDirection::fitText($trial);
        if ($trial['fontSize']<$minimum) return;
        $candidate=$slide;
        $candidate['objects'][$index]=$trial;
        if (!array_diff(ArtDirection::inspect($candidate),ArtDirection::inspect($slide))) $o=$trial;
    }

    /** Keep text, original tables, stacking order and positions intact. */
    public static function repair(array &$slide,array $rules=[]): int
    {
        $count=0;
        $original=$slide;
        $signals=null;
        foreach ($slide['objects'] as $i=>$o) {
            if (!self::editable($o)) continue;
            if ($o['kind']==='table'&&ArtDirection::contrast('#f2f5fa',$o['color']??'#172021')<3) {
                $slide['objects'][$i]['color']='#172021';
                ++$count;
            }
            if ($o['kind']!=='text') continue;
            $before=$o;
            if (empty($rules['fixed_size'])&&($o['fontSize']??28)>14) {
                ArtDirection::fitText($o);
                if (($before['fontSize']??28)===$o['fontSize']&&!isset($before['fontSize'])) unset($o['fontSize']);
            }
            $size=$o['fontSize']??28;
            if (empty($rules['fixed_size'])&&($size<Composition::MIN_BODY_SIZE||(($o['name']??'')==='heading'&&$size<38))) {
                $signals??=Composition::signals($original);
                self::enlargeText($slide,$i,$o,$signals);
            }
            $surface=ArtDirection::surfaceAt($slide,$i);
            $minimum=!empty($rules['intent'])&&($o['fontSize']??28)<38?4.5:3;
            if (ArtDirection::contrast($surface,$o['color']??'#172021')<$minimum) {
                $o['color']=ArtDirection::contrast($surface,'#FFFFFF')>ArtDirection::contrast($surface,'#16242A')?'#FFFFFF':'#16242A';
            }
            if ($before!=$o) { $slide['objects'][$i]=$o;++$count; }
        }
        return $count;
    }

    /** A final comparison of local layouts only. Never start a third layout call.
     * A supplied layout or an explicit card design takes precedence over style hints. */
    public static function alternative(array $slide,array $rules,array $page,?array $scene,
        array $direction,bool $retried,string $request): ?array
    {
        $risks=DesignReview::signals($slide,$rules);
        $crowded=trim($request)!==''&&empty($rules['fixed_size'])&&empty($rules['fixed_column'])&&empty($rules['requested_style'])
            &&!preg_match('/卡片|分栏|分欄|cards?|columns?/iu',$request)
            &&in_array('多个近似等大的文字卡片',$risks,true)&&in_array('多处正文过小',$risks,true);
        $weak=!empty($rules['intent'])&&empty($rules['fixed_size'])&&empty($rules['fixed_column'])&&empty($rules['requested_style'])
            &&array_intersect($risks,['主次文字都偏小','文字层级接近','多处正文过小','内容全部集中在上半页'])
            &&!preg_match('/卡片|原版|原样|模板|分栏|分欄|cards?|columns?|template/iu',$request);
        if (!$crowded&&!$weak&&(!$retried||!array_intersect($risks,['文字可能溢出','内容可能重叠','前景图形可能遮挡文字']))) return null;
        foreach ($slide['objects'] as $o) {
            if (!self::editable($o)) return null;
            // Don't replace a diagram or turn an already chosen chart into a table.
            if ($weak&&!$crowded&&$o['kind']==='shape'&&($o['name']??'')!=='配图'&&
                (isset($o['points'])||min($o['box'][2],$o['box'][3])>3)) return null;
            if ($o['kind']==='chart') $page['native_chart']??=$o['chart'];
        }
        try {
            $safe=ArtDirection::recover($page,(bool)$scene,$scene['asset']??0,$direction,$rules);
            $safe['repairs']=DesignReview::style($safe['slide'],$rules)+self::repair($safe['slide'],$rules);
            $safe['warnings']=ArtDirection::inspect($safe['slide']);
            if ($safe['warnings']||DesignReview::rank([$slide,$safe['slide']],$rules,0)!==1) return null;
            if (($crowded||$weak)&&DesignReview::signals($safe['slide'],$rules)) return null;
            return $safe+['reason'=>$crowded?'正文过小':($weak?'文字层级或分布不清晰':'存在遮挡风险')];
        } catch (InvalidArgumentException) {
            // Preserve the original, checked candidate and its warnings if it is safer.
            return null;
        }
    }

    public static function issues(array $doc,array $pages,array $constraints,array $perPage=[]): array
    {
        $issues=[];
        foreach ($doc['slides'] as $i=>$s) {
            if (!in_array($s['slide_id'],$pages,true)) continue;
            $risks=DesignReview::signals($s,$perPage[$s['slide_id']]??$constraints);
            $risks=array_merge($risks,Deck::unresolvedCopy($s));
            if ($risks) $issues[]=['page'=>$i+1,'risks'=>array_values(array_unique($risks))];
        }
        return $issues;
    }

    /** A provider failure in optional review never authorizes replaying a paid operation.
     * Only the exact, complete, published deck is eligible for a local finish. */
    public static function canFinishReview(array $book,array $run,array $c): bool
    {
        $last=end($run['events']);
        $stage=$run['state']==='failed'?($last['finished']??''):$run['state'];
        if (!in_array($stage,['proof','verify','jury','reflow'],true)||empty($run['policy']['auto_review'])||
            ($last['revision']??-1)!=$book['revision']||!empty($c['instruction'])||!empty($c['redesign'])||
            !empty($c['receipt'])||!empty($c['reconcile'])||!empty($c['working'])||!empty($c['slots'])||
            empty($c['generated'])||count($c['generated'])!==count($c['plan']??[])||
            $c['generated']!==array_column($book['document']['slides'],'slide_id')||
            !in_array($c['recovery']['state']??'',['released','partial','unknown','refunded'],true)||
            Projects::inbox($book,$run)) return false;
        return true;
    }

    public static function finishReview(array &$book,array &$c): void
    {
        VisualCheck::interrupt($c);
        unset($c['resume']);
        self::finish($book,$c);
        $c['quality']['review_interrupted']=true;
        $c['quality']['benchmark']['review_interrupted']=true;
        $c['chat'][]=['role'=>'assistant','channel'=>'delivery','text'=>'自动审稿中断。已保留完成的页面和配图，未采用未确认的候选稿。'];
    }

    /** Final pass also covers changes made by visual review. No manual edits may be rewritten. */
    public static function finish(array &$book,array &$c): void
    {
        $doc=$book['document'];
        $counts=$c['local_repairs']??[];
        $pages=[];$changed=false;
        foreach ($doc['slides'] as $i=>$s) {
            $id=$s['slide_id'];
            if (!in_array($id,$c['generated'],true)) continue;
            $pages[]=$id;
            $rules=$c['page_constraints'][$id]??$c['constraints']??[];
            $n=DesignReview::style($s,$rules)+self::repair($s,$rules);
            $index=array_search($id,$c['generated'],true);
            if ($index!==false&&empty(WorkPlan::task($c,$index+1)['layout_updates'])) {
                $n+=DesignDirector::rescueCopy($s,$c['plan'][$index]??[],$rules);
            }
            if ($n) {
                $counts[$id]=($counts[$id]??0)+$n;
                $doc['slides'][$i]=$s;
                $changed=true;
            }
        }
        if ($changed) self::save($book,$doc);
        $c['quality']=['revision'=>(int)$book['revision'],'slides'=>$pages,'repaired'=>array_sum($counts),
            'issues'=>self::issues($doc,$pages,$c['constraints']??[],$c['page_constraints']??[]),'measured'=>false,'fitted'=>0,'unresolved'=>[]];
        array_push($c['quality']['issues'],...CreativeDirection::requirements($doc,$pages,$c['delivery_prompt']??''));
        if (!empty($c['pending_verification'])) $c['quality']['review_interrupted']=true;
        $c['quality']['benchmark']=DesignBenchmark::evaluate($doc,$c);
    }

    private static function save(array &$book,array $doc): void
    {
        $assets=Assets::imageIds($book['tenant_id'],$book['user_id'],$doc);
        $next=Deck::check($doc,count($doc['slides']),$assets,$book['document']);
        Projects::write($book,$next,'layout_check');
    }

    public static function reviewPending(array $q,bool $visualReview=false): bool
    {
        $metrics=$q['benchmark']??[];
        return !empty($q['slides']) && empty($q['layout_reviewed']) &&
            (!empty($q['issues']) || !empty($q['unresolved']) || !empty($q['review_interrupted']) ||
            !empty($metrics['overflow']) || !empty($metrics['deferred']) ||
            ($visualReview && (int)($metrics['reviewed']??0)<count($q['slides'])));
    }

    /** Revisit only reported pages from this generation. An unchanged candidate never creates a revision. */
    public static function reviewLayout(array &$book,array &$ctx,array $p,bool $visualReview): void
    {
        $q=$ctx['quality']??[];
        if (!self::reviewPending($q,$visualReview) || (int)$q['revision']!==(int)$book['revision'] ||
            (int)($p['base_revision']??-1)!==(int)$book['revision']) throw new InvalidArgumentException('版本冲突，请刷新');
        $doc=$book['document'];
        $affected=array_merge(array_column($q['issues']??[],'page'),$q['unresolved']??[],$q['benchmark']['risk_pages']??[]);
        $improved=0;
        foreach ($doc['slides'] as $index=>$slide) {
            $id=$slide['slide_id'];
            if (($affected&&!in_array($index+1,$affected,true)) || !in_array($id,$q['slides'],true)) continue;
            $rules=$ctx['page_constraints'][$id]??$ctx['constraints']??[];
            $before=DesignReview::signals($slide,$rules);
            if (!$before) continue;
            $changes=DesignReview::style($slide,$rules)+self::repair($slide,$rules);
            $after=DesignReview::signals($slide,$rules);
            if (!$changes || count($after)>=count($before) || array_diff($after,$before)) continue;
            $doc['slides'][$index]=$slide;
            $improved+=$changes;
        }
        if ($improved) self::save($book,$doc);
        $q['repaired']=($q['repaired']??0)+$improved;
        $q['layout_reviewed']=true;
        $q['measured']=false;
        self::updateQuality($book,$ctx,$q);
    }

    /** Accept measurements for this revision only. New clients remeasure each saved adjustment. */
    public static function measure(array &$book,array &$ctx,array $p): void
    {
        $q=$ctx['quality']??[];
        if (empty($q['slides'])||!empty($q['measured'])||$q['revision']!=(int)$book['revision']||
            (int)($p['base_revision']??-1)!==(int)$book['revision']) throw new InvalidArgumentException('版本冲突，请刷新');
        $rows=$p['measurements']??null;
        if (!is_array($rows)||!array_is_list($rows)||count($rows)>500) throw new InvalidArgumentException('无效格式');
        $pending=[];
        foreach ($rows as $row) {
            $id=$row['object_id']??null;
            $size=$row['size']??null;
            if (!is_string($id)||isset($pending[$id])||!is_int($size)||($size!==0&&($size<14||$size>240))) throw new InvalidArgumentException('无效格式');
            $pending[$id]=$size;
        }
        $doc=$book['document'];
        $q['unresolved']=[];
        $fits=0;
        $passes=(int)($q['fit_passes']??0);
        $verifyChanges=($p['verify_changes']??false)===true;
        foreach ($doc['slides'] as $i=>$s) {
            if (!in_array($s['slide_id'],$q['slides'],true)) continue;
            foreach ($s['objects'] as $j=>$o) {
                $id=$o['object_id'];
                if (!isset($pending[$id])) continue;
                $size=$pending[$id];unset($pending[$id]);
                if (!in_array($o['kind'],['text','table','chart'],true)) throw new InvalidArgumentException('无效格式');
                $old=$o['fontSize']??match($o['kind']) {'text'=>28,'table'=>20,'chart'=>18};
                if ($size>=$old) throw new InvalidArgumentException('无效格式');
                $rules=$ctx['page_constraints'][$s['slide_id']]??$ctx['constraints']??[];
                if (!$size||!self::editable($o)||!empty($rules['fixed_size'])||$size<ceil($old*.7)||$passes>=1) {
                    $q['unresolved'][]=$i+1;
                    continue;
                }
                $doc['slides'][$i]['objects'][$j]['fontSize']=$size;
                ++$fits;
            }
        }
        if ($pending) throw new InvalidArgumentException('无效格式');
        if ($fits) {
            self::save($book,$doc);
            $q['fitted']=($q['fitted']??0)+$fits;
            $q['fit_passes']=$passes+1;
        }
        $q['measured']=!$fits||!$verifyChanges;
        self::updateQuality($book,$ctx,$q);
    }

    private static function updateQuality(array $book,array &$ctx,array $q): void
    {
        $q['issues']=self::issues($book['document'],$q['slides'],$ctx['constraints']??[],$ctx['page_constraints']??[]);
        array_push($q['issues'],...CreativeDirection::requirements($book['document'],$q['slides'],$ctx['delivery_prompt']??''));
        $q['unresolved']=array_values(array_unique($q['unresolved']??[]));
        $q['revision']=(int)$book['revision'];
        $ctx['quality']=$q;
        $ctx['quality']['benchmark']=DesignBenchmark::evaluate($book['document'],$ctx);
    }
}
