<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Compile layout candidates into bounded, editable slide objects. No model HTML or arbitrary URLs. */
final class ArtDirection
{
    /** Quarter labels identify positions, never evidence for numbers in the series. */
    private static function quarterly(array $rows,string $facts): array
    {
        $header=$rows[0]??null;
        if (!is_array($header)||!array_is_list($header)||count($header)<2||count($header)>7||count($rows)>5) return [];
        foreach ($header as $label) {
            if (!is_string($label)||mb_strlen($label)>100||!ArtDirection::supported($label,$facts)) return [];
        }
        $source=preg_replace('/Q[1-4](?!\d)|第?[1-4]季度|(?:19|20)\d{2}年/iu',' ',str_replace('％','%',$facts));
        $seen=$data=[];
        for ($q=1;$q<=4;++$q) $data[$q]=['Q'.$q,...array_fill(0,count($header)-1,'')];
        foreach (array_slice($rows,1) as $row) {
            if (!is_array($row)||!array_is_list($row)||count($row)!==count($header)||!is_string($row[0])) return [];
            if (!preg_match('/^(?:Q([1-4])|第?([一二三四1-4])季度)$/iu',trim($row[0]),$m)) return [];
            $q=(int)strtr($m[1]?:$m[2],['一'=>'1','二'=>'2','三'=>'3','四'=>'4']);
            if (isset($seen[$q])) return [];
            $seen[$q]=true;
            for ($i=1;$i<count($header);++$i) {
                if (!is_string($row[$i])&&!is_numeric($row[$i])) continue;
                $value=trim(str_replace('％','%',(string)$row[$i]));
                $percent=preg_match('/[%％]/u',$header[$i]);
                if ($percent) $value=preg_replace('/%$/','',$value);
                if (!preg_match('/^[+-]?\d+(?:\.\d+)?$/D',$value)||strlen($value)>32) continue;
                if (ArtDirection::supported($value.($percent?'%':''),$source)) $data[$q][$i]=$value;
            }
        }
        return [$header,...array_values($data)];
    }

    /** Only raw, deliberately blank worksheets qualify. Never exempt a cell erased by fact checking. */
    private static function worksheet(array $rows,array $page,string $source): bool
    {
        if (count($rows)<2||count($rows)>9||count($rows[0])>5) return false;
        $marker='/观察卡|记录卡|记录单|练习表|练习单|填写|填空|留空|空白表|worksheet|blank form/iu';
        if (!preg_match($marker,$source)||!preg_match($marker,$page['title']."\n".$page['summary']."\n".$page['visual']."\n".$page['evidence'])) return false;
        foreach ($rows[0] as $label) if (!is_string($label)||trim($label)===''||mb_strlen($label)>24) return false;
        foreach (array_slice($rows,1) as $row) foreach ($row as $cell) if ($cell!=='') return false;
        return true;
    }

