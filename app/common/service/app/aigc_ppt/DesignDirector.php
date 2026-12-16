<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

/** Give the visual reviewer a common frame of reference across otherwise independent batches. */
final class DesignDirector
{
    public const DIRECT='按实际受众和任务定设计语言，选两个真正不同的构图方向，给出具体取舍。每页 pages 增加 family，从 focal、split、steps、matrix、comparison、evidence、illustration 中选。标题和网格要形成秩序，但不要把每页都做成同一种卡片。禁止在 reason 或 note 中直接引用内置字段名。';
    public const LAYOUT='director 指定本页的阅读任务、全稿已出现的版式与相邻页层级。按内容设计两个区别明显的候选布局，避免仅换颜色。构图要有明确的视觉主体，勿强塞卡片。标题、正文、图示要有层级，有意义的留白可保留，整页压在一个角落则必须调整。数据、素材、用户原话和 required_keys 优先。数据表和带标注的图示必须分区，不用表格覆盖图示。不要绘制没有内容的侧栏。text_fit 给出文案角色、目标字号以及在参考宽度下预估的最小高度。按实际分栏宽度重算行数。正文标题优先使用 director.body_heading 的边距、基线和字号，保留内容需要的变化。长标题优先给足横向空间；若需两行，按意群均衡断行，不能改动原文。';
    public const REVIEW='全稿缩略信息用于对照不同页面的节奏与层级，只评价截图中实际可见的页面。检查相邻页是否重复、标题是否换行生硬、主次是否清楚、图表是否有阅读空间。列表、分节和封面允许不同重心。图片顺序和文稿页码不同。只用 pages 中每张图的 page 指定重排页码，建议写清实际页码。输出意见时用「本页」「排版要求」等自然用语，不要透露输入字段名称或技术术语。';

    public static function map(array $c,array $out): array
    {
        $requested=[];
        foreach ((array)($out['pages']??[]) as $frame) {
            if (!is_array($frame)||!is_int($frame['page']??null)) continue;
            $family=$frame['family']??'';
            if (in_array($family,['focal','split','steps','matrix','comparison','evidence','illustration'],true)) $requested[$frame['page']]=$family;
        }
        $result=[];
        foreach ($c['plan'] as $i=>$page) {
            $n=$i+1;$task=WorkPlan::task($c,$n);
            // A model can suggest an image/data family even when there is no such medium.
            if (in_array($requested[$n]??'',['evidence','illustration'],true)) unset($requested[$n]);
            $result[$n]=!empty($page['rows'])?'evidence':(!empty($c['design']['scenes'][$n])?'illustration':
                ($requested[$n]??self::family($task['intent'])));
        }
        return $result;
    }

    private static function family(string $intent): string
    {
        return match($intent) {
            'action','sequence'=>'steps','comparison'=>'comparison','opening'=>'focal','evidence'=>'evidence',default=>'split'
        };
    }

    public static function instruction(array $c,int $n): array
    {
        $task=WorkPlan::task($c,$n);
        $family=$c['director'][$n]??self::family($task['intent']);
        if (isset($task['layout_updates'])&&!in_array($family,['evidence','illustration'],true)&&
            ($c['page_tasks'][$n-1]['intent']??'')!==$task['intent']) $family=self::family($task['intent']);
        $map=$c['rhythm']??[];
        $neighbors=[];
        foreach ([$n-2,$n-1,$n+1,$n+2] as $id) if (isset($map[$id])) $neighbors[$id]=$map[$id];
        $focus=match($family) {
            'steps'=>'行动或教学步骤按先后排列，动词清楚、行距充足，避免大块底板。',
            'comparison'=>'对照项共享基线、尺度和阅读顺序，差异突出，避免平均切成几张卡片。',
            'matrix'=>'按行列建立关联，保持相同语义对齐，避免密集边框。',
            'evidence'=>'以原生数据对象为中心，预留长标签空间。结论解释证据，不重复数字。',
            'illustration'=>'图像承担叙事，文字让开主体，不要在图位叠加冗余图形。',
            'focal'=>'只突出最值得记住的一句话，以尺度和空间区分证据与结论。',
            default=>'依据内容长短组织不等宽区域，保持视觉重心和对齐关系。'
        };
        if ($task['intent']==='opening'&&!in_array($family,['illustration','evidence'],true)&&empty($task['layout_updates'])) {
            $focus.='开场不套用正文标题栏。若题材有具体意象，一稿用少量可编辑轮廓或负空间表现它，另一稿让文字成为主视觉。没有可信的意象时以字形、尺度与留白构图。禁止把装饰画成没有来源的数据。';
        }
        $advice=['family'=>$family,'focus'=>$focus,'neighbors'=>$neighbors,'requested_style'=>$task['layout_updates']??[]];
        // Select a peer by page distance, not worker completion order. Never use a cover as the body grid.
        if ($task['intent']!=='opening'&&empty($task['layout_updates'])) {
            $distance=PHP_INT_MAX;
            $peer=null;
            foreach ($map as $id=>$profile) {
                $delta=abs($n-$id);
                if (!$delta||$delta>$distance||($delta===$distance&&$id>$peer)||empty($profile['heading'])) continue;
                $source=WorkPlan::task($c,(int)$id);
                if ($source['intent']==='opening'||!empty($source['layout_updates'])) continue;
                $peer=$id;
                $distance=$delta;
                $advice['body_heading']=$profile['heading'];
            }
        }
        return $advice;
    }

