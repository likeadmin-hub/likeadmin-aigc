<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

/** Recompose approved references, never draft new copy. Used only during creation. */
final class NativeLayout
{
    /** Choose the display size and measure together. Keep a near-fitting headline
     * on one line. Longer text gets a balanced measure without inserting breaks. */
    private static function display(string $text,int $width,int $maxSize,int $height): array
    {
        $full=ArtDirection::textExtent($text,$maxSize,$width);
        $single=(int)floor($maxSize*$width/max(1,$full['width']));
        $size=$single>=$maxSize*.68?min($maxSize,$single):$maxSize;
        for (;$size>24;--$size) {
            $extent=ArtDirection::textExtent($text,$size,$width);
            if ($extent['height']+6<=$height) break;
        }
        $extent=ArtDirection::textExtent($text,$size,$width);
        $measure=$width;
        if ($extent['lines']>1&&!str_contains($text,"\n")) {
            $ideal=(int)ceil($extent['width']/$extent['lines']);
            // Leave headroom for the difference between browser and Office fonts.
            for ($w=$ideal;$w<$width;$w+=max(1,intdiv($size,3))) {
                if (ArtDirection::textExtent($text,$size,$w)['lines']<=$extent['lines']) {
                    $measure=min($width,$w+intdiv($size,3));
                    break;
                }
            }
        }
        return [$size,$measure,min($height,$extent['height']+6)];
    }