    public static function evidence(array $plan,string $facts,int $count,?int $year=null): array
    {
        if (count($plan)!==$count) throw new InvalidArgumentException('大纲页数不符，请重试');
        $pages=[];
        $original=$facts;$comparisons=$cohorts=[];
        $shared=str_replace('％','%',$facts)."\n".implode("\n",EvidenceMath::verified($plan,$facts,$comparisons,$cohorts));
        foreach (array_values($plan) as $pageIndex=>$p) {
            $rates=$cohorts[$pageIndex]??[];
            $facts=$shared."\n".implode("\n",array_merge([],...array_values($rates)));
            $page=[];
            foreach (['title'=>120,'summary'=>600,'notes'=>2400,'visual'=>800,'evidence'=>500] as $k=>$limit) {
                $page[$k]=Deck::text($p[$k]??'',$limit,$k==='title');
            }
            $pairs=ConversionEvidence::from($page['evidence'],$original);
            $context=implode("\n",[$page['title'],$page['summary'],...array_filter((array)($p['blocks']??[]),'is_string')]);
            $rowCount=is_array($p['rows']??null)?count($p['rows'])-1:0;
            $fixed=0;
            $page['blocks']=[];
            foreach (array_slice((array)($p['blocks']??[]),0,6) as $line) {
                $line=trim(Deck::text($line,300));
                if ($line==='') continue;
                $local=$facts."\n".ConversionEvidence::literal($line,$context,$pairs);
                if (!self::supported($rates?EvidenceMath::verifyStages($line,$p['rows']??[],$rates):$line,$local,$year)) {
                    $line=self::redact($line,$local,$year);
                }
                $line=EvidenceMath::fillCounts($line,$page['title'],$comparisons,$fixed,$pageIndex,$rowCount);
                if (str_contains($line,'[XX]')) $page['missing']=true;
                $page['blocks'][]=$line;
            }
            $rows=$p['rows']??[];
            if (!is_array($rows)||!array_is_list($rows)||count($rows)>14||!is_array($rows[0]??null)) $rows=[];
            $rowRates=ConversionEvidence::rates($rows,$pairs)?:$rates;
            if ($rows&&is_string($rows[1][0]??null)&&preg_match('/^(?:Q[1-4]|第?[一二三四1-4]季度)$/iu',trim($rows[1][0]))) {
                $rows=self::quarterly($rows,$facts);
            } else foreach ($rows as $i=>$row) {
                if (!is_array($row)||!array_is_list($row)||count($row)!==count($rows[0])||count($row)>7||count($row)<2) { $rows=[]; break; }
                foreach ($row as $j=>$cell) {
                    if (!is_string($cell)&&!is_numeric($cell)) { $rows=[];break 2; }
                    $n=str_replace('％','%',(string)$cell);
                    // A transposed two-column metric table can carry its unit in the first cell of a row.
                    $percent=preg_match('/[%％]/u',(string)$rows[0][$j])||
                        (count($row)===2&&is_string($row[0])&&preg_match('/[（(]\s*[%％]\s*[）)]$/u',trim($row[0])));
                    if ($i&&$j&&$percent&&is_numeric(rtrim($n,'%'))) {
                        $n=rtrim($n,'%').'%';
                        $rows[$i][$j]=rtrim($n,'%');
                    }
                    if ($rowRates&&$i&&count($row)>2&&$j===count($row)-1) {
                        $share=rtrim(trim($n),'%').'%';
                        if (in_array($share,$rowRates[$i]??[],true)) {
                            $rows[$i][$j]=$percent?rtrim($share,'%'):$share;
                            continue;
                        }
                        $rows[$i][$j]='';
                        continue;
                    }
                    if (!self::supported($n,$facts,$year)) {
                        if (!$i||!$j) { $rows=[];break 2; }
                        $rows[$i][$j]='';
                    }
                }
            }
            if ($rows&&$rows===($p['rows']??null)&&self::worksheet($rows,$page,$original)) {
                $page['worksheet']=true;
                $page['native_chart']='table';
            } else foreach (array_slice($rows,1) as $row) if (in_array('',$row,true)) $page['missing']=true;
            // One unsupported figure in notes must not erase valid headings or copy.
            foreach (['title','summary','notes'] as $field) {
                $comparison=EvidenceMath::verifyComparisons($page[$field],$comparisons);
                $local=$facts."\n".ConversionEvidence::literal($page[$field],$context,$pairs);
                if (!self::supported($rates?EvidenceMath::verifyStages($comparison,$p['rows']??[],$rates):$comparison,$local,$year)) {
                    $page[$field]=self::redact($page[$field],$local,$year);
                }
                $page[$field]=EvidenceMath::fillCounts($page[$field],$page['title'],$comparisons,$fixed,$pageIndex,$rowCount);
                if (str_contains($page[$field],'[XX]')) $page['missing']=true;
            }
            if (!empty($p['rows'])&&!$rows) $page['missing']=true;
            if (!str_contains($original,$page['evidence'])) $page['evidence']='';
            if (preg_match('/\[[^\]]+\]|待填|待补/u',implode("\n",CreativeDirection::copy($page)))) $page['missing']=true;
            if ($page['evidence']!=='') $page['summary']=EvidenceMath::qualifyDecline($page['summary'],$rows,$page['evidence']);
            if ($fixed) $page['verified_differences']=$fixed;
            $pages[]=$page+['rows'=>$rows];
        }
        return $pages;
    }
    // Treat the hour and minute as one fact. A headcount of 30 cannot justify 19:30.
    private const CLOCK='(?<![\d.:：])(?:[01]?\d|2[0-3])\h*(?:[:：]\h*[0-5]\d(?![\d:：])|[点时](?:整|半|[0-5]?\d分)?(?![\d半整分钟]))';