    public static function textFit(array $page,array $refs,array $rules): array
    {
        $fit=[];
        $copy=CreativeDirection::copy($page);
        foreach ($refs as $id=>$key) {
            $role=match($key) {'title'=>'title','summary'=>'summary',default=>'body'};
            $size=match($role) {
                'title'=>($rules['intent']??'')==='opening'?72:($rules['body_heading']['size']??52),
                'summary'=>32,default=>28
            };
            $width=$role==='title'?1136:(!empty($page['rows'])?424:544);
            $extent=ArtDirection::textExtent($copy[$key],$size,$width);
            $fit[$id]=['role'=>$role,'size'=>$size,'width'=>$width,'min_height'=>$extent['height'],'natural_width'=>$extent['width']];
        }
        return $fit;
    }

    /**
     * Rebalance a generated row only when identical pale panels clearly contain
     * groups of copy and one or more siblings have been left completely empty.
     * Refuse diagrams, full-bleed art, mixed shapes or intersecting content.
     */
    public static function balanceRow(array &$slide): int
    {
        $panels=[];$groups=[];$key=null;
        foreach ($slide['objects'] as $i=>$o) {
            if (!empty($o['locked'])||!empty($o['manual_fields'])||!empty($o['rotation'])||
                !empty($o['group'])||!empty($o['source'])||isset($o['points'])) return 0;
            if ($o['kind']==='text') continue;
            [$x,$y,$w,$h]=$o['box'];
            if ($o['kind']!=='shape'||($o['name']??'')==='配图'||($o['geometry']??'rect')!=='rect') return 0;
            if (min($w,$h)<=6) continue;
            if ($w<220||$h<100||empty($o['fill'])||ArtDirection::contrast('#FFFFFF',$o['fill'])>1.6) return 0;
            $spec=[$y,$w,$h,$o['fill'],$o['radius']??0,$o['opacity']??100];
            if ($key!==null&&$spec!==$key) return 0;
            $key=$spec;
            $panels[$i]=$x;
        }
        if (count($panels)<3) return 0;
        asort($panels,SORT_NUMERIC);
        [$y,$w,$h]=$key;
        $end=0;
        foreach ($panels as $i=>$x) {
            if ($x<$end) return 0;
            $end=$x+$w;
            foreach ($slide['objects'] as $j=>$o) {
                if (isset($panels[$j])) continue;
                [$a,$b,$c,$e]=$o['box'];
                if ($b>=$y+$h||$b+$e<=$y) continue;
                if ($o['kind']!=='text') return 0;
                if ($a>=$end||$a+$c<=$x) continue;
                if ($j<$i||$a<$x||$a+$c>$end||$b<$y||$b+$e>$y+$h) return 0;
                $groups[$i][]=$j;
            }
        }
        $grouped=array_merge(...array_values($groups));
        foreach ($slide['objects'] as $j=>$o) {
            if ($o['kind']!=='text'||in_array($j,$grouped,true)) continue;
            [$a,$b,$c,$e]=$o['box'];
            if ($b<$y+$h&&$b+$e>$y) return 0;
        }
        $n=count($groups);
        if ($n<2||$n===count($panels)) return 0;
        $start=reset($panels);
        $gap=(end($panels)-$start-$w*(count($panels)-1))/(count($panels)-1);
        $width=(int)floor(($end-$start-$gap*($n-1))/$n);
        $trial=$slide;$col=0;
        foreach ($panels as $i=>$x) {
            if (!isset($groups[$i])) { unset($trial['objects'][$i]);continue; }
            $delta=(int)round($start+$col++*($width+$gap)-$x);
            foreach ([$i,...$groups[$i]] as $j) {
                $trial['objects'][$j]['box'][0]+=$delta;
                $trial['objects'][$j]['box'][2]+=$width-$w;
            }
        }
        $trial['objects']=array_values($trial['objects']);
        if (DesignReview::regression($slide,$trial)) return 0;
        $slide=$trial;
        return count($panels);
    }

    /** Only flatten an empty sidebar on a plain generated text slide. */
    public static function emptyAside(array &$slide,array $rules): int
    {
        if (empty($rules['white'])||!empty($rules['fixed_column'])||!empty($rules['fixed_size'])) return 0;
        $line=$panel=null;$right=0;$lines=0;
        foreach ($slide['objects'] as $i=>$o) {
            if (isset($o['points'])||!empty($o['source'])||!empty($o['manual_fields'])||!empty($o['locked'])||
                !empty($o['rotation'])||!empty($o['group'])||($o['name']??'')==='配图') return 0;
            [$x,$y,$w,$h]=$o['box'];
            if ($o['kind']==='text') {
                $right=max($right,$x+$w);++$lines;continue;
            }
            if ($o['kind']!=='shape'||($o['geometry']??'rect')!=='rect'||$x<650||empty($o['fill'])||
                ArtDirection::contrast('#FFFFFF',$o['fill'])>1.55) return 0;
            if ($line===null&&$w<=6&&$h>=350) $line=$i;
            elseif ($panel===null&&$w>=220&&$h>=32&&$h<110) $panel=$i;
            else return 0;
        }
        if ($lines<4||$line===null||$panel===null) return 0;
        [$x,$y]=$slide['objects'][$line]['box'];
        [$a,$b]=$slide['objects'][$panel]['box'];
        if ($right>$x||$a<$x||$a-$x>100||abs($b-$y)>24) return 0;
        unset($slide['objects'][$panel],$slide['objects'][$line]);
        $slide['objects']=array_values($slide['objects']);
        return 2;
    }

