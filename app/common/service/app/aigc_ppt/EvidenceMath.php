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

    /** Recover a missing count only when both labels, metric, unit and direction match verified source cells. */
    public static function fillCounts(string $text,string $title,array $pairs,int &$fixed,int $page,int $rowCount): string
    {
        if (!$pairs||(!str_contains($text,'[XX]人')&&!str_contains($text,'[XX]倍'))) return $text;
        $counts=[];$labels=[];$series=[];
        foreach ($pairs as $entries) foreach ($entries as [$metric,$word,$gap,$from,$to,$a,$b,$left,$right,$onlyPage]) {
            $labels[$from]=$labels[$to]=true;
            if (!ctype_digit($a)||!ctype_digit($b)||!ctype_digit($gap)) continue;
            $metric=preg_replace('/(?<=客流)量$/u','',$metric);
            if (mb_strlen($metric)<2) continue;
            $names=in_array($metric,['到店','客流','进店'],true)?['客流','到店','进店']:[$metric];
            foreach ([$left,$right] as $index=>$part) {
                $number=$index?$b:$a;
                $pattern=implode('|',array_map(static fn($v)=>preg_quote($v,'/'),$names));
                if (!preg_match('/(?:'.$pattern.')(?:人数|量)?\s*[：:]?\s*'.$number.'\s*人(?!次)/u',$part)) continue 2;
            }
            // Only this page's single series may supply an omitted metric, never another slide.
            if ($onlyPage===$page&&array_filter($names,static fn($name)=>str_contains($title,$name))) {
                $series[$from]=(int)$a;
                $series[$to]=(int)$b;
            }
            $counts[]=[$from,$to,$names,$word,$gap,$a,$b];
        }
        if ($series&&count($series)===$rowCount) $text=self::singleSeries($text,$series,$fixed);
        $subjects=array_filter(array_keys($labels),static fn($label)=>str_contains($title,(string)$label));
        $subject=count($subjects)===1?(string)reset($subjects):null;
        return preg_replace_callback('/[^。！？；\n]+/u',static function($match)use($counts,$subject,&$fixed){
            $line=trim($match[0]);
            if (substr_count($line,'[XX]')!==1) return $match[0];
            $possible=[];
            foreach ($counts as [$from,$to,$aliases,$word,$gap,$a,$b]) {
                $heads=[$from];
                if ($from===$subject) $heads[]='';
                foreach ($aliases as $metric) foreach ($heads as $head) {
                    $stem=preg_quote($head.$metric,'/');
                    $name=preg_quote($to,'/');
                    // Ratios are directional and local to the named comparison. Never add them to the global evidence.
                    if ($head!==''&&(int)$b>0&&preg_match('/^'.$stem.'(?:人数)?(?:是|为|相当于)'.$name.'(?:'.preg_quote($metric,'/').'(?:人数)?)?的\s*\[XX\]倍$/u',$line)) {
                        $ratio=(int)$a/(int)$b;
                        if (round($ratio,2)==(float)$ratio) $possible[(string)$ratio]=true;
                        else return $match[0];
                    }
                    if (preg_match('/^'.$stem.'(?:人数)?(?:却|反而)?(?:比|较)'.$name.'(?:'.preg_quote($metric,'/').')?'.$word.'(?:了)?\s*\[XX\]人$/u',$line)
                        ||($head!==''&&preg_match('/^'.$stem.$a.'人[，,](?:对比|相比)'.$name.$b.'人[，,]'.$word.'\[XX\]人$/u',$line))) {
                        $possible[$gap]=true;
                    }
                }
            }
            if (count($possible)!==1) return $match[0];
            ++$fixed;
            return str_replace('[XX]',(string)array_key_first($possible),$match[0]);
        },$text);
    }

    /** A single count chart can omit the metric. Explicit labels must still identify both sides. */
    private static function singleSeries(string $text,array $values,int &$fixed): string
    {
        $labels=implode('|',array_map(static fn($s)=>preg_quote((string)$s,'/'),array_keys($values)));
        return preg_replace_callback('/[^。！？\n]+/u',static function($match)use($labels,$values,&$fixed) {
            $line=$match[0];
            if (!str_contains($line,'[XX]人')) return $line;
            // Subject elision is legal only inside one uninterrupted chain of verified comparisons.
            $prefix='';$subject=null;
            if (preg_match('/^('.$labels.')(最高|最低)[，,]/u',$line,$rank)) {
                $target=$rank[2]==='最高'?max($values):min($values);
                if ($values[$rank[1]]!==$target||count(array_keys($values,$target,true))!==1) return $line;
                $prefix=$rank[0];
                $subject=$rank[1];
            }
            if ($prefix!==''||preg_match('/^('.$labels.')(?:比|较)/u',$line)) {
                $parts=preg_split('/([，,、])/u',substr($line,strlen($prefix)),-1,PREG_SPLIT_DELIM_CAPTURE);
                $changed=0;
                foreach ($parts as $i=>$part) {
                    if ($i%2) continue;
                    if (!preg_match('/^('.$labels.')?(?:比|较)('.$labels.')(多|少)(?:了)?(\[XX\]|\d+)人$/u',$part,$m)) return $line;
                    if ($m[1]!=='') $subject=$m[1];
                    if ($subject===null) return $line;
                    $diff=$values[$subject]-$values[$m[2]];
                    if (!$diff||($diff>0)!==($m[3]==='多')) return $line;
                    if ($m[4]==='[XX]') {
                        $parts[$i]=str_replace('[XX]',(string)abs($diff),$part);
                        ++$changed;
                    } elseif ((int)$m[4]!==abs($diff)) return $line;
                }
                $fixed+=$changed;
                return $prefix.implode('',$parts);
            }
            // In a "respectively" statement require the entire ordered list, counts and direction.
            if (!preg_match('/^([^；]+)；('.$labels.')分别(领先|落后)(.+)$/u',$line,$m)) return $line;
            $order=[];
            foreach (preg_split('/[，,、]/u',$m[1]) as $entry) {
                if (!preg_match('/^('.$labels.')(\d+)人$/u',$entry,$a)||$values[$a[1]]!==(int)$a[2]||isset($order[$a[1]])) return $line;
                $order[$a[1]]=$values[$a[1]];
            }
            if (count($order)!==count($values)||(string)array_key_first($order)!==$m[2]) return $line;
            $list=preg_split('/[、和与]/u',$m[4]);
            if (count($list)!==count($order)-1) return $line;
            $gaps=[];
            foreach (array_slice(array_values($order),1) as $i=>$value) {
                $diff=($values[$m[2]]-$value)*($m[3]==='领先'?1:-1);
                if ($diff<=0) return $line;
                if ($list[$i]==='[XX]人') $gaps[]=$diff;
                elseif ($list[$i]!==$diff.'人') return $line;
            }
            if (count($gaps)!==substr_count($line,'[XX]')) return $line;
            $fixed+=count($gaps);
            $parts=explode('[XX]',$line);
            $out=array_shift($parts);
            foreach ($parts as $i=>$part) $out.=$gaps[$i].$part;
            return $out;
        },$text);
    }

    /** A tied absolute decline is not evidence of a uniquely worst stage.
     * Check each source pair, the order and the unit before correcting an overclaim. */
    public static function qualifyDecline(string $copy,array $rows,string $source): string
    {
        if (!preg_match('/人数减少最(?:多|明显)/u',$copy)||count($rows)<4||
            !preg_match('/步骤|阶段|环节/u',$rows[0][0]??'')||!str_contains($rows[0][1]??'','人数')) return $copy;
        $labels=$gaps=[];$previous=null;$offset=0;
        foreach (array_slice($rows,1) as $row) {
            [$label,$value]=$row;
            if (!is_string($label)||$label===''||in_array($label,$labels,true)||!preg_match('/^\d{1,10}$/D',(string)$value)) return $copy;
            if (!preg_match('/'.preg_quote($label,'/').'\s*[:：]?\s*'.preg_quote((string)$value,'/').'\s*人/u',$source,$match,PREG_OFFSET_CAPTURE,$offset)) return $copy;
            $offset=$match[0][1]+strlen($match[0][0]);
            if ($previous!==null) $gaps[]=$previous-(int)$value;
            $previous=(int)$value;
            $labels[]=$label;
        }
        if (min($gaps)<0||max($gaps)<=0) return $copy;
        $peaks=array_keys($gaps,max($gaps),true);
        if (count($peaks)<2) return $copy;
        $changes=[];
        foreach ($peaks as $k) $changes[]=$labels[$k].'到'.$labels[$k+1];
        $fact=implode('、',$changes).'各减少'.max($gaps).'人';
        foreach ($gaps as $k=>$_) {
            $pattern='/^从'.preg_quote($labels[$k],'/').'到'.preg_quote($labels[$k+1],'/').'[，,]?人数减少最(?:多|明显)(?=[；;。！]|$)/u';
            if (!preg_match($pattern,$copy,$m)) continue;
            $result=$fact.substr($copy,strlen($m[0]));
            if (mb_strlen($result)<=80) return $result;
        }
        return $copy;
    }

    /** A single cohort can appear at several stages. Never add those headcounts.
     * Permit a share only for the exact row, an explicit common base and a literal source. */
    private static function cohort(array $rows,string $source): ?array
    {
        $header=$rows[0];
        if (!is_string($header[0]??null)||!is_string($header[1]??null)||
            !preg_match('/人数|人數|用户数|用戶數|users|people/iu',$header[1])) return null;
        $result=['rates'=>[]];
        $first=$rows[1][0]??'';
        $stage=preg_match('/步骤|步驟|阶段|階段|环节|環節|stage|step/iu',$header[0]);
        // Compact funnel tables declare the common denominator in the share heading.
        // Treat their headcounts as overlapping even when the source cannot be verified.
        $compact=count($header)===3&&is_string($header[2]??null)&&preg_match('/^[占佔](?!比|总比|總比)/u',trim($header[2]));
        // A table can call its first column "指标". The base and share columns,
        // not that display label, determine whether its rows may be added.
        $withBase=count($header)===4&&is_string($header[2]??null)&&is_string($header[3]??null)
            &&preg_match('/总|總|基数|基數/u',$header[2])&&preg_match('/^[占佔]/u',trim($header[3]));
        if (!$stage&&!$compact&&!$withBase) return null;
        if (!is_string($first)||$first===''||!array_is_list($rows)) return $result;
        // “First stage” names the first row only when every denominator equals its verified count.
        if ($withBase
            &&preg_match('/^(?:首|第一)(?:阶段|階段)(?:总|總)(?:人数|人數)(?:[（(]人[）)])?$/u',$header[2])
            &&preg_match('/^[占佔](?:首|第一)(?:阶段|階段)(?:人数|人數)?(?:比例|比率)?(?:[（(]?[%％][）)]?)?$/u',$header[3])) {
            $header[2]=$first.'总人数';
            $header[3]='占'.$first.'比例';
        }
        $base=preg_quote($first,'/');
        if (!$compact&&(!$withBase||!preg_match('/^'.$base.'(?:总|總|基数|基數)(?:人数|人數|用户数|用戶數)?(?:[（(]人[）)])?$/u',
            preg_replace('/\s+/u','',$header[2])))) return $result;
        if (!preg_match('/^[占佔]'.$base.'(?:总|總)?(?:人数|人數|用户数|用戶數)?(?:比例|比率|比)?(?:[（(]?[%％][)）]?)?$/u',
            preg_replace('/\s+/u','',$header[$compact?2:3]))) return $result;
        $limit=$total=null;$rates=[];$labels=[];
        foreach (array_slice($rows,1) as $k=>$row) {
            if (!is_array($row)||!array_is_list($row)||count($row)!==count($header)||!is_string($row[0])||$row[0]===''||
                isset($labels[$row[0]])||!is_numeric($row[1])||(!$compact&&!is_numeric($row[2]))||
                !preg_match('/^\d{1,12}$/D',(string)$row[1])||
                !preg_match('/'.preg_quote($row[0],'/').'\s*[:：]?\s*'.preg_quote((string)$row[1],'/').'\s*人/u',$source)) return $result;
            $labels[$row[0]]=true;
            $n=(int)$row[1];
            $total??=$n;
            if (!$total||($limit!==null&&$n>$limit)||(!$compact&&(string)$row[2]!== (string)$total)) return $result;
            $limit=$n;
            foreach ([0,1,2] as $digits) {
                $value=round(100*$n/$total,$digits);
                if (($value==0&&$n>0)||($value==100&&$n!==$total)) continue;
                $rates[$k+1][]=$value.'%';
            }
        }
        return ['rates'=>$rates];
    }

    /** Extract one adjacent, named pair only. Neither the order of magnitudes
     * nor model formatting can decide which people form the denominator. */
    public static function sourcePair(string $source): ?array
    {
        $base='(?:进店|到店|到访|访问)';
        $part='(?:成交|下单|购买|付款)';
        if (preg_match_all('/'.$base.'/u',$source)!==1||preg_match_all('/'.$part.'/u',$source)!==1||
            preg_match('/(?:未|非|不|无|没|预计|目标|假设)(?:'.$base.'|'.$part.')|人次|(?:预计|目标|假设|假如|例如|可能)/u',$source)) return null;
        $term=static fn($label)=>'('.$label.'(?:人数)?\s*[:：]?\s*\d{1,10}\s*人|(?<![\d.])\d{1,10}\s*人\s*'.$label.')';
        if (!preg_match('/'.$term($base).'\s*[,，、]?\s*(?:其中)?\s*'.$term($part).'(?!次)/u',$source,$m)) return null;
        $numbers=[];
        foreach ([1,2] as $i) {
            preg_match('/'.$base.'|'.$part.'/u',$m[$i],$key);
            preg_match('/\d+/',$m[$i],$amount);
            $numbers[$key[0]]=$amount[0];
        }
        if ((int)reset($numbers)<=0||(int)end($numbers)>(int)reset($numbers)) return null;
        return $numbers;
    }

    public static function percentages(int $part,int $base): array
    {
        $rates=[];
        foreach ([0,1,2] as $digits) {
            $value=round(100*$part/$base,$digits);
            if (($value==0&&$part>0)||($value==100&&$part!==$base)) continue;
            $rates[]=$value.'%';
        }
        return array_values(array_unique($rates));
    }

    private static function stageLabels(array $rows): array
    {
        foreach ($rows as $k=>$row) {
            if (!$k||!is_string($row[0]??null)) continue;
            $rows[$k][0]=preg_replace('/^(进店|到店|到访|访问|成交|下单|购买|付款)(?:总)?人数(?:[（(]人[）)])?$/u','$1',trim($row[0]));
        }
        return $rows;
    }

    /**
     * A single conversion can also be shown horizontally. Require both labelled
     * counts and one unambiguous source pair, regardless of column order. Keep
     * the derived share local to this page, just as for a vertical funnel.
     */
    private static function conversionRow(array $rows,string $source): ?array
    {
        if (count($rows)!==2||!is_array($rows[0])||!is_array($rows[1])||!array_is_list($rows[0])||
            !array_is_list($rows[1])||!in_array(count($rows[0]),[3,4],true)||count($rows[1])!==count($rows[0])) return null;
        $header=$rows[0];$row=$rows[1];
        if (count(array_filter($header,'is_string'))!==count($header)) return null;
        $last=count($header)-1;
        if (!preg_match('/^(?:进店|到店|成交|下单|购买|付款)?(?:转化率|成交率)(?:[（(]?[%％][)）]?)?$/u',trim($header[$last]))) return null;
        $values=[];
        for ($i=$last-2;$i<$last;++$i) {
            if (!preg_match('/^(进店|到店|到访|访问|成交|下单|购买|付款)(?:人数|数)?(?:[（(]人[)）])?$/u',trim($header[$i]),$m)||
                !is_numeric($row[$i])||!preg_match('/^\d{1,10}$/D',(string)$row[$i])) return null;
            $role=in_array($m[1],['进店','到店','到访','访问'],true)?'base':'part';
            $values[$role]=[$m[1],(string)$row[$i]];
        }
        if (count($values)!==2) return null;
        [$first,$base]=$values['base'];
        [$lastStage,$part]=$values['part'];
        if (self::sourcePair($source)!==[$first=>$base,$lastStage=>$part]) return null;
        if ($last===3&&(!is_string($row[0])||$row[0]===''||
            (!in_array($row[0],['总计','合计','整体','全店'],true)&&!str_contains($source,$row[0])))) return null;
        return ['rates'=>[1=>self::percentages((int)$part,(int)$base)]];
    }

    /** When the two labels are rows rather than columns, retain the input cells.
     * This applies to raw counts only, never to an already inconsistent rate column. */
    private static function countTable(array $rows,string $source,string $facts): ?array
    {
        if (count($rows)!==3||count($rows[0])!==2||!preg_match('/转化率|成交率/u',$facts)) return null;
        $first=$rows[1][0]??null;$last=$rows[2][0]??null;
        if (!in_array($first,['进店','到店','访问','到访'],true)||!in_array($last,['成交','下单','购买','付款'],true)) return null;
        $empty=['rates'=>[]];
        if (!is_string($rows[0][1]??null)||!preg_match('/^(?:人[数數]|人|数值|用户数)(?:[（(]人[）)])?$/u',trim($rows[0][1]))) return $empty;
        $pair=self::sourcePair($source);
        if (!$pair||array_keys($pair)!==[$first,$last]) return $empty;
        foreach ([1,2] as $i) {
            if (count($rows[$i])!==2||!is_numeric($rows[$i][1]??null)||(string)$rows[$i][1]!==$pair[$rows[$i][0]]) return $empty;
        }
        return ['rates'=>[1=>['100%'],2=>self::percentages((int)$pair[$last],(int)$pair[$first])]];
    }

    /** With no table, an isolated percentage needs a literal source and both
     * displayed counts bound to exactly the same labelled population. */
    private static function inlineRate(array $page,string $source): array
    {
        $pair=self::sourcePair($source);
        if (!$pair||!is_string($page['title']??null)||!is_string($page['summary']??'')||!is_array($page['blocks']??[])) return [];
        $visible=[$page['title'],$page['summary']??'',...array_values(array_filter($page['blocks']??[],'is_string'))];
        if (!preg_match('/转化率|成交率/u',implode(' ',$visible))) return [];
        foreach ($visible as $sentence) if (self::sourcePair($sentence)===$pair)
            return [1=>self::percentages((int)end($pair),(int)reset($pair))];
        return [];
    }
    /** Keep equivalent ratios and complements bound to the verified stages. */
    public static function verifyStages(string $line,array $rows,array $rates): string
    {
        if (count($rows)!==3||!isset($rates[1],$rates[2])) return $line;
        $rows=self::stageLabels($rows);
        $start=preg_quote($rows[1][0],'/');$end=preg_quote($rows[2][0],'/');
        if (preg_match('/^每\s*([1-9]\d{0,3})\s*[位人]'.$start.'(?:顾客|用户)?[，,]?约?\s*(\d{1,4})\s*[位人]'.$end.'[。.]?$/u',$line,$m)) {
            return (int)$m[1]*(int)$rows[2][1]===(int)$m[2]*(int)$rows[1][1]?'#':$line;
        }
        $count=(int)$rows[1][1]-(int)$rows[2][1];
        $amount=$count.'\s*人';
        $formula=$amount.'为'.$start.'人数减'.$end.'人数';
        return preg_replace('/(^|[。；\n])(?:未'.$end.'\s*[:：]?\s*'.$amount.'|'.$amount.'未'.$end.'|'.$formula.')(?=[。，；.\n]|$)/u','$1#',$line);
    }

    public static function verified(array $plan,string $facts,array &$comparisons=[],array &$cohorts=[]): array
    {
        $verified=[];
        foreach (array_values($plan) as $page=>$p) {
            $rows=$p['rows']??[];
            $source=$p['evidence']??'';
            if (!is_string($source)||$source===''||!str_contains($facts,$source)) continue;
            if ($rows===[]) {
                if ($rates=self::inlineRate($p,$source)) $cohorts[$page]=$rates;
                continue;
            }
            if (!is_array($rows)||count($rows)<2||count($rows)>14||!is_array($rows[0]??null)||count($rows[0])>7) continue;
            if (count($rows)===2) {
                if ($one=self::conversionRow($rows,$source)) $cohorts[$page]=$one['rates'];
                continue;
            }
            // Multi-population conversions are proven cell by cell, never pooled.
            if (ConversionEvidence::table($rows)) continue;
            $labels=self::stageLabels($rows);
            $cohort=self::countTable($labels,$source,$facts)??self::cohort($labels,$source);
            if ($cohort!==null) {
                $cohorts[$page]=$cohort['rates'];
                continue;
            }
            $columns=[];
            for ($j=1;$j<count($rows[0]);++$j) {
                if (!is_string($rows[0][$j]??null)||preg_match('/%|％|编号|序号|ID/i',$rows[0][$j])) continue;
                $series=[];$labels=[];$sources=[];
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
                    $sources[]=$part;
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
                    $comparisons[$names[$i].'比'.$names[$k]][]=[$metric,$v>$other?'多':'少',(string)round(abs($v-$other),6),
                        (string)$names[$i],(string)$names[$k],(string)$v,(string)$other,$sources[$i],$sources[$k],count($rows[0])===2?$page:null];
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
