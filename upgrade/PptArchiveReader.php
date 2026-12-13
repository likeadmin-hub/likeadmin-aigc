<?php
declare(strict_types=1);

use app\common\service\app\aigc_ppt\{Deck,ArtDirection};

/**
 * Offline conversion to review drafts. The original archive is never executed.
 * Asset references are unresolved until verified against a user's managed files.
 */
final class PptArchiveReader
{
    public array $review=[];
    public array $assets=[];
    private int $page=0;
    private array $objects=[];
    private array $edits=[];
    private function flag(string $message): void
    {
        $this->review[$this->page][$message]=true;
    }
    private function add(string $kind,array $box,array $style=[],string $key=''): void
    {
        $edit=$this->edits[$key]??null;
        if ($edit) {
            unset($this->edits[$key]);
            if (!empty($edit['hidden'])) return;
            foreach (['x','y','w','h'] as $i=>$field) if (isset($edit[$field])) $box[$i]=$edit[$field];
            if (isset($edit['content'])) $style['text']=$edit['content'];
            if (isset($edit['color'])) $style['color']=$edit['color'];
        }
        [$x,$y,$w,$h]=array_map('floatval',$box);
        if ($x<0||$y<0||$x+$w>1280||$y+$h>720) $this->flag('检查边界及裁切');
        $w=min(1280,max(1,$w));$h=min(720,max(1,$h));
        $id='s'.$this->page.'o'.count($this->objects);
        $this->objects[]=['kind'=>$kind,'object_id'=>$id,'box'=>[min(1280-$w,max(0,$x)),min(720-$h,max(0,$y)),$w,$h]]+$style;
    }
    private function picture(array $box,mixed $data,string $key=''): void
    {
        if (!$data) return;
        $this->flag('复核图片归属并绑定新素材');
        $slot='s'.$this->page.'o'.count($this->objects);
        $this->assets[$slot]=hash('sha256',Deck::encode($data));
        $this->add('shape',$box,['name'=>'图片待绑定','fill'=>'#cfd5dc'],$key);
    }
    private static function cell(mixed $value): string
    {
        if (is_scalar($value)) return (string)$value;
        return implode('',array_column($value['runs']??[],'text'));
    }
    private function data(array $box,array $rows,string $kind,string $chart='bar',string $key=''): void
    {
        if (!$rows) return;
        $matrix=[];
        foreach ($rows as $row) {
            $cells=array_map([self::class,'cell'],array_values((array)$row));
            if (isset($matrix[0])&&count($cells)!==count($matrix[0])) $this->flag('复核数据列');
            $matrix[]=$cells;
        }
        if ($kind==='chart'&&!in_array($chart,['bar','line','pie'],true)) $this->flag('复核图表类型');
        $this->add($kind,$box,['rows'=>$matrix,'chart'=>$chart],$key);
    }
    private function element(array $e,float $x,float $y,string $key,int $depth=0): void
    {
        if ($depth>12) throw new RuntimeException('对象嵌套过深');
        $x+=(float)($e['position']['x']??0);$y+=(float)($e['position']['y']??0);
        $w=(float)($e['size']['width']??400);$h=(float)($e['size']['height']??80);
        $b=[$x,$y,$w,$h];$type=$e['type']??'';
        switch ($type) {
            case 'text':
                $font=$e['font']??[];
                $this->add('text',$b,['text'=>self::cell($e),'fontSize'=>$font['size']??24,'font'=>$font['family']??'Arial',
                    'color'=>$font['color']??'#172021','bold'=>!empty($font['bold']),'rotation'=>$e['rotation']??0,
                    'align'=>$e['alignment']['horizontal']??'left'],$key);
                break;
            case 'chart':
                $series=$e['series']??[];
                if (!$series||!$e['categories']) { $this->flag('复核图表数据'); break; }
                $rows=[['',...array_column($series,'name')]];
                foreach ($e['categories'] as $i=>$label) $rows[]=[$label,...array_map(static fn($s)=>$s['values'][$i]??'',$series)];
                $this->data($b,$rows,'chart',$e['chart_type']??'bar',$key);
                break;
            case 'table':
                $this->data($b,[$e['columns'],...$e['rows']],'table','bar',$key);
                break;
            case 'image':
                $this->picture($b,$e['data']??'',$key);
                break;
            case 'vector':
                $this->flag('复核矢量图形');
                $this->add('shape',$b,['fill'=>Deck::color($e['fill']??'','#e1e6e8')],$key);
                break;
            case 'container':
                if (isset($e['child'])) {
                    if (($e['child']['type']??'')==='vector') $e['child']['size']=$e['size']??[];
                    $this->element($e['child'],$x,$y,$key.'.child',$depth+1);
                }
                break;
            case 'flex':
            case 'group':
            case 'grid':
                $dx=$dy=0;
                foreach ($e['children']??[] as $i=>$child) {
                    if ($type==='grid') {
                        $cols=max(1,(int)$e['columns']);$lines=max(1,ceil(count($e['children'])/$cols));
                        $dx=($i%$cols)*$w/$cols;$dy=intdiv($i,$cols)*$h/$lines;
                    }
                    $this->element($child,$x+$dx,$y+$dy,$key.'.children.'.$i,$depth+1);
                    if ($type==='flex') {
                        if (($e['direction']??'')==='column') $dy+=($child['size']['height']??0)+($e['gap']??0);
                        else $dx+=($child['size']['width']??0)+($e['gap']??0);
                    }
                }
                break;
            default:$this->flag('未知对象，需人工提取');
        }
    }

