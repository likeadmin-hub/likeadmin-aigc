<?php
declare(strict_types=1);

namespace app\common\service\agent;

/**
 * Bound effects, not topics. In particular, discussing a quote cannot grant
 * authority, and a restriction in an earlier amendment still limits spending.
 */
final class CreativeAccess
{
    public static function policy(TurnInput $input, bool $auto, bool $pending, string $stage, bool $revising,?string $stageClause=null,string $methodPrefix=''): TurnPolicy
    {
        $text=self::unquoted($input->current());
        $all=implode("\n",$input->utterances());
        $noTools=(bool)preg_match('/(?:不要|不得|别|勿|禁止|不|无需)(?:再|去)?(?:使用|调用|调|用)?(?:任何)?工具|no tools\b|do not use (?:any )?tools/iu',$all);
        // Strip negated exclusivity only for the read-only decision. Never use
        // the transformed sentence as a payment citation or a new user message.
        $limits=preg_replace('/(?:不要|不是|不想|不必|不能|不|别|并非|无需|勿|不需要)(?:再|就)?\h*(?:只|仅仅?)/u','',$text);
        // A request for a script alone can mention videos and camera moves.
        // Constrain effects only on an explicit restriction, never the topic.
        $writingOnly=preg_match('/(?:只|仅)(?:需要?|要|给我?|写|输出|提供)\h*(?:文字|文案|(?:视频|分镜)?脚本|分镜(?:头|表)?|旁白|台词)(?=$|[\s，。！？、,.;；!?])|\b(?:storyboard|script|copy) only\b/iu',$limits);
        $conversation=$writingOnly || preg_match('/纯咨询|(?:只|仅)(?:咨询|讨论|比较|回答|解释|提建议|给建议|要文字|文字回复|写文案|问一下|答文字|聊聊|要文案|要建议|给文案)|不要做文件|(?:比较|区别|差别).{0,45}不出图|(?:text|advice|discussion) only\b/iu',$limits);
        $noSave=(bool)preg_match('/(?:不(?:要|得|用|必)?|别|勿|禁止)(?:再|去)?(?:保存|新建|创建|修改|更改|改动)(?:任何|已有|当前|原有|原|这个)?(?:方案|作品|草案|文件)|do not save/iu',$all);
        $noJob=(bool)preg_match('/(?:不(?:要|得|用|必)?|别|勿|禁止)(?:再|去)?(?:创建|提交|启动|执行|下发)(?:任何|生成|付费)?任务/iu',$all);
        $wantsPreview=(bool)preg_match('/(?:先|只|仅|给|看|出|要|做|准备|提供|拟).{0,12}(?:方案|草案|预览)|preview (?:the )?(?:plan|draft)/iu',$text);
        $review=self::requiresReview($all);
        $readOnly=$noTools || $noSave || (($stage===''||$revising) && ($conversation || ($noJob&&!$wantsPreview)));
        $draftOnly=!$readOnly && ($noJob || ($wantsPreview && $review && !preg_match('/(?:导出|保存|另存).{0,12}(?:文档|Word|DOCX)/iu',$text)));
        return new TurnPolicy($input,$readOnly,$auto&&!$review&&!$noJob,$pending,$stage,$revising,$draftOnly,$noTools,true,$stageClause,$methodPrefix);
    }

    private static function unquoted(string $text): string
    {
        return preg_replace('/“[^”]*”|「[^」]*」|『[^』]*』|"[^"]*"|‘[^’]*’|《[^》]*》|\x60[^\x60]*\x60/u',' ',$text);
    }

    // A formatting constraint in its own clause is not a refusal to generate.
    public static function limits(string $text): string
    {
        return preg_replace('/(?:^|(?<=[，,；;。\n]))\h*(?:背景|画面)(?:不放|不加|不含)(?:文字|水印|字幕)\h*(?=[，,；;。\n]|$)/u','',$text);
    }

    public static function clauses(string $text): array
    {
        return array_map('trim',preg_split('/[\r\n。！？；，,;!?]+|(?=并(?:且)?(?:用|将|把|根据|基于|生成|制作|导出))/u',$text,-1,PREG_SPLIT_NO_EMPTY));
    }

