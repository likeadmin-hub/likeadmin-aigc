<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** In-memory review raster, including the real owned images. Do not persist temporary model inputs. */
final class SlideProof
{
    private static function font(string $name): ?string
    {
        // FPM may only read project files. CLI and web prefer the same local faces.
        foreach ([dirname(__DIR__,5).'/runtime/fonts/', '/usr/share/fonts/opentype/noto/'] as $dir) {
            try {
                if (@is_readable($dir.$name)) return $dir.$name;
            } catch (\ErrorException) {
                // An optional system font can be outside open_basedir.
            }
        }
        return null;
    }
    private const COLORS=['#285cdb','#f09b39','#00a48a','#a361db','#dc536e','#6c8295'];

    public static function available(): bool
    {
        if (!function_exists('imagettftext') || !function_exists('imagettfbbox') || !function_exists('imagejpeg')
            || !function_exists('imagecreatefromstring') || !function_exists('imagecreatetruecolor')) return false;
        return self::font('NotoSansCJK-Regular.ttc')!==null;
    }

    private static function color(string $hex): int { return (int)hexdec(substr($hex,1)); }

    private static function typeface(array $o): string
    {
        $family=preg_match('/Serif|Song|宋|明朝|Times/i',$o['font']??'')?'Serif':'Sans';
        $font=self::font('Noto'.$family.'CJK-'.(empty($o['bold'])?'Regular':'Bold').'.ttc')
            ?? self::font('NotoSansCJK-Regular.ttc');
        if ($font===null) throw new InvalidArgumentException('视觉审稿缺少渲染字体');
        return $font;
    }

    /** Use the original plain string and the exact saved character ranges, including CJK and emoji. */
    private static function styledText(\GdImage $im,array $o): void
    {
        [$x,$y,$w,$h]=$o['box'];
        $chars=mb_str_split($o['text']);
        $styles=[];$start=0;
        foreach ($o['runs'] as $run) {
            if ($run['start']>$start) $styles[]=['end'=>$run['start']];
            $styles[]=$run;
            $start=$run['end'];
        }
        if ($start<count($chars)) $styles[]=['end'=>count($chars)];
        $line=[];$lines=[];$used=0;$height=0;$size=0;$n=0;$para=1;
        $flush=static function()use(&$lines,&$line,&$height,&$used,&$size,$o):void {
            $size=$size?:($o['fontSize']??28);
            $step=$o['lineHeight']??($size*1.2);
            $lines[]=[$line,$used,$step,$size];
            $height+=$step;$line=[];$used=$size=0;
        };
        foreach ($styles as $i=>$range) {
            $style=$range+$o;
            $px=$style['fontSize']??28;
            $pt=$px*.75;
            $font=self::typeface($style);
            $ink=self::color($style['color']??'#172021')|((int)round(127*(1-($style['textOpacity']??100)/100))<<24);
            $raw=implode('',array_slice($chars,$n,$range['end']-$n));
            $n=$range['end'];
            $prefix=static fn(int $k)=>match($o['list']??'') {'number'=>$k.'. ', 'bullet'=>'• ',default=>''};
            if (!$i) $raw=$prefix($para).$raw;
            $raw=preg_replace_callback('/\n/',static function()use(&$para,$prefix){return "\n".$prefix(++$para);},$raw);
            foreach (preg_split('/([^\p{Latin}\d ]| +)/u',$raw,-1,PREG_SPLIT_DELIM_CAPTURE|PREG_SPLIT_NO_EMPTY) as $word) {
                if ($word==="\n") {$flush();continue;}
                if ($height>$h) break 2;
                $m=imagettfbbox($pt,0,$font,$word);
                $width=$m[2]-$m[0];
                if ($line&&$used+$width>$w) $flush();
                $size=max($size,$px);
                $line[]=[$word,$width,$px,$font,$ink,!empty($style['underline']),!empty($style['strike'])];
                $used+=$width;
            }
        }
        if ($line) $flush();
        $free=max(0,$h-$height);
        $top=$y+match ($o['vAlign']??'') {'middle'=>$free/2,'bottom'=>$free,default=>0};
        imageSetClip($im,(int)$x,(int)$y,(int)($x+$w-1),(int)($y+$h-1));
        foreach ($lines as [$words,$width,$step,$ascent]) {
            $left=$x+match($o['align']??''){ 'right'=>$w-$width,'center'=>($w-$width)/2,default=>0 };
            $baseline=$top+$ascent;
            foreach ($words as [$word,$length,$px,$font,$ink,$underline,$strike]) {
                imagettftext($im,$px*.75,0,(int)round($left),(int)round($baseline),$ink,$font,$word);
                if ($underline) imageline($im,(int)$left,(int)($baseline+.12*$px),(int)($left+$length),(int)($baseline+.12*$px),$ink);
                if ($strike) imageline($im,(int)$left,(int)($baseline-.34*$px),(int)($left+$length),(int)($baseline-.34*$px),$ink);
                $left+=$length;
            }
            $top+=$step;
        }
        imagesetclip($im,0,0,1279,719);
    }