    /** Move a group of unreadable bubble labels into an unused horizontal band. */
    public static function rescueLabels(array &$slide,array $rules): int
    {
        if (empty($rules['intent'])||!empty($rules['fixed_size'])||!empty($rules['fixed_column'])) return 0;
        $pairs=[];$skip=[];$tiny=0;
        foreach ($slide['objects'] as $i=>$o) {
            if (!empty($o['manual_fields'])||!empty($o['locked'])||!empty($o['rotation'])||!empty($o['group'])) return 0;
            if ($o['kind']!=='text'||($o['name']??'')==='heading'||mb_strlen($o['text'])<4) continue;
            $back=$slide['objects'][$i-1]??[];
            if (($back['geometry']??'')!=='ellipse'||!empty($back['source'])||($back['name']??'')==='配图') continue;
            [$x,$y,$w,$h]=$back['box'];[$a,$b,$c,$d]=$o['box'];
            if ($w>180||$h>180||$a<$x||$b<$y||$a+$c>$x+$w||$b+$d>$y+$h) continue;
            if (($o['fontSize']??28)<18) ++$tiny;
            $pairs[$i]=$x;$skip[$i-1]=$skip[$i]=true;
        }
        $n=count($pairs);
        if ($tiny<2||$n<2||$n>4) return 0;
        $occupied=[];
        foreach ($slide['objects'] as $i=>$o) {
            if (isset($skip[$i])) continue;
            [, $y,$w,$h]=$o['box'];
            if ($i===0&&$w>=1279&&$h>=719&&$o['kind']==='shape') continue;
            $occupied[]=[$y,$y+$h];
        }
        sort($occupied);
        $start=40;$space=0;$row=0;
        foreach ([...$occupied,[680,680]] as [$y,$end]) {
            if ($y-$start>$space) { $space=$y-$start;$row=$start; }
            $start=max($start,$end);
        }
        if ($space<112) return 0;
        $trial=$slide;
        $step=(int)floor(1176/$n);$y=$row+floor(($space-88)/2);
        $ink=ArtDirection::ink($slide['background']??'#FFFFFF');
        asort($pairs,SORT_NUMERIC);
        foreach (array_keys($pairs) as $k=>$i) {
            $x=64+$step*$k;
            $o=$trial['objects'][$i];$o['box']=[$x+32,$y,$step-56,88];$o['align']='left';
            $o['fontSize']=30;ArtDirection::fitText($o);
            if ($o['fontSize']<24) return 0;
            if (ArtDirection::contrast($slide['background']??'#FFFFFF',$o['color']??$ink)<4.5) $o['color']=$ink;
            $trial['objects'][$i]=$o;
            $trial['objects'][$i-1]['box']=[$x,$y+8,16,16];
            $trial['objects'][$i-1]['fill']=$o['color']??$ink;
        }
        if (ArtDirection::inspect($trial)||DesignReview::regression($slide,$trial,$rules)) return 0;
        $slide=$trial;
        return 2*$n;
    }

    /** Give the captions of a single wide illustration a distinct reading band. */
    public static function captions(array &$slide,array $rules): int
    {
        if (!empty($rules['fixed_size'])||!empty($rules['fixed_column'])||empty($rules['intent'])) return 0;
        $art=null;$labels=[];$top=0;$small=0;
        foreach ($slide['objects'] as $i=>$o) {
            [$x,$y,$w,$h]=$o['box'];
            if (!empty($o['locked'])||!empty($o['manual_fields'])||!empty($o['rotation'])||!empty($o['group'])||
                !empty($o['source'])||($o['name']??'')==='配图') return 0;
            if ($o['kind']==='shape') {
                if (!$i&&$w>=1279&&$h>=719&&!isset($o['points'])) continue;
                if ($art!==null||empty($o['points'])||$w<900||$h<160) return 0;
                $art=$i;continue;
            }
            if ($o['kind']!=='text') return 0;
            if ($y<200&&$w>=480) { $top=max($top,$y+$h);continue; }
            if ($w>360||$y<200||mb_strwidth($o['text'])>36||str_contains($o['text'],"\n")) return 0;
            if (($o['fontSize']??28)<22) ++$small;
            $labels[$i]=$x;
        }
        $n=count($labels);
        if ($art===null||$n<3||$n>5||$small<2||$top<30||$top>290) return 0;
        asort($labels,SORT_NUMERIC);
        $trial=$slide;
        $start=max($top+24,min(300,$slide['objects'][$art]['box'][1]));
        $trial['objects'][$art]['box']=[64,$start,1152,548-$start];
        $step=(int)floor(1172/$n);
        foreach (array_keys($labels) as $k=>$idx) {
            if (abs($labels[$idx]-(64+$step*$k))>$step*.45) return 0;
            $item=$slide['objects'][$idx];
            $item['box']=[64+$step*$k,574,$step-20,104];
            $item['fontSize']=26;
            ArtDirection::fitText($item);
            if ($item['fontSize']<23) return 0;
            $trial['objects'][$idx]=$item;
        }
        if (ArtDirection::inspect($trial)||DesignReview::regression($slide,$trial,$rules)) return 0;
        $slide=$trial;
        return $n+1;
    }

