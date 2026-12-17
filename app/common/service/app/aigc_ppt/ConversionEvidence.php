<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

/**
 * A quoted population owns its own denominator. A verified share on one
 * line cannot qualify another line, a different store, or an unrelated KPI.
 */
final class ConversionEvidence
{
    private const BASE='(?:进店|到店|到访|访问)';
    private const PART='(?:成交|付款|下单|购买)';
    private const RATE='(?:成交率|转化率)';
    private const COUNT='(?:0|[1-9]\d{0,9})';
    private const PERIOD='(?:上周|本周|上月|本月|昨日|昨天|今日|今天|周末)';
    private const GROUP='[\p{sc:Han}A-Za-z0-9]{1,12}(?:店|组|站|馆|区|班|渠道|门市|分部|网点)';

    public static function table(array $rows): bool
    {
        $h=$rows[0]??null;
        return count($rows)>2&&is_array($h)&&array_is_list($h)&&count($h)===4&&is_string($h[3])
            &&(bool)preg_match('/^'.self::RATE.'(?:[（(][%％][)）])?$/u',trim($h[3]));
    }

    /** Match adjacent, factual, named headcounts. A repeated observation
     * (for example another week at the same branch) is ambiguous. */
    public static function from(string $quote,string $facts): array
    {
        if ($quote===''||!str_contains($facts,$quote)) return [];
        $term=static fn(string $role)=>'(?:'.$role.'(?:人数)?\h*[:：]?\h*'.self::COUNT.'\h*人|'.self::COUNT.'\h*人\h*'.$role.')';
        $pattern='/(?:^|[，,、；;：:。！？\n])\h*('.self::PERIOD.')?'
            .'('.self::GROUP.')\h*[:：]?\h*('.$term(self::BASE).'\h*[,，、]?\h*(?:其中)?\h*'.$term(self::PART).')(?=$|[，,、；;。！？\s])/u';
        preg_match_all($pattern,$facts,$matches,PREG_SET_ORDER|PREG_OFFSET_CAPTURE);
        $pairs=$seen=[];
        $last=-1;$period='';
        foreach ($matches as $capture) {
            $m=array_column($capture,0);
            $at=$capture[0][1];
            // A leading date scopes consecutive peers in the same list only.
            if ($at!==$last||!preg_match('/^[，,、]/u',$m[0])) $period='';
            if ($m[1]!=='') $period=$m[1];
            $last=$at+strlen($m[0]);
            $name=$m[2];
            if (isset($seen[$name])) { unset($pairs[$name]); continue; }
            $seen[$name]=true;
            if (preg_match('/预计|目标|假设|例如|可能|假如|计划|预估|若|如果|示例|并非/u',$name)
                ||!str_contains($quote,substr($m[0],strpos($m[0],$name)))) continue;
            $pair=EvidenceMath::sourcePair($m[3]);
            if ($pair) $pairs[$name]=['period'=>$period,'base'=>array_key_first($pair),'part'=>array_key_last($pair),
                'total'=>(int)reset($pair),'count'=>(int)end($pair),'value'=>100*end($pair)/reset($pair)];
        }
        return $pairs;
    }

    /** An empty permitted set intentionally invalidates a mismatched row.
     * Check units, labels and counts before considering any percentage. */
    public static function rates(array $rows,array $pairs): array
    {
        if (!self::table($rows)) return [];
        $h=$rows[0];
        $rates=[1=>[]];$columns=[];
        foreach ([1,2] as $i) {
            if (!is_string($h[$i])||!preg_match('/^('.self::BASE.'|'.self::PART.')(?:人数|数)?(?:[（(]人[)）])?$/u',trim($h[$i]),$m)) return $rates;
            $columns[$i]=$m[1];
        }
        if ($columns[1]===$columns[2]) return $rates;
        $seen=[];
        foreach (array_slice($rows,1) as $offset=>$row) {
            if (!is_array($row)||!array_is_list($row)||count($row)!==4||!is_string($row[0])) continue;
            $name=trim($row[0]);
            if (!isset($pairs[$name])) continue;
            if (isset($seen[$name])) { unset($rates[$seen[$name]]); continue; }
            $seen[$name]=$offset+1;
            $pair=$pairs[$name];
            foreach ($columns as $i=>$label) {
                $count=$label===$pair['base']?$pair['total']:($label===$pair['part']?$pair['count']:null);
                if ($count===null||(!is_string($row[$i])&&!is_numeric($row[$i]))||!preg_match('/^'.$count.'\h*人?$/Du',trim((string)$row[$i]))) continue 2;
            }
            $rates[$offset+1]=EvidenceMath::percentages($pair['count'],$pair['total']);
        }
        return $rates?:[1=>[]];
    }

