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
        // “投影字号要大” is a readability request, not a lock on every size.
        if (preg_match('/[0-9]\s*(?:px|pt|磅|[号號]字)|字[号號].{0,5}\d|(?:保持|保留原|固定|锁定|鎖定|不[改变變]|勿[改动動]|不要(?:调|調|改|动|動)).{0,5}字[号號]|字[号號].{0,4}(?:不变|不變|照旧|照舊|固定|不[动動改]|保持|不要改)|(?:keep|fixed|unchanged|preserve).{0,15}font size|font size.{0,6}(?:\d|fixed|unchanged)/iu',$style)) $result['fixed_size']=true;
        foreach (preg_split('/[，,；;。\n]/u',$style) as $part) {
            if (preg_match('/不|别|別|避免|无需|不要|或者|可选|(?:no|not|avoid|without|or)\b/iu',$part)) continue;
            if (!preg_match('/表[头頭]|表格[颜顏]色/u',$style)&&preg_match('/(?:琥珀色?|橙[黄黃]色?)\s*(?:[强強][调調]|突出)\s*([\p{L}\d]{2,12}?)(?:[数數][据據]|指[标標]|表[现現]|$)/u',$part,$m)) $result['amber_target']=$m[1];
            if (preg_match('/(?:暖橙|橘色|橙色|warm orange).*(?:[强強][调調]|突出|accent|highlight)/iu',$part)) $result['highlight']='#B44712';
            if (preg_match('/强调|強調|点缀|點綴|accent|highlight/iu',$part)) $result['accent']=true;
            if (preg_match('/白底|白色背景|白色底|white background/iu',$part)) $result['white']=true;
            if (preg_match('/深蓝(?:色)?(?:大|主)?标题|深藍(?:色)?(?:大|主)?標題|navy (?:headings?|titles?)/iu',$part)) $result['navy']=true;
        }
        if (preg_match('/(?:无|無|不要|不加|去[掉除]|避免|不用|禁用)(?:任何|多余的)?[装裝][饰飾]|no decorations/iu',$style)) $result['plain']=true;
        if (preg_match('/单栏|單欄|左侧留白|右侧留白|single column/iu',$style)) $result['fixed_column']=true;
        return $result;
    }

    public static function signals(array $slide,array $constraints=[]): array
    {
        $issues=array_merge(ArtDirection::inspect($slide),Composition::signals($slide));
        if (DesignDirector::clearRules($slide,true)) $issues[]='细线穿过文字区域';
        if (DesignDirector::coveredDiagram($slide)) $issues[]='数据对象遮挡了标注图形';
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

    public static function priority(array $slide,array $constraints): int
    {
        return self::cost(self::signals($slide,$constraints));
    }

    private static function cost(array $issues): int
    {
        $hard=['前景图形可能遮挡文字','文字可能溢出','内容可能重叠','文字对比度不足','数据对象遮挡了标注图形','数据区域空间不足或重复绘制柱形'];
        $style=['背景不符合白底要求','标题不符合深蓝色要求','大面积底色覆盖了白底'];
        return 20*count(array_intersect($hard,$issues))+5*count(array_intersect($style,$issues))+count($issues);
    }

    /** Rank after safe local repairs. A visual tie goes to the model's preferred candidate. */
    public static function rank(array $slides,array $constraints,?int $preferred=null): ?int
    {
        $options=[];
        foreach ($slides as $i=>$s) {
            $issues=self::signals($s,$constraints);
            $options[$i]=['cost'=>self::cost($issues)*10+DesignDirector::penalty($s,$constraints),'blocked'=>Composition::obscured($s)];
        }
        return AgentKernel::choose($options,$preferred);
    }

    public static function regression(array $before,array $after,array $constraints=[]): array
    {
        $prior=self::signals($before,$constraints);
        $next=self::signals($after,$constraints);
        $introduced=array_values(array_diff($next,$prior));
        if (!$introduced) return [];
        $hard=['前景图形可能遮挡文字','文字可能溢出','内容可能重叠','文字对比度不足','数据对象遮挡了标注图形','数据区域空间不足或重复绘制柱形',
            '背景不符合白底要求','标题不符合深蓝色要求','大面积底色覆盖了白底'];
        return self::cost($next)>self::cost($prior)||array_intersect($hard,$introduced)?$introduced:[];
    }

    /**
     * Expand a compressed, single-column generated composition into unused space.
     * Only axis-aligned text and plain, co-aligned rules/backgrounds are eligible.
     * Keep all layers, their order and the relative positions of aligned panels.
     */
    private static function expandColumn(array &$slide): int
    {
        $text=[];$bottom=0;$right=0;$left=1280;$top=720;$head=null;
        foreach ($slide['objects'] as $i=>$o) {
            if (!in_array($o['kind'],['shape','text'],true)||isset($o['points'])||($o['name']??'')==='配图'||
                ($o['geometry']??'rect')!=='rect'||!empty($o['locked'])||!empty($o['manual_fields'])||!empty($o['group'])||!empty($o['rotation'])) return 0;
            [$x,$y,$w,$h]=$o['box'];
            $top=min($top,$y);$bottom=max($bottom,$y+$h);
            $left=min($left,$x);$right=max($right,$x+$w);
            if ($o['kind']!=='text') continue;
            if (($o['name']??'')==='heading') $head=$i;
            $text[$i]=$y;
        }
        if ($head===null||count($text)<3||count($text)>7||$left>180||$top>160) return 0;
        $vertical=$bottom<=380&&$bottom-$top>=160;
        $narrow=$right<810&&$right-$left>350;
        if (!$vertical&&!$narrow) return 0;
        asort($text);
        $end=0;
        foreach ($text as $index=>$_) {
            [$x,$y,$w,$h]=$slide['objects'][$index]['box'];
            if ($x-$left>24||$y<$end||$w<180) return 0;
            $end=$y+$h;
        }
        $trial=$slide;
        $sy=$vertical?min(2.5,(630-$top)/($bottom-$top)):1;
        $changed=0;
        foreach ($trial['objects'] as $i=>&$o) {
            [$x,$y,$w,$h]=$o['box'];
            if ($x-$left>24) return 0;
            $o['box'][1]=round($top+($y-$top)*$sy);
            $o['box'][3]=round($h*($h<=5?1:$sy));
            if ($narrow&&$w>=180) $o['box'][2]=min(1200-$x,round($w*2.45));
            if ($o['kind']==='text') {
                $size=$o['fontSize']??28;
                $o['fontSize']=max($size,$i===$head?52:($h>=64?38:30));
                ArtDirection::fitText($o);
                if ($o['fontSize']<$size) return 0;
                if ($i===$head) $o['bold']=true;
            }
            if ($o!=$slide['objects'][$i]) ++$changed;
        }
        unset($o);
        if (!$changed||self::regression($slide,$trial)||Composition::obscured($trial)||ArtDirection::inspect($trial)) return 0;
        $slide=$trial;
        return $changed;
    }

    /** Measure occupied text, not empty space inside a wide text box. Only rebalance
     * a short, single reading sequence; leave illustrations and designed groups alone. */
    private static function spread(array &$slide,array $rules): int
    {
        $intent=$rules['intent']??'';
        if (!empty($rules['fixed_column'])||!empty($rules['fixed_size'])||!in_array($intent,['opening','action','sequence','statement','comparison'],true)) return 0;
        $ids=[];$head=$sub=null;$rulesOnly=[];$maxRight=0;$badges=[];
        $topHeavy=$intent==='opening'&&!empty($rules['white']);
        foreach ($slide['objects'] as $obj) {
            if ($obj['kind']==='text'&&$obj['box'][1]+$obj['box'][3]>370) $topHeavy=false;
        }
        foreach ($slide['objects'] as $i=>$o) {
            [$x,$y,$w,$h]=$o['box'];
            if ($i===0&&$o['kind']==='shape'&&$w>=1279&&$h>=719&&strtolower($o['fill']??'')==='#ffffff'&&
                !isset($o['points'])&&($o['name']??'')!=='配图') continue;
            if ($o['kind']==='shape'&&($o['geometry']??'rect')==='rect'&&!isset($o['points'])&&min($w,$h)<=6&&($o['name']??'')!=='配图') {
                $rulesOnly[]=$i;continue;
            }
            if ($intent==='opening'&&$o['kind']==='shape'&&($o['geometry']??'rect')==='rect'&&
                empty($o['source'])&&!isset($o['points'])&&($o['name']??'')!=='配图'&&$w<=360&&$h<=100&&$x+$w<640) {
                $badges[$i]=$o['box'];continue;
            }
            if ($o['kind']!=='text'||str_contains($o['text'],"\n")||(!$topHeavy&&($o['align']??'left')!=='left')) return 0;
            if (($o['name']??'')==='heading') { $head=$i;continue; }
            if ($o['text']===($rules['subheading']??'')) { $sub=$i;continue; }
            if ((!$topHeavy&&$x>260)||mb_strwidth($o['text'])>42) return 0;
            $maxRight=max($maxRight,$x+min($w,mb_strwidth($o['text'])*.6*($o['fontSize']??28)));
            $ids[$i]=$y;
        }
        if ($head===null||$sub===null||(!$topHeavy&&$maxRight>710)||count($ids)<2||count($ids)>5||count($rulesOnly)>6) return 0;
        // Only replace small label backgrounds when every item has its own panel.
        // Never infer a group from bar widths or detach a decorative illustration.
        if ($badges) {
            if (count($badges)!==count($ids)||empty($rules['white'])||$rulesOnly) return 0;
            $matched=[];
            foreach ($badges as $j=>[$x,$y,$w,$h]) {
                $k=$j+1;
                if (!isset($ids[$k])) return 0;
                [$a,$b,$c,$e]=$slide['objects'][$k]['box'];
                if ($a<$x||$b<$y||$a+$c>$x+$w||$b+$e>$y+$h) return 0;
                $matched[$k]=$j;
            }
        }
        asort($ids);
        $n=count($ids);
        $trial=$slide;
        $opening=$intent==='opening';
        foreach ($matched??[] as $k=>$j) {
            unset($trial['objects'][$j]);
            $trial['objects'][$k]['color']='#12355B';
        }
        $positions=[$head=>$opening?[74,138,568,258,66]:[72,62,1136,120,60],
            $sub=>$opening?[76,428,544,126,30]:[74,239,426,240,40]];
        $step=$opening?floor(520/$n):floor(416/$n);
        foreach (array_keys($ids) as $j=>$i) {
            $positions[$i]=$opening?[710,102+$j*$step,498,$step-22,46]:[552,235+$j*$step,642,$step-18,36];
        }
        foreach ($positions as $i=>$geometry) {
            $o=$trial['objects'][$i];
            $o['box']=array_slice($geometry,0,4);
            $o['fontSize']=$geometry[4];
            if ($i!==$head&&$i!==$sub) {
                // Long headings can fit only after shrinking. Keep the supporting copy subordinate.
                $o['fontSize']=min($o['fontSize'],max(26,(int)floor($trial['objects'][$head]['fontSize']/1.67)));
            }
            if ($topHeavy) {
                $o['align']='left';
                if ($i!==$head) $o['color']='#12355B';
            }
            $o['bold']=$i===$head||($i===$sub&&!$opening)||($opening&&$i===array_key_last($ids));
            ArtDirection::fitText($o);
            if ($o['fontSize']<($i===$head?44:26)) return 0;
            $trial['objects'][$i]=$o;
        }
        // Reuse only the existing separator lines, maintaining all text IDs and ordering.
        foreach ($rulesOnly as $j=>$i) {
            if (!empty($rules['plain'])||$j>=$n) { unset($trial['objects'][$i]);continue; }
            $trial['objects'][$i]['box']=$j===0?($opening?[667,90,2,520]:[72,196,1136,2]):
                ($opening?[710,89+$j*$step,498,2]:[552,222+$j*$step,642,2]);
        }
        $trial['objects']=array_values($trial['objects']);
        if (ArtDirection::inspect($trial)||self::regression($slide,$trial,$rules)) return 0;
        $slide=$trial;
        return count($positions)+count($rulesOnly)+count($badges);
    }

    private static function accent(array &$trial,array $rules): int
    {
        if (empty($rules['highlight'])) return 0;
        $targets=[];$numbers=[];
        foreach ($trial['objects'] as $o) if (($o['name']??'')==='heading') {
            preg_match_all('/\d+(?:\.\d+)?%?/u',$o['text'],$m);
            $numbers=$m[0];
        }
        foreach ($trial['objects'] as $i=>$o) {
            if ($o['kind']!=='text'||($o['name']??'')==='heading') continue;
            if (strcasecmp($o['color']??'',$rules['highlight'])===0) return 0;
            if (ArtDirection::contrast(ArtDirection::surfaceAt($trial,$i),$rules['highlight'])<4.5) continue;
            preg_match_all('/\d+(?:\.\d+)?%?/u',$o['text'],$m);
            $targets[$i]=array_intersect($numbers,$m[0])?($m[0]&&end($numbers)===end($m[0])?4:3):($o['text']===($rules['subheading']??'')?2:($m[0]?1:0));
        }
        if (!$targets||!max($targets)) return 0;
        $best=array_search(max($targets),$targets,true);
        $trial['objects'][$best]['color']=$rules['highlight'];
        return 1;
    }

    /** A short table stranded on one side can share a row with its conclusion.
     * Require a single two-column dataset, no illustrations, and an unambiguous summary. */
    private static function evidenceLayout(array &$slide,array $rules): int
    {
        if (($rules['intent']??'')!=='evidence'||empty($rules['white'])||empty($rules['subheading'])||
            !empty($rules['fixed_size'])||!empty($rules['fixed_column'])) return 0;
        $table=$head=$sub=$caption=null;
        $lines=[];$right=0;
        foreach ($slide['objects'] as $i=>$o) {
            [$x,$y,$w,$h]=$o['box'];
            $right=max($right,$x+$w);
            if ($o['kind']==='table'&&$table===null&&count($o['rows'])<=6&&count($o['rows'][0]??[])===2) {
                if ($w>720) return 0;
                $table=$i;
            } elseif ($o['kind']==='text') {
                if (($o['name']??'')==='heading'&&$head===null) $head=$i;
                elseif ($o['text']===$rules['subheading']&&$sub===null) $sub=$i;
                elseif ($caption===null) $caption=$i;
                else return 0;
            } elseif ($o['kind']==='shape'&&($o['geometry']??'rect')==='rect'&&!isset($o['points'])&&$w<=150&&$h<=14&&
                empty($o['source'])&&($o['name']??'')!=='配图') $lines[$i]=[$w,$h,$o['fill']??''];
            else return 0;
        }
        if ($right>950||$head===null||$sub===null||$table===null||count(array_unique($lines,SORT_REGULAR))>1) return 0;
        $trial=$slide;
        foreach ($lines as $i=>$_) unset($trial['objects'][$i]);
        $positions=[$head=>[68,60,1144,128,58],$sub=>[798,248,408,350,35]];
        if ($caption!==null) $positions[$caption]=[72,190,1112,48,26];
        foreach ($positions as $i=>$pos) {
            $o=$trial['objects'][$i];
            $o['box']=array_slice($pos,0,4);
            $o['fontSize']=$pos[4];$o['align']='left';
            ArtDirection::fitText($o);
            if ($o['fontSize']<($i===$head?42:24)) return 0;
            $trial['objects'][$i]=$o;
        }
        $trial['objects'][$table]['box']=[72,258,656,350];
        $trial['objects']=array_values($trial['objects']);
        if (ArtDirection::inspect($trial)||!Composition::dataFits($trial)||self::regression($slide,$trial,$rules)) return 0;
        $slide=$trial;
        return count($positions)+1+count($lines);
    }

    /** Projector legibility. Use existing boxes only and leave explicit type sizes alone. */
    private static function legibility(array &$slide,array $rules): int
    {
        if (empty($rules['intent'])||!empty($rules['fixed_size'])) return 0;
        $count=0;
        foreach ($slide['objects'] as $i=>$o) {
            $size=$o['fontSize']??28;
            if ($o['kind']==='text'&&$size<24&&($o['name']??'')!=='heading') {
                $o['fontSize']=24;
                ArtDirection::fitText($o);
            } elseif ($o['kind']==='table'&&$size<27&&!empty($o['rows'][0])) {
                $rows=$o['rows'];
                $room=$o['box'][2]/count($rows[0])-28;
                $limit=min(27,floor(($o['box'][3]/count($rows)-14)/1.45));
                foreach ($rows as $row) foreach ($row as $cell) {
                    if (str_contains((string)$cell,"\n")) continue 3;
                    $limit=min($limit,floor($room/max(1,.63*mb_strwidth((string)$cell))));
                }
                $o['fontSize']=(int)$limit;
            } else continue;
            if ($o['fontSize']>$size) { $slide['objects'][$i]=$o;++$count; }
        }
        return $count;
    }

    /** On a plain action list, remove only light rectangles behind dark text.
     * A drawing, chart or a picture overlapping the area vetoes removal. */
    private static function textPanel(array $slide,int $index): bool
    {
        $o=$slide['objects'][$index];
        if (($o['geometry']??'rect')!=='rect'||empty($o['fill'])||!empty($o['source'])||
            ArtDirection::contrast('#FFFFFF',$o['fill'])>1.5) return false;
        [$x,$y,$w,$h]=$o['box'];
        if ($w<300||$h<110) return false;
        $lines=0;
        foreach ($slide['objects'] as $i=>$item) {
            if ($i===$index) continue;
            [$a,$b,$c,$d]=$item['box'];
            if ($a>=$x+$w||$a+$c<=$x||$b>=$y+$h||$b+$d<=$y) continue;
            if ($i<$index||$item['kind']!=='text'||$a<$x||$b<$y||$a+$c>$x+$w||$b+$d>$y+$h||
                ArtDirection::contrast('#FFFFFF',$item['color']??'#16242A')<4.5) return false;
            ++$lines;
        }
        return $lines>=2;
    }

    /** Preserve all copy, order and user work. Do not recolor a heading on a dark panel. */
    public static function style(array &$slide,array $constraints): int
    {
        foreach ($slide['objects'] as $o) if (!empty($o['locked'])||!empty($o['manual_fields'])||!empty($o['group'])||!empty($o['rotation'])) return 0;
        $trial=$slide;
        $changed=DesignDirector::emptyAside($trial,$constraints);
        $changed+=DesignDirector::rescueLabels($trial,$constraints);
        $changed+=DesignDirector::captions($trial,$constraints);
        $changed+=DesignDirector::separateLabels($trial,$constraints);
        $changed+=empty($constraints['fixed_column'])?DesignDirector::balanceRow($trial):0;
        $changed+=self::evidenceLayout($trial,$constraints)?:self::spread($trial,$constraints);
        if (!$changed&&empty($constraints['fixed_column'])) $changed=self::expandColumn($trial);
        if (!empty($constraints['plain'])) {
            foreach ($trial['objects'] as $i=>$o) {
                if ($o['kind']!=='shape'||($o['name']??'')==='配图'||isset($o['points'])) continue;
                [$x,$y,$w,$h]=$o['box'];
                if (min($w,$h)<=6||(!empty($constraints['white'])&&($constraints['intent']??'')==='action'&&self::textPanel($trial,$i))) {
                    unset($trial['objects'][$i]);++$changed;
                }
            }
            $trial['objects']=array_values($trial['objects']);
        }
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
        // Reserve a specifically requested amber highlight for the named subject.
        // Use the existing table header palette when no matching callout is present.
        if (isset($constraints['amber_target'],$constraints['navy'])) {
            $accent=[];
            foreach ($trial['objects'] as $i=>$o) {
                if ($o['kind']==='text'&&($o['name']??'')!=='heading'&&str_starts_with(trim($o['text']),$constraints['amber_target'])&&
                    ArtDirection::contrast(ArtDirection::surfaceAt($trial,$i),'#995000')>=4.5) $accent[]=$i;
            }
            if ($accent) foreach ($trial['objects'] as $i=>$o) {
                if (in_array($i,$accent,true)&&($o['color']??'')!=='#995000') {
                    $trial['objects'][$i]['color']='#995000';++$changed;
                }
                if ($o['kind']!=='table'||empty($o['fill'])) continue;
                [$r,$g,$b]=array_map('hexdec',str_split(substr($o['fill'],1),2));
                if ($r>=200&&$g>=110&&$g<$r&&$b<100) {
                    $trial['objects'][$i]['fill']='#12355B';++$changed;
                }
            }
        }
        $changed+=DesignDirector::clearRules($trial);
        $changed+=self::legibility($trial,$constraints);
        $changed+=self::accent($trial,$constraints);
        if (!$changed) return 0;
        $changed+=StudioCheck::repair($trial,$constraints);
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
