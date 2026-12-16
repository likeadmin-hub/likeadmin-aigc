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
                foreach (['bold','italic','locked'] as $k) if (isset($o[$k])) $v[$k]=(bool)$o[$k];
                foreach (['fontSize'=>[6,320],'rotation'=>[-360,360],'radius'=>[0,640],'opacity'=>[0,100]] as $k=>[$min,$max]) {
                    if (isset($o[$k])) $v[$k]=min($max,max($min,(float)$o[$k]));
                }
                if (isset($o['group']) && preg_match('/^[a-zA-Z0-9_-]{1,80}$/D',(string)$o['group'])) $v['group']=$o['group'];
                if (isset($o['color'])) $v['color']=self::color($o['color'],'#172021');
                if (isset($o['fill'])) $v['fill']=self::color($o['fill'],'#dddddd');
                if (in_array($o['align']??'',['left','center','right'],true)) $v['align']=$o['align'];
                if (isset($o['font'])&&preg_match('/^[\p{L}\p{N} -]{1,60}$/uD',$o['font'])) $v['font']=$o['font'];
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
                        $v['chart']=in_array($o['chart']??'',['line','pie','bar'],true)?$o['chart']:'bar';
                    }
                }
                $old=$before[$id]??[];
                $protected=$old['manual_fields']??[];
                if ($manual) {
                    foreach (self::FIELDS as $k) if (($old[$k]??null)!=($v[$k]??null)) $protected[]=$k;
                    if (!$old) $protected[]='created';
                }
                $v['manual_fields']=array_values(array_unique($protected));
                $items[]=$v;
            }
            $slide=['slide_id'=>$sid,'background'=>self::color($page['background']??null,'#ffffff'),'notes'=>self::text($page['notes']??'',16000),'objects'=>$items];
            if (($page['hidden']??false)===true) $slide['hidden']=true;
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