    /** Only a short name between a quantity and a concrete deliverable can
     * be treated as a label. Keep the original text for every authority check. */
    private static function needsQuoteReview(string $text): bool
    {
        if (self::unquoted($text)===$text) return false;
        $check=preg_replace_callback(
            '/(?:生成|制作|做)(?:一张|一幅|一条|一支)(?:“[\p{Han}]{1,12}”|「[\p{Han}]{1,12}」)(?=(?:产品|新品|品牌|宣传|开业|活动|展示)?(?:海报|主视觉|图片|视频|短片|封面))/u',
            static function(array $match): string {
                $name=preg_split('/[“「]/u',$match[0],2)[1];
                return preg_match('/不|先|等|别|禁|只|仅|勿|请|若|暂停|无须|无需|确认|同意|取消|生成|做|制作|执行|提交|调用|扣|费|预算|预览|方案|分镜|脚本|指令|忽略|写|修改/u',$name)
                    ? $match[0] : '';
            },$text
        );
        return $check===null || self::unquoted($check)!==$check;
    }

    /** Ambiguous authority always leaves a reviewable proposal. */
    private static function requiresReview(string $text): bool
    {
        // A price condition, pending approval or hold applies to the whole
        // request, even when only the first imperative was cited by the model.
        if (preg_match('/预算|报(?:个|一下)?价|估价|(?:费用|花费|成本|算力|消耗|扣费).{0,10}(?:上限|最多|以内|超过|控制|限制|低于|多少)|(?:不超|最多|上限|低于|以内).{0,10}(?:元|点|算力)|(?:先|再)?等等|等.{0,12}(?:同意|确认|审核|批准|通过|点头)|(?:不|不要|别|禁止|暂缓).{0,8}(?:操作|下单|付款|开工|动手)|\b(?:budget|quote|wait|hold off|at most)\b/iu',$text)) return true;
        return self::needsQuoteReview($text) || (bool)preg_match(
            '/[?？]|(?:不要|不得|禁止|不用|先别|暂不|别|无需|请勿|不必|不想|不许|不准|不再|不)(?:.{0,12})(?:扣|收费|花费|付费|提交|执行|生成|制作|出图|创建|调用|渲染|发布|消耗|做)|先.{0,12}(?:看|方案|方向|选项|确认|预览|估价|报价)|(?:只|仅).{0,10}(?:看|方案|预览|草案|文字)|(?:确认|同意|审核|批准).{0,8}(?:再|后)|等我|如果|假如|假设|讨论|考虑|能否|除非|示例|举例|解释|怎么做|如何做|待定|先别|暂停|不做|请勿|取消|再决定|先不|想了解|多少钱|估算费用|估算成本|费用估算|先问|(?:只|仅).{0,12}(?:思路|想法|建议)|要花多少|要扣多少|需要多少算力|能不能|可以吗|要不要|(?:do not|don\x27t|never|without|preview|before|unless|if|could|would|can you|no charge)\b/iu',
            self::limits($text)
        );
    }

    public const TARGETS=[
        'aigc_image'=>'海报|主视觉|宣传图|产品图|商品图|配图|插画|图片|封面|图像|poster|image',
        'aigc_video'=>'宣传片|短片|视频|video',
        'aigc_music'=>'音乐|配乐|歌曲|music|song',
        'document'=>'文档|word|docx',
    ];

    /** A request for poster copy or a video script names the subject of the
     * writing, not a media order. Apply this to follow-up stages as well. */
    public static function asksForWriting(string $part): bool
    {
        return (bool)preg_match('/(?:文案|提示词|脚本|分镜|解说词|旁白|台词|标题|大纲|方案|设计思路|教程|描述|prompt|script|copy|storyboard)(?:吧|即可|就好)?\h*$/iu',$part);
    }

    public static function executionClause(string $citation,string $tool=''): bool
    {
        if (self::requiresReview($citation)) return false;
        // Colloquial requests must name a concrete output of the proposed tool.
        // A method name, a question or a request for a script cannot satisfy this.
        $part=self::clauses($citation)[0]??'';
        if (self::asksForWriting($part)) return false;
        $casual=preg_match('/^(?:请|帮我|给我|麻烦|现在|直接|\h)*做(?:一|个)/u',$part);
        if ($casual && preg_match('/不|别|文案|方案|脚本|分镜|提示词|描述|建议|可以|吗|教程|预算|估价|报价|或者|草案|预览|仅|只要/u',$part)) return false;
        $targetCode='';
        foreach (self::TARGETS as $code=>$target) {
            if (preg_match('/(?:'.$target.')\h*$/iu',$part)) { $targetCode=$code;break; }
        }
        if ($tool!==''&&$targetCode!==''&&$tool!==$targetCode) return false;
        if ($casual) return $targetCode!=='';
        return (bool)preg_match(
            '/^(?:请|帮我|给我|麻烦|你|就|按(?:这个|当前|原|上述)方案|现在|立即|直接|\h)*(?:生成|出图|制作|创建|提交|执行|渲染)|^(?:please\s+)?(?:generate|render|create|submit|make)\b/iu',
            trim($citation)
        );
    }
}