    private static function text(\GdImage $im,array $o): void
    {
        if (!empty($o['runs'])) {self::styledText($im,$o);return;}
        [$x,$y,$w,$h]=$o['box'];
        $size=$o['fontSize']??28;
        $font=self::typeface($o);
        $pt=$size*.75;
        $measure=static function(string $s)use($pt,$font):int {
            $dim=imagettfbbox($pt,0,$font,$s);
            return $dim[2]-$dim[0];
        };
        $step=$o['lineHeight']??($size*1.2);
        $lines=[];
        foreach (explode("\n",$o['text']) as $i=>$paragraph) {
            $line=match ($o['list']??'') {'bullet'=>'• ','number'=>($i+1).'. ',default=>''};
            foreach (preg_split('/([^\p{Latin}\d ]| +)/u',$paragraph,-1,PREG_SPLIT_DELIM_CAPTURE|PREG_SPLIT_NO_EMPTY) as $word) {
                if ($line!==''&&$measure($line.$word)>$w) { $lines[]=$line;$line=''; }
                $line.=$word;
                if (count($lines)>$h/$step+1) break 2;
            }
            $lines[]=$line;
            if (count($lines)>$h/$step+1) break;
        }
        $space=max(0,$h-$step*count($lines));
        $baseline=$y+$size+match ($o['vAlign']??'') {'middle'=>$space/2,'bottom'=>$space,default=>0};
        $ink=self::color($o['color']??'#172021')|((int)round(127*(1-($o['textOpacity']??100)/100))<<24);
        imageSetClip($im,(int)$x,(int)$y,(int)($x+$w-1),(int)($y+$h-1));
        foreach ($lines as $line) {
            $length=$measure($line);
            $space=$w-$length;
            $start=(int)round($x+match($o['align']??''){ 'right'=>$space,'center'=>$space/2,default=>0 });
            imagettftext($im,$pt,0,$start,(int)round($baseline),$ink,$font,$line);
            foreach (['underline'=>.12,'strike'=>-.34] as $key=>$factor) if (!empty($o[$key])) {
                $pos=(int)round($baseline+$size*$factor);
                imageline($im,$start,$pos,$start+$length,$pos,$ink);
            }
            $baseline+=$step;
        }
        imagesetclip($im,0,0,1279,719);
    }

    private static function edges(float $start,float $width,int $count,array $weights): array
    {
        $edges=[(int)$start];
        $total=$weights?array_sum($weights):$count;
        for ($i=0;$i<$count;$i++) {
            $start+=$width*($weights[$i]??1)/$total;
            $edges[]=(int)round($start);
        }
        return $edges;
    }

