<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** The same bounded object graph is used by the editor, agent and OOXML writer. */
final class Deck
{
    public const EMPTY=['schema_version'=>'deck.v2','slides'=>[]];

    /** Check deliverable content only. Asset metadata, object names and source annotations are not copy. */
    public static function unresolvedCopy(array $slide): array
    {
        $parts=[$slide['notes']??''];
        foreach ($slide['objects'] as $object) {
            $parts[]=$object['text']??'';
            foreach ($object['rows']??[] as $row) $parts[]=implode("\n",$row);
        }
        $copy=implode("\n",$parts);
        $risks=[];
        if (str_contains($copy,'[XX]')) $risks[]='正文、表格或备注有待核实的数字';
        if (self::hasUnfilledSlot($copy)) $risks[]='存在待填写的占位内容';
        return $risks;
    }

    public static function hasUnfilledSlot(string $copy): bool
    {
        return (bool)preg_match('/[【\[][^】\]\n]{0,32}(?:待定|待填|待补|待補|待确认|待確認|TBD|TODO)[^】\]\n]{0,32}[】\]]/iu',$copy);
    }
    public const SHAPES=['ellipse','triangle','rtTriangle','diamond','parallelogram','hexagon','chevron'];
    private const FIELDS=['points','geometry','box','text','color','fill','fontSize','font','bold','italic','align','rotation','radius','asset_id','crop','fit','rows','chart','group','locked','name','opacity','source'];
    public const CHARTS=['bar','line','pie','area','scatter','histogram','waterfall','funnel','treemap'];
    // Editable metadata is protected like copy, but it is never in an AI tool's field allowlist.
    private const FORMAT=['runs','paint','stroke','shadow','link','underline','strike','vAlign','list','lineHeight','textOpacity',
        'seriesColors','legend','axes','gridlines','values','merges','borders','headerColumn','headerRow','bandedRows','cells','colWidths','rowHeights'];

    /** Include fills in the existing owner check. Never accept an arbitrary image URL in a deck. */
    public static function slideImages(array $page): array
    {
        $ids=[];
        if (isset($page['paint']['asset_id'])) $ids[]=$page['paint']['asset_id'];
        foreach ($page['objects']??[] as $o) {
            if (isset($o['asset_id'])) $ids[]=$o['asset_id'];
            if (isset($o['paint']['asset_id'])) $ids[]=$o['paint']['asset_id'];
        }
        return $ids;
    }

    private static function bounded(mixed $value,float $min,float $max): float
    {
        if (!is_numeric($value)||!is_finite((float)$value)||$value<$min||$value>$max) throw new InvalidArgumentException('格式参数超出范围');
        return (float)$value;
    }

    private static function paint(mixed $paint,array $assets): array
    {
        $type=$paint['type']??'';
        if (!in_array($type,['solid','none','gradient','image'],true)) throw new InvalidArgumentException('填充类型无效');
        $out=['type'=>$type];
        if (isset($paint['opacity'])) $out['opacity']=self::bounded($paint['opacity'],0,100);
        if ($type==='gradient') {
            $out['end']=self::color($paint['end']??null,'#ffffff');
            $out['angle']=self::bounded($paint['angle']??90,-360,360);
        } elseif ($type==='image') {
            $id=$paint['asset_id']??null;
            if (!is_int($id)||$id<1||!in_array($id,$assets,true)) throw new InvalidArgumentException('图片素材不可用');
            $out['asset_id']=$id;
        }
        return $out;
    }

    private static function lettering(array $o): array
    {
        $out=[];
        foreach (['underline','strike','bold','italic'] as $k) if (isset($o[$k])) $out[$k]=(bool)$o[$k];
        foreach (['align'=>['left','center','right'],'vAlign'=>['top','middle','bottom'],'list'=>['bullet','number']] as $k=>$values) {
            if (in_array($o[$k]??null,$values,true)) $out[$k]=$o[$k];
        }
        foreach (['color'=>'#172021','fill'=>'#dddddd'] as $k=>$fallback) if (isset($o[$k])) $out[$k]=self::color($o[$k],$fallback);
        if (isset($o['font'])&&is_string($o['font'])&&preg_match('/^[\p{L}\p{N} -]{1,60}$/uD',$o['font'])) $out['font']=$o['font'];
        if (isset($o['fontSize'])) $out['fontSize']=min(320,max(6,(float)$o['fontSize']));
        if (isset($o['textOpacity'])) $out['textOpacity']=self::bounded($o['textOpacity'],0,100);
        if (isset($o['lineHeight'])) $out['lineHeight']=self::bounded($o['lineHeight'],1,960);
        return $out;
    }