    private static function clockKey(string $clock): string
    {
        preg_match_all('/\d+/',$clock,$n);
        return sprintf('%02d:%02d',(int)$n[0][0],str_contains($clock,'半')?30:(int)($n[0][1]??0));
    }

    private static function redact(string $text,string $facts,?int $year): string
    {
        // An optional discussion prompt can be expressed without a quantity.
        // Drop a whole unsupported range, never one endpoint. Exclude findings,
        // requirements, KPIs, tables and verbatim instructions from this rewrite.
        $text=preg_replace_callback('/((?:^|[：:，。；]\h*)(?:建议|可以|可)?(?:准备|提出|列出|分享|选择|设计|討論|準備|選擇|設計))(\h*\d+(?:\h*[—–\-~～至到]\h*\d+)?\h*[个個条條道项項])\h*((?:开放式?|開放式?|讨论|討論|引导性|引導性|互动|互動)?(?:问题|問題|话题|話題|观点|觀點|例子|案例|想法|练习|練習))(?=$|[，。；、！？\s])/u',
            static function($m)use($facts,$year) {
                if (str_contains($facts,trim($m[2]).$m[3])||self::supported($m[2],$facts,$year)) return $m[0];
                return $m[1].$m[3];
            },$text);
        return preg_replace_callback('/'.self::CLOCK.'|(?<![\d.])[-+]?\d+(?:[,.]\d+)*(?:\h*(?:个百分点|個百分點|[%％])|\h+percentage points?)?(?:年度|年)?/u',
            static fn($m)=>self::supported($m[0],$facts,$year)?$m[0]:'[XX]',$text);
    }

    public static function supported(string $value,string $facts,?int $year=null): bool
    {
        if (preg_match_all('/'.self::CLOCK.'/u',$value,$times)) {
            preg_match_all('/'.self::CLOCK.'/u',$facts,$source);
            if (array_diff(array_map(self::class.'::clockKey',$times[0]),array_map(self::class.'::clockKey',$source[0]))) return false;
            $value=preg_replace('/'.self::CLOCK.'/u',' ',$value);
        }
        // A typographic gap is not a unit conversion. Keep a percentage, a
        // percentage-point difference and a bare count in separate evidence sets.
        [$value,$facts]=preg_replace(['/(?<=\d)\h+(?=个百分点|個百分點|[%％])/u','/(?<=\d)\h+(?=percentage points?)/u','/％/u'],
            ['',' ','%'],[$value,$facts]);
        if ($year!==null) {
            // Calendar labels are navigation, not evidence for a KPI of the same magnitude.
            $value=preg_replace('/(?<!\d)(?:'.$year.'|'.($year+1).')(?=年度|年)/u','',$value);
        }
        preg_match_all('/(?<![\d.])[-+]?\d+(?:[,.]\d+)*(?:个百分点|個百分點|%| percentage points?)?/u',$value,$a);
        preg_match_all('/(?<![\d.])[-+]?\d+(?:[,.]\d+)*(?:个百分点|個百分點|%| percentage points?)?/u',$facts,$b);
        return !array_diff($a[0],$b[0]);
    }
    private static function luminance(string $color): float
    {
        $rgb=array_map(static function($v){
            $v=hexdec($v)/255;
            return $v<=.04045?$v/12.92:(($v+.055)/1.055)**2.4;
        },str_split(substr($color,1),2));
        return $rgb[0]*.2126+$rgb[1]*.7152+$rgb[2]*.0722;
    }