    private static function chart(\GdImage $im,array $o): void
    {
        [$x,$y,$w,$h]=$o['box'];
        $rows=$o['rows'];$font=$o['fontSize']??($o['kind']==='table'?20:18);
        $fill=$o['fill']??self::COLORS[0];
        $ink=$o['color']??'#172021';
        if ($o['kind']==='table') {
            $xs=self::edges($x,$w,count($rows[0]),$o['colWidths']??[]);
            $ys=self::edges($y,$h,count($rows),$o['rowHeights']??[]);
            $merged=[];
            foreach ($o['merges']??[] as [$r,$c,$rh,$cw]) {
                for ($i=$r;$i<$r+$rh;$i++) for ($j=$c;$j<$c+$cw;$j++) $merged[$i][$j]=false;
                $merged[$r][$c]=[$rh,$cw];
            }
            foreach ($rows as $i=>$row) foreach ($row as $j=>$cell) {
                if (($merged[$i][$j]??null)===false) continue;
                [$rh,$cw]=$merged[$i][$j]??[1,1];
                $a=$xs[$j];$b=$ys[$i];$right=$xs[$j+$cw];$bottom=$ys[$i+$rh];
                $header=(!$i&&($o['headerRow']??true))||(!$j&&!empty($o['headerColumn']));
                $style=$o['cells'][$i.':'.$j]??[];
                $background=$style['fill']??($header?$fill:($i%2&&($o['bandedRows']??true)?'#f2f5fa':'#ffffff'));
                imagefilledrectangle($im,$a,$b,$right-1,$bottom-1,self::color($background));
                if ($cell==='') continue;
                self::text($im,$style+['text'=>$cell,'fontSize'=>$font,'color'=>$header?ArtDirection::headerInk($fill):$ink,
                    'box'=>[$a+5,$b+4,max(1,$right-$a-10),max(1,$bottom-$b-8)],'vAlign'=>$o['vAlign']??'middle',
                    'bold'=>$o['bold']??$header]+$o);
            }
            return;
        }
        $keys=array_shift($rows);$n=count($rows);$step=$w/$n;
        $series=count($keys)-1;$low=$high=0;$sum=0;
        foreach ($rows as $row) foreach (array_slice($row,1) as $v) {
            $low=min($low,(float)$v);$high=max($high,(float)$v);
        }
        foreach ($rows as $row) $sum+=max(0,(float)$row[1]);
        $scale=($h-3*$font)/max(.000001,$high-$low);
        $zero=$y+$font+$high*$scale;
        $last=[];$angle=0;
        foreach ($rows as $i=>$row) {
            $mid=$x+($i+.5)*$step;
            self::text($im,['text'=>$row[0],'align'=>'center','fontSize'=>$font,'color'=>$ink,'box'=>[$x+$i*$step,$y+$h-1.6*$font,$step,$font*1.6]]);
            if ($o['chart']==='pie'&&$sum>0) {
                $to=$angle+360*max(0,(float)$row[1])/$sum;
                $d=max(1,(int)min($w,$h-3*$font));
                if ($to>$angle) imagefilledarc($im,(int)($x+$w/2),(int)($y+$d/2),$d,$d,(int)$angle,(int)$to,self::color($i?self::COLORS[$i%6]:$fill),IMG_ARC_PIE);
                $angle=$to;continue;
            }
            for ($j=1;$j<=$series;++$j) {
                if ($row[$j]==='') { unset($last[$j]);continue; }
                $cy=(int)($zero-$row[$j]*$scale);
                $color=self::color($j===1?$fill:self::COLORS[($j-1)%6]);
                if ($o['chart']==='line') {
                    if (isset($last[$j])) {
                        imagesetthickness($im,3);
                        imageline($im,(int)($mid-$step),$last[$j],(int)$mid,$cy,$color);
                        imagesetthickness($im,1);
                    }
                    imagefilledellipse($im,(int)$mid,$cy,8,8,$color);
                    $last[$j]=$cy;
                } else {
                    $bar=.7*$step/$series;$bx=$mid-.35*$step+($j-1)*$bar;
                    imagefilledrectangle($im,(int)$bx,$cy,(int)($bx+$bar-1),(int)$zero,$color);
                }
            }
        }
    }

    private static function image(\GdImage $im,int $t,int $u,int $id,array $bounds,?array $crop=null): void
    {
        [$x,$y,$w,$h]=$bounds;
        $src=imagecreatefromstring(Assets::image($t,$u,$id));
        if (!$src) throw new InvalidArgumentException('审稿图片不可用');
        $iw=imagesx($src);$ih=imagesy($src);
        if ($crop===null) {
            $factor=max($w/$iw,$h/$ih);
            $sw=max(1,(int)round($w/$factor));$sh=max(1,(int)round($h/$factor));
            $left=(int)(($iw-$sw)/2);$top=(int)(($ih-$sh)/2);
        } else {
            [$l,$a,$r,$b]=$crop;
            $left=(int)($iw*$l/100);$top=(int)($ih*$a/100);
            $sw=max(1,(int)round($iw*(100-$l-$r)/100));$sh=max(1,(int)round($ih*(100-$a-$b)/100));
        }
        imagecopyresampled($im,$src,$x,$y,$left,$top,$w,$h,$sw,$sh);
    }