    /** Cut hairlines around text before rasterization. Only generated, ungrouped rectangles qualify. */
    public static function clearRules(array &$slide,bool $detectOnly=false): int
    {
        $result=[];$cuts=0;
        foreach ($slide['objects'] as $o) {
            if (!empty($o['locked'])||!empty($o['manual_fields'])||!empty($o['rotation'])||!empty($o['group'])) return 0;
            [$x,$y,$w,$h]=$o['box'];
            // Project a horizontal stroke onto the same axis as a vertical one.
            $horizontal=$h<=5&&$w>=90;
            if ($horizontal) [$x,$y,$w,$h]=[$y,$x,$h,$w];
            if ($o['kind']!=='shape'||$w>5||$h<90||!empty($o['source'])||isset($o['points'])||
                ($o['name']??'')==='配图'||($o['geometry']??'rect')!=='rect') {
                $result[]=$o;continue;
            }
            $segments=[[$y,$y+$h]];
            foreach ($slide['objects'] as $text) {
                if ($text['kind']!=='text') continue;
                [$a,$b,$c,$d]=$text['box'];
                if ($horizontal) [$a,$b,$c,$d]=[$b,$a,$d,$c];
                if ($x<=$a+4||$x+$w>=$a+$c-4||$b>=$y+$h||$b+$d<=$y) continue;
                if ($detectOnly) return 1;
                $next=[];
                foreach ($segments as [$top,$bottom]) {
                    if ($top>=$b+$d||$bottom<=$b) { $next[]=[$top,$bottom];continue; }
                    if ($b-$top>=20) $next[]=[$top,$b-8];
                    if ($bottom-$b-$d>=20) $next[]=[$b+$d+8,$bottom];
                    ++$cuts;
                }
                $segments=$next;
            }
            foreach ($segments as $k=>[$top,$bottom]) {
                $part=$o;
                if ($k) $part['object_id']=Deck::id();
                $part['box']=$horizontal?[$top,$x,$bottom-$top,$w]:[$x,$top,$w,$bottom-$top];
                $result[]=$part;
            }
        }
        if (!$cuts||count($result)>48) return 0;
        $slide['objects']=$result;
        return $cuts;
    }

    /** Small, labelled diagrams can be hidden by a data object without any text boxes intersecting. */
    public static function coveredDiagram(array $slide): bool
    {
        foreach ($slide['objects'] as $i=>$o) {
            if (!in_array($o['kind'],['table','chart'],true)) continue;
            [$x,$y,$w,$h]=$o['box'];
            foreach (array_slice($slide['objects'],0,$i) as $shape) {
                if ($shape['kind']!=='shape'||isset($shape['points'])) continue;
                [$a,$b,$c,$d]=$shape['box'];
                if (min($c,$d)<64||$c>280||$d>360||$c>=$w) continue;
                $area=max(0,min($x+$w,$a+$c)-max($x,$a))*max(0,min($y+$h,$b+$d)-max($y,$b));
                if ($area<$c*$d*.22) continue;
                foreach ($slide['objects'] as $label) {
                    if ($label['kind']!=='text') continue;
                    [$l,$t,$u]=$label['box'];
                    if ($t>=$b+$d-2&&$t<=$b+$d+40&&$u<=$c*1.5&&abs(($l+$u/2)-($a+$c/2))<$c*.3) return true;
                }
            }
        }
        return false;
    }

    /** Bounding boxes alone are not solid text surfaces for paths and other silhouettes.
     * Use a nearby free strip on the same axis, keeping every layer editable. */
    public static function separateLabels(array &$slide,array $rules): int
    {
        if (empty($rules['intent'])||!empty($rules['fixed_column'])) return 0;
        foreach ($slide['objects'] as $o) {
            if (!empty($o['locked'])||!empty($o['manual_fields'])||!empty($o['rotation'])||!empty($o['group'])) return 0;
        }
        $changed=0;
        foreach ($slide['objects'] as $i=>$label) {
            if ($label['kind']!=='text') continue;
            [$x,$y,$w,$h]=$label['box'];
            $target=null;
            foreach (array_slice($slide['objects'],0,$i) as $shape) {
                if ($shape['kind']!=='shape'||(!isset($shape['points'])&&!isset($shape['geometry']))||
                    ($shape['opacity']??100)<90||!empty($shape['source'])) continue;
                [$a,$b,$c,$d]=$shape['box'];
                if ($c<200||$d<120||min($x+$w,$a+$c)-max($x,$a)<min($c,$w)*.25||
                    min($y+$h,$b+$d)-max($y,$b)<min($d,$h)*.25) continue;
                $fill=$shape['fill']??'#dddddd';
                if (ArtDirection::contrast($fill,$slide['background'])<1.6) continue;
                // Keep a label fully inside the safe centre of a simple ellipse.
                if (($shape['geometry']??'')==='ellipse'&&$x>=$a+.16*$c&&$x+$w<=$a+.84*$c&&$y>=$b+.16*$d&&$y+$h<=$b+.84*$d) continue;
                $target=[$b-$h-14,$b+$d+14];
            }
            if (!$target) continue;
            foreach ($target as $top) {
                if ($top<20||$top+$h>700) continue;
                foreach ($slide['objects'] as $j=>$other) {
                    if ($i===$j) continue;
                    [$a,$b,$c,$d]=$other['box'];
                    if ($a+$c<=$x||$a>=$x+$w||$b+$d<=$top-6||$b>=$top+$h+6) continue;
                    if ($j<$i&&$other['kind']==='shape'&&!isset($other['points'])&&!isset($other['geometry'])&&
                        ($other['name']??'')!=='配图'&&$a<=$x&&$b<=$top&&$a+$c>=$x+$w&&$b+$d>=$top+$h) continue;
                    continue 2;
                }
                $trial=$slide;
                $trial['objects'][$i]['box'][1]=$top;
                $color=ArtDirection::surfaceAt($trial,$i);
                if (ArtDirection::contrast($color,$label['color']??'#172021')<4.5) {
                    $trial['objects'][$i]['color']=ArtDirection::ink($color);
                }
                if (array_diff(ArtDirection::inspect($trial),ArtDirection::inspect($slide))) continue;
                $slide=$trial;++$changed;
                break;
            }
        }
        return $changed;
    }