    /** Same luminance boundary as the canvas and the exported native table. */
    public static function headerInk(string $fill): string
    {
        return self::luminance($fill)>.179?'#000000':'#ffffff';
    }

    public static function ink(string $background): string
    {
        return self::luminance($background)>.32?'#16242a':'#f5f6fa';
    }

    public static function contrast(string $background,string $color): float
    {
        $l=self::luminance($background);$f=self::luminance($color);
        return (max($l,$f)+.05)/(min($l,$f)+.05);
    }

    public static function surfaceAt(array $page,int $i): string
    {
        $bg=$page['background'];
        [$x,$y,$w,$h]=$page['objects'][$i]['box'];
        foreach (array_slice($page['objects'],0,$i) as $layer) {
            [$a,$b,$c,$d]=$layer['box'];
            if ($layer['kind']==='shape'&&$x>=$a&&$y>=$b&&$x+$w<=$a+$c&&$y+$h<=$b+$d) $bg=$layer['fill']??$bg;
        }
        return $bg;
    }

    public static function inspect(array $page): array
    {
        $warnings=[]; $occupied=[];
        foreach ($page['objects'] as $i=>$o) {
            if ($o['kind']==='shape'&&($o['name']??'')!=='配图') {
                [$x,$y,$w,$h]=$o['box'];
                foreach ($occupied as [$a,$b,$c,$d]) {
                    $cover=max(0,min($x+$w,$a+$c)-max($x,$a))*max(0,min($y+$h,$b+$d)-max($y,$b));
                    if ($cover>$c*$d*.07&&($o['opacity']??100)>30) $warnings[]='前景图形可能遮挡文字';
                }
                if (!isset($o['geometry'])&&!isset($o['points'])&&$w*$h>120000&&$w*$h<700000&&min($w,$h)>180&&($o['radius']??0)<min($w,$h)/3) {
                    $hasContent=false;
                    foreach ($page['objects'] as $inner) {
                        if ($inner['kind']==='shape'&&($inner['name']??'')!=='配图') continue;
                        [$a,$b,$c,$d]=$inner['box'];
                        if ($a+$c/2>=$x&&$a+$c/2<=$x+$w&&$b+$d/2>=$y&&$b+$d/2<=$y+$h) { $hasContent=true;break; }
                    }
                    if (!$hasContent) $warnings[]='大面积色块缺少内容';
                }
                continue;
            }
            [$x,$y,$w,$h]=$o['box'];
            if ($o['kind']==='text') {
                $bg=self::surfaceAt($page,$i);
                if (self::contrast($bg,$o['color']??'#172021')<3) $warnings[]='文字对比度不足';
                $size=$o['fontSize']??28;
                $lines=self::lines(self::runs($o['text']??''),$w/$size);
                if ($lines*$size*1.2>$h+2) $warnings[]='文字可能溢出';
            }
            foreach ($occupied as [$a,$b,$c,$d]) {
                $area=max(0,min($a+$c,$x+$w)-max($a,$x))*max(0,min($b+$d,$y+$h)-max($b,$y));
                if ($area>min($c*$d,$w*$h)*.07) $warnings[]='内容可能重叠';
            }
            $occupied[]=$o['box'];
        }
        return array_values(array_unique($warnings));
    }

    /** Measure unbroken runs in em. CJK punctuation and percentage suffixes stay with the preceding token. */
    private static function runs(string $text): array
    {
        preg_match_all('/\n|(?:[+-]?\d+(?:[.,]\d+)*[%％]?|[a-zA-Z]+|.)[，。！？、：；）】」]*/u',$text,$m);
        $runs=[];
        foreach ($m[0] as $token) {
            if ($token==="\n") { $runs[]=0;continue; }
            $ascii=preg_match_all('/[\x00-\x7F]/',$token);
            $runs[]=(mb_strlen($token)-$ascii)*1.04+$ascii*.63;
        }
        return $runs;
    }

