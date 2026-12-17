<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Read-only shortcut for a single, literal correction. No model output is accepted. */
final class DataCellEdit
{
    private const NUMBER='-?(?:0|[1-9]\d{0,13})(?:\.\d{1,10})?';

    public static function preview(array $doc,array $input): ?array
    {
        $text=$input['instruction']??'';
        if (!is_string($text)||strlen($text)>1200) return null;
        $n=self::NUMBER;
        $zh='~^(?:请|請)?(?:直接修改(?:刚才|剛才)?[这這]同一份幻[灯燈]片[，,]\s*)?(?:只|仅|僅)?(?:把|将|將)?\s*(?:第\s*(?<page>\d+)\s*[页頁]\s*)?'
            .'(?:的)?(?<type>柱状图|柱狀圖|折线图|折線圖|饼图|圓餅圖|图表|圖表|表格)?(?:中|里|裡)?(?:的)?\s*'
            .'(?<label>[^，。；,\n]{1,80}?)\s*[从從]\s*(?<old>'.$n.')\s*(?<unit>小时|小時|分钟|分鐘|元|人|件|个|個|次)?'
            .'\s*(?:改|调|調|修改|调整|調整)(?:为|為|成|到|至)\s*(?<new>'.$n.')\s*\k<unit>?'
            .'(?:[，,]\s*(?:其[他它餘余](?:内容|內容)?(?:不变|不變|不要动|不要動|保持不变)|保留(?:我)?手[工动動]修改的[标標][题題]|不[创創]建副本))*[。！!]?$~uD';
        $en='~^(?:please\s+)?change\s+(?<label>[^,\n]{1,80}?)(?:\s+on\s+slide\s+(?<page>\d+))?'
            .'\s+from\s+(?<old>'.$n.')\s+to\s+(?<new>'.$n.')[.!]?$~iD';
        if (!preg_match($zh,trim($text),$m)&&!preg_match($en,trim($text),$m)) return null;
        $selected=$input['selected']??[];
        $slides=$doc['slides'];
        $current=array_search($input['slide_id']??'',array_column($slides,'slide_id'),true);
        $page=($m['page']??'')!==''?(int)$m['page']-1:$current;
        if ($current===false||!isset($slides[$page])||!is_array($selected)||!array_is_list($selected)
            ||count($selected)>1||($selected&&$current!==$page)) {
            throw new InvalidArgumentException('请确认页码并只选择一个图表或表格');
        }
        $type=$m['type']??'';
        $kind=match($type) {''=>null,'表格'=>'table',default=>'chart'};
        $chart=match($type) {'柱状图','柱狀圖'=>'bar','折线图','折線圖'=>'line','饼图','圓餅圖'=>'pie',default=>null};
        $label=trim($m['label']," \t\"'");
        $matches=[];
        foreach ($slides[$page]['objects'] as $o) {
            if (!in_array($o['kind'],['chart','table'],true)||($kind&&$o['kind']!==$kind)
                ||($chart&&$o['chart']!==$chart)||($selected&&$selected[0]!==$o['object_id'])) continue;
            foreach ($o['rows'] as $i=>$row) {
                if (!$i||trim($row[0])!==$label||$label==='') continue;
                foreach ($row as $j=>$value) {
                    if (!$j||(string)$value!==$m['old']) continue;
                    $matches[]=['slide_id'=>$slides[$page]['slide_id'],'object_id'=>$o['object_id'],
                        'page'=>$page+1,'row'=>$i,'column'=>$j,'label'=>$row[0],'series'=>$o['rows'][0][$j],
                        'before'=>$value,'after'=>$m['new'],'locked'=>!empty($o['locked'])];
                }
            }
        }
        if (count($matches)!==1||$m['old']===$m['new']) {
            throw new InvalidArgumentException('无法确定唯一的数据项，请核对行名和原值，或在属性里修改');
        }
        if ($matches[0]['locked']) throw new InvalidArgumentException('请先解锁要修改的图表或表格');
        return $matches[0];
    }
}
