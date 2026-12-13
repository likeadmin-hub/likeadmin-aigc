<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

/** Layout in the editor's 1280 × 720 coordinate space. All rules, labels and values remain native objects. */
final class ReportCanvas
{
    private array $objects=[];
    private ?string $photoId=null;
    private string $paper='#101413', $ink='#F5F3ED', $accent='#C29962', $muted='#A5ABA6', $line='#414744';
    private string $heading='Noto Serif SC';
    private const MONO='IBM Plex Mono';

    private function __construct(private array $page,private int $year,private bool $photo,private int $asset)
    {
        if ($page['type']==='market') $this->paper='#151A18';
    }

    private function text(string $s,int $x,int $y,int $w,int $h,int $size,string $color='',string $font='',bool $bold=false,string $align='left'): void
    {
        $s=trim($s);
        if ($s==='') return;
        // Reserve breathing room for CJK fallback fonts and the PowerPoint line box.
        $lines=explode("\n",$s);
        $fits=static function(int $px) use($lines,$w,$h) {
            $rows=0;
            foreach ($lines as $line) $rows+=max(1,ceil(mb_strwidth($line)*.55*$px/$w));
            return $rows*$px*1.25<=$h;
        };
        while ($size>13&&!$fits($size)) --$size;
        if (!$fits($size)) {
            $max=max(2,(int)floor($h/($size*1.25))*(int)floor($w/($size*.55))-4);
            $this->overflow[]=$s;
            $s=mb_strimwidth(str_replace("\n",' ',$s),0,$max,'…');
        }
        $this->objects[]=['object_id'=>Deck::id(),'kind'=>'text','text'=>$s,'box'=>[$x,$y,$w,$h],
            'color'=>$color?:$this->ink,'font'=>$font?:'Microsoft YaHei','fontSize'=>$size,'bold'=>$bold,'align'=>$align];
    }

    private array $overflow=[];
    private function rule(int $x,int $y,int $w,int $h=1,string $color='',int $radius=0): void
    {
        $this->objects[]=['object_id'=>Deck::id(),'kind'=>'shape','box'=>[$x,$y,$w,$h],'fill'=>$color?:$this->line,'radius'=>$radius];
    }

    private function picture(int $x,int $y,int $w,int $h): void
    {
        if (!$this->photo) return;
        $this->photoId=Deck::id();
        $this->objects[]=['object_id'=>$this->photoId,'box'=>[$x,$y,$w,$h],'name'=>'配图']+
            ($this->asset?['kind'=>'image','asset_id'=>$this->asset,'fit'=>'cover']:['kind'=>'shape','fill'=>$this->line]);
    }

    private function masthead(array $art): void
    {
        $type=$this->page['type'];
        $w=$type==='cover'&&$this->photo?693:1146;
        $default=match($type) {
            'cover'=>range(1,12),'timeline'=>[4,5,6,10,11,12],'market'=>[6],'action'=>[12],default=>[10,11,12]
        };
        $months=array_intersect(range(1,12),array_filter((array)($art['months']??[]),'is_int'));
        if (!$months || $type==='cover') $months=$default;
        for ($i=1;$i<=12;++$i) {
            $x=67+($i-1)*36;
            $active=in_array($i,$months,true);
            $this->text(sprintf('%02d',$i),$x,56,30,23,15,$active?$this->ink:$this->muted,self::MONO);
            if ($active) $this->rule($x,81,18,2,$this->accent);
        }
        $caption=is_string($art['caption']??null)?trim($art['caption']):'';
        if (preg_match('/[\d%]|增长|下滑|突破|达成|完成|领先|审计/u',$caption)) $caption='';
        $label=$type==='cover'?'FULL YEAR  '.$this->year:'FY '.($type==='action'?$this->year+1:$this->year).'    '.mb_substr($caption,0,12);
        $this->text($label,67+$w-270,56,270,24,15,$this->accent,self::MONO,false,'right');
        $this->rule(67,96,$w);
    }

    private function headline(int $x,int $y,int $w,int $h,int $size=43): void
    {
        $this->text($this->page['title'],$x,$y,$w,$h,$size,'',$this->heading,true);
    }