    /** A retained step graphic on a two-line slide must not suggest missing content.
     * Only match an isolated spine and aligned markers between two text bands. */
    public static function emptySteps(array $slide): array
    {
        $nodes=$dots=$text=[];
        $line=null;
        foreach ($slide['objects'] as $i=>$o) {
            [$x,$y,$w,$h]=$o['box'];
            if ($o['kind']==='text') { $text[]=$o;continue; }
            if ($o['kind']!=='shape'||isset($o['points'])||!empty($o['name'])||!empty($o['source'])||!empty($o['rotation'])) return [];
            if (($o['geometry']??'')==='ellipse'&&$w<=32&&$h<=32) {
                $dots[]=[$x+$w/2,$y+$h/2];
            } elseif (($o['geometry']??'rect')==='rect') {
                if ($w>=900&&$y>=560) continue;
                if ($line||$w>8||$h<250) return [];
                $line=[$x+$w/2,$y,$y+$h];
            } else return [];
            $nodes[]=$i;
        }
        if (!$line||count($dots)<3||count($text)!==2||max(array_column($dots,1))-min(array_column($dots,1))<160) return [];
        foreach ($dots as [$x,$y]) if (abs($x-$line[0])>5||$y<$line[1]-16||$y>$line[2]+16) return [];
        foreach ($text as $o) {
            [, $y,,$h]=$o['box'];
            if (($o['name']??'')==='heading'?$y+$h>$line[1]:$y<$line[2]) return [];
        }
        return $nodes;
    }

    /** Keep axis markers, paths and labels in register when captions are too small. */
    private static function enlargeCaptions(array &$slide,array $rules): int
    {
        $bottom=0;$centers=[];$row=null;$small=0;
        foreach ($slide['objects'] as $i=>$o) {
            foreach (['locked','manual_fields','source','rotation','group'] as $key) if (!empty($o[$key])) return 0;
            [$x,$y,$w,$h]=$o['box'];
            if ($o['kind']==='shape') {
                if (($o['name']??'')==='配图') return 0;
                $bottom=max($bottom,$y+$h);continue;
            }
            if ($o['kind']!=='text') return 0;
            if ($y+$h<=240) continue;
            if (($o['align']??'')!=='center'||($o['name']??'')==='heading'||$w>340||$y<300||
                abs($y-($row??$y))>10||mb_strwidth($o['text'])>28) return 0;
            $row??=$y;
            $centers[$i]=(int)round($x+$w/2);
            if (($o['fontSize']??28)<23) ++$small;
        }
        if ($small<2||count($centers)>5||$bottom<240||abs($bottom-$row)>75) return 0;
        asort($centers,SORT_NUMERIC);
        $xs=array_values($centers);
        $size=min(32,(int)floor(max(array_column($slide['objects'],'fontSize')?:[0])/1.65));
        $top=max($bottom+20,$row);
        if ($top>574) return 0;
        $trial=$slide;
        foreach (array_keys($centers) as $k=>$i) {
            $center=$xs[$k];
            $half=(int)min(176,$center-44,1236-$center,($center-($xs[$k-1]??-500))/2-14,(($xs[$k+1]??1780)-$center)/2-14);
            $o=$slide['objects'][$i];
            if (2*$half<$o['box'][2]||$o['box'][3]>100) return 0;
            $o['box']=[$center-$half,$top,2*$half,100];
            $o['fontSize']=max($size,$o['fontSize']??28);
            ArtDirection::fitText($o);
            if ($o['fontSize']<max(26,$slide['objects'][$i]['fontSize']??28)) return 0;
            $trial['objects'][$i]=$o;
        }
        if (DesignReview::signals($trial,$rules)||DesignReview::rank([$slide,$trial],$rules,0)!==1) return 0;
        $slide=$trial;
        return count($centers);
    }

