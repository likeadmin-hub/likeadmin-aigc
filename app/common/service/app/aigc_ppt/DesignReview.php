<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use app\common\service\agent\AgentKernel;

/** Compare candidates with the request and their actual layers, independently of the designer's claims. */
final class DesignReview
{
    public static function constraints(string $style): array
    {
        $result=[];
        foreach (preg_split('/[，,；;。\n]/u',$style) as $part) {
            if (preg_match('/不|别|別|避免|无需|不要|或者|可选|(?:no|not|avoid|without|or)\b/iu',$part)) continue;
            if (preg_match('/强调|強調|点缀|點綴|accent|highlight/iu',$part)) $result['accent']=true;
            if (preg_match('/白底|白色背景|白色底|white background/iu',$part)) $result['white']=true;
            if (preg_match('/深蓝(?:色)?(?:大|主)?标题|深藍(?:色)?(?:大|主)?標題|navy (?:headings?|titles?)/iu',$part)) $result['navy']=true;
        }
        return $result;
    }

    public static function signals(array $slide,array $constraints=[]): array
    {
        $issues=array_merge(ArtDirection::inspect($slide),Composition::signals($slide));
        if (!Composition::dataFits($slide)) $issues[]='数据区域空间不足或重复绘制柱形';
        if (!empty($constraints['white'])&&strtolower($slide['background'])!=='#ffffff') $issues[]='背景不符合白底要求';
        $area=0;$titles=0;
        foreach ($slide['objects'] as $i=>$o) {
            if ($o['kind']==='shape') {
                if (!empty($constraints['white'])&&($o['opacity']??100)>70&&$o['box'][2]*$o['box'][3]>1280*720*.45&&
                    strtolower($o['fill']??'#ffffff')!=='#ffffff') $issues[]='大面积底色覆盖了白底';
                continue;
            }
            $area+=$o['box'][2]*$o['box'][3];
            if ($o['kind']!=='text'||($o['name']??'')!=='heading') continue;
            ++$titles;
            if (!empty($constraints['navy'])) {
                [$r,$g,$b]=array_map('hexdec',str_split(substr($o['color']??'#172021',1),2));
                if ($b<=$r||$b<=$g||$r>80||$g>110||$b>195) $issues[]='标题不符合深蓝色要求';
            }
        }
        if ($titles&&count($slide['objects'])>=4&&$area<1280*720*.12) $issues[]='主要信息占用空间过小';
        return array_values(array_unique($issues));
    }

    private static function cost(array $issues): int
    {
        $hard=['前景图形可能遮挡文字','文字可能溢出','内容可能重叠','文字对比度不足','数据区域空间不足或重复绘制柱形'];
        $style=['背景不符合白底要求','标题不符合深蓝色要求','大面积底色覆盖了白底'];
        return 20*count(array_intersect($hard,$issues))+5*count(array_intersect($style,$issues))+count($issues);
    }

    /** Rank after safe local repairs. A visual tie goes to the model's preferred candidate. */
    public static function rank(array $slides,array $constraints,?int $preferred=null): ?int
    {
        $options=[];
        foreach ($slides as $i=>$s) {
            $issues=self::signals($s,$constraints);
            $options[$i]=['cost'=>self::cost($issues),'blocked'=>Composition::obscured($s)];
        }
        return AgentKernel::choose($options,$preferred);
    }

    public static function regression(array $before,array $after,array $constraints=[]): array
    {
        $prior=self::signals($before,$constraints);
        $next=self::signals($after,$constraints);
        $introduced=array_values(array_diff($next,$prior));
        if (!$introduced) return [];
        $hard=['前景图形可能遮挡文字','文字可能溢出','内容可能重叠','文字对比度不足','数据区域空间不足或重复绘制柱形',
            '背景不符合白底要求','标题不符合深蓝色要求','大面积底色覆盖了白底'];
        return self::cost($next)>self::cost($prior)||array_intersect($hard,$introduced)?$introduced:[];
    }