    private static function lines(array $runs,float $width): int
    {
        $lines=1;$used=0;
        foreach ($runs as $run) {
            if (!$run) { ++$lines;$used=0;continue; }
            if ($used>0&&$used+$run>$width) { ++$lines;$used=0; }
            if ($run>$width) {
                $wraps=(int)ceil($run/$width)-1;
                $lines+=$wraps;$run-=$wraps*$width;
            }
            $used+=$run;
        }
        return $lines;
    }

    /** Use the same token widths for model guidance, fallback layout and fit checks. */
    public static function textExtent(string $text,int $size,int $width): array
    {
        $runs=self::runs($text);
        $lines=self::lines($runs,$width/$size);
        $longest=$line=0;
        foreach ($runs as $run) {
            $line=$run?$line+$run:0;
            $longest=max($longest,$line);
        }
        return ['width'=>(int)ceil($longest*$size),'height'=>(int)ceil($lines*$size*1.35),'lines'=>$lines];
    }

    /** Centre a top-anchored editable label on its existing axis, using the fit calculation. */
    public static function centerLabel(array &$o): void
    {
        $size=$o['fontSize']??28;
        $height=$o['box'][3];
        $fitted=min($height,(int)ceil(self::lines(self::runs($o['text']),$o['box'][2]/$size)*$size*1.32)+4);
        $o['box'][1]+=intdiv($height-$fitted,2);
        $o['box'][3]=$fitted;
    }

    public static function fitText(array &$o): void
    {
        [,,$width,$height]=$o['box'];
        $runs=self::runs($o['text']);
        $lo=14;$hi=min(240,max($lo,(int)($o['fontSize']??28)));
        while ($lo<$hi) {
            $size=(int)ceil(($lo+$hi)/2);
            if (self::lines($runs,$width/$size)*$size*1.32<=$height) $lo=$size;
            else $hi=$size-1;
        }
        $o['fontSize']=$lo;
    }

    /** Inset instead of cropping or stretching a selected project mark. The
     * same box and asset are used by the editor, visual checks and PPTX. */
    public static function fitProjectLogo(array &$slide,int $asset,float $aspect): void
    {
        if ($aspect<=0 || !is_finite($aspect)) throw new InvalidArgumentException('标志尺寸无效');
        foreach ($slide['objects'] as &$item) {
            if ($item['kind']!=='image'||($item['asset_id']??0)!==$asset||!empty($item['locked'])||!empty($item['manual_fields'])) continue;
            [$x,$y,$w,$h]=$item['box'];
            $height=min($h,$w/$aspect);
            $width=$height*$aspect;
            if (min($width,$height)<1) throw new InvalidArgumentException('请为标志预留足够的版面');
            $item['box']=[$x+($w-$width)/2,$y+($h-$height)/2,$width,$height];
            $item['crop']=[0,0,0,0];
            unset($item['fit']);
        }
    }