    /** A short, ordered series can use a full-width reading band. Keep meaningful diagrams and every user edit. */
    /** Expand a sparse timeline or action list without rasterizing, changing words or
     * removing graphical marks. Only a plain spine, short rules and one-to-one labels
     * are eligible. A comparison chart, custom design or hand edit stays intact. */
    private static function readingFlow(array &$slide,array $page,array $rules): int
    {
        $blocks=count($page['blocks']??[]);
        if ($blocks<3||$blocks>5||empty($page['summary'])) return 0;
        if (!array_intersect(DesignReview::signals($slide,$rules),
            ['多处正文过小','内容全部集中在上半页','主次文字都偏小','文字层级接近'])) return 0;
        $pending=CreativeDirection::copy($page);
        $slots=$dots=$lines=$spines=[];
        foreach ($slide['objects'] as $i=>$o) {
            foreach (['locked','manual_fields','source','rotation','group','points'] as $key) if (!empty($o[$key])) return 0;
            if ($o['kind']==='text') {
                $key=array_search($o['text'],$pending,true);
                if ($key===false||($key==='title'&&($o['name']??'')!=='heading')) return 0;
                $slots[$key]=$i;
                unset($pending[$key]);
                continue;
            }
            if ($o['kind']!=='shape'||!empty($o['name'])||!empty($o['text'])) return 0;
            [$x,$y,$w,$h]=$o['box'];
            if (($o['geometry']??'')==='ellipse'&&$w===$h&&$w<=32) $dots[$i]=[$x+$w/2,$y+$h/2];
            elseif (($o['geometry']??'rect')!=='rect') return 0;
            elseif ($w<=6&&$h>=70) $spines[]=$i;
            elseif ($h<=6&&$w>=420) $lines[]=$i;
            else return 0;
        }
        $sequence=$rules['intent']==='sequence';
        if ($pending||count($slots)!==$blocks+2||!isset($slots['title'],$slots['summary'])) return 0;
        if ($sequence) {
            // Markers denote either each step, or the transitions between two steps.
            if (count($lines)!==1||$spines||!in_array(count($dots),[$blocks,$blocks-1],true)) return 0;
        } elseif (count($spines)!==1||count($dots)!==$blocks||!in_array(count($lines),[0,1,2,$blocks],true)) return 0;
        $alignment=array_column($dots,$sequence?1:0);
        $axis=array_column($dots,$sequence?0:1);
        if (max($alignment)-min($alignment)>12||count(array_unique($axis))!==count($dots)) return 0;
        $trial=$slide;
        $items=&$trial['objects'];
        $pitch=(int)floor(($sequence?1140:552)/$blocks);
        $step=$sequence?0:1;
        uasort($dots,static fn($a,$b)=>$a[$step]<=>$b[$step]);
        foreach (array_keys($dots) as $k=>$i) {
            $d=$items[$i]['box'][2];
            $center=$sequence?70+($k+(count($dots)===$blocks?.5:1))*$pitch:84+($k+.5)*$pitch;
            $items[$i]['box']=$sequence?[(int)($center-$d/2),324-intdiv($d,2),$d,$d]:
                [540-intdiv($d,2),(int)($center-$d/2),$d,$d];
        }
        foreach ($spines as $i) $items[$i]['box']=[539,84,2,552];
        foreach ($lines as $k=>$i) {
            $items[$i]['box']=$sequence?[70,323,1140,2]:
                (count($lines)===$blocks?[582,84+($k+1)*$pitch,624,1]:[72,($k?600:112),380,2]);
        }
        $items[$slots['title']]['box']=$sequence?[70,58,1140,112]:[72,126,438,272];
        $items[$slots['summary']]['box']=$sequence?[72,184,1136,84]:[74,408,404,172];
        foreach ($slots as $key=>$i) {
            $o=$items[$i];
            $o['align']='left';
            if ($key==='title') {
                $o['fontSize']=$sequence?64:56;
                $o['bold']=true;
            } elseif ($key==='summary') {
                $o['fontSize']=$sequence?33:29;
            } else {
                $k=(int)substr($key,1)-1;
                $o['box']=$sequence?[82+$pitch*$k,382,$pitch-24,204]:[582,100+$pitch*$k,624,$pitch-32];
                $o['align']=$sequence?'center':'left';
                $o['fontSize']=$sequence?34:36;
            }
            ArtDirection::fitText($o);
            if ($o['fontSize']<($key==='title'?42:25)) return 0;
            if (!$sequence&&str_starts_with($key,'b')) ArtDirection::centerLabel($o);
            $items[$i]=$o;
        }
        unset($items);
        StudioCheck::repair($trial,$rules);
        if (DesignReview::signals($trial,$rules)||DesignReview::rank([$slide,$trial],$rules,0)!==1) return 0;
        $slide=$trial;
        return count($trial['objects']);
    }

