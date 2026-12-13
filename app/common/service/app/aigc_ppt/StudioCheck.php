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

    /** Only shrink type and improve contrast. Preserve text, original tables, stacking order and coordinates. */
    public static function repair(array &$slide): int
    {
        $count=0;
        foreach ($slide['objects'] as $i=>$o) {
            if (!self::editable($o)||$o['kind']!=='text') continue;
            $before=$o;
            if (($o['fontSize']??28)>14) {
                ArtDirection::fitText($o);
                if (($before['fontSize']??28)===$o['fontSize']&&!isset($before['fontSize'])) unset($o['fontSize']);
            }
            $surface=ArtDirection::surfaceAt($slide,$i);
            if (ArtDirection::contrast($surface,$o['color']??'#172021')<3) {
                $o['color']=ArtDirection::contrast($surface,'#FFFFFF')>ArtDirection::contrast($surface,'#16242A')?'#FFFFFF':'#16242A';
            }
            if ($before!=$o) { $slide['objects'][$i]=$o;++$count; }
        }
        return $count;
    }

    /** Final pass also covers changes made by visual review. No manual edits may be rewritten. */
    public static function finish(array &$book,array &$c): void
    {
        $doc=$book['document'];
        $counts=$c['local_repairs']??[];
        $pages=[];$issues=[];$changed=false;
        foreach ($doc['slides'] as $i=>$s) {
            $id=$s['slide_id'];
            if (!in_array($id,$c['generated'],true)) continue;
            $pages[]=$id;
            if ($n=self::repair($s)) {
                $counts[$id]=($counts[$id]??0)+$n;
                $doc['slides'][$i]=$s;
                $changed=true;
            }
            $risks=array_unique(array_merge(ArtDirection::inspect($s),Composition::signals($s)));
            if ($risks) $issues[]=['page'=>$i+1,'risks'=>array_values($risks)];
        }
        if ($changed) self::save($book,$doc);
        $c['quality']=['revision'=>(int)$book['revision'],'slides'=>$pages,'repaired'=>array_sum($counts),
            'issues'=>$issues,'measured'=>false,'fitted'=>0,'unresolved'=>[]];
    }

    private static function save(array &$book,array $doc): void
    {
        $assets=Assets::imageIds($book['tenant_id'],$book['user_id'],$doc);
        $next=Deck::check($doc,count($doc['slides']),$assets,$book['document']);
        Projects::write($book,$next,'layout_check');
    }

    /** One bounded browser pass for the exact finished generation. Never accept a replacement document. */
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
        foreach ($doc['slides'] as $i=>$s) {
            if (!in_array($s['slide_id'],$q['slides'],true)) continue;
            foreach ($s['objects'] as $j=>$o) {
                $id=$o['object_id'];
                if (!isset($pending[$id])) continue;
                $size=$pending[$id];unset($pending[$id]);
                if (!in_array($o['kind'],['text','table'],true)) throw new InvalidArgumentException('无效格式');
                $old=$o['fontSize']??($o['kind']==='text'?28:20);
                if (!$size||!self::editable($o)||$size<ceil($old*.7)) {
                    $q['unresolved'][]=$i+1;
                    continue;
                }
                if ($size>=$old) throw new InvalidArgumentException('无效格式');
                $doc['slides'][$i]['objects'][$j]['fontSize']=$size;
                ++$q['fitted'];
            }
        }
        if ($pending) throw new InvalidArgumentException('无效格式');
        if ($q['fitted']) self::save($book,$doc);
        $q['unresolved']=array_values(array_unique($q['unresolved']));
        $q['revision']=(int)$book['revision'];
        $q['measured']=true;
        $ctx['quality']=$q;
    }
}
