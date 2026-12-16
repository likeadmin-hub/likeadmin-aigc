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
            '這'=>'这','請'=>'请','給'=>'给','兩'=>'两','於'=>'于','單'=>'单','餘'=>'余','別'=>'别','無'=>'无',
            '０'=>'0','１'=>'1','２'=>'2','３'=>'3','４'=>'4','５'=>'5','６'=>'6','７'=>'7','８'=>'8','９'=>'9','．'=>'.',
        ]);
        if (preg_match('/(?:不花|不扣|不用|不能花|不要花)(?:一[点分]|任何|我的)?(?:算力)|(?:任何|一点|一分)算力(?:也|都)?(?:不|别)|\b(?:no credits|do not (?:spend|use) any credits|zero credits)\b/iu',$text)
            || preg_match('/(?:连|包括|包含)?(?:本次|本轮|这次|本条|任何|文字|文本|思考|推理|对话|回复|回答)(?:也|都)?\h*(?:请)?\h*(?:不要|不得|不能|禁止|不许|别|不准|不)(?:有任何|再|产生|进行)?(?:收费|扣费|付费|花费|扣除|消耗)(?!生成|制作|出图|媒体)|(?:不要|不许|禁止|不得|不能|不准|别|不)(?:再|额外)?(?:消耗|使用|扣除|扣|花费|花)(?:任何|一点|我的|一分)?算力|(?:^|[，,。；;\n])\s*(?:请)?(?:不要扣费|不要收费|不要花钱|不扣费|零费用|零算力|免费回答|no charge|do not spend any credits)\s*(?=$|[，,。！；;\n])/iu',$text)) {
            throw new InvalidArgumentException('文字推理也会消耗算力。本次未调用模型，也未提交制作。');
        }
        $number='(?:[+\-\d零一二两三四五六七八九十百千万亿〇]|(?<=\d)[.,，](?=\d))++';
        $cap='(?:不(?:要|能|得|可|许|准)?超(?:过|出)?|别超过|至多|最多|上限|限额|封顶|控制在|不得高于|不高于|不得多于|不能多于|不多于|不可以超过|禁止超(?:过|出)?|最多允许|最高允许|只(?:能|有|剩|允许|可以|可)?|仅(?:能|有|可)?|就给你|只给你|预算)';
        $spend='(?:使用|花费|花|消耗|耗费|扣除|扣|用掉|用|给你|给|支出)';
        // Match both "预算不能超过 3 点算力" and "算力上限 3".
        // The entire numeric token must be valid. Never accept the last digit
        // of a range, a negative value or an unrepresentable decimal.
        $pattern='/
            (?:'.$cap.'\h*){1,3}(?:'.$spend.'\h*)?(?:为|是|[：:=])?\h*('.$number.')\h*(?:点|个)?\h*算力
            |算力\h*(?:'.$cap.'\h*){1,3}(?:'.$spend.'\h*)?(?:为|是|[：:=])?\h*('.$number.')(?![\d])\h*(?:点|个)?(?!\h*(?:元|块|%))
            |(?<![\d.+\-])('.$number.')\h*(?:点|个)?\h*算力\h*(?:以内|为限|封顶|之内|为上限|就够了)
            |\b(?:budget(?:\h+of)?|limit(?:ed)?\h+to|limit|at\h+most|no\h+more\h+than|up\h+to|max(?:imum)?|only(?:\h+(?:use|spend))?)\h*[:=]?\h*
            ([+\-\d.,]+)\h*credits?\b
        /iux';
        if (preg_match('/(?:[\d一二两三四五六七八九十]\h*(?:至|到|~|～|—)\h*[\d一二两三四五六七八九十]+(?:\.\d+)?\h*(?:点|个)?算力|算力\h*(?:'.$cap.'\h*){1,3}(?:为|是|[：:=])?\h*'.$number.'\h*(?:至|到|~|～|—|或)\h*[\d一二两三四五六七八九十]|\d\h*(?:to|through|or)\h*\d+(?:\.\d+)?\h*credits?\b)/iu',$text)) {
            throw new InvalidArgumentException('请明确本轮算力上限，例如“最多 3 算力”。本次未提交任务。');
        }
        $limit=null;
        $rest=preg_replace_callback($pattern,static function(array $m)use(&$limit): string {
            $raw=end($m);
            $amount=preg_match('/^\d+(?:\.\d+)?$/D',$raw)?(float)$raw:(float)CreativeOrder::number($raw);
            if (!AgentPilot::validLimit($amount)) throw new InvalidArgumentException(self::INVALID);
            $limit=min($limit??$amount,$amount);
            return ' ';
        },$text);
        if ($rest===null) throw new InvalidArgumentException(self::INVALID);
        if (preg_match('/(?:^|[，,。；;\n]|\b|这次|本轮|本次|这单|合计|总计|共)\h*(?:0+(?:\.0+)?|零)\h*(?:点|个)?算力(?:\s|[，,。；;！？!?]|$)|\b0+(?:\.0+)?\h*credits?\b/iu',$rest)) {
            throw new InvalidArgumentException('文字推理也会消耗算力。本次未调用模型，也未提交制作。');
        }
        // A spending constraint we cannot reliably quantify must not
        // silently fall back to a higher form limit.
        if (preg_match('/(?:最多|至多|上限|限额|封顶|预算|不(?:要|得|能)?超[过出]|不得高于|只(?:能|允许|可以)(?:消耗|花|用|扣|支出)|不能多于)[^，,。；;\n元]{0,14}(?:[\d零一二两三四五六七八九十半几]|[a-z]+)\h*(?:个|点)?算力|算力\h*(?:预算|上限|限额|封顶|不能超过|最多)\h*(?!多少|是多少|是什么)[^，。；\n]{0,14}\d|\b(?:limit|budget|max(?:imum)?|at most)\b[^\r\n,;.]{0,16}\d[^\r\n,;]{0,10}\bcredits?\b/iu',$rest)) {
            throw new InvalidArgumentException('请明确本轮算力上限，例如“最多 3 算力”。本次未提交任务。');
        }
        return $limit;
    }
}
