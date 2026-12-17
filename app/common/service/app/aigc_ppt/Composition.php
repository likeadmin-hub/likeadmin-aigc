<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** A scene is a fresh arrangement of references, never executable model output. */
final class Composition
{
    public const MIN_BODY_SIZE=18;
    public const RULES=<<<'TEXT'
你是一位同时擅长字体、信息可视化和艺术指导的演示设计师。独立设计两种可以交付的整页构图。先看内容的关系，再决定视觉重心、阅读路径、比例和留白。两稿要有不同的空间逻辑和视觉主角。结合受众、风格与相邻页，避免仅改色、对调左右、复制上页。不要照抄原画面。
以一个强焦点带动整页，可让核心文案、主图、数据或有意义的几何图解成为主角。通过标题与细节的尺度反差、对齐与疏密组织信息。允许非对称、出血、反白和张力。留白要服务焦点，避免整片无主空区。不要为每条文案套底框、序号圆点、色条或图标，避免等分卡片墙、空容器、通用页眉、信息无关的装饰和假数据。节点必须有对应内容，只有标题和一句话的页面不要延续上一页的时间轴。不要复制同一种仪表盘。用原生图形表达内容关系，拒绝用无含义的矩形拼图。
输出紧凑 JSON {"candidates":[{"label":"这稿的具体创意短名","background":"#RRGGBB","objects":[...]},{"label":"另一个创意短名","background":"#RRGGBB","objects":[...]}]}。不输出分析。每稿最多26个对象。颜色必须6位hex。每个对象用一行紧凑数组，按从底到顶的图层顺序排列。1280×720，x,y为左上角，w,h为宽高，均为正尺寸像素。不要越界。各类对象格式如下：
["文案键",x,y,w,h,字号,"#颜色",字重,"left或center或right","serif或sans或mono"]，字重为400或700。字从框顶端开始，中文每个字宽约字号，容器高留每行1.35倍字号，避免孤字折行。建立两到三级字阶，主视觉文字可用68–150，正文宜24–36。为每条 copy 精确放置一次，键不能合并。禁止输出自由文案。
["shape",x,y,w,h,"#填充色","rect或ellipse或triangle或rtTriangle或diamond或parallelogram或hexagon或chevron",圆角半径]。还可用 ["path",x,y,w,h,"#填充色",[x1,y1,x2,y2,...]] 画原创闭合轮廓，顶点是框内0至100的百分数，3至32个点。避免同一坐标反复叠画，不用一堆箭头、同心色块假装图解。把图形和文字编排成有意义的整体。细线可用长宽比大的矩形，几何背景先画，不能压住文字。
["图片键",x,y,w,h]，使用已有素材，不以文字遮盖图片。["数据键",x,y,w,h,"bar或pie或line或table","#主色",字号]，指标名称、刻度与图例需要空间，不用形状代替图表。每个 media 键各一次。无素材时不要预留图片。背景、几何与文字均为可编辑原生图层。
TEXT;

    public const CRITIQUE=<<<'TEXT'
你是独立艺术指导。阅读 correction，避开 previous 的构图，自主设计一个更有说服力、可直接使用的原创版本。用内容解决视觉中心和阅读顺序，不要沿用失败的骨架。挑出最有表现力的事实、意象或动作，让它决定原创版面。图解要准确，每个形状都与要表达的内容相呼应，不能用一块大色块、一个箭头承载所有文字。若是过程，呈现过程中的变化；若是比较，表现差异；只有短句也能做有冲击力的海报。不必把标题永远放在左上角。可用一组 path 或形状合成独特主视觉，克制使用装饰。发挥字体、色彩、负空间、独特轮廓与图文关系的表现力。保留所有文案和数据，给每个文案键单独留足两行或一行高度，不允许挤压、越界、叠字和框住每条文字。交付一个 candidate，放进 candidates 数组中。紧凑输出，最多20个对象，不解释。
TEXT;
    public const JUDGE=<<<'TEXT'
作为创意总监对照原稿和候选稿。所附图片按 frames 顺序，编号0是原稿。逐稿比较画面是否有明确主角、阅读层次、内容特有的视觉想法、构图张力和节奏。尤其检查重复卡片、无意义的空框、贴边、对比度、遮挡、过小的字和无关装饰。核对每份的结构风险和用户要求，渲染图文字或刻度与编辑器可能略有差别。不要因为候选稿是新稿就优先选择。每稿必须有一眼可辨的视觉中心。警惕空洞图形、图解含义错误、标题与正文同大和大箭头包围全部文字。原稿有明确问题且有合格替代时选解决问题最好的版本，候选都不如原稿时选0。按 user_style 检查用户要求。原稿已经合适时 retry 为 false；只有原稿还有明确可修复的阅读障碍且候选都无改善时才请求再设计。只输出 {"choice":数字编号,"retry":true或false,"note":"面向用户简洁指出取舍依据及不足"}，不声称已修改。
TEXT;

