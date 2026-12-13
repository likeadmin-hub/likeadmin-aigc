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

    /** Structural observations only. A scan never grants access to edit another page. */
    public static function scan(array $slides,string $style): array
    {
        $report=[];$constraints=self::constraints($style);
        foreach ($slides as $i=>$slide) {
            $sizes=[];
            foreach ($slide['objects'] as $o) if ($o['kind']==='text') $sizes[]=$o['fontSize']??28;
            $report[]=['page'=>$i+1,'font_range'=>$sizes?[min($sizes),max($sizes)]:[],
                'layers'=>array_count_values(array_column($slide['objects'],'kind')),
                'risks'=>self::signals($slide,$constraints)];
        }
        return ['design_scan'=>$report,'basis'=>'native_objects_only'];
    }
}