    /** A second incomplete design may not discard an approved page or start a third charge. */
    public static function recover(array $page,bool $photo,int $image,array $direction,array $rules=[]): array
    {
        if ($rules&&($draft=NativeLayout::candidate($page,$photo,$direction,$rules))) {
            try {
                $layout=self::compose([$draft],$page,$photo,$image);
                if (!$layout['warnings']&&!array_intersect(Composition::signals($layout['slide']),['多处正文过小','主次文字都偏小'])) return $layout;
            } catch (InvalidArgumentException) {
                // A dense exhibit can need the full legacy safety layout below.
            }
        }
        $paper=Deck::color($direction['paper']??null,'#FFFFFF');
        $ink=self::ink($paper);
        $copy=CreativeDirection::copy($page);
        $data=!empty($page['rows']);
        $width=$photo||$data?482:1112;
        $objects=[['title',64,40,1152,110,54,$ink,700,'left']];
        unset($copy['title']);
        $top=185;
        $step=(int)floor(480/max(1,count($copy)));
        foreach ($copy as $key=>$text) {
            $size=$key==='summary'?36:28;
            $objects[]=[$key,66,$top,$width,$step-12,$size,$ink,$key==='summary'?700:400,'left'];
            $top+=$step;
        }
        $height=$photo?max(259,(int)ceil(count($page['rows']??[])*26)):470;
        if ($data) $objects[]=['data',588,178,628,$height,'table','#304863',20];
        if ($photo) $objects[]=['photo',588,$data?199+$height:166,628,$data?464-$height:494];
        $layout=self::compose([['background'=>$paper,'objects'=>$objects]],$page,$photo,$image);
        if (array_intersect($layout['warnings'],['文字可能溢出','内容可能重叠','文字对比度不足'])) {
            throw new InvalidArgumentException('设计稿缺少已确认的内容、图位或有效坐标');
        }
        return $layout;
    }