    public static function unpack(array $candidate): array
    {
        $layers=[];
        foreach (array_slice((array)($candidate['objects']??[]),0,48) as $v) {
            if (!is_array($v)) continue;
            if (!array_is_list($v)) { $layers[]=$v;continue; }
            if (count($v)<5||!is_string($v[0])) continue;
            $key=$v[0];
            $o=['box'=>array_slice($v,1,4),'ref'=>$key];
            if ($key==='path') {
                $o+=['kind'=>'shape','fill'=>$v[5]??null,'points'=>$v[6]??[]];
            } elseif ($key==='shape') {
                $o+=['kind'=>'shape','fill'=>$v[5]??null,'geometry'=>$v[6]??'rect','radius'=>(int)($v[7]??0)];
            } elseif (str_starts_with($key,'photo')) {
                $o['kind']='photo';
            } elseif (str_starts_with($key,'data')) {
                $o+=['kind'=>'data','chart'=>$v[5]??'bar','fill'=>$v[6]??null,'fontSize'=>(int)($v[7]??19)];
            } else {
                $o+=['kind'=>'text','fontSize'=>(int)($v[5]??28),'color'=>$v[6]??null,
                    'bold'=>in_array($v[7]??400,[true,1,700,800,900,'700','800','bold'],true),
                    'align'=>$v[8]??'left','font'=>match($v[9]??'sans'){'serif'=>'Noto Serif SC','mono'=>'IBM Plex Mono',default=>'Microsoft YaHei'}];
            }
            $layers[]=$o;
        }
        $candidate['objects']=$layers;
        return $candidate;
    }

    /** Independent of the subject. Detect repeated enclosures around different pieces of copy. */
    public static function signals(array $slide): array
    {
        $shapes=[];$sizes=[];$anchors=[];$enclosures=[];$small=0;$anchorGraphic=false;
        foreach ($slide['objects'] as $o) {
            [$x,$y,$w,$h]=$o['box'];
            if ($o['kind']==='shape') {
                if (($o['geometry']??'')==='chevron'&&$w*$h>180000) $anchorGraphic=true;
                if (!isset($o['geometry'])&&!isset($o['points'])&&$w>=120&&$h>=55&&$w*$h<320000&&($o['radius']??0)<min($w,$h)*.4) $shapes[]=$o['box'];
                continue;
            }
            $anchors[]=[$x+$w/2,$y+$h/2];
            if ($o['kind']!=='text') continue;
            $sizes[]=$size=$o['fontSize']??28;
            if ($size<self::MIN_BODY_SIZE) ++$small;
            foreach ($shapes as $n=>[$a,$b,$c,$d]) {
                if ($x>=$a-2&&$x+$w<=$a+$c+2&&$y>=$b-2&&$y+$h<=$b+$d+2) $enclosures[$n]=true;
            }
        }
        $risk=[];
        $similar=0;
        foreach ($enclosures as $n=>$_) {
            [,, $w,$h]=$shapes[$n];
            $similar=max($similar,count(array_filter(array_keys($enclosures),static fn($j)=>
                abs($shapes[$j][2]-$w)<=$w*.16&&abs($shapes[$j][3]-$h)<=$h*.22)));
        }
        if (count($sizes)===2&&DesignDirector::emptySteps($slide)) $risk[]='时间轴节点缺少对应内容';
        if ($similar>=3) $risk[]='多个近似等大的文字卡片';
        if ($anchorGraphic) $risk[]='过大的箭头可能干扰整页';
        if (count($sizes)>=3&&max($sizes)<38) $risk[]='主次文字都偏小';
        if ($small>=2) $risk[]='多处正文过小';
        if (count($sizes)>=3&&max($sizes)<min($sizes)*1.65) $risk[]='文字层级接近';
        if (count($anchors)>=3&&max(array_column($anchors,1))<365) $risk[]='内容全部集中在上半页';
        return $risk;
    }

