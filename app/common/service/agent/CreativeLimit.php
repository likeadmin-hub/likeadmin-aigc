<?php
declare(strict_types=1);

namespace app\common\service\agent;

use InvalidArgumentException;

/** A spending instruction can narrow an existing grant, never authorize a tool.
 * Do not treat the content of a quote, an advertising price or a model's
 * explanation as the user's per-turn ceiling. */
final class CreativeLimit
{
    private const INVALID='本轮算力上限需在 1 到 10000 之间，最多两位小数。未提交任务。';

    private const CLARIFY='请明确本轮算力上限，例如“最多 3 算力”。本次未提交任务。';

    private static function noSpend(string $text): bool
    {
        $deny='(?:不要|不得|禁止|不能|不许|不准|不允许|不可以|别|不)';
        $scope='(?:本次|本轮|这次|本条|任何|文字|文本|思考|推理|对话|回复|回答)';
        return (bool)preg_match('/
            '.$deny.'\h*(?:本次|本轮|这次|再|额外)?\h*(?:使用|消耗|扣除|扣|花费|花|用)\h*(?:一[点分]|任何|我的)?\h*算力
            |(?:任何|一点|一分)算力(?:也|都)?(?:不|别)
            |(?:连|包括|包含)?'.$scope.'(?:也|都)?\h*(?:请)?\h*(?:先)?'.$deny.'(?:有任何|再|产生|进行)?(?:收费|扣费|付费|花费|扣除|消耗)(?!生成|制作|出图|媒体)
            |(?:^|[，,。；;！!\n])\s*(?:请)?(?:先|暂时)?(?:'.$deny.'(?:扣费|收费|花钱|收钱)|零费用|免费回答|no\h+charge)(?:哈|吧|哦)?\s*(?=$|[，,。！？!?；;\n])
            |'.$deny.'\h*(?:再)?收取(?:任何|额外)?费用(?!生成|制作|出图|媒体)
            |(?:使用|消耗|耗费|扣除|扣|花费|花|用|全程|全单|总共|合计|整单|按)\h*(?:零|0+(?:\.0+)?)\h*(?:点|个)?算力
            |算力\h*(?:为|是|[：:=])\h*(?:零|0+(?:\.0+)?)(?![\d.]|[一二三四五六七八九十])
            |(?<![\d.零一二两三四五六七八九十百千万])(?:零|0+)\h*算力\h*(?:回答|回复|推理|分析|讨论|解答)
            |\b(?:no\h+credits?|zero\h+credits?|(?:do\h+not|don\x27t)\h+(?:(?:spend|use)\h+(?:any\h+)?credits?|charge\h+me(?:\h+anything)?))\b
        /iux',$text);
    }

    public static function requiresReview(string $content): bool
    {
        try {
            return self::read($content)!==null;
        } catch (InvalidArgumentException) {
            return true;
        }
    }

    public static function read(string $content): ?float
    {
        $text=strtr(CreativeAccess::unquoted($content),[
            '預算'=>'预算','總'=>'总','本輪'=>'本轮','點'=>'点','個'=>'个','費'=>'费','僅'=>'仅','過'=>'过','額'=>'额','對話'=>'对话',
            '這'=>'这','請'=>'请','給'=>'给','兩'=>'两','於'=>'于','單'=>'单','餘'=>'余','別'=>'别','無'=>'无','許'=>'许','費用'=>'费用','這輪'=>'这轮','準'=>'准','張'=>'张',
            '０'=>'0','１'=>'1','２'=>'2','３'=>'3','４'=>'4','５'=>'5','６'=>'6','７'=>'7','８'=>'8','９'=>'9','．'=>'.','＜'=>'<','＝'=>'=','≦'=>'≤',
        ]);
        // Only suppress an explicitly described unit price. An accompanying
        // instruction in the same message still needs to bind the run.
        $text=preg_replace('/(?:会员|商品|产品|活动|促销|广告|零售|参考)(?:价(?:格)?|定价)\h*(?:为|是|[：:])?\h*(?:最多|最高|只要|不超过)?\h*\d+(?:\.\d+)?\h*(?:个|点)?算力\h*(?:(?:每|一|\/)[张次份秒])?/u',' ',$text);
        // Normalize just the compute labels, keeping prices and unrelated
        // numeric comparisons out of the spending grammar.
        $text=preg_replace('/算力\h*(?:支出|消耗|开销|用量|花费)(?=\h*(?:不得|不要|不能|不|别|上限|限额|为|是|最多|至多|控制|小于|低于|少于|[<≤：:=]))/u','算力',$text);
        $text=preg_replace('/控制\h*算力\h*在/u','算力控制在',$text);
        if (self::noSpend($text)) {
            throw new InvalidArgumentException('文字推理也会消耗算力。本次未调用模型，也未提交制作。');
        }
        $digit='[\d零一二两三四五六七八九十百千万亿〇]';
        $number='(?:[+\-]|'.$digit.'|(?<=\d)[.,，](?=\d))++';
        $spend='(?:使用|花费|花|消耗|耗费|扣除|扣|用掉|用|给你|给|支出)';
        $turn='(?:整单|本次|本轮|这次|总共|合计|共计|全程|这一单|一共)\h*(?:就|可(?:以)?)?\h*(?='.$spend.')';
        $compare='(?:(?:不(?:要|能|得|可|许|准|允许|可以)?|别|禁止)(?:超(?:过|出)?|高于|多于|大于)|≤|<\h*=)';
        $cap='(?:'.$compare.'|'.$turn.'|至多|最多(?:允许|能|可(?:以)?)?|最高(?:允许|能|可(?:以)?)?|上限|限额|封顶|控制在|只(?:能|有|准|剩|允许你?|可以|可)?|仅(?:能|有|可)?|就给你|只给你|预算)';
        $unit='(?:个\h*点(?:的)?|点(?:的)?|个)?\h*算力';
        $prefix='(?:'.$cap.'\h*){1,3}(?:'.$spend.'\h*)?(?:为|是|[：:=])?\h*';
        $tail='(?:以内|为限|封顶|之内|为上限|就够了)';
        // Match both "预算不能超过 3 点算力" and "算力上限 3".
        // A range, fraction or colloquial decimal must never be truncated
        // to its first or last digit. Ask for a precise ceiling instead.
        $range=$digit.'\h*(?:至|到|~|～|—|或|\/|／|点|分之|[+-]|\h+)\h*'.$digit;
        if (preg_match('/(?:'.$range.'(?:'.$digit.'|\.\d+)*\h*'.$unit.'
            |'.$prefix.$number.'\h*'.$unit.'\h*(?:左右|上下|多一点|或更高)
            |算力\h*(?:'.$prefix.'|限(?:制)?(?:为)?)\h*(?:半|一半|几|一?点几)
            |(?:低于|少于|小于|<)\h*'.$number.'\h*'.$unit.'
            |算力\h*(?:必须|要求|需)?\h*(?:低于|少于|小于|<(?!\h*=))\h*'.$number.'
            |算力\h*(?:'.$prefix.'|限(?:制)?(?:为)?)\h*'.$number.'\h*(?:至|到|~|～|—|或|\/|／|点|分之|\h+)\h*'.$digit.'
            |\d\h*(?:to|through|or|\/)\h*\d+(?:\.\d+)?\h*credits?\b
            |\b(?:below|less\h+than|under)\h*\d+(?:\.\d+)?\h*credits?\b)/iux',$text)) {
            throw new InvalidArgumentException(self::CLARIFY);
        }
        $pattern='/
            '.$prefix.'('.$number.')\h*'.$unit.'
            |算力\h*(?:'.$prefix.'|限(?:制)?(?:为)?\h*)('.$number.')\h*(?:点|个)?+(?!\h*(?:元|块|%|半|左右|上下|多一点))
            |(?<![\d.+\-\/／])('.$number.')\h*'.$unit.'\h*'.$tail.'
            |算力\h*('.$number.')\h*(?:点|个)?\h*'.$tail.'
            |\b(?:budget(?:\h+of)?|limit(?:ed)?\h+to|limit|at\h+most|no\h+more\h+than|up\h+to|max(?:imum)?|only(?:\h+(?:use|spend))?)\h*[:=]?\h*
            ([+\-\d.,]+)\h*credits?\b
        /iux';
        $limit=null;
        $rest=preg_replace_callback($pattern,static function(array $m)use(&$limit): string {
            $raw=end($m);
            $amount=preg_match('/^\d+(?:\.\d+)?$/D',$raw)?(float)$raw:(float)CreativeOrder::number($raw);
            if (!AgentPilot::validLimit($amount)) throw new InvalidArgumentException(self::INVALID);
            $limit=min($limit??$amount,$amount);
            return ' ';
        },$text);
        if ($rest===null) throw new InvalidArgumentException(self::INVALID);
        if (preg_match('/(?:^|[，,。；;\n]|(?<![\d.])\b|这次|本轮|本次|这单|合计|总计|共)\h*(?:0+(?:\.0+)?|零)\h*(?:点|个)?算力(?:\s|[，,。；;！？!?]|$)|(?<![\d.])\b0+(?:\.0+)?\h*credits?\b/iu',$rest)) {
            throw new InvalidArgumentException('文字推理也会消耗算力。本次未调用模型，也未提交制作。');
        }
        // A spending constraint we cannot reliably quantify must not
        // silently fall back to a higher form limit.
        if (preg_match('/算力\h*(?:严禁|请勿|务必|严格|应当|不得|不许|不要|不能)?\h*(?:超[过出]|高于|多于|大于|≤|<)\h*(?:半|几|约|左右|[零一二两三四五六七八九十\d])
            |(?:最多|至多|最高|上限|限额|封顶|预算|不(?:要|得|能)?超[过出]|不得高于|只(?:能|允许|可以)(?:消耗|花|用|扣|支出)|不能多于)[^，,。；;\n元]{0,14}(?:[\d零一二两三四五六七八九十半几]|[a-z]+)\h*(?:个|点)?算力
            |算力\h*(?:预算|上限|限额|封顶|不能超过|最多|最高|限|[<≤]|不得高于|控制在)\h*(?!多少|是多少|是什么)[^，。；\n]{0,14}\d
            |\b(?:limit|budget|max(?:imum)?|at\h+most)\b[^\r\n,;.]{0,16}\d[^\r\n,;]{0,10}\bcredits?\b/iux',$rest)) {
            throw new InvalidArgumentException(self::CLARIFY);
        }
        return $limit;
    }
}