    private function cover(): void
    {
        $p=$this->page;
        $w=$this->photo?690:1090;
        $this->picture(813,59,400,602);
        $this->text('A N N U A L    R E V I E W',67,137,$w,25,16,$this->accent,self::MONO);
        $title=preg_replace('/^((?:19|20)\d{2}\s*年(?:度)?)\s*[·｜|：:]?\s*/u',"$1\n",$p['title']);
        $this->text($title,65,173,$w,202,79,'',$this->heading,true);
        $this->text($p['summary'],67,395,$w,94,28);
        $this->rule(67,559,$w);
        foreach (['ENTITY','PRESENTER'] as $i=>$tag) {
            $x=67+$i*(int)($w*.52);
            $this->text($tag,$x,586,300,22,14,$this->muted,self::MONO);
            $item=$p['items'][$i]??[];
            $this->text($item['detail']??($item['label']??''),$x,613,310,51,20);
        }
    }

    private function value(string $s,int $x,int $y,int $w,bool $first,int $size=60): void
    {
        $col=$first?$this->accent:$this->ink;
        if (preg_match('/^(\[XX\]|[-+]?\d[\d.,]*)\s*([%\p{Han}]{1,4})$/iu',$s,$m) && mb_strlen($m[1])<=5) {
            $split=(int)($w*.69);
            $this->text($m[1],$x,$y,$split,80,$size,$col,'Arial',true);
            $this->text($m[2],$x+$split+3,$y+(int)($size*.57),$w-$split-3,36,20,$this->muted);
        } else $this->text($s,$x,$y,$w,80,$size,$col,'Arial',true);
    }

    private function metrics(): void
    {
        $p=$this->page;
        $this->headline(67,128,1146,63);
        $this->text($p['summary'],67,205,1130,65,23,$this->muted);
        $n=max(1,count($p['items']));
        $w=(int)floor((1146-24*($n-1))/$n);
        foreach ($p['items'] as $i=>$item) {
            $x=67+($w+24)*$i;
            $this->rule($x,292,$w,2,$i?$this->muted:$this->accent);
            $this->text($item['label'],$x,315,$w,36,21,$this->muted);
            $this->value($item['value']?:'[XX]',$x,364,$w,!$i,64);
            $this->text($item['detail'],$x,453,$w,72,18);
        }
        $this->rule(67,543,1146);
        foreach ($p['insights'] as $i=>$s) {
            $x=67+$i*600;
            $this->text('0'.($i+1),$x,573,39,28,17,$this->accent,self::MONO);
            $this->text($s,$x+47,571,495,92,20,$this->muted);
        }
    }

    private function market(): void
    {
        $p=$this->page;
        $w=$this->photo?573:1146;
        $this->picture(693,128,520,543);
        $this->headline(67,126,$w,108);
        $this->text($p['summary'],67,248,$w,64,21,$this->muted);
        $this->rule(67,322,$w);
        if ($p['rows']) {
            $this->objects[]=['object_id'=>Deck::id(),'kind'=>'chart','chart'=>'line','rows'=>$p['rows'],'source'=>$p['evidence'],
                'box'=>[67,330,$w,182],'fill'=>$this->accent,'color'=>$this->ink,'fontSize'=>16];
        } else {
            $this->text($p['insights'][0]??'季度观察',67,343,$w-180,32,18);
            $this->text('季度数据待补',67+$w-170,343,170,32,16,$this->muted,'',false,'right');
            // No invented upward curve. These are independent editable quarter values.
            $cw=(int)($w/4);
            foreach (range(0,3) as $j) {
                $x=67+$cw*$j;
                $this->text('[XX]',$x,390,$cw-10,46,30,$j===3?$this->accent:$this->ink,'Arial',true);
                $this->rule($x,443,$cw-10,2,$j===3?$this->accent:$this->line);
                $this->text('Q'.($j+1),$x,460,$cw-10,25,16,$this->muted,self::MONO);
            }
        }
        $this->rule(67,521,$w);
        foreach (array_slice($p['items'],0,2) as $i=>$item) {
            $x=67+(int)(($w+24)/2)*$i;
            $cw=(int)(($w-24)/2);
            $this->text($item['label'],$x,540,$cw,30,18,$this->muted);
            $this->text($item['value']?:'[XX]',$x,575,$cw,46,33,$i?$this->accent:$this->ink,'',true);
            $this->text($item['detail'],$x,626,$cw,60,16,$this->muted);
        }
    }