    private static function sequenceBand(array &$slide,array $page,array $rules): int
    {
        if (count($page['blocks']??[])!==3||empty($page['summary'])) return 0;
        $risks=DesignReview::signals($slide,$rules);
        if (!array_intersect($risks,['多处正文过小','主要信息占用空间过小','内容全部集中在上半页'])) return 0;
        $pending=CreativeDirection::copy($page);
        $marks=$lines=[];
        foreach ($slide['objects'] as $o) {
            foreach (['locked','manual_fields','source','rotation','group'] as $key) if (!empty($o[$key])) return 0;
            if (!empty($o['points'])&&$o['points']!==[0,0,100,0,100,100,0,100]) return 0;
            if ($o['kind']==='shape'&&empty($o['name'])&&empty($o['text'])) {
                $marks[]=$o;
                continue;
            }
            if ($o['kind']!=='text'||($key=array_search($o['text'],$pending,true))===false) return 0;
            $lines[$key]=$o;
            unset($pending[$key]);
        }
        if ($pending||($lines['title']['name']??'')!=='heading'||count($marks)>3) return 0;
        $tiles=count($marks)===3;
        if ($tiles) {
            // Each disk must enclose exactly the corresponding caption. A Venn diagram is not decoration.
            usort($marks,static fn($a,$b)=>$a['box'][0]<=>$b['box'][0]);
            $right=0;
            foreach ($marks as $i=>$shape) {
                [$x,$y,$w,$h]=$shape['box'];
                [$l,$t,$u,$v]=$lines['b'.($i+1)]['box'];
                if (($shape['geometry']??'')!=='ellipse'||abs($w-$h)>1||$w<140||$x<$right||
                    abs($x+$w/2-$l-$u/2)>$w*.15||abs($y+$h/2-$t-$v/2)>$h*.18) return 0;
                $right=$x+$w;
                $marks[$i]['box']=[70+$i*390,250,360,360];
            }
        } else {
            foreach ($marks as $i=>$shape) {
                [$x,$y,$w,$h]=$shape['box'];
                if (($shape['geometry']??'rect')==='ellipse'&&max($w,$h)<=56&&$y<180) {
                    $marks[$i]['box']=[72,78,24,24];
                } elseif (($shape['geometry']??'rect')==='rect'&&$w<=112&&$h>=180&&$x>=450) {
                    $marks[$i]['box']=[72,224,1136,3];
                } else return 0;
            }
            if (count($marks)>1&&($marks[0]['geometry']??'rect')===($marks[1]['geometry']??'rect')) return 0;
        }
        $trial=$slide;
        $trial['objects']=$marks;
        foreach (array_keys(CreativeDirection::copy($page)) as $i=>$key) {
            $o=$lines[$key];
            $o['align']=$tiles?'center':'left';
            $o['box']=match ($i) {
                0=>[124,48,1032,86],1=>[126,148,1028,64],
                default=>$tiles?[108+390*($i-2),348,284,164]:[124,256+128*($i-2),1032,104]
            };
            $o['fontSize']=match ($i) {0=>56,1=>31,default=>$tiles?31:40};
            ArtDirection::fitText($o);
            if ($o['fontSize']<($i===0?42:27)) return 0;
            $trial['objects'][]=$o;
        }
        StudioCheck::repair($trial,$rules);
        if (DesignReview::signals($trial,$rules)||DesignReview::rank([$slide,$trial],$rules,0)!==1) return 0;
        $slide=$trial;
        return count($trial['objects']);
    }

    /** Last-resort reading layout for generated text and simple decoration only.
     * Keep the approved order, text object identities, notes, palette and heading. */
    public static function rescueCopy(array &$slide,array $page,array $rules): int
    {
        if (!isset($page['title'],$page['summary'])||!empty($page['rows'])||!empty($rules['fixed_size'])||!empty($rules['fixed_column'])||
            !empty($rules['requested_style'])||!in_array($rules['intent']??'', ['statement','comparison','action','sequence'],true)) return 0;
        if (in_array($rules['intent'],['action','sequence'],true)&&($flow=self::readingFlow($slide,$page,$rules))) return $flow;
        if ($rules['intent']==='sequence') return self::sequenceBand($slide,$page,$rules);
        if (empty($page['blocks'])&&($rules['intent']??'')==='action'&&($steps=self::emptySteps($slide))) {
            $trial=$slide;
            foreach ($slide['objects'] as $i=>$o) {
                if (!empty($o['locked'])||!empty($o['manual_fields'])||!empty($o['rotation'])||!empty($o['group'])||!empty($o['source'])) return 0;
                if (in_array($i,$steps,true)) unset($trial['objects'][$i]);
                if ($o['kind']!=='text') continue;
                if (($o['name']??'')==='heading') {
                    if ($o['text']!==$page['title']||$o['box'][1]+$o['box'][3]>200) return 0;
                    $o['box']=[72,236,1136,200];$o['align']='center';$o['fontSize']=88;
                    ArtDirection::fitText($o);
                    if ($o['fontSize']<56) return 0;
                    $trial['objects'][$i]=$o;
                } elseif ($o['text']!==$page['summary']||$o['box'][1]<480) return 0;
            }
            $trial['objects']=array_values($trial['objects']);
            if (DesignReview::signals($trial,$rules)||DesignReview::rank([$slide,$trial],$rules,0)!==1) return 0;
            $slide=$trial;
            return count($steps)+1;
        }
        $signals=DesignReview::signals($slide,$rules);
        if (!array_intersect($signals,['多处正文过小','主要信息占用空间过小','内容全部集中在上半页','大面积色块缺少内容'])) return 0;
        if ($n=self::enlargeCaptions($slide,$rules)) return $n;
        $pending=CreativeDirection::copy($page);
        $items=[];$marks=0;
        foreach ($slide['objects'] as $o) {
            foreach (['locked','manual_fields','source','points','rotation','group'] as $key) if (!empty($o[$key])) return 0;
            if ($o['kind']==='shape'&&empty($o['name'])&&empty($o['text'])) {
                if (++$marks>6) return 0;
                [,,$w,$h]=$o['box'];
                // Retain diagrams, large backgrounds and non-uniform bars.
                if (($o['geometry']??'rect')==='rect'&&min($w,$h)>12&&($w<420||$w*$h>1280*720*.4)) return 0;
                if (!in_array($o['geometry']??'rect',['rect','ellipse'],true)) return 0;
                if (($o['geometry']??'')==='ellipse'&&(max($w,$h)>40||$w!==$h)) return 0;
                continue;
            }
            if ($o['kind']!=='text') return 0;
            $key=array_search($o['text'],$pending,true);
            if ($key===false) return 0;
            $items[$key]=$o;
            unset($pending[$key]);
        }
        $n=count($items)-2;
        if ($pending||$n<2||$n>5||!isset($items['title'],$items['summary'])||($items['title']['name']??'')!=='heading') return 0;
        $trial=$slide;$trial['objects']=[];
        $step=(int)floor(462/$n);
        foreach (array_keys(CreativeDirection::copy($page)) as $i=>$key) {
            $o=$items[$key];
            $o['align']='left';
            $o['box']=match($i) {
                0=>[72,62,1136,106],1=>[74,224,422,340],default=>[564,202+($i-2)*$step,636,$step-20]
            };
            if ($n===2&&$i) $o['box']=$i===1?[74,212,1110,118]:[74+($i-2)*578,380,528,240];
            $o['fontSize']=match($i) {0=>64,1=>42,default=>34};
            if ($i<2) $o['bold']=true;
            ArtDirection::fitText($o);
            if ($o['fontSize']<($i===0?46:26)) return 0;
            $trial['objects'][]=$o;
        }
        StudioCheck::repair($trial,$rules);
        if (DesignReview::signals($trial,$rules)||DesignReview::rank([$slide,$trial],$rules,0)!==1) return 0;
        $slide=$trial;
        return count($items);
    }