    /** Return only a single, proven literal for this sentence. Validate the
     * operands and direction as well as the unit. Never allow a relative gain
     * to stand in for a difference expressed in percentage points. */
    public static function literal(string $text,string $context,array $pairs): string
    {
        $line=preg_replace('/\s+/u','',str_replace(['％','＝','／'],['%','=','/'],$text));
        if (preg_match('/(?:成交|付款|购买|下单)人数[÷\/](?:进店|到店|到访|访问)人数[×*]100%[。.]?$/u',$line)
            &&substr_count($line,'%')===1) return '100%';
        if (!$pairs||!preg_match('/^([^%]*?)(\d+(?:\.\d+)?)(%|个百分点)[。.]?$/u',$line,$m)) return '';
        [, $prefix,$number,$unit]=$m;
        $metric=(bool)preg_match('/'.self::RATE.'/u',$context);
        if ($unit==='%') {
            foreach ($pairs as $name=>$pair) {
                if (!in_array($number.'%',EvidenceMath::percentages($pair['count'],$pair['total']),true)) continue;
                $key=preg_quote($name,'/');
                $period=$pair['period']!==''?'(?:'.$pair['period'].')?':'';
                if (count($pairs)===1&&str_contains($context,$name)&&preg_match('/^'.self::RATE.'[:：=为]?$/u',$prefix)) return $number.'%';
                $expression=$pair['count'].'[÷\/]'.$pair['total'].'=';
                if (preg_match('/^(?:答案[:：]?)?'.$key.$period.self::RATE.($metric?'?':'').'[:：=为]?$/u',$prefix)) return $number.'%';
                if (preg_match('/^'.$key.'(?:'.self::RATE.')?[:：=]?'.$expression.'$/u',$prefix)) return $number.'%';
                if (preg_match('/^'.$expression.'$/u',$prefix)&&str_contains($context,$name)&&$metric) return $number.'%';
            }
            return '';
        }
        if (count($pairs)!==2||!$metric) return '';
        [$a,$b]=array_values($pairs);
        if (($a['period']!==''&&$b['period']!==''&&$a['period']!==$b['period'])||$a['base']!==$b['base']||$a['part']!==$b['part']||(float)$number!==round(abs($a['value']-$b['value']),2)) return '';
        if (preg_match('/^(?:同一口径下[，,])?(?:两[店组站馆区班]|两者)?(?:'.self::RATE.')?(?:相差|差距|差值|差异)(?:为|是|[:：=])?$/u',$prefix))
            return $number.$unit;
        foreach ($pairs as $name=>$one) {
            $other=array_key_first(array_diff_key($pairs,[$name=>true]));
            if ($one['value']===$pairs[$other]['value']) continue;
            $direction=$one['value']>$pairs[$other]['value']?'高':'低';
            if (preg_match('/^'.preg_quote($name,'/').'(?:'.self::RATE.')?(?:比'.preg_quote($other,'/').')?'.$direction.'(?:出|了)?$/u',$prefix))
                return $number.$unit;
        }
        return '';
    }

    /** Derive missing copy from the same proof as the validator. The generated
     * draft is the only writer. Never fill a worksheet or an authored gap. */
    public static function repair(array &$page,string $facts): bool
    {
        if (empty($page['missing'])||!empty($page['worksheet'])||preg_match('/模板|留空|填空|占位|\[XX\]|template/iu',$facts)) return false;
        $pairs=self::from($page['evidence']??'',$facts);
        if (!$pairs) return false;
        $context=implode("\n",CreativeDirection::copy($page));
        $values=[];
        foreach ($pairs as $pair) $values[]=round($pair['value'],2).'%';
        if (count($pairs)===2) {
            [$a,$b]=array_values($pairs);
            $values[]=round(abs($a['value']-$b['value']),2).'个百分点';
        }
        $before=$page;
        $rewrite=static function(string $text)use($context,$pairs,$values,$facts): string {
            if (!str_contains($text,'[XX]')) return $text;
            return preg_replace_callback('/[^，,；;。！？\n]+/u',static function($m)use($context,$pairs,$values,$facts) {
                $part=$m[0];
                if (substr_count($part,'[XX]')!==1) return $part;
                foreach ($values as $value) {
                    $proposal=str_replace('[XX]',$value,$part);
                    if (self::literal($proposal,$context,$pairs)===$value&&ArtDirection::supported($proposal,$facts."\n".$value))
                        return $proposal;
                }
                return $part;
            },$text);
        };
        foreach (['title','summary','notes'] as $key) if (isset($page[$key])) $page[$key]=$rewrite($page[$key]);
        $page['blocks']=array_map($rewrite,$page['blocks']??[]);
        $rows=$page['rows']??[];
        foreach (self::rates($rows,$pairs) as $i=>$rates) {
            if (!$rates||($rows[$i][3]??null)!=='') continue;
            $rate=end($rates);
            $page['rows'][$i][3]=preg_match('/[%％]/u',$rows[0][3])?rtrim($rate,'%'):$rate;
        }
        if ($page===$before) return false;
        $page['recalculated']=true;
        if (!CreativeDirection::unresolvedDraft([$page],'')&&!str_contains($page['notes']??'','[XX]')&&
            !array_filter($page['rows']??[],static fn($row)=>in_array('',$row,true))) unset($page['missing']);
        return true;
    }
}