    private static function format(array $o,array $assets): array
    {
        $out=self::lettering($o);
        if (isset($o['runs'])) {
            // Half-open Unicode character ranges. Plain text remains the only content source.
            $runs=$o['runs'];
            if ($o['kind']!=='text'||!is_array($runs)||!array_is_list($runs)||count($runs)>512) {
                throw new InvalidArgumentException('文本样式无效');
            }
            $length=mb_strlen(self::text($o['text']??'',12000));
            $last=0;
            foreach ($runs as $run) {
                if (!is_array($run)||!is_int($run['start']??null)||!is_int($run['end']??null)||
                    $run['start']<$last||$run['start']>=$run['end']||$run['end']>$length) {
                    throw new InvalidArgumentException('文本样式范围无效');
                }
                $style=array_intersect_key(self::lettering($run),array_flip(['color','font','fontSize','textOpacity','bold','italic','underline','strike']));
                $last=$run['end'];
                if ($style) $out['runs'][]=['start'=>$run['start'],'end'=>$last]+$style;
            }
        }
        if (isset($o['paint'])) $out['paint']=self::paint($o['paint'],$assets);
        if (isset($o['stroke'])) {
            $s=$o['stroke'];
            $out['stroke']=['color'=>self::color($s['color']??null,'#172021'),'width'=>self::bounded($s['width']??1,0,96)];
            if (isset($s['opacity'])) $out['stroke']['opacity']=self::bounded($s['opacity'],0,100);
            if (in_array($s['dash']??null,['solid','dash','dot'],true)) $out['stroke']['dash']=$s['dash'];
        }
        if (isset($o['shadow'])) {
            $s=$o['shadow'];
            $out['shadow']=['color'=>self::color($s['color']??null,'#000000'),'opacity'=>self::bounded($s['opacity']??25,0,100),
                'blur'=>self::bounded($s['blur']??10,0,200),'x'=>self::bounded($s['x']??0,-400,400),'y'=>self::bounded($s['y']??4,-400,400)];
        }
        if (isset($o['link'])&&$o['link']!=='') {
            $link=self::text($o['link'],2048,true);
            $url=parse_url($link);
            $allowed=preg_match('/^#[a-zA-Z0-9_-]{1,80}$/D',$link)||preg_match('/^mailto:[^@?]+@[^@?]+$/iD',$link)
                ||(preg_match('~^https?://~i',$link)&&!empty($url['host'])&&!isset($url['user'])&&!isset($url['pass']));
            if (!$allowed||$link!==$o['link']||preg_match('/[\s\x00-\x1f<>\x7f"\\\\]/u',$link)) throw new InvalidArgumentException('链接无效');
            $out['link']=$link;
        }
        if ($o['kind']==='chart') {
            foreach (['legend','axes','gridlines','values'] as $k) if (isset($o[$k])) $out[$k]=(bool)$o[$k];
            if (isset($o['seriesColors'])) {
                $colors=$o['seriesColors'];
                if (!is_array($colors)||!array_is_list($colors)||count($colors)>100) throw new InvalidArgumentException('图表配色无效');
                $out['seriesColors']=array_map(static fn($c)=>self::color($c,'#3772ff'),$colors);
            }
        }
        if ($o['kind']==='table') {
            foreach (['headerRow','headerColumn','bandedRows'] as $k) if (isset($o[$k])) $out[$k]=(bool)$o[$k];
            $rows=count($o['rows']); $cols=count($o['rows'][0]);
            if (in_array($o['borders']??null,['all','inside','columns','rows','none'],true)) $out['borders']=$o['borders'];
            if (isset($o['merges'])) {
                $merges=$o['merges'];
                if (!is_array($merges)||!array_is_list($merges)||count($merges)>intdiv($rows*$cols,2)) throw new InvalidArgumentException('表格合并区域无效');
                $used=[];
                foreach ($merges as $m) {
                    if (!is_array($m)||!array_is_list($m)||count($m)!==4||count(array_filter($m,'is_int'))!==4
                        ||min($m)<0||$m[2]<1||$m[3]<1||$m[0]+$m[2]>$rows||$m[1]+$m[3]>$cols||$m[2]*$m[3]<2)
                        throw new InvalidArgumentException('表格合并区域无效');
                    for ($i=$m[0];$i<$m[0]+$m[2];$i++) for ($j=$m[1];$j<$m[1]+$m[3];$j++) {
                        if (isset($used[$i][$j])) throw new InvalidArgumentException('表格合并区域重叠');
                        $used[$i][$j]=true;
                    }
                    $out['merges'][]=$m;
                }
            }
            foreach (['colWidths'=>$cols,'rowHeights'=>$rows] as $k=>$count) {
                if (!isset($o[$k])) continue;
                if (!is_array($o[$k])||!array_is_list($o[$k])||count($o[$k])!==$count) throw new InvalidArgumentException('表格尺寸无效');
                $out[$k]=array_map(static fn($v)=>self::bounded($v,0.001,10000),$o[$k]);
            }
            if (isset($o['cells'])) {
                if (!is_array($o['cells'])||count($o['cells'])>$rows*$cols) throw new InvalidArgumentException('单元格格式无效');
                foreach ($o['cells'] as $key=>$cell) {
                    if (!is_array($cell)||!preg_match('/^(0|[1-9]\d?):(0|[1-9]\d?)$/D',(string)$key,$m)||$m[1]>=$rows||$m[2]>=$cols)
                        throw new InvalidArgumentException('单元格位置无效');
                    $style=self::lettering($cell);
                    if (isset($cell['fillOpacity'])) $style['fillOpacity']=self::bounded($cell['fillOpacity'],0,100);
                    if ($style) $out['cells'][$key]=$style;
                }
            }
        }
        return $out;
    }

