<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use DOMElement;
use DOMXPath;

/** Materialize a requested numeric exhibit from a single source matrix, never model literals. */
final class PptSourceExhibits
{
    private static function requested(string $instructions): bool
    {
        return (bool)preg_match('/(?:图表|柱状图|折线图|条形图|\bchart\b)/iu',$instructions)
            && (bool)preg_match('/(?:表格|原表|数据表|\btable\b)/iu',$instructions)
            && !preg_match('/(?:不(?:要|用|需|生成)|避免|禁止|without|no\s+)[^，。;\n]{0,6}(?:图表|表格|数据表|原表|chart|table)/iu',$instructions);
    }

    // Replace a duplicate numeric caption only when the source row, chart labels
    // and every value agree. Keep the template's geometry and editable chart.
    public static function standard(array $layout, string $source, string $instructions): array
    {
        if (!self::requested($instructions)) return $layout;
        $table=PptStandardEvidence::catalogTable('', $source, 12, 9);
        if (!$table) return $layout;
        $visit=static function (array &$node) use (&$visit,$table,$source): void {
            foreach (['elements','components','children'] as $list) {
                if (!isset($node[$list])) continue;
                foreach ($node[$list] as &$item) $visit($item);
                unset($item);
                $charts=array_values(array_filter($node[$list],static fn($item)=>($item['type'] ?? '')==='chart'));
                if (count($charts)!==1 || in_array('table',array_column($node[$list],'type'),true)) continue;
                $chart=$charts[0];
                if (count($chart['series'] ?? [])!==1) continue;
                $series=$chart['series'][0];
                $label=$series['name'] ?? '';
                $categories=$chart['categories'] ?? [];
                $match=PptStandardEvidence::sourceSeries([$label],$categories,$source);
                if (!$match || $match['series'][0]['values']!=($series['values'] ?? [])) continue;
                $rows=$table;
                if ($categories!==array_slice($rows[0],1)) $rows=array_map(null,...$rows);
                if ($categories!==array_slice($rows[0],1)) continue;
                $index=array_search($label,array_column($rows,0),true);
                if (!$index) continue;
                foreach ($node[$list] as &$caption) {
                    if (($caption['type'] ?? '')!=='text' || !empty($caption['decorative'])) continue;
                    $text=implode('',array_column($caption['runs'] ?? [],'text'));
                    $values=array_slice($rows[$index],1);
                    if (!str_contains($text,$label) || array_filter($values,static fn($v)=>!str_contains($text,$v))) continue;
                    $width=$caption['size']['width'] ?? 0;
                    $height=$caption['size']['height'] ?? 0;
                    $weights=array_map(static fn($a,$b)=>max(4,mb_strwidth($a),mb_strwidth($b))+2,$rows[0],$rows[$index]);
                    $font=min(18,(int)floor($width*1.6/array_sum($weights)),(int)floor($height/3.6));
                    if ($font<12) continue;
                    $cells=static fn(array $data)=>array_map(static fn($v)=>['runs'=>[['text'=>$v]]],$data);
                    $caption=array_intersect_key($caption,array_flip(['position','size','rotation','name','id']))+[
                        'type'=>'table','columns'=>$cells($rows[0]),'rows'=>[$cells($rows[$index])],
                        'column_widths'=>$weights,'font'=>['family'=>'Arial','size'=>$font,'color'=>$chart['text_color'] ?? '#172033']
                    ];
                    break;
                }
                unset($caption);
            }
            if (isset($node['child'])) $visit($node['child']);
        };
        $visit($layout);
        return $layout;
    }