    /** Reject stacks of identical opaque shapes that hide the earlier layers. */
    public static function obscured(array $slide): bool
    {
        $seen=[];
        foreach ($slide['objects'] as $o) {
            if ($o['kind']!=='shape'||isset($o['points'])||($o['opacity']??100)<100) continue;
            $key=Deck::encode([$o['geometry']??'rect',$o['box'],$o['radius']??0]);
            if (isset($seen[$key])) return true;
            $seen[$key]=true;
        }
        return false;
    }

    public static function score(array $slide,array $warnings): int
    {
        return 40*count($warnings)+12*count(self::signals($slide));
    }

    /** Fixed and grouped elements are obstacles. User text, media and data stay on the server. */
    public static function source(array $slide): array
    {
        $copy=$media=$bindings=$fixed=$underlay=[];
        $inBackground=true;
        foreach ($slide['objects'] as $o) {
            if ($o['kind']!=='shape') $inBackground=false;
            if (!empty($o['locked'])||!empty($o['manual_fields'])||!empty($o['group'])||!empty($o['rotation'])) {
                if ($inBackground&&empty($o['group'])) $underlay[]=$o;
                else $fixed[]=$o;
                continue;
            }
            if ($o['kind']==='shape') continue;
            if ($o['kind']==='text') {
                $key='t'.(count($copy)+1);
                $copy[$key]=$o['text']??'';
            } else {
                $key=($o['kind']==='image'?'photo':'data').(count($media)+1);
                $media[$key]=['kind'=>$o['kind'],'rows'=>$o['rows']??[],'chart'=>$o['chart']??null];
            }
            $bindings[$key]=$o;
        }
        if (!$bindings||count($bindings)>24) throw new InvalidArgumentException('请保留 1 至 24 个可重排的文字、图片或图表对象');
        return compact('copy','media','bindings','fixed','underlay');
    }

    public static function input(array $slide): array
    {
        $s=self::source($slide);
        $old=[];
        foreach ($s['bindings'] as $key=>$o) $old[$key]=$o['box'];
        $backgrounds=array_map(static fn($v)=>array_intersect_key($v,array_flip(['box','fill','geometry','opacity'])),$s['underlay']);
        return ['underlay'=>$backgrounds,'copy'=>$s['copy'],'media'=>$s['media'],'old'=>$old,'original_background'=>$slide['background'],'fixed'=>array_column($s['fixed'],'box'),
            'requirement'=>'所有 copy 和 media 的对象数组第一项必须逐字使用对应的键，例如 ["t1",80,90,600,180,60,"#122333",700,"left","sans"]。每个键各用一次。固定对象原位保留，避开 fixed 区域。underlay 是已存在的底层图形，保留其可见性，考虑其颜色与文字对比。重建原稿的信息层级、焦点与阅读路径，大幅改变关键对象位置和尺度。原装饰将被替换。'];
    }

    /** Tighten empty padding on model-authored boxes only. Never move a protected layer. */
    public static function fitGaps(array $slide): array
    {
        foreach ($slide['objects'] as $i=>$o) {
            if ($o['kind']!=='text'||!empty($o['locked'])||!empty($o['manual_fields'])||!empty($o['group'])||!empty($o['rotation'])) continue;
            [$x,$y,$w,$h]=$o['box'];
            $original=$o['fontSize']??28;
            foreach ($slide['objects'] as $j=>$other) {
                if ($i===$j||($other['kind']==='shape'&&($other['name']??'')!=='配图')) continue;
                [$a,$b,$c,$d]=$other['box'];
                $overlapX=min($x+$w,$a+$c)-max($x,$a);
                $overlapY=min($y+$h,$b+$d)-max($y,$b);
                if ($overlapX<=0||$overlapY<=0) continue;
                $trial=$o;
                if ($b>$y&&$overlapY<=$h*.34) {
                    $trial['box'][3]=$b-$y-4;
                } elseif ($a>$x&&$overlapX<=$w*.16&&($o['align']??'left')==='left') {
                    $trial['box'][2]=$a-$x-4;
                } else continue;
                if (min($trial['box'][2],$trial['box'][3])<1) continue;
                ArtDirection::fitText($trial);
                if ($trial['fontSize']<$original*.92) continue;
                $o=$trial;
                [$x,$y,$w,$h]=$o['box'];
            }
            $slide['objects'][$i]=$o;
        }
        return $slide;
    }