    private static function paint(\GdImage $im,int $t,int $u,array $bounds,string $base,array $paint): void
    {
        [$x,$y,$w,$h]=$bounds;
        $type=$paint['type']??'solid';
        $opacity=(int)round($paint['opacity']??100);
        if ($type==='none'||!$opacity) return;
        $tile=imagecreatetruecolor($w,$h);
        $from=self::color($base);
        imagefill($tile,0,0,$from);
        if ($type==='image') self::image($tile,$t,$u,$paint['asset_id'],[0,0,$w,$h]);
        if ($type==='gradient') {
            $to=self::color($paint['end']);
            $angle=deg2rad($paint['angle']);
            $dx=sin($angle);$dy=-cos($angle);
            $span=abs($dx)*$w+abs($dy)*$h;
            $radius=hypot($w,$h);
            imagesetthickness($tile,3);
            for ($i=0;$i<=ceil($span);$i++) {
                $mix=min(1,$i/$span);
                $ink=0;
                foreach ([0,8,16] as $k) $ink|=(int)round((($from>>$k)&255)*(1-$mix)+(($to>>$k)&255)*$mix)<<$k;
                $a=$w/2+($i-$span/2)*$dx;$b=$h/2+($i-$span/2)*$dy;
                imageline($tile,(int)($a+$dy*$radius),(int)($b-$dx*$radius),(int)($a-$dy*$radius),(int)($b+$dx*$radius),$ink);
            }
        }
        imagecopymerge($im,$tile,$x,$y,0,0,$w,$h,$opacity);
    }

    public static function jpeg(int $t,int $u,array $slide): string
    {
        if (!self::available()) throw new InvalidArgumentException('缺少审稿字体或图形组件');
        $im=imagecreatetruecolor(1280,720);
        imagefill($im,0,0,0xffffff);
        self::paint($im,$t,$u,[0,0,1280,720],$slide['background'],$slide['paint']??[]);
        foreach ($slide['objects'] as $o) {
            [$x,$y,$w,$h]=array_map('intval',$o['box']);
            if (isset($o['paint'])&&in_array($o['kind'],['text','chart'],true)) {
                self::paint($im,$t,$u,[$x,$y,$w,$h],$o['fill']??'#ffffff',$o['paint']);
            }
            switch ($o['kind']) {
                case 'text': self::text($im,$o);break;
                case 'image':
                    self::image($im,$t,$u,$o['asset_id'],[$x,$y,$w,$h],($o['fit']??'')==='cover'?null:($o['crop']??[0,0,0,0]));
                    break;
                case 'shape':
                    if (($o['paint']['type']??'')==='none') break;
                    if (isset($o['paint'])&&empty($o['geometry'])&&empty($o['points'])) {
                        self::paint($im,$t,$u,[$x,$y,$w,$h],$o['fill']??'#dddddd',$o['paint']);
                        break;
                    }
                    $fill=self::color($o['fill']??'#dddddd');$r=(int)min($o['radius']??0,$w/2,$h/2);
                    if (!empty($o['points'])) {
                        $vertices=[];
                        foreach ($o['points'] as $i=>$n) $vertices[]=(int)round($i%2?$y+$h*$n/100:$x+$w*$n/100);
                        imagefilledpolygon($im,$vertices,$fill);
                        break;
                    }
                    if (isset($o['geometry'])) {
                        if ($o['geometry']==='ellipse') {
                            imagefilledellipse($im,$x+intdiv($w,2),$y+intdiv($h,2),$w,$h,$fill);
                            break;
                        }
                        $a=$x+$w;$b=$y+$h;$centerX=$x+$w/2;$v=$y+$h/2;$d=min($w,$h)/4;
                        $points=match ($o['geometry']) {
                            'triangle'=>[$x,$b,$centerX,$y,$a,$b],
                            'rtTriangle'=>[$x,$y,$x,$b,$a,$b],
                            'diamond'=>[$x,$v,$centerX,$y,$a,$v,$centerX,$b],
                            'parallelogram'=>[$x+$d,$y,$a,$y,$a-$d,$b,$x,$b],
                            'hexagon'=>[$x+$d,$y,$a-$d,$y,$a,$v,$a-$d,$b,$x+$d,$b,$x,$v],
                            'chevron'=>[$x,$y,$a-2*$d,$y,$a,$v,$a-2*$d,$b,$x,$b,$x+2*$d,$v],
                        };
                        imagefilledpolygon($im,array_map('intval',$points),$fill);
                        break;
                    }
                    if (!$r) imagefilledrectangle($im,$x,$y,$x+$w-1,$y+$h-1,$fill);
                    else {
                        if ($w>2*$r) imagefilledrectangle($im,$x+$r,$y,$x+$w-$r-1,$y+$h-1,$fill);
                        if ($h>2*$r) imagefilledrectangle($im,$x,$y+$r,$x+$w-1,$y+$h-$r-1,$fill);
                        foreach ([$x+$r,$x+$w-$r] as $a) foreach ([$y+$r,$y+$h-$r] as $b) imagefilledellipse($im,$a,$b,$r*2,$r*2,$fill);
                    }
                    break;
                default:self::chart($im,$o);
            }
        }
        ob_start();
        try { imagejpeg($im,null,86);return (string)ob_get_contents(); }
        finally { ob_end_clean(); }
    }
}
