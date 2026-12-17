<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use InvalidArgumentException;

/** Select saved pages before any text reaches the model. Only the adapter sees page numbers. */
final class PresentationSelection
{
    private const LIMIT=6;
    private const NUM='(?:[0-9]+|[一二三四五六七八九十]+)';

    private static function number(string $input): int
    {
        if (ctype_digit($input)) return (int)$input;
        if (!preg_match('/^(?:[一二三四五六七八九]?十)?[一二三四五六七八九]?$/u',$input))
            throw new InvalidArgumentException('请用数字指定页码');
        $digits=strtr($input,['一'=>'1','二'=>'2','三'=>'3','四'=>'4','五'=>'5','六'=>'6','七'=>'7','八'=>'8','九'=>'9']);
        $pair=explode('十',$digits);
        return count($pair)===2?10*(int)($pair[0]?:1)+(int)$pair[1]:(int)$digits;
    }

    /** A version written in a document title or a product name is not a revision selector. */
    public static function assertRevision(string $text,int $revision): void
    {
        if (!preg_match('/文稿|PPT|幻灯片|《|第.{1,4}页/iu',$text)) return;
        $input=preg_replace('/《[^》]*》/u','文稿',$text);
        $n=self::NUM;
        preg_match_all('/(?:文稿|PPT|幻灯片|版本|修订版)\h*(?:的|版本)?\h*[vV]\h*(\d+)(?![\d.])'
            .'|(?:文稿|PPT|幻灯片)\h*的?\h*第\h*('.$n.')\h*版'
            .'|(?:版本|修订版)\h*[：:]?\h*(\d+)(?![\d.])/iu',$input,$matches,PREG_SET_ORDER);
        foreach ($matches as $m) {
            if (self::number((string)end($m))!==$revision)
                throw new InvalidArgumentException('指定版本与当前保存的文稿不一致，请打开所需版本后再试');
        }
    }

    /** An empty result delegates ordinary, untargeted reading to the paginated reader. */
    public static function explicit(string $text,int $total): array
    {
        $n=self::NUM;
        $span='(?:[-~～—–至到]|、|和|与|及)';
        $pattern='/第\s*('.$n.'(?:\h*[页頁]?\h*'.$span.'\h*第?\h*'.$n.')*)\h*[页頁]'
            .'|\b(?:slide|page)s?\h*(\d+(?:\h*[-–]\h*\d+)?)'
            .'|(?:最后一|末|尾|封底|首)[页頁]|\b(?:last|first)\h+(?:page|slide)\b/iu';
        preg_match_all($pattern,$text,$matches,PREG_SET_ORDER);
        $pages=[];
        foreach ($matches as $match) {
            $expr=$match[2]??$match[1]??'';
            if ($expr==='') $expr=preg_match('/首|first/iu',$match[0])?'1':(string)$total;
            $previous=null;
            foreach (preg_split('/('.$span.')/u',$expr,-1,PREG_SPLIT_DELIM_CAPTURE) as $index=>$part) {
                if ($index%2) { $gap=$part;continue; }
                $value=self::number(preg_replace('/[第页頁\s]/u','',$part));
                if ($value<1||$value>$total) throw new InvalidArgumentException('引用页尚未保存或页码超出范围');
                $first=$previous!==null&&preg_match('/[-~～—–至到]/u',$gap)?$previous:$value;
                if ($first>$value) throw new InvalidArgumentException('请按从小到大的顺序指定页码范围');
                for ($i=$first;$i<=$value;++$i) {
                    $pages[$i]=$i;
                    if (count($pages)>self::LIMIT) throw new InvalidArgumentException('一次最多引用六页，请缩小范围');
                }
                $previous=$value;
            }
        }
        return array_values($pages);
    }

    /** A deck-level summary plus a named page is different from only quoting that page.
     * Include saved evidence for the summary, preferring pages matching the requested terms.
     * Never enlarge an explicit page-only selection. */
    public static function context(string $text,array $slides): array
    {
        $total=count($slides);
        if (!$total) throw new InvalidArgumentException('该文稿还没有可读取的页面');
        $pages=self::explicit($text,$total);
        $summary=preg_match('/(?:整份|整套|全篇|全稿|(?:PPT|文稿|演示|报告|报告书|幻灯片)(?:中|里|的)?(?:主要|核心|总体|关键)?(?:结论|要点|数据|摘要|观点|指标|概览|总结))|\b(?:whole|entire)\s+(?:deck|presentation)\b/iu',$text);
        if (!$summary||preg_match('/(?:仅|只|限于|只限|仅限|不要引用其他|only\b)[^，。；\n]{0,16}(?:第|末页|尾页|首页|slide|page)/iu',$text))
            return $pages?:array_values(array_unique([1,$total]));
        if (count($pages)>=self::LIMIT) return $pages;
        $weights=[];
        preg_match_all('/(?=([\p{Han}]{2}))|\b[a-z]{3,}\b/iu',mb_substr($text,0,700),$terms,PREG_SET_ORDER);
        $terms=array_unique(array_map(static fn($m)=>$m[1]??$m[0],$terms));
        foreach ($slides as $i=>$slide) {
            if (in_array($i+1,$pages,true)) continue;
            $textParts=[];
            foreach ($slide['objects']??[] as $o) {
                if (isset($o['text'])) $textParts[]=$o['text'];
                if (isset($o['rows'])) $textParts[]=AgentStore::encode($o['rows']);
            }
            $body=mb_substr(implode("\n",$textParts),0,1000);
            if (trim($body)==='') continue;
            $score=0;
            foreach ($terms as $term) if (mb_stripos($body,$term)!==false) ++$score;
            if ($score||$i===0||$i===$total-1) $weights[$i+1]=$score;
        }
        arsort($weights,SORT_NUMERIC);
        $pages=array_merge($pages,array_slice(array_keys($weights),0,self::LIMIT-count($pages)));
        sort($pages);
        return $pages?:array_values(array_unique([1,$total]));
    }
}