    /** Preserve all copy, order and user work. Do not recolor a heading on a dark panel. */
    public static function style(array &$slide,array $constraints): int
    {
        if (!$constraints) return 0;
        foreach ($slide['objects'] as $o) if (!empty($o['locked'])||!empty($o['manual_fields'])||!empty($o['group'])||!empty($o['rotation'])) return 0;
        $trial=$slide;$changed=0;
        if (!empty($constraints['white'])&&strtolower($trial['background'])!=='#ffffff') {
            $trial['background']='#ffffff';++$changed;
        }
        if (!empty($constraints['white'])) foreach ($trial['objects'] as $i=>$o) {
            if ($o['kind']!=='shape'||empty($o['fill'])||($o['name']??'')==='配图'||($o['opacity']??100)<95) continue;
            [$x,$y,$w,$h]=$o['box'];
            $rgb=array_map('hexdec',str_split(substr($o['fill'],1),2));
            // Flatten only a pale, full-canvas underlay. Preserve foreground paths and real media.
            if ($i===0&&$w>=1279&&$h>=719&&min($rgb)>=220&&min($rgb)<255) {
                $trial['objects'][$i]['fill']='#ffffff';++$changed;
                continue;
            }
            if (empty($constraints['accent'])||$w*$h<1280*720*.15||max($rgb)-min($rgb)<110||
                isset($o['points'])||($o['geometry']??'rect')!=='rect') continue;
            // Limit a saturated accent panel to a tint only if it backs editable text, not a plot.
            $hasText=false;
            foreach (array_slice($trial['objects'],$i+1) as $inner) {
                [$a,$b,$c,$e]=$inner['box'];
                if ($a+$c/2<$x||$a+$c/2>$x+$w||$b+$e/2<$y||$b+$e/2>$y+$h) continue;
                if (in_array($inner['kind'],['chart','image','table'],true)) continue 2;
                if ($inner['kind']==='text') $hasText=true;
            }
            if ($hasText) {
                $trial['objects'][$i]['fill']='#'.implode('',array_map(static fn($n)=>sprintf('%02x',round(255*.84+$n*.16)),$rgb));
                ++$changed;
            }
        }
        if (!empty($constraints['navy'])&&in_array('标题不符合深蓝色要求',self::signals($trial,$constraints),true)) {
            foreach ($trial['objects'] as $i=>$o) {
                if (($o['name']??'')!=='heading'||$o['kind']!=='text') continue;
                if (ArtDirection::contrast(ArtDirection::surfaceAt($trial,$i),'#12355B')>=4.5) {
                    $trial['objects'][$i]['color']='#12355B';++$changed;
                }
            }
        }
        if (!$changed) return 0;
        $changed+=StudioCheck::repair($trial);
        if (self::regression($slide,$trial,$constraints)) return 0;
        $slide=$trial;
        return $changed;
    }

    /** Offer the model an editable preview confined to measured text on the existing canvas. */
    public static function readability(array $slide,array $fields): array
    {
        $changes=[];
        foreach ($slide['objects'] as $i=>$o) {
            if ($o['kind']!=='text'||empty($o['text'])||!empty($o['locked'])||!empty($o['group'])||!empty($o['rotation'])) continue;
            $set=[];
            $heading=($o['name']??'')==='heading';
            if (in_array('created',$o['manual_fields']??[],true)) continue;
            $allowed=array_diff($fields,$o['manual_fields']??[]);
            if (in_array('color',$allowed,true)) {
                $bg=ArtDirection::surfaceAt($slide,$i);
                if (ArtDirection::contrast($bg,$o['color']??'#172021')<4.5) {
                    foreach (['#12355B','#FFFFFF','#000000'] as $ink) {
                        if (ArtDirection::contrast($bg,$ink)>=4.5) { $set['color']=$ink;break; }
                    }
                }
            }
            if (in_array('fontSize',$allowed,true)) {
                $candidate=$o;
                $candidate['fontSize']=$heading?48:($o['box'][3]<=54?22:32);
                ArtDirection::fitText($candidate);
                if ($candidate['fontSize']>($o['fontSize']??28)) $set['fontSize']=$candidate['fontSize'];
            }
            if ($set) $changes[]=['object_id'=>$o['object_id'],'set'=>$set];
        }
        return $changes;
    }

    /** Structural observations only. A scan never grants access to edit another page. */
    public static function scan(array $slides,string $style): array
    {
        $report=[];$constraints=self::constraints($style);$focus=null;$maxCost=0;
        foreach ($slides as $i=>$slide) {
            $sizes=[];
            foreach ($slide['objects'] as $o) if ($o['kind']==='text') $sizes[]=$o['fontSize']??28;
            $report[]=['page'=>$i+1,'font_range'=>$sizes?[min($sizes),max($sizes)]:[],
                'layers'=>array_count_values(array_column($slide['objects'],'kind')),
                'risks'=>self::signals($slide,$constraints)];
            $cost=self::cost($report[$i]['risks']);
            if ($cost>$maxCost) { $maxCost=$cost;$focus=$i; }
        }
        $out=['design_scan'=>$report,'basis'=>'native_objects_only','unit'=>'px'];
        if ($focus!==null) {
            $out['priority_page']=$focus+1;
            $page=$slides[$focus];
            // Return just the evidence an editor needs. Skip sources, notes and image references.
            foreach ($page['objects'] as &$item) unset($item['source'],$item['asset_id']);
            unset($item,$page['notes']);
            if (strlen(Deck::encode($page))<=12000) $out['pages']=[['page'=>$focus+1]+$page];
        }
        return $out;
    }
}
