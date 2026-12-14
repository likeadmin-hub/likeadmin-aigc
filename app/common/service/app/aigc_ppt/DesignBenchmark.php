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
        $pages=$media=$holes=$weak=$layouts=[];
        $previous=null;$repeat=$longest=0;
        foreach ($doc['slides'] as $i=>$slide) {
            $n=$i+1;
            if (!isset($ids[$slide['slide_id']])) { $previous=null;continue; }
            $pages[]=$n;
            $profile=DesignDirector::profile($slide);
            $layout=$profile['layout'];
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
        return ['version'=>1,'pages'=>count($pages),'risk_pages'=>array_values(array_intersect($pages,$risks)),
            'image_pages'=>array_keys($media),'missing_media'=>array_keys($holes),
            'reviewed'=>count(array_intersect($pages,array_keys($seen))),'layouts'=>count($layouts),
            'max_repeat'=>$longest,'weak_hierarchy'=>$weak,'overflow'=>$q['measured']?count($q['unresolved']):null,
            'deferred'=>count(array_intersect($pages,$c['agenda']['deferred']??[]))];
    }
}
