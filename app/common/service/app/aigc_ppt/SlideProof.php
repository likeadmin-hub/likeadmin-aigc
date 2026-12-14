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

    private static function text(\GdImage $im,array $o): void
    {
        [$x,$y,$w,$h]=$o['box'];
        $size=$o['fontSize']??28;
        $family=preg_match('/Serif|Song|宋|明朝|Times/i',$o['font']??'')?'Serif':'Sans';
        $font=self::font('Noto'.$family.'CJK-'.(empty($o['bold'])?'Regular':'Bold').'.ttc')
            ?? self::font('NotoSansCJK-Regular.ttc');
        if ($font===null) throw new InvalidArgumentException('视觉审稿缺少渲染字体');
        $pt=$size*.75;
        $measure=static function(string $s)use($pt,$font):int {
            $dim=imagettfbbox($pt,0,$font,$s);
            return $dim[2]-$dim[0];
        };
        $line='';
        $baseline=$y+$size;
        $draw=static function($line)use($im,$o,$x,$w,$size,$font,$pt,$measure,&$baseline){
            $space=$w-$measure($line);
            $offset=match($o['align']??''){ 'right'=>$space,'center'=>$space/2,default=>0 };
            imagettftext($im,$pt,0,(int)round($x+$offset),(int)round($baseline),self::color($o['color']??'#172021'),$font,$line);
            $baseline+=$size*1.2;
        };
        imageSetClip($im,(int)$x,(int)$y,(int)($x+$w-1),(int)($y+$h-1));
        foreach (preg_split('/(\n|[^\p{Latin}\d ]| +)/u',$o['text'],-1,PREG_SPLIT_DELIM_CAPTURE|PREG_SPLIT_NO_EMPTY) as $word) {
            if ($baseline>$y+$h+$size) break;
            if ($word==="\n"||($line!==''&&$measure($line.$word)>$w)) { $draw($line);$line=''; }
            if ($word!=="\n") $line.=$word;
        }
        if ($line!=='') $draw($line);
        imagesetclip($im,0,0,1279,719);
    }

    private static function chart(\GdImage $im,array $o): void
    {
        [$x,$y,$w,$h]=$o['box'];
        $rows=$o['rows'];$font=$o['fontSize']??($o['kind']==='table'?20:18);
        $fill=$o['fill']??self::COLORS[0];
        $ink=$o['color']??'#172021';
        if ($o['kind']==='table') {
            $cw=$w/count($rows[0]);$rh=$h/count($rows);
            $header=ArtDirection::headerInk($fill);
            foreach ($rows as $i=>$row) foreach ($row as $j=>$cell) {
                $a=$x+$j*$cw;$b=$y+$i*$rh;
                imagefilledrectangle($im,(int)$a,(int)$b,(int)($a+$cw-1),(int)($b+$rh-1),self::color($i?($i%2?'#f2f5fa':'#ffffff'):$fill));
                self::text($im,['text'=>$cell,'fontSize'=>$font,'color'=>$i?$ink:$header,'box'=>[$a+5,$b+4,max(1,$cw-10),max(1,$rh-5)]]);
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

    public static function jpeg(int $t,int $u,array $slide): string
    {
        if (!self::available()) throw new InvalidArgumentException('缺少审稿字体或图形组件');
        $im=imagecreatetruecolor(1280,720);
        imagefill($im,0,0,self::color($slide['background']));
        foreach ($slide['objects'] as $o) {
            [$x,$y,$w,$h]=array_map('intval',$o['box']);
            switch ($o['kind']) {
                case 'text': self::text($im,$o);break;
                case 'image':
                    $src=imagecreatefromstring(Assets::image($t,$u,$o['asset_id']));
                    if (!$src) throw new InvalidArgumentException('审稿图片不可用');
                    $iw=imagesx($src);$ih=imagesy($src);$factor=max($w/$iw,$h/$ih);
                    $sw=(int)round($w/$factor);$sh=(int)round($h/$factor);
                    imagecopyresampled($im,$src,$x,$y,(int)(($iw-$sw)/2),(int)(($ih-$sh)/2),$w,$h,$sw,$sh);
                    unset($src);
                    break;
                case 'shape':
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
                        $a=$x+$w;$b=$y+$h;$u=$x+$w/2;$v=$y+$h/2;$d=min($w,$h)/4;
                        $points=match ($o['geometry']) {
                            'triangle'=>[$x,$b,$u,$y,$a,$b],
                            'rtTriangle'=>[$x,$y,$x,$b,$a,$b],
                            'diamond'=>[$x,$v,$u,$y,$a,$v,$u,$b],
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