    public static function id(): string { return 'o'.bin2hex(random_bytes(9)); }
    public static function encode(mixed $value): string { return json_encode($value,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR); }
    public static function text(mixed $v,int $limit,bool $required=false): string
    {
        $s=is_string($v)?preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u','',$v):'';
        if ($required && trim($s)==='') throw new InvalidArgumentException('请填写必填内容');
        if (mb_strlen($s)>$limit) throw new InvalidArgumentException('内容过长，请拆分后再试');
        return $s;
    }
    public static function color(mixed $v,string $fallback): string
    {
        return is_string($v)&&preg_match('/^#[0-9a-f]{6}$/iD',$v)?$v:$fallback;
    }
    private static function identity(mixed $v,array &$ids): string
    {
        if (!is_string($v)||!preg_match('/^[a-zA-Z0-9_-]{1,80}$/D',$v)||isset($ids[$v])) throw new InvalidArgumentException('页面或对象标识无效');
        $ids[$v]=true;
        return $v;
    }

    public static function check(array $doc,int $limit,array $assets,array $previous=[],bool $manual=false): array
    {
        $slides=$doc['slides']??null;
        if (($doc['schema_version']??null)!=='deck.v2'||!is_array($slides)||!array_is_list($slides)||count($slides)>$limit||strlen(self::encode($doc))>5000000)
            throw new InvalidArgumentException('文稿格式或大小超限');
        $ids=$pages=$before=[];
        foreach ($previous['slides']??[] as $p) foreach ($p['objects'] as $o) $before[$o['object_id']]=$o;
        foreach ($slides as $page) {
            $sid=self::identity($page['slide_id']??null,$ids);
            $objects=$page['objects']??null;
            if (!is_array($objects)||count($objects)>180) throw new InvalidArgumentException('页面对象超限');
            $items=[];
            foreach ($objects as $o) {
                $id=self::identity($o['object_id']??null,$ids);
                $kind=$o['kind']??'';
                if (!in_array($kind,['text','shape','image','table','chart'],true)) throw new InvalidArgumentException('不支持此对象类型');
                $b=$o['box']??[];
                if (!is_array($b)||!array_is_list($b)||count($b)!==4||count(array_filter($b,'is_numeric'))!==4) throw new InvalidArgumentException('对象尺寸无效');
                [$x,$y,$w,$h]=array_map('floatval',$b);
                if ($x<0||$y<0||$w<1||$h<1||$x+$w>1280.05||$y+$h>720.05) throw new InvalidArgumentException('对象超出页面范围');
                $v=['object_id'=>$id,'kind'=>$kind,'box'=>[$x,$y,$w,$h]];
                foreach (['text'=>12000,'name'=>100,'source'=>500] as $k=>$n) if (isset($o[$k])) $v[$k]=self::text($o[$k],$n);
                if (isset($o['locked'])) $v['locked']=(bool)$o['locked'];
                foreach (['rotation'=>[-360,360],'radius'=>[0,640],'opacity'=>[0,100]] as $k=>[$min,$max]) {
                    if (isset($o[$k])) $v[$k]=min($max,max($min,(float)$o[$k]));
                }
                if (isset($o['group']) && preg_match('/^[a-zA-Z0-9_-]{1,80}$/D',(string)$o['group'])) $v['group']=$o['group'];
                if ($kind==='shape'&&in_array($o['geometry']??null,self::SHAPES,true)) $v['geometry']=$o['geometry'];
                if ($kind==='shape'&&!isset($v['geometry'])&&isset($o['points'])) {
                    $points=$o['points'];
                    if (!is_array($points)||!array_is_list($points)||count($points)<6||count($points)>64||count($points)%2) throw new InvalidArgumentException('图形顶点数量无效');
                    foreach ($points as $n) {
                        if (!is_numeric($n)||!is_finite((float)$n)||$n<0||$n>100) throw new InvalidArgumentException('图形顶点无效');
                        $v['points'][]=round((float)$n,3);
                    }
                }
                if ($kind==='image') {
                    $asset=(int)($o['asset_id']??0);
                    if (!$asset||!in_array($asset,$assets,true)) throw new InvalidArgumentException('图片素材不可用');
                    $v['asset_id']=$asset;
                    $crop=$o['crop']??[0,0,0,0];
                    if (!array_is_list($crop)||count($crop)!==4||count(array_filter($crop,'is_numeric'))!==4||min($crop)<0||$crop[0]+$crop[2]>=100||$crop[1]+$crop[3]>=100) throw new InvalidArgumentException('裁切区域无效');
                    $v['crop']=array_map('floatval',$crop);
                    if (($o['fit']??'')==='cover'&&!array_sum($v['crop'])) $v['fit']='cover';
                }
                if (in_array($kind,['chart','table'],true)) {
                    $rows=$o['rows']??[];
                    if (!is_array($rows)||!array_is_list($rows)||!$rows||count($rows)>100||!is_array($rows[0]??null)) throw new InvalidArgumentException('缺少表格数据');
                    $columns=count($rows[0]);
                    foreach ($rows as $i=>$row) {
                        if (!is_array($row)||!array_is_list($row)||$columns<1||$columns>24||count($row)!==$columns) throw new InvalidArgumentException('列数不一致');
                        foreach (array_values($row) as $j=>$cell) {
                            if (!is_scalar($cell)) throw new InvalidArgumentException('单元格内容无效');
                            if ($kind==='chart' && $i && $j && $cell!=='' && (!is_numeric($cell)||!is_finite((float)$cell))) throw new InvalidArgumentException('图表数值无效');
                            $v['rows'][$i][] = self::text((string)$cell,1000);
                        }
                    }
                    if ($kind==='chart') {
                        if (count($rows)<2||$columns<2) throw new InvalidArgumentException('图表需要标题行和数据');
                        $v['chart']=in_array($o['chart']??'',self::CHARTS,true)?$o['chart']:'bar';
                    }
                }
                $v+=self::format($o,$assets);
                $old=$before[$id]??[];
                $protected=$old['manual_fields']??[];
                if ($manual) {
                    foreach (array_merge(self::FIELDS,self::FORMAT) as $k) if (($old[$k]??null)!=($v[$k]??null)) $protected[]=$k;
                    if (!$old) $protected[]='created';
                }
                $v['manual_fields']=array_values(array_unique($protected));
                $items[]=$v;
            }
            $slide=['slide_id'=>$sid,'background'=>self::color($page['background']??null,'#ffffff'),'notes'=>self::text($page['notes']??'',16000),'objects'=>$items];
            if (($page['hidden']??false)===true) $slide['hidden']=true;
            if (isset($page['paint'])) $slide['paint']=self::paint($page['paint'],$assets);
            // Missing means a continuation. An empty title still starts a new grid row.
            if (is_string($page['section']??null)) $slide['section']=trim(self::text($page['section'],120));
            $pages[]=$slide;
        }
        return ['schema_version'=>'deck.v2','slides'=>$pages];
    }