    public static function distance(array $a,array $b): float
    {
        $byId=array_column($b['objects'],null,'object_id');
        $sum=0;$n=0;
        foreach ($a['objects'] as $o) {
            if ($o['kind']==='shape'||!isset($byId[$o['object_id']])||!empty($o['locked'])||!empty($o['manual_fields'])||
                !empty($o['group'])||!empty($o['rotation'])) continue;
            [$x,$y,$w,$h]=$o['box'];[$l,$t,$u,$v]=$byId[$o['object_id']]['box'];
            $sum+=hypot(($x+$w/2-$l-$u/2)/1280,($y+$h/2-$t-$v/2)/720)+.4*abs($w-$u)/1280+.4*abs($h-$v)/720;
            ++$n;
        }
        return $sum/max(1,$n);
    }

    /** Keep redesigns from replacing useful plots with a sliver of data or a second set of fake bars. */
    public static function dataFits(array $slide): bool
    {
        $chart=false;$table=false;$bars=[];
        foreach ($slide['objects'] as $o) {
            [$x,$y,$w,$h]=$o['box'];
            if ($o['kind']==='chart') {
                if ($w<320||$h<210) return false;
                $chart=true;
            }
            if ($o['kind']==='table') {
                $table=true;
                $size=max(14,ceil(($o['fontSize']??20)*.7));
                if ($h<count($o['rows'])*(9+1.2*$size)) return false;
            }
            if ($o['kind']==='shape'&&($o['geometry']??'rect')==='rect'&&$w>=25&&$w<220&&$h>=$w*.6&&$h>=60&&!isset($o['points'])) {
                $bars[]=[$x,$y+$h,$w,$h];
            }
        }
        if ($chart||$table) foreach ($bars as [$x,$base,$w,$h]) {
            $matching=array_filter($bars,static fn($bar)=>abs($bar[1]-$base)<=3&&abs($bar[2]-$w)<=3);
            $heights=array_column($matching,3);
            if (count(array_unique(array_column($matching,0)))<3||max($heights)-min($heights)<=20) continue;
            if ($chart) return false;
            // A table may be accompanied by a diagram, but not unexplained bars without individual labels.
            foreach ($matching as [$left,$bottom,$width,$height]) {
                foreach ($slide['objects'] as $item) {
                    if ($item['kind']!=='text') continue;
                    [$a,$b,$c,$d]=$item['box'];
                    if ($c<=$width*1.5&&abs(($a+$c/2)-($left+$width/2))<=$width*.5&&
                        $b+$d>=$bottom-$height-44&&$b<=$bottom+44) continue 2;
                }
                return false;
            }
        }
        return true;
    }