    private function html(string $raw): void
    {
        if (strlen($raw)>3000000||preg_match('/<!DOCTYPE|<!ENTITY/i',$raw)) throw new RuntimeException('需要人工检查页面结构');
        $this->flag('核对实际画面、图表和层级');
        $dom=new DOMDocument();
        @$dom->loadHTML('<meta charset="utf-8">'.$raw,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING);
        $xp=new DOMXPath($dom);
        foreach ($xp->query('//script|//style|//iframe|//object|//embed|//template') as $node) $node->parentNode->removeChild($node);
        $lines=[];
        foreach ($xp->query('//text()[normalize-space() and not(ancestor::table)]') as $node) $lines[]=trim($node->textContent);
        $step=580/max(1,count($lines));
        foreach ($lines as $i=>$line) $this->add('text',[70,60+$i*$step,1120,$step],
            ['text'=>$line,'fontSize'=>min($i?26:60,max(10,$step*.68)),'bold'=>!$i]);
        foreach ($xp->query('//table') as $table) {
            $rows=[];
            foreach ($xp->query('.//tr',$table) as $tr) {
                $row=[];
                foreach ($xp->query('th|td',$tr) as $cell) $row[]=trim($cell->textContent);
                if ($row) $rows[]=$row;
            }
            $this->data([80,230,1080,400],$rows,'table');
        }
        foreach ($xp->query('//img') as $img) $this->picture([720,160,490,390],$img->getAttribute('src'));
        if ($xp->query('//canvas|//svg')->length) $this->flag('需提取图形和数值');
    }

    public function draft(array $row,array $slides): array
    {
        $doc=Deck::EMPTY;
        if (!$slides) {
            $this->flag('未完成的文稿，核对原始需求和任务状态');
            $slides=[['title'=>$row['title']?:'未完成文稿','summary'=>mb_substr($row['source'],0,500),'notes'=>mb_substr($row['source'],0,15000)]];
        }
        foreach ($slides as $i=>$s) {
            $this->page=$i+1;$this->objects=[];$this->edits=array_column($s['object_edits']??[],null,'key');
            $page=['slide_id'=>'s'.$this->page,'background'=>'#ffffff','notes'=>$s['notes']??''];
            if (!empty($s['html'])) $this->html($s['html']);
            elseif (!empty($s['presenton_layout']['components'])) {
                $this->flag('核对版式、字体和原始图片');
                foreach ($s['presenton_layout']['components'] as $j=>$comp) foreach ($comp['elements']??[] as $n=>$e) {
                    $this->element($e,$comp['position']['x']??0,$comp['position']['y']??0,"components.$j.elements.$n");
                }
            } else {
                $texts=[$s['subtitle']??'',$s['summary']??'',...($s['points']??[])];
                foreach ($s['metrics']??[] as $m) $texts[]=implode(' ',[$m['label'],$m['value'],$m['detail']??'']);
                $p=['title'=>$s['title']?:$row['title'],'notes'=>$s['notes']??'','summary'=>implode("\n",array_filter($texts)),'rows'=>$s['rows']??[],'evidence'=>$s['source_label']??''];
                if (!empty($s['chart'])) {
                    $p['rows']=[['',...(!empty($s['series'])?array_column($s['series'],'name'):['数值'])]];
                    foreach ($s['chart'] as $j=>$v) $p['rows'][]=[$v['label'],...(!empty($s['series'])?array_map(static fn($a)=>$a['values'][$j]??'',$s['series']):[$v['value']])];
                }
                $layout=ArtDirection::compose([],$p,$i,[],false);
                $page['notes']=$layout['slide']['notes'];$page['background']=$layout['slide']['background'];
                foreach ($layout['slide']['objects'] as $object) {
                    $object['object_id']='s'.$this->page.'o'.count($this->objects);
                    if (!empty($s['chart'])&&$object['kind']==='table') {$object['kind']='chart';$object['chart']=$s['chart_type']??'bar';}
                    $this->objects[]=$object;
                }
                foreach ($layout['warnings'] as $warning) $this->flag($warning);
                if (!empty($s['scene'])||!empty($s['frame'])||!empty($s['layout_id'])) $this->flag('复核原布局');
            }
            if (!empty($s['asset'])) $this->picture([720,70,480,580],$s['asset']);
            foreach ($s['figures']??[] as $figure) if (!empty($figure['asset'])) $this->picture([720,70,480,580],$figure['asset']);
            foreach ($this->edits as $key=>$e) {
                if (($e['kind']??'')==='text') $this->add('text',[$e['x'],$e['y'],$e['w'],$e['h']],['text'=>$e['content']??''],$key);
                else $this->flag('核对手工对象补丁');
            }
            if (!$this->objects) $this->flag('未提取到可编辑内容');
            $doc['slides'][]=$page+['objects'=>$this->objects];
        }
        return $doc;
    }
}
