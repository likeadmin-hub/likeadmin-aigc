<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Compile layout candidates into bounded, editable slide objects. No model HTML or arbitrary URLs. */
final class ArtDirection
{
    public const RULES=<<<'PROMPT'
你是演示文稿美术指导。只返回 JSON {"candidates":[{"background":"#ffffff","objects":[...]}]}。
提供两套不同构图，按重要度建立视觉层级。画布 1280×720，文字距边至少 48，正文 22–34，标题 48–104。
采用杂志式网格、非对称留白和有意义的对齐，深浅页交替要有叙事目的。不要把所有页面做成卡片。
每个对象有 kind、box:[x,y,width,height]，按从底到顶排序。文本 kind=text, text,fontSize,color,bold,align(left|center|right)，顶部对齐，行高1.2。形状 kind=shape,fill,radius。颜色只用 #RRGGBB。
必须逐字保留标题，表达摘要，信息不可虚构。标题以外必须保留摘要的实质内容，不画空卡片。若需要图像，必须预留 kind=photo 的矩形，不能压字。若有数据表，使用一个 kind=data 并设置 chart 为 bar/line/pie/table，预留至少 460×260。不要重复上一页构图。
PROMPT;

    public static function evidence(array $plan,string $facts,int $count,?int $year=null): array
    {
        if (count($plan)!==$count) throw new InvalidArgumentException('大纲页数不符，请重试');
        $pages=[];
        foreach (array_values($plan) as $i=>$p) {
            $page=[];
            foreach (['title'=>120,'summary'=>600,'notes'=>2400,'visual'=>800,'evidence'=>500] as $k=>$limit) {
                $page[$k]=Deck::text($p[$k]??'',$limit,$k==='title');
            }
            $rows=$p['rows']??[];
            if (!is_array($rows)||count($rows)>14) $rows=[];
            if ($rows) foreach ($rows as $row) {
                if (!is_array($row)||count($row)!==count($rows[0])||count($row)>7||count($row)<2) { $rows=[]; break; }
                foreach ($row as $cell) if (!is_scalar($cell)||!self::supported((string)$cell,$facts)) { $rows=[]; break 2; }
            }
            // One unsupported figure in notes must not erase valid headings or copy.
            foreach (['title','summary','notes'] as $field) {
                if (self::supported($page[$field],$facts,$year)) continue;
                $page[$field]=preg_replace_callback('/(?<![\d.])[-+]?\d+(?:[,.]\d+)*%?(?:年度|年)?/u',
                    static fn($m)=>self::supported($m[0],$facts,$year)?$m[0]:'[XX]',$page[$field]);
                $page['missing']=true;
            }
            if (!empty($p['rows'])&&!$rows) $page['missing']=true;
            if (!str_contains($facts,$page['evidence'])) $page['evidence']='';
            $pages[]=$page+['rows'=>$rows];
        }
        return $pages;
    }
    public static function supported(string $value,string $facts,?int $year=null): bool
    {
        if ($year!==null) {
            // Calendar labels are navigation, not evidence for a KPI of the same magnitude.
            $value=preg_replace('/(?<!\d)(?:'.$year.'|'.($year+1).')(?=年度|年)/u','',$value);
        }
        preg_match_all('/(?<![\d.])[-+]?\d+(?:[,.]\d+)*%?/u',$value,$a);
        preg_match_all('/(?<![\d.])[-+]?\d+(?:[,.]\d+)*%?/u',$facts,$b);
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

    public static function inspect(array $page): array
    {
        $warnings=[]; $occupied=[];
        foreach ($page['objects'] as $i=>$o) {
            if ($o['kind']==='shape'&&($o['name']??'')!=='配图') continue;
            [$x,$y,$w,$h]=$o['box'];
            if ($o['kind']==='text') {
                $bg=$page['background'];
                foreach (array_slice($page['objects'],0,$i) as $layer) {
                    [$a,$b,$c,$d]=$layer['box'];
                    if ($layer['kind']==='shape'&&$x>=$a&&$y>=$b&&$x+$w<=$a+$c&&$y+$h<=$b+$d) $bg=$layer['fill']??$bg;
                }
                $l=self::luminance($bg);$f=self::luminance($o['color']??'#172021');
                if ((max($l,$f)+.05)/(min($l,$f)+.05)<3) $warnings[]='文字对比度不足';
                $size=$o['fontSize']??28;
                $lines=0;
                foreach (explode("\n",$o['text']??'') as $line) $lines+=max(1,ceil(mb_strwidth($line)*.52*$size/$w));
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

    private static function alternative(array $p,int $i,array $direction,bool $photo): array
    {
        $bg=Deck::color($direction['paper']??'','#f6f3eb');
        $ink=Deck::color($direction['ink']??'','#142c30');
        $accent=Deck::color($direction['accent']??'','#dd6133');
        if (!$i||$i%4===3) [$bg,$ink]=[$ink,$bg];
        $data=!empty($p['rows']);
        $visual=$data||$photo;
        $left=$visual&&$i%2?724:72;
        $width=$visual?490:1120;
        $x=$i%2?56:640;
        $headline=$i?54:76;
        $objects=[
            ['kind'=>'shape','fill'=>$accent,'box'=>[$left,78,78,8]],
            ['kind'=>'text','text'=>$p['title'],'fontSize'=>$headline,'color'=>$ink,'bold'=>true,'box'=>[$left,124,$width,240]],
            ['kind'=>'text','text'=>$p['summary'],'fontSize'=>29,'color'=>$ink,'box'=>[$left,392,$width,250]]
        ];
        if ($visual) $objects[]=['kind'=>$data?'data':'photo','box'=>[$x,64,584,592]];
        else {
            $objects[]=['kind'=>'shape','fill'=>$accent,'box'=>[70,656,min(1120,90+80*$i),4]];
        }
        return ['background'=>$bg,'objects'=>$objects];
    }

    public static function compose(array $candidates,array $p,int $i,array $direction,bool $photo,int $image=0): array
    {
        $best=null; $score=PHP_INT_MAX;
        $candidates=array_slice(array_values($candidates),0,2);
        $candidates[]=self::alternative($p,$i,$direction,$photo);
        foreach ($candidates as $n=>$candidate) {
            $photoId=null; $data=false; $objects=[]; $words='';
            if (!is_array($candidate['objects']??null)) continue;
            foreach (array_slice($candidate['objects'],0,40) as $item) {
                if (!is_array($item)) continue;
                $o=array_intersect_key($item,array_flip(['kind','box','fill','color','text','fontSize','bold','italic','align','radius']));
                $o['object_id']=Deck::id();
                $kind=$o['kind']??'';
                if ($kind==='photo'&&$photo&&!$photoId) {
                    $photoId=$o['object_id'];
                    $o['name']='配图';
                    if ($image) { $o['kind']='image';$o['asset_id']=$image;$o['fit']='cover'; }
                    else { $o['kind']='shape';$o['fill']=Deck::color($direction['accent']??'','#b9c2c4'); }
                } elseif ($kind==='data'&&!$data&&$p['rows']) {
                    $data=true;
                    $o['rows']=$p['rows'];$o['source']=$p['evidence'];
                    $o['color']=self::luminance(Deck::color($candidate['background']??'','#ffffff'))>.3?'#16242a':'#f5f6fa';
                    $chart=$item['chart']??'table';
                    foreach (array_slice($p['rows'],1) as $row) foreach (array_slice($row,1) as $cell) if (!is_numeric($cell)) $chart='table';
                    $o['kind']=$chart==='table'||count($p['rows'])<2?'table':'chart';
                    $o['chart']=$chart;
                    if ($o['kind']==='table') $o['color']='#16242a';
                } elseif ($kind==='text'&&is_string($o['text']??null)) {
                    if (!self::supported($o['text'],Deck::encode(array_intersect_key($p,array_flip(['title','summary','rows','evidence','notes']))))) continue;
                    $words.=$o['text'];
                    $o['fontSize']=min(130,max(16,(int)($o['fontSize']??28)));
                    if (isset($o['box'][3])&&is_numeric($o['box'][3])&&is_numeric($o['box'][2])) {
                        $w=max(1,(float)$o['box'][2]); $h=(float)$o['box'][3];
                        while ($o['fontSize']>16&&ceil(mb_strwidth($o['text'])*.53*$o['fontSize']/$w)*$o['fontSize']*1.2>$h) $o['fontSize']--;
                    }
                } elseif ($kind!=='shape') continue;
                $objects[]=$o;
            }
            if (!$words||!str_contains($words,$p['title'])||($p['rows']&&!$data)||($photo&&!$photoId&&!$data)) continue;
            if ($n<count($candidates)-1 && !$data && mb_strlen(trim($p['summary']))>=10 &&
                mb_strlen(str_replace($p['title'],'',$words))<min(14,mb_strlen($p['summary'])/2)) continue;
            $notes=trim(($p['notes']?:$p['summary'])."\n".$p['evidence']);
            $slide=['slide_id'=>Deck::id(),'background'=>$candidate['background']??'#ffffff','notes'=>$notes,'objects'=>$objects];
            try {
                $slide=Deck::check(['schema_version'=>'deck.v2','slides'=>[$slide]],1,[$image])['slides'][0];
            } catch (\Throwable) { continue; }
            $warnings=self::inspect($slide);
            $grade=count($warnings)*10+$n;
            if ($grade<$score) {
                $score=$grade;
                $best=compact('slide','photoId','warnings');
            }
        }
        if (!$best) throw new InvalidArgumentException('无法排版，请精简大纲后重新生成');
        return $best;
    }
}