    public static function candidate(array $page,bool $photo,array $direction,array $rules): ?array
    {
        if (empty($rules['intent'])||!empty($rules['fixed_size'])||!empty($rules['fixed_column'])||
            !empty($rules['requested_style'])||!empty($page['worksheet'])) return null;

        $paper=!empty($rules['white'])?'#FFFFFF':Deck::color($direction['paper']??null,'#FFFFFF');
        $ink=Deck::color($direction['ink']??null,ArtDirection::ink($paper));
        if (ArtDirection::contrast($paper,$ink)<4.5) $ink=ArtDirection::headerInk($paper);
        $accent=Deck::color($direction['accent']??null,$ink);
        if (ArtDirection::contrast($paper,$accent)<3) $accent=$ink;
        $head=!empty($rules['navy'])?'#142C50':$ink;
        $peer=$rules['body_heading']??[];
        $font=match($peer['font']??'') {'Noto Serif SC'=>'serif','IBM Plex Mono'=>'mono',default=>'sans'};
        $x=$peer['x']??72;$y=$peer['y']??52;$width=1280-2*$x;
        $size=$peer['size']??54;
        $copy=CreativeDirection::copy($page);
        $keys=array_keys($copy);
        $objects=[];
        $put=static function(string $key,int $left,int $top,int $w,int $h,int $px,string $color,bool $bold=false,string $align='left')
            use (&$objects,$font): void {
            $objects[]=[$key,$left,$top,$w,$h,$px,$color,$bold?700:400,$align,$font];
        };
        $line=static function(int $left,int $top,int $w) use (&$objects,$accent,$rules): void {
            if (empty($rules['plain'])) $objects[]=['shape',$left,$top,$w,2,$accent,'rect',0];
        };
        $opening=$rules['intent']==='opening';
        $data=!empty($page['rows']);
        $lead=isset($copy['summary']);
        $blocks=array_slice($keys,$lead?2:1);
        $n=count($blocks);

        if (!$data&&!$photo&&!$n) {
            // With no illustration, use the type itself as the focal point.
            [$px,$tw,$th]=self::display($copy['title'],$width,$opening?128:102,$lead?380:510);
            $spacing=0;
            if ($lead) {
                [$sub,$sw,$sh]=self::display($copy['summary'],$width,min(36,(int)floor($px*.55)),168);
                $spacing=$sh+min(36,(int)ceil($px*.28));
            }
            $top=intdiv(700-$th-$spacing,2);
            $put('title',intdiv(1280-$tw,2),$top,$tw,$th,$px,$head,true,'center');
            if ($lead) {
                $color=ArtDirection::contrast($paper,$accent)>=4.5?$accent:$ink;
                $put('summary',intdiv(1280-$sw,2),$top+$th+$spacing-$sh,$sw,$sh,$sub,$color,false,'center');
            }
        } elseif ($photo&&!$data) {
            $textWidth=$n>2?548:500;
            $mediaX=$x+$textWidth+48;
            $objects[]=['photo',$mediaX,0,1280-$mediaX,720];
            $px=$opening?68:$size;
            $th=min(210,ArtDirection::textExtent($copy['title'],$px,$textWidth)['height']+4);
            $top=$n?60:intdiv(($lead?516:684)-$th,2);
            $put('title',$x,$top,$textWidth,$th,$px,$head,true);
            $rest=array_slice($keys,1);
            $top+=$th+28;
            $step=intdiv(666-$top,max(1,count($rest)));
            foreach ($rest as $i=>$key) {
                $put($key,$x,$top+$i*$step,$textWidth,$step-12,$key==='summary'?34:28,$ink);
            }
        } else {
            // Keep short headings on a single line. Give longer headings a real second line.
            $title=ArtDirection::textExtent($copy['title'],$size,$width);
            $two=$title['lines']>1&&$title['width']>$width*1.18;
            $h=(int)ceil($size*($two?2.8:1.4));
            $headingWidth=$width;
            if ($two&&$title['lines']===2&&!str_contains($copy['title'],"\n")) {
                // Balance the lines through the editable box, preserving the author's text.
                $balanced=(int)ceil($title['width']*.54);
                if ($balanced<$width&&ArtDirection::textExtent($copy['title'],$size,$balanced)['lines']===2) {
                    $headingWidth=$balanced;
                }
            }
            $put('title',$x,$y,$headingWidth,$h,$size,$head,true);
            $top=$y+$h+24;
            if ($data) {
                $left=$x;$w=$width;
                if ($photo) {
                    if ($n||$lead) return null;
                    $w=(int)floor($width*.62);
                    $objects[]=['photo',$x+$w+32,$top,$width-$w-32,656-$top];
                } elseif ($n) {
                    $aside=(int)floor($width*.35);
                    $rest=array_slice($keys,1);
                    $step=intdiv(656-$top,count($rest));
                    foreach ($rest as $i=>$key) $put($key,$x,$top+$i*$step,$aside,$step-10,$key==='summary'?34:27,$ink,$key==='summary');
                    $left+=$aside+40;$w-=$aside+40;
                } elseif ($lead) {
                    $dh=min(105,ArtDirection::textExtent($copy['summary'],30,$width)['height']+6);
                    $put('summary',$x,$top,$width,$dh,30,$ink);
                    $top+=$dh+20;
                }
                $objects[]=['data',$left,$top,$w,656-$top,$page['native_chart']??'table',$accent,20];
            } elseif ($rules['intent']==='comparison'&&$n>=2&&$n<=4) {
                if ($lead) {
                    $put('summary',$x,$top,$width,88,30,$ink);
                    $top+=110;
                }
                $cols=$n===3?3:2;
                $col=intdiv($width-48*($cols-1),$cols);
                $top+=min($n===4?34:148,max(20,338-$top));
                $step=intdiv(662-$top,$n===4?2:1);
                foreach ($blocks as $i=>$key) {
                    $a=$x+($i%$cols)*($col+48);$b=$top+intdiv($i,$cols)*$step;
                    $line($a,$b,$col);
                    $put($key,$a,$b+24,$col,$step-40,$n===2?40:($n===3?34:32),$ink);
                }
            } else {
                $stack=in_array($rules['intent'],['sequence','action'],true);
                $left=$x;$w=$width;
                if ($lead&&!$stack&&$n>1) {
                    $aside=(int)floor($width*.39);
                    $put('summary',$x,$top+42,$aside,580-$top,40,$head,true);
                    $left+=$aside+64;$w-=$aside+64;
                } elseif ($lead) {
                    $put('summary',$x,$top,$width,92,32,$ink);
                    $top+=110;
                }
                $step=intdiv(660-$top,max(1,$n));
                foreach ($blocks as $i=>$key) {
                    $b=$top+$i*$step;
                    if ($stack&&$n>1) $line($left,$b,$w);
                    $px=$n<=2?38:30;
                    $extent=ArtDirection::textExtent($copy[$key],$px,$w);
                    $gap=max(8,intdiv($step-$extent['height'],2));
                    $put($key,$left,$b+$gap,$w,$step-$gap-6,$px,$ink);
                }
            }
        }
        return ['background'=>$paper,'objects'=>$objects];
    }
}