    /** Resolve references to the approved copy. Invalid geometry is returned to the designer. */
    public static function compose(array $candidates,array $p,bool $photo,int $image=0,array $refs=[],?array $constraints=null,array &$reasons=[]): array
    {
        // A writing surface occupies the body of a form. Do not put the entire grid under a single heading.
        if (!empty($p['worksheet'])&&!empty($p['rows'])&&!$photo&&empty($p['blocks'])&&
            empty($constraints['fixed_size'])&&empty($constraints['fixed_column'])&&empty($constraints['requested_style'])) {
            $paper=Deck::color($candidates[0]['background']??null,'#ffffff');
            $ink=self::ink($paper);
            $form=[['title',68,42,1144,90,54,$ink,700,'left']];
            if (trim($p['summary']??'')!=='') $form[]=['summary',70,136,1140,66,30,$ink,400,'left'];
            $form[]=['data',68,224,1144,436,'table',self::luminance($paper)>.32?'#314154':'#536479',22];
            $candidates=[['background'=>$paper,'objects'=>$form],...array_slice($candidates,0,1)];
        }
        $best=null;$score=PHP_INT_MAX;$valid=[];
        foreach (array_slice($candidates,0,2) as $candidate) {
            if (!is_array($candidate['objects']??null)) continue;
            $candidate=Composition::unpack($candidate);
            $pending=CreativeDirection::copy($p);
            $photoId=null;$data=false;$objects=[];
            $background=Deck::color($candidate['background']??null,'#ffffff');
            $ink=self::luminance($background)>.32?'#16242a':'#f5f6fa';
            foreach (array_slice($candidate['objects'],0,48) as $item) {
                if (!is_array($item)) continue;
                $o=array_intersect_key($item,array_flip(['kind','geometry','points','box','fill','color','font','fontSize','bold','italic','align','radius']));
                $box=$o['box']??null;
                if (!is_array($box)||!array_is_list($box)||count($box)!==4||count(array_filter($box,'is_numeric'))!==4) continue;
                [$x,$y,$w,$h]=array_map('floatval',$box);
                if ($w<1||$h<1||$x< -2||$y< -2||$x>=1280||$y>=720||$x+$w>1300||$y+$h>740) continue;
                $o['box']=[max(0,$x),max(0,$y),min(1280-max(0,$x),$w),min(720-max(0,$y),$h)];
                $o['object_id']=Deck::id();
                $kind=$o['kind']??'';
                if ($kind==='photo'&&$photo&&!$photoId) {
                    $photoId=$o['object_id'];
                    $o['name']='配图';
                    if ($image) { $o['kind']='image';$o['asset_id']=$image;$o['fit']='cover'; }
                    else { $o['kind']='shape';$o['fill']='#c1c7ca'; }
                } elseif ($kind==='data'&&!$data&&$p['rows']) {
                    $data=true;
                    $o['rows']=$p['rows'];$o['source']=$p['evidence'];
                    $chart=$p['native_chart']??$item['chart']??'table';
                    foreach (array_slice($p['rows'],1) as $row) foreach (array_slice($row,1) as $cell) {
                        if ($cell!==''&&!is_numeric($cell)) $chart='table';
                    }
                    $o['kind']=$chart==='table'||count($p['rows'])<2?'table':'chart';
                    $o['chart']=$chart;
                    if (!empty($p['native_chart'])) $o['fontSize']=min(22,max(16,(int)($o['fontSize']??18)));
                    $o['color']=$o['kind']==='table'?'#16242a':$ink;
                } elseif ($kind==='text') {
                    $ref=$item['ref']??'';
                    if (!is_string($ref)) continue;
                    $ref=$refs[$ref]??$ref;
                    if (!isset($pending[$ref])) $ref=array_search($item['text']??$ref,$pending,true);
                    if ($ref===false) continue;
                    $o['text']=$pending[$ref];unset($pending[$ref]);
                    $o['color']=Deck::color($o['color']??null,$ink);
                    if ($ref==='title') $o['name']='heading';
                    self::fitText($o);
                    // A minor size adjustment avoids stranding the end of a headline on a second line.
                    if ($ref==='title'&&!empty($constraints['intent'])&&empty($constraints['fixed_size'])&&
                        empty($constraints['requested_style'])&&!str_contains($o['text'],"\n")&&$o['fontSize']>40) {
                        $width=(int)$o['box'][2];
                        $natural=self::textExtent($o['text'],$o['fontSize'],$width)['width'];
                        $single=(int)floor($o['fontSize']*($width-4)/max(1,$natural));
                        if ($natural>$width&&$single>=max(40,$o['fontSize']*.84)) $o['fontSize']=$single;
                    }
                } elseif ($kind!=='shape') continue;
                $objects[]=$o;
            }
            if ($pending||($p['rows']&&!$data)||($photo&&!$photoId)) {
                $missing=array_keys($pending);
                if ($refs) $missing=array_keys(array_intersect($refs,$missing));
                if ($p['rows']&&!$data) $missing[]='data';
                if ($photo&&!$photoId) $missing[]='photo';
                $reasons[]='缺失或越界的键 '.implode(', ',$missing);
                continue;
            }
            $notes=trim(($p['notes']?:$p['summary'])."\n".$p['evidence']);
            $slide=['slide_id'=>Deck::id(),'background'=>$background,'notes'=>$notes,'objects'=>$objects];
            try {
                $slide=Deck::check(['schema_version'=>'deck.v2','slides'=>[$slide]],1,[$image])['slides'][0];
            } catch (\Throwable) { $reasons[]='形状或样式无效，去掉路径，只用有效文字、矩形和必要素材';continue; }
            $slide=Composition::fitGaps($slide);
            $warnings=self::inspect($slide);
            if (Composition::obscured($slide)) { $reasons[]='重复不透明图层，请去掉重叠装饰';continue; }
            if ($data&&!Composition::dataFits($slide)) { $reasons[]='data 空间不足，增加区域并移除装饰柱形';continue; }
            if ($constraints!==null) {
                $repairs=DesignReview::style($slide,$constraints)+StudioCheck::repair($slide,$constraints);
                $warnings=self::inspect($slide);
                $valid[]=compact('slide','photoId','warnings','repairs');
                continue;
            }
            $cost=Composition::score($slide,$warnings);
            if ($cost<$score) {
                $score=$cost;
                $best=compact('slide','photoId','warnings');
            }
        }
        if ($valid) {
            $choice=DesignReview::rank(array_column($valid,'slide'),$constraints);
            if ($choice!==null) $best=$valid[$choice]+['options'=>count($valid)];
        }
        if (!$best) throw new InvalidArgumentException('设计稿缺少已确认的内容、图位或有效坐标');
        return $best;
    }
}