    public static function profile(array $s): array
    {
        $heading=null;$title=0;$body=[];$columns=[];$media=[];$right=$bottom=0;$left=1280;$top=720;
        foreach ($s['objects'] as $o) {
            if ($o['kind']==='shape'&&($o['name']??'')!=='配图') continue;
            [$x,$y,$w,$h]=$o['box'];
            if ($o['kind']==='text') {
                $size=$o['fontSize']??28;
                $span=min($w,max($size,mb_strwidth($o['text'])*.59*$size));
                $x+=($w-$span)*match($o['align']??'left') {'right'=>1,'center'=>.5,default=>0};
                $w=$span;
                if (($o['name']??'')==='heading') {
                    $title=$size;
                    if (($o['align']??'left')==='left'&&$y>=24&&$y<=100&&$x>=36&&$x<=120&&$size>=42&&$size<=64) {
                        $heading=['x'=>(int)$x,'y'=>(int)$y,'size'=>(int)$size,'font'=>$o['font']??'Microsoft YaHei'];
                    }
                }
                else { $body[]=$size;$columns[]=(int)floor($x/256); }
            } else $media[]=$o['kind'];
            $left=min($left,$x);$right=max($right,$x+$w);$top=min($top,$y);$bottom=max($bottom,$y+$h);
        }
        sort($body);sort($columns);
        $shape=($media[0]??(count(array_unique($columns))>1?'columns':'stack')).'-'.min(5,count($body));
        return ['layout'=>$shape,'heading'=>$heading,'title'=>$title,'body'=>$body[intdiv(count($body),2)]??0,
            'width'=>(int)round(max(0,$right-$left)/12.8),'height'=>(int)round(max(0,$bottom-$top)/7.2),
            'background'=>strtolower($s['background']??'#ffffff')];
    }

    /** An aesthetic preference only breaks structural ties. It is never an editing authorization. */
    public static function penalty(array $s,array $rules): int
    {
        if (empty($rules['intent'])) return 0;
        $m=self::profile($s);$cost=self::coveredDiagram($s)?40:0;
        if (empty($rules['fixed_column'])&&$m['body']>0) {
            if ($m['width']<48&&$m['height']<66) $cost+=4;
            if ($m['height']<39&&count($s['objects'])>3) $cost+=2;
        }
        if (empty($rules['fixed_size'])&&$m['body']&&$m['title']&&$m['title']<$m['body']*1.4) ++$cost;
        if (empty($rules['fixed_size'])&&empty($rules['requested_style'])) {
            $peer=$rules['body_heading']??null;
            if ($peer&&$m['heading']) {
                $h=$m['heading'];
                if (abs($peer['x']-$h['x'])>12||abs($peer['y']-$h['y'])>12) ++$cost;
                if (abs($peer['size']-$h['size'])>5||$peer['font']!==$h['font']) ++$cost;
            }
            if ($m['title']>0&&$m['title']<38) $cost+=2;
            foreach ($s['objects'] as $o) {
                if ($o['kind']!=='text'||($o['name']??'')!=='heading'||str_contains($o['text'],"\n")) continue;
                $extent=ArtDirection::textExtent($o['text'],max(1,(int)$m['title']),max(1,(int)$o['box'][2]));
                if ($extent['lines']>1&&$extent['width']<1.18*$o['box'][2]) $cost+=3;
            }
        }
        $neighbors=$rules['neighbors']??[];
        if (count($neighbors)>=2&&count(array_unique(array_column($neighbors,'layout')))===1&&
            reset($neighbors)['layout']===$m['layout']) $cost+=2;
        return $cost;
    }

    /** Keep safe modifications even when a different page in the batch fails geometry validation. */
    public static function revise(array $slides,array $changes,array $constraints): array
    {
        $result=['slides'=>$slides,'changes'=>[],'rejected'=>[]];
        $changes=array_slice($changes,0,50);
        foreach ($slides as $i=>$s) {
            $keys=array_column($s['objects'],'object_id');
            $ops=array_values(array_filter($changes,static fn($op)=>is_array($op)&&in_array($op['object_id']??null,$keys,true)));
            if (!$ops) continue;
            $id=$s['slide_id'];$rules=$constraints[$id]??[];
            try { $new=VisualCheck::revise([$s],$ops); } catch (\InvalidArgumentException) { $new=[]; }
            if (!$new||DesignReview::regression($s,$new['slides'][0],$rules)) {
                $result['rejected'][]=$id;continue;
            }
            $result['slides'][$i]=$new['slides'][0];
            array_push($result['changes'],...$new['changes']);
        }
        return $result;
    }
}