    // Refill empty visual containers only. Never replace prose, media, a valid
    // exhibit, or choose between multiple plausible matrices.
    public static function smart(DOMElement $root, string $source, string $instructions, int $index): bool
    {
        if (!self::requested($instructions) || $root->getAttribute('data-slide-type')!=='content') return false;
        $doc=$root->ownerDocument;
        $xpath=new DOMXPath($doc);
        if ($xpath->query('.//table|.//canvas',$root)->length) return false;
        $rows=PptStandardEvidence::catalogTable('', $source, 7, 5);
        if (!$rows || count($rows)<3 || count($rows[0])<2) return false;
        $context=$root->textContent;
        if (!preg_match('/图表|统计|对比|趋势|数据|chart|comparison|trend/iu',$context)) return false;
        $headers=array_slice($rows[0],1);
        $names=array_column(array_slice($rows,1),0);
        $isPresent=static fn(string $value)=>str_contains($context,$value);
        if (count(array_filter(array_unique([...$headers,...$names]),$isPresent))<2) return false;
        $slots=[];
        foreach ($xpath->query('.//div[not(*) and not(normalize-space()) and not(@aria-hidden) and not(@data-decorative)]',$root) as $node) {
            $class=$node->getAttribute('class');
            if (preg_match('/(?:^|\s)(?:absolute|fixed|hidden|invisible)(?:\s|$)/',$class)) continue;
            if (preg_match('/\b(?:flex-1|grow|h-\[|min-h-|h-full|aspect-)/',$class)) $slots['chart'][]=$node;
            elseif (preg_match('/\b(?:overflow-hidden|overflow-auto|border|rounded-|shadow-)/',$class)) $slots['table'][]=$node;
        }
        if (count($slots['chart'] ?? [])!==1 || count($slots['table'] ?? [])!==1) return false;
        $chart=PptStandardEvidence::sourceSeries($names,$headers,$source);
        if (!$chart) $chart=PptStandardEvidence::sourceSeries($headers,$names,$source);
        if (!$chart || count($chart['series'])>5) return false;
        $chartSlot=$slots['chart'][0];
        $tableSlot=$slots['table'][0];
        $id='chart-'.substr(hash('sha256', $index.json_encode($rows,JSON_THROW_ON_ERROR)),0,12);
        $canvas=$doc->createElement('canvas');
        $canvas->setAttribute('id',$id);
        $chartSlot->appendChild($canvas);
        $palette=['#059669','#2563eb','#d97706','#7c3aed','#dc2626'];
        $datasets=[];
        foreach ($chart['series'] as $i=>$series) {
            $datasets[]=['label'=>$series['name'],'data'=>$series['values'],'backgroundColor'=>$palette[$i]];
        }
        $config=['type'=>'bar','data'=>['labels'=>$chart['categories'],'datasets'=>$datasets],
            'options'=>['responsive'=>true,'maintainAspectRatio'=>false,'animation'=>false,
                'scales'=>['y'=>['beginAtZero'=>true]],'plugins'=>['legend'=>['position'=>'bottom']]]];
        $json=json_encode($config,JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_THROW_ON_ERROR);
        $script=$doc->createElement('script');
        $script->appendChild($doc->createTextNode('new Chart(document.getElementById("'.$id.'"),'.$json.');'));
        $root->appendChild($script);
        $table=$doc->createElement('table');
        $table->setAttribute('class','w-full text-center text-base text-slate-800 bg-white');
        foreach ($rows as $i=>$row) {
            $tr=$doc->createElement('tr');
            foreach ($row as $value) {
                $cell=$doc->createElement($i===0?'th':'td');
                $cell->setAttribute('class',($i===0?'bg-slate-100 ':'').'px-2 py-4 border-b border-slate-200');
                $cell->appendChild($doc->createTextNode((string)$value));
                $tr->appendChild($cell);
            }
            $table->appendChild($tr);
        }
        $tableSlot->setAttribute('class',trim((string)preg_replace('/(?:^|\s)overflow-hidden(?=\s|$)/',' ',$tableSlot->getAttribute('class'))));
        $tableSlot->appendChild($table);
        // A heading without any remaining body is an empty card after filtering.
        foreach ($xpath->query('./following-sibling::div',$tableSlot) as $card) {
            $head=$xpath->query('./h3|./h4',$card);
            if ($head->length!==1 || trim($card->textContent)!==trim($head[0]->textContent)
                || $xpath->query('.//img|.//canvas|.//table|.//svg',$card)->length) continue;
            $card->parentNode->removeChild($card);
            $tableSlot->parentNode->setAttribute('class',$tableSlot->parentNode->getAttribute('class').' justify-center');
        }
        return true;
    }
}