    private function timeline(): void
    {
        $p=$this->page;
        $this->text('M I L E S T O N E S',67,138,304,26,15,$this->accent,self::MONO);
        $this->headline(67,190,293,156,39);
        $this->text($p['summary'],67,370,276,175,21,$this->muted);
        $this->rule(375,132,1,530);
        $this->rule(421,240,791,2);
        foreach (range(0,3) as $i) {
            $x=421+$i*205;
            $a=$p['items'][$i]??[];
            $tone=$i%2?$this->accent:$this->muted;
            $this->text(sprintf('%02d – %02d',$i*3+1,$i*3+3),$x,171,176,31,17,$tone,self::MONO,false,'center');
            $this->rule($x+87,213,1,56,$tone);
            $this->rule($x+81,234,14,14,$tone,7);
            $this->text('Q'.($i+1),$x,283,176,36,23,$tone,self::MONO,true,'center');
            $this->rule($x,365,176,2,$tone);
            $this->text($a['label']??'',$x,394,176,65,23,'',$this->heading,true);
            $this->text($a['detail']??'',$x,473,176,110,18,$this->muted);
            $this->rule($x,603,176);
            $this->text($a['value']??'',$x,624,176,46,18,$tone);
        }
    }

    private function compare(): void
    {
        $p=$this->page;
        $this->text('R E V I E W   /   P R E S S U R E   P O I N T S',67,127,1110,25,14,$this->muted,self::MONO);
        $this->headline(67,161,1146,62);
        foreach (range(0,1) as $i) {
            $x=67+600*$i;
            $this->rule($x,245,546,2,$this->muted);
            $this->text($p['insights'][$i]??'',$x,267,546,39,26,'',$this->heading,true);
            foreach (range(0,1) as $j) {
                $y=329+122*$j;
                $a=$p['items'][$i*2+$j]??[];
                $this->text($a['label']??'',$x,$y,342,37,22,'','',true);
                $this->text($a['value']??'',$x+350,$y+2,196,31,17,$this->accent,'',false,'right');
                $this->text($a['detail']??'',$x,$y+45,530,55,19,$this->muted);
                $this->rule($x,$y+103,546);
            }
        }
        $this->rule(67,603,33,3,$this->accent);
        $this->text($p['summary'],67,620,1146,54,21);
    }

    private function action(): void
    {
        $p=$this->page;
        $w=$this->photo?639:1146;
        $this->picture(760,128,453,573);
        $this->headline(67,127,$w,109,42);
        $this->text($p['summary'],67,244,$w,56,20,$this->muted);
        foreach ($p['items'] as $i=>$item) {
            $y=312+$i*92;
            $this->rule(67,$y,$w,$i?1:2,$i?$this->line:$this->accent);
            $this->text($item['label'],67,$y+12,$w-228,33,22,'','',true);
            $this->text($item['value']?:'0'.($i+1),67+$w-214,$y+15,214,27,16,$this->accent,'',false,'right');
            $this->text($item['detail'],67,$y+51,$w,37,18,$this->muted);
        }
        if ($p['type']==='action') $this->text('FY '.($this->year+1).'   /   01 — 12',67,677,$w,22,15,$this->accent,self::MONO);
    }

    public static function compose(array $page,int $year,array $art,bool $photo,int $asset=0): array
    {
        $grid=new self($page,$year,$photo,$asset);
        $grid->masthead($art);
        match ($page['type']) {
            'cover'=>$grid->cover(), 'metrics'=>$grid->metrics(), 'timeline'=>$grid->timeline(),
            'market'=>$grid->market(), 'compare'=>$grid->compare(), default=>$grid->action()
        };
        $slide=['slide_id'=>Deck::id(),'background'=>$grid->paper,'objects'=>$grid->objects,
            'notes'=>trim(implode("\n",array_merge([$page['notes']?:$page['summary'],$page['evidence']],$grid->overflow)))];
        $slide=Deck::check(['schema_version'=>'deck.v2','slides'=>[$slide]],1,[$asset])['slides'][0];
        $warnings=ArtDirection::inspect($slide);
        if ($grid->overflow) $warnings[]='部分长文已收进备注';
        return ['slide'=>$slide,'photoId'=>$grid->photoId,'warnings'=>$warnings];
    }
}
