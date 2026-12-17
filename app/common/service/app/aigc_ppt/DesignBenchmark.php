<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

/** Versioned counts for one generated revision. No copy, prompts, media URLs or model calls. */
final class DesignBenchmark
{
    public static function evaluate(array $doc,array $c): array
    {
        $q=$c['quality'];
        $ids=array_flip($q['slides']);
        $pages=$media=$holes=$weak=$layouts=$unfinished=[];
        $previous=null;$repeat=$longest=0;
        foreach ($doc['slides'] as $i=>$slide) {
            $n=$i+1;
            if (!isset($ids[$slide['slide_id']])) { $previous=null;continue; }
            $pages[]=$n;
            if (Deck::unresolvedCopy($slide)) $unfinished[]=$n;
            $profile=DesignDirector::profile($slide);
            // Four short lines in a timeline and four points in a column should not be identical.
            $anchors=[];
            foreach ($slide['objects'] as $o) {
                if ($o['kind']==='shape') continue;
                [$x,$y,$w,$h]=$o['box'];
                $anchors[]=$o['kind'][0].(int)floor(($x+$w/2)/320).(int)floor(($y+$h/2)/240);
            }
            sort($anchors);
            $layout=$profile['layout'].'/'.implode(',',$anchors);
            $layouts[$layout]=true;
            $repeat=$previous===$layout?$repeat+1:1;
            $previous=$layout;
            $longest=max($longest,$repeat);
            if ($profile['body']&&$profile['title']&&$profile['title']<$profile['body']*1.4) $weak[]=$n;
            foreach ($slide['objects'] as $o) {
                if ($o['kind']==='image'&&!empty($o['asset_id'])) $media[$n]=true;
                elseif (($o['name']??'')==='配图') $holes[$n]=true;
            }
            if (!empty($c['design']['scenes'][$n])&&!isset($media[$n])) $holes[$n]=true;
        }
        $seen=[];
        foreach ($c['audits']??[] as $audit) {
            if (($audit['stage']??'')==='proof') foreach ($audit['pages'] as $n) $seen[$n]=true;
        }
        $risks=array_unique(array_merge(array_column($q['issues'],'page'),$q['unresolved'],array_keys($holes)));
        return ['version'=>1,'review_interrupted'=>!empty($q['review_interrupted']),'pages'=>count($pages),'risk_pages'=>array_values(array_intersect($pages,$risks)),
            'image_pages'=>array_keys($media),'missing_media'=>array_keys($holes),
            'reviewed'=>count(array_intersect($pages,array_keys($seen))),'layouts'=>count($layouts),
            'max_repeat'=>$longest,'weak_hierarchy'=>$weak,'unfinished_copy'=>$unfinished,'overflow'=>$q['measured']?count($q['unresolved']):null,
            'deferred'=>count(array_intersect($pages,$c['agenda']['deferred']??[]))];
    }

    /** Compare like-sized named cases. A missing observation must never equal zero defects. */
    public static function regressions(array $now,?array $base,int $pages,int $images,bool $review): array
    {
        if (($now['version']??0)!==1||$now['pages']!==$pages) return ['incomplete'];
        $issues=[];
        if ($now['overflow']===null) $issues[]='unmeasured';
        elseif ($now['overflow']) $issues[]='overflow';
        if ($now['missing_media']||count($now['image_pages'])<$images) $issues[]='images';
        if ($review&&$now['reviewed']!==$pages) $issues[]='coverage';
        if (!empty($now['unfinished_copy'])) $issues[]='unfinished_copy';
        // Missing review evidence is a hard gap, even on the first run or when the baseline also failed.
        if ($review&&!empty($now['review_interrupted'])) $issues[]='review_interrupted';
        if ($review&&!empty($now['deferred'])) $issues[]='deferred';
        if (!$base) return $issues;
        if (($base['version']??0)!==1||($base['pages']??0)!==$pages) return [...$issues,'incompatible'];
        foreach (['risk_pages','weak_hierarchy'] as $field) {
            if (count($now[$field])>count($base[$field])) $issues[]=$field;
        }
        if (!$review&&!empty($now['review_interrupted'])&&empty($base['review_interrupted'])) $issues[]='review_interrupted';
        if (!$review&&$now['deferred']>$base['deferred']) $issues[]='deferred';
        if ($now['max_repeat']>max(2,$base['max_repeat'])) $issues[]='repetition';
        if ($now['reviewed']<$base['reviewed']&&!in_array('coverage',$issues,true)) $issues[]='coverage';
        if (count($now['image_pages'])<count($base['image_pages'])&&!in_array('images',$issues,true)) $issues[]='images';
        return $issues;
    }
}