    /** Tools can only patch selected fields. Never trust IDs, locks or before-values supplied by a model. */
    public static function propose(array $doc,array $changes,array $scope,array $selected,array $assets): array
    {
        $index=[];
        foreach ($doc['slides'] as $i=>$slide) {
            if (!in_array($slide['slide_id'],$scope,true)) continue;
            foreach ($slide['objects'] as $j=>$o) {
                if (!empty($o['locked'])||($selected&&!in_array($o['object_id'],$selected,true))) continue;
                $index[$o['object_id']]=[$i,$j];
            }
        }
        $next=$doc; $summary=[]; $skipped=[];
        $skip=static function(string $reason)use(&$skipped){
            $skipped[$reason]=($skipped[$reason]??0)+1;
        };
        foreach (array_slice($changes,0,400) as $change) {
            $id=$change['object_id']??'';
            if (!is_string($id)||!isset($index[$id])) { $skip('scope');continue; }
            [$i,$j]=$index[$id];
            $old=$doc['slides'][$i]['objects'][$j];
            $protected=$old['manual_fields']??[];
            // A rewrite cannot safely map a user's inline formatting to new wording.
            if (!empty($old['runs'])) $protected[]='text';
            if (in_array('created',$protected,true)) { $skip('protected');continue; }
            $allowed=array_diff(self::FIELDS,$protected,['asset_id','locked','group','rows','source','name','geometry','points']);
            foreach ((array)($change['set']??[]) as $field=>$value) {
                if (!in_array($field,$allowed,true)) { $skip('protected');continue; }
                if ($field==='text'&&$old['kind']!=='text'
                    || $field==='chart'&&$old['kind']!=='chart'
                    || in_array($field,['crop','fit'],true)&&$old['kind']!=='image'
                    || ($field==='text'&&!is_string($value))
                    || ($field==='box'&&(!is_array($value)||!array_is_list($value)||count($value)!==4||count(array_filter($value,'is_numeric'))!==4
                        ||min($value)<0||$value[2]<1||$value[3]<1||$value[0]+$value[2]>1280.05||$value[1]+$value[3]>720.05))
                    || ($field==='align'&&!in_array($value,['left','center','right'],true))
                    || ($field==='fontSize'&&!is_numeric($value))
                    || ($field==='bold'&&!is_bool($value)&&!in_array($value,[0,1],true))
                    || ($field!=='box'&&$field!=='crop'&&!is_scalar($value))
                    || (in_array($field,['color','fill'],true)&&!self::color($value,''))) { $skip('invalid');continue; }
                if ($field==='text'&&preg_match_all('/[+−-]?\d+(?:[.,]\d+)*[%％]?/u',(string)($old['text']??''),$a)!==false) {
                    preg_match_all('/[+−-]?\d+(?:[.,]\d+)*[%％]?/u',(string)$value,$b);
                    if ($a[0]!==$b[0]) { $skip('numbers');continue; }
                }
                $next['slides'][$i]['objects'][$j][$field]=$value;
            }
        }
        $next=self::check($next,50,$assets,$doc);
        // Report only canonical changes, including normalization and repeated fields.
        foreach ($index as $id=>[$i,$j]) {
            $old=$doc['slides'][$i]['objects'][$j];
            foreach ($next['slides'][$i]['objects'][$j] as $field=>$after) {
                if (self::encode($old[$field]??null)===self::encode($after)) continue;
                $summary[]=['slide_id'=>$doc['slides'][$i]['slide_id'],'object_id'=>$id,'field'=>$field,
                    'before'=>$old[$field]??null,'after'=>$after];
            }
        }
        return ['document'=>$next,'operations'=>$summary,'skipped'=>$skipped,'digest'=>hash('sha256',self::encode($next))];
    }
}