    public static function drafts(array $original,array $out,array &$reasons=[],?array $constraints=null): array
    {
        $source=self::source($original);$drafts=[];

        $list=$out['candidates']??(isset($out['candidate'])?[$out['candidate']]:[$out]);
        if (is_array($list)&&isset($list['objects'])) $list=[$list];
        foreach (array_slice((array)$list,0,2) as $candidate) {
            if (!is_array($candidate)) continue;
            $pending=$source['bindings'];$objects=[];
            foreach (self::unpack($candidate)['objects'] as $item) {
                $ref=$item['ref']??'';
                if (!is_string($ref)) continue;
                if (!isset($pending[$ref])&&($item['kind']??'')==='text') {
                    // Some providers repeat the exact supplied text instead of the key.
                    $literal=$item['text']??$ref;
                    foreach ($source['copy'] as $key=>$copy) {
                        if ($copy===$literal&&isset($pending[$key])) { $ref=$key;break; }
                    }
                }
                if (($item['kind']??'')==='shape') {
                    if ($source['underlay']&&is_array($item['box']??null)&&($item['box'][2]??0)>=1279&&($item['box'][3]??0)>=719) continue;
                    $o=['kind'=>'shape','object_id'=>Deck::id(),'fill'=>Deck::color($item['fill']??null,'#cccccc'),
                        'radius'=>(int)($item['radius']??0),'geometry'=>$item['geometry']??'rect'];
                    if (isset($item['points'])) $o['points']=$item['points'];
                } elseif (isset($pending[$ref])) {
                    $o=$pending[$ref];unset($pending[$ref]);
                    if ($o['kind']==='text') {
                        $o=array_replace($o,array_intersect_key($item,array_flip(['color','fontSize','font','bold','align'])));
                    } elseif ($o['kind']==='chart') {
                        $o['fill']=Deck::color($item['fill']??null,$o['fill']??'#215485');
                        $o['color']=ArtDirection::ink(Deck::color($candidate['background']??null,$original['background']));
                    }
                } else continue;
                $box=$item['box']??null;
                if (!is_array($box)||!array_is_list($box)||count($box)!==4||count(array_filter($box,'is_numeric'))!==4||min($box[2],$box[3])<1) continue 2;
                $o['box']=array_map('floatval',$box);
                [$x,$y,$w,$h]=$o['box'];
                if ($x>=0&&$y>=0&&$x+$w<=1296&&$y+$h<=736) {
                    $o['box']=[(float)$x,(float)$y,min(1280-$x,$w),min(720-$y,$h)];
                }
                if ($o['kind']==='text') ArtDirection::fitText($o);
                $objects[]=$o;
            }
            if ($pending) { $reasons[]='缺少键 '.implode(',',array_keys($pending));continue; }
            $slide=$original;
            $slide['background']=Deck::color($candidate['background']??null,$original['background']);
            $slide['objects']=array_merge($source['underlay'],$objects,$source['fixed']);
            try {
                $slide=Deck::check(['schema_version'=>'deck.v2','slides'=>[$slide]],1,Deck::slideImages($original),
                    ['slides'=>[$original]])['slides'][0];
            } catch (\Throwable) { $reasons[]='检查边界和图形坐标';continue; }
            $slide=self::fitGaps($slide);
            if ($constraints!==null) {
                // Evaluate the same repaired version that will be shown to the visual reviewer.
                DesignReview::style($slide,$constraints);
                StudioCheck::repair($slide,$constraints);
            }
            if (DesignDirector::coveredDiagram($slide)) { $reasons[]='表格或图表遮挡了带标注的示意图';continue; }
            if (!self::dataFits($slide)) { $reasons[]='请给原生图表保留足够空间，避免用形状重复绘制柱子';continue; }
            if (self::obscured($slide)) { $reasons[]='多个图形完全覆盖';continue; }
            $warnings=ArtDirection::inspect($slide);
            if ($invalid=array_intersect($warnings,['前景图形可能遮挡文字','文字可能溢出','文字对比度不足','内容可能重叠'])) {
                $reasons[]=implode('、',$invalid);continue;
            }
            if (self::distance($slide,$original)<.08) { $reasons[]='与原稿构图过于相似';continue; }
            foreach ($drafts as $prior) if (self::distance($slide,$prior['slide'])<.09) continue 2;
            $label=is_string($candidate['label']??null)?mb_substr(trim($candidate['label']),0,60):'';
            $risks=array_merge($warnings,self::signals($slide));
            $drafts[]=['slide'=>$slide,'label'=>$label,'risks'=>$risks,'score'=>self::score($slide,$warnings)];
        }
        usort($drafts,static fn($a,$b)=>$a['score']<=>$b['score']);
        return $drafts;
    }

    /** Store just the page deltas. Resolve a client selection against the server's saved digest. */
    public static function proposal(array $doc,int $index,array $drafts,int $choice): array
    {
        $options=[];
        foreach ($drafts as $draft) {
            $doc['slides'][$index]=$draft['slide'];
            $options[]=['designer'=>$draft['designer']??'layout','risks'=>$draft['risks'],'slide'=>$draft['slide'],'label'=>$draft['label'],'digest'=>hash('sha256',Deck::encode($doc))];
        }
        $selected=$options[$choice-1]??$options[0];
        $doc['slides'][$index]=$selected['slide'];
        return ['document'=>$doc,'digest'=>$selected['digest'],'variants'=>$options,'choice'=>$choice,'operations'=>[
            ['slide_id'=>$selected['slide']['slide_id'],'field'=>'composition','before'=>'','after'=>$selected['label']]]];
    }

    public static function apply(array $proposal,string $digest): array
    {
        if ($digest===($proposal['digest']??null)) return $proposal['document'];
        $doc=$proposal['document'];
        foreach ($proposal['variants']??[] as $v) {
            if ($digest!==$v['digest']) continue;
            foreach ($doc['slides'] as $i=>$slide) {
                if ($v['slide']['slide_id']!==$slide['slide_id']) continue;
                $doc['slides'][$i]=$v['slide'];
                if (hash_equals($digest,hash('sha256',Deck::encode($doc)))) return $doc;
            }
        }
        throw new InvalidArgumentException('提案已过期，请重新生成');
    }
}
