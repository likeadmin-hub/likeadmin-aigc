<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

/** Recompute only from a complete source-backed numeric column. No model expressions are evaluated. */
final class EvidenceMath
{
    /** Find a supported statement in the same sentence, e.g. "甲店比乙店多12人到店，成交少3人". */
    public static function verifyComparisons(string $text,array $pairs): string
    {
        if (!$pairs||!str_contains($text,'比')) return $text;
        return preg_replace_callback('/[^。！？；\n]+/u',static function($match)use($pairs) {
            $line=$match[0];
            if (substr_count($line,'比')!==1) return $line;
            foreach ($pairs as $key=>$entries) {
                if (!str_contains($line,$key)) continue;
                [$before,$after]=explode($key,$line,2);
                $parts=preg_split('/([，,])/u',$after,3,PREG_SPLIT_DELIM_CAPTURE);
                foreach ([0,2] as $i) {
                    if (!isset($parts[$i])) continue;
                    foreach ($entries as [$metric,$word,$value]) {
                        if (!str_contains($parts[$i],$metric)||($i===2&&!str_starts_with(trim($parts[$i]),$metric))) continue;
                        $parts[$i]=preg_replace('/('.$word.'(?:了)?\s*)'.preg_quote($value,'/').'(?![.\d%％]|个百分)/u','$1#',$parts[$i]);
                    }
                }
                return $before.$key.implode('',$parts);
            }
            return $line;
        },$text);
    }

    public static function verified(array $plan,string $facts,array &$comparisons=[]): array
    {
        $verified=[];
        foreach ($plan as $p) {
            $rows=$p['rows']??[];
            if (!is_array($rows)||count($rows)<3||count($rows)>14||!is_array($rows[0]??null)||count($rows[0])>7) continue;
            $source=$p['evidence']??'';
            if (!is_string($source)||$source===''||!str_contains($facts,$source)) continue;
            $columns=[];
            for ($j=1;$j<count($rows[0]);++$j) {
                if (!is_string($rows[0][$j]??null)||preg_match('/%|％|编号|序号|ID/i',$rows[0][$j])) continue;
                $series=[];$labels=[];
                foreach (array_slice($rows,1) as $row) {
                    $label=$row[0]??null;$cell=$row[$j]??null;
                    if (!is_string($label)||$label===''||isset($labels[$label])||!is_numeric($cell)||abs((float)$cell)>1e12) continue 2;
                    $start=mb_strpos($source,$label);
                    if ($start===false) continue 2;
                    $part=preg_split('/[;；。\\n]/u',mb_substr($source,$start+mb_strlen($label),120),2)[0];
                    foreach (array_slice($rows,1) as $other) {
                        if (is_string($other[0]??null)&&$other[0]!==''&&$other[0]!==$label) $part=explode($other[0],$part,2)[0];
                    }
                    if (!ArtDirection::supported((string)$cell,$part)) continue 2;
                    $labels[$label]=true;
                    $series[]=(float)$cell;
                }
                $columns[]=$series;
                // Keep differences bound to the two labels and metric, never in the global number pool.
                $metric=preg_replace('/[（(].*$/u','',trim($rows[0][$j]));
                $metric=preg_replace('/人数$/u','',$metric);
                if (mb_strlen($metric)<2) continue;
                $names=array_keys($labels);
                foreach ($series as $i=>$v) foreach ($series as $k=>$other) {
                    if ($i===$k||$v===$other) continue;
                    $comparisons[$names[$i].'比'.$names[$k]][]=[$metric,$v>$other?'多':'少',(string)round(abs($v-$other),6)];
                }
            }
            $rate=static function($n,$d)use(&$verified) {
                if ($d<=0||$n<0||$n>$d) return;
                foreach ([0,1,2] as $digits) {
                    $v=round(100*$n/$d,$digits);
                    if (($v==0&&$n!=0)||($v==100&&$n!=$d)) continue;
                    $verified[]=$v.'%';
                }
            };
            foreach ($columns as $values) {
                $total=array_sum($values);
                $verified[]=(string)round($total,6);
                foreach ($values as $v) $rate($v,$total);
                foreach ($columns as $base) {
                    if ($values===$base) continue;
                    $ratios=[];
                    foreach ($values as $k=>$v) {
                        $rate($v,$base[$k]);
                        if ($base[$k]>0&&$v>=0&&$v<=$base[$k]) $ratios[]=100*$v/$base[$k];
                    }
                    foreach ($ratios as $k=>$value) foreach (array_slice($ratios,$k+1) as $other) {
                        $gap=round(abs($value-$other),2);
                        foreach (['个百分点','個百分點',' percentage points',' percentage point'] as $suffix) $verified[]=$gap.$suffix;
                    }
                    $rate($total,array_sum($base));
                }
            }
        }
        return array_values(array_unique($verified));
    }
}
