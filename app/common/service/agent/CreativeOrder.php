<?php
declare(strict_types=1);

namespace app\common\service\agent;

/**
 * Evidence in the user's own words. The same concrete outputs are used for
 * planning and checking receipts. Recognition alone never permits a tool call.
 */
final class CreativeOrder
{
    // Kind, producing tool, user-facing noun and recognizable object.
    private const OUTPUTS=[
        'logo'=>['aigc_image','标志','(?<![a-z])logo(?![a-z])|标志|标识图'],
        'poster'=>['aigc_image','海报','海报|主视觉|\bposters?\b'],
        'cover'=>['aigc_image','封面','封面|\bcovers?\b'],
        'image'=>['aigc_image','图片','宣传图|产品图|商品图|配图|插画|插图|图片|图像|首帧图|效果图|写真|\bimages?\b'],
        'video'=>['aigc_video','视频','宣传片|短片|视频|\bvideos?\b'],
        'music'=>['aigc_music','音乐','音乐|配乐|歌曲|\bmusic\b|\bsongs?\b'],
        'document'=>['document','文档','文档|(?<![a-z])(?:word|docx|txt)(?![a-z])'],
        'slides'=>['presentation','幻灯片','幻灯片|演示文稿|pptx?|\bslide deck\b'],
        'speech'=>['speech_synthesis','配音','语音|配音|朗读音频'],
        'fitting'=>['aigc_fitting','试衣图','试衣图|试穿图'],
        'copy'=>['text','文案','文案|宣传语|广告语|社交帖|\bcopy\b'],
        'script'=>['text','脚本','脚本|分镜|剧本|\bscript\b|\bstoryboard\b'],
        'name'=>['text','品牌名','品牌名(?:称|字)?|店名|名字|名称|\bbrand name\b'],
    ];

    public static function describe(string $kind): ?array
    {
        if (!isset(self::OUTPUTS[$kind])) return null;
        [$tool,$label]=self::OUTPUTS[$kind];
        return compact('tool','label');
    }

    /** Keep clauses use the same nouns as explicit removals. */
    public static function mentions(string $text,string $kind): bool
    {
        return isset(self::OUTPUTS[$kind]) && (bool)preg_match('/(?:'.self::OUTPUTS[$kind][2].')/iu',$text);
    }

    /** Match an entire object in a user edit. This is never a grant. */
    public static function namedOutput(string $noun): ?string
    {
        foreach (self::OUTPUTS as $kind=>[,,$pattern]) {
            if (preg_match('/^(?:'.$pattern.')$/iuD',trim($noun))) return $kind;
        }
        return null;
    }

    /** Identify the object of a direct command. A reference before the
     * verb and a channel of use after the object are not additional orders. */
    public static function order(string $clause): ?array
    {
        $part=trim($clause);
        if ($part==='' || mb_strlen($part)>400) return null;
        $part=preg_replace('/^(?:(?:请|帮我|给我|麻烦|你|就|按(?:这个|当前|原|上述)方案|现在|立即|直接|先|再|然后|并且|并|最后|同时|接着|继续|另外|另|还要|please\h+|then\h+|and\h+|\h)++)/iu','',$part);
        $action='生成|出图|制作|创建|提交|执行|渲染|创作|导出|保存|做成|做|转成|制成|设计|画|写|取(?!消)|起|想|拟|(?:generate|render|create|submit|make|export|write|design)\b';
        if (!preg_match('/^(?:(?:用|基于|根据|把|为|将|按|以).{1,48}?)?('.$action.')(.*)$/iuD',$part,$m)) return null;
        $verb=$m[1];
        // The channel/purpose is not a second output, but advice or
        // metatext about that output is not a generation order either.
        if (preg_match('/(?:方法|做法|技巧|注意事项|操作步骤|流程|指南|教程|策略|清单|计划书|(?:的|相关|关于).{0,20}(?:说明|要求|要点|报告|总结|评价|分析|文章|笔记|推荐)|(?:教程|提示词|建议|报价|预算)\h*$|\b(?:brief|tutorial|guide|checklist|copywriting|advice|pricing|cost|summary|article|inspiration|how to)\b)/iu',$m[2])) return null;
        $object=trim(preg_split('/用于|用来|用作|作为|发布到|投放到|投放在|发到|\h(?:for|using|based on|to post)\h/iu',$m[2],2)[0]);
        // Even a clearly named artifact can be the subject of requested
        // prose. Never convert the subject of the writing into a media order.
        $object=preg_replace('/“[^”]*”|「[^」]*」|『[^』]*』|"[^"]*"|《[^》]*》/u',' ',$object);
        if (preg_match('/教程|建议|提示词|思路|方案|方向|说明书|设计稿建议|攻略|描述|样例|例子|报价|预算|预览|指令|创意|大纲|是否|可否|或者|二选一|抑或|或是|选一个|任选|还是|(?:^|\h)(?:prompt|tips|suggestions?|ideas?|plan|or|either|vs|outline|instructions?)\b/iu',$object)) return null;
        if (preg_match('/(?:配音|配乐|文案|脚本|音乐|视频|图片|海报)或|关于|有关|方案书|调研|研究|评测|说明|对比|举例|的小?报告|的优缺点|的区别|的步骤|(?:的|写一篇)(?:文章|新闻|推文|邮件)|\b(?:about|comparison|review|plan|caption|concept|title|sample|example|template|price|quote|estimate|storyboard only)\b/iu',$object)) return null;
        // A file explicitly containing copy remains a document, not a
        // separate commission to write, render and deliver several files.
        if (preg_match('/(?:以及|和|、|及|并且|同时|另做|另生成|还有|\hand\h)(?:一|两|[0-9]|封面|主视觉|海报|标志|logo|文案|图片|视频|配乐|文档|音乐)/iu',$object)) return null;
        if (preg_match('/(?:文档|(?<![a-z])(?:word|docx|txt))(?:文件)?\h*$/iu',$object)) return self::item('document',$object);
        if (preg_match('/(?:幻灯片|演示文稿|pptx?|slide deck)\h*$/iu',$object)) return self::item('slides',$object);
        foreach (['script','copy','name'] as $key) {
            if (preg_match('/(?:'.self::OUTPUTS[$key][2].')/iu',$object)) return self::item($key,$object);
        }
        if (preg_match('/^(?:写|取|起|想|拟|write)$/iuD',$verb)
            ||preg_match('/解说词|旁白|台词|标题|文字|文稿|文案|广告词|歌词|简介|推荐|需求|模板|参考|示例|价格|费用|草案|草稿|预估|构思|分析|介绍|建议|指南|如何|怎样|怎么|可以|吗|[?？]|(?:不|别|勿|禁)(?!放文字|放水印)/u',$object)) return null;
        // "Video cover" is a single image. Other compound objects are
        // ambiguous and can only be offered for review.
        $object=preg_replace('/(?:视频|短片|音乐|歌曲)(?:的)?封面/u','封面',$object);
        $found=[];
        foreach (self::OUTPUTS as $key=>[$tool,,$pattern]) {
            if (preg_match('/(?:'.$pattern.')/iu',$object)) $found[]=$key;
        }
        if (!$found && $verb==='出图') return self::item('image',$object);
        return count($found)===1?self::item(reset($found),$object):null;
    }

    /** Display targets, never executable parameters. A list may share a
     * verb. It is deliberately more permissive than the spending gate. */
    public static function requested(string $text,bool $extended=false): array
    {
        if ($extended) return self::checklist($text);
        $items=[];
        foreach (CreativeAccess::clauses($text) as $clause) {
            $parts=preg_split('/(?:以及|和|、|及|并且|还要|并|\h+and\h+)(?=(?:另|再|制作|生成|写|导出|设计|做|取|起|海报|图片|标志|封面|主视觉|视频|配乐|文档|音乐|文案|脚本|logo|[一二两三四五六七八九十\d]|(?:a|an)\h))/iu',$clause);
            $explicit=false;
            foreach ($parts as $i=>$part) {
                $order=self::order($part);
                if (!$order && $i===0 && preg_match('/^(?:我要|我需要|还需要|需要|还要|要|来|补上|补齐|再来|另加|加上)(.+)$/uD',$part,$m)) {
                    $order=self::order('制作'.$m[1]);
                }
                if (!$order && $i>0 && $explicit) $order=self::order('制作'.$part);
                if (!$order || $order['count']<1) continue;
                $items[]=$order;
                $explicit=true;
            }
        }
        return $items;
    }

    /** The richer noun list is for completeness checks only. Never pass the
     * expanded wording to order authorization, quotation or execution. */
    private static function deferred(string $clause): bool
    {
        return (bool)preg_match('/(?:之后|以后|下次|稍后|改天|后面|回头|过几天)(?:再说|再议|再考虑|再决定|再安排|再处理)|先(?:搁置|缓一缓|放一放)|暂缓|暂不(?:考虑|安排|制作)|\b(?:some other time|defer for now)\b/iu',$clause);
    }

    /** "PPT 以后再做" postpones a named object. "做完海报以后再做 PPT"
     * links two current stages. Keep the two readings separate even when
     * the user lists several deferred objects with a shared verb. */
    private static function postponed(string $clause): bool
    {
        if (preg_match('/^(?:下次|改天|回头|过几天|另找时间)\h*再(?:做|拍|生成|制作|设计|导出|写|画)/u',$clause)) return true;
        if (!preg_match('/^(.{1,50}?)\h*(?:之后|以后|下次|改天|回头|过几天|稍后)\h*再(?:做|拍|生成|制作|设计|导出|写|画)(?:吧|就好)?$/uD',$clause,$m)) return false;
        foreach (preg_split('/[、和及]/u',$m[1]) as $noun) {
            if (!self::namedOutput($noun)) return false;
        }
        return true;
    }

    private static function enumeration(string $text): iterable
    {
        // A comma can continue a list. Do not carry a verb across sentences
        // or infer another poster from a direction on visual consistency.
        foreach (preg_split('/[。；;！？!?\r\n]+|(?<!\d)\.(?=\s|$)/u',$text) as $sentence) {
            foreach (CreativeAccess::clauses($sentence) as $i=>$clause) {
                yield [$clause,$i===0];
            }
        }
    }

    /** Read the editable "missing items only" receipt in supported PC locales.
     * Reject the entire list on an unknown label. Never pass it to order(). */
    private static function missingItems(string $text): ?array
    {
        if (!preg_match('~^(?:(?:请保留已有成果，)?只补齐|(?:請保留已有成果，)?只補齊|Keep the existing work and add only )([^。.\r\n]+)(?:。先给我看方案，不要提交生成任务。|。先讓我看方案，不要提交生成任務。|\. Show me the plan first\. Do not start generation\.)$~iuD',trim($text),$match)) return null;
        $aliases=[
            'logo'=>['標誌','Logo'],'poster'=>['海報','Poster'],'cover'=>['Cover'],'image'=>['圖片','Image'],
            'video'=>['影片','Video'],'music'=>['音樂','Music'],'document'=>['文件','Documents'],
            'slides'=>['投影片','Slides'],'speech'=>['Voiceover'],'fitting'=>['試衣圖','Try-on image'],
            'copy'=>['Copy'],'script'=>['腳本','Script'],'name'=>['Brand name'],'business_card'=>['Business card'],
        ];
        $labels=[];
        foreach ($aliases as $kind=>$names) {
            $item=self::describe($kind)??['tool'=>'aigc_image','label'=>'名片'];
            foreach ([$item['label'],...$names] as $label) $labels[$label]=['kind'=>$kind]+$item;
        }
        $items=[];
        foreach (explode('/',$match[1]) as $part) {
            if (count($items)>=32 || !preg_match('/^(.+?)\h*×\h*([1-9][0-9]{0,3})$/uD',trim($part),$row) || !isset($labels[$row[1]])) return [];
            $items[]=$labels[$row[1]]+['count'=>(int)$row[2]];
        }
        return $items;
    }

    /** Used for counting outputs and deciding whether to look for receipts.
     * A file about a plan is not a request to preview a plan. Never use this
     * text to grant tool access, spending, a change or a cancellation. */
    public static function receiptWording(string $text): string
    {
        $text=CreativeAccess::unquoted($text);
        $file='(?:PPTX?|Word|DOCX|TXT|文档|幻灯片|演示文稿)';
        $subject='(?:方案书?|报价单|预算表|提纲|大纲)';
        // "活动方案 PPT", "把方案保存成 Word", "根据之前的方案做海报".
        $text=preg_replace('/'.$subject.'(?=的?\h*(?:[一二两三四五六七八九十\d]+\h*页的?\h*)?'.$file.')/iu','材料',$text);
        $text=preg_replace('/((?:根据|基于|按(?:照)?|沿用|参考|用|把|将)(?:(?!先看|先给|先出|只看|只给|只出|需要确认)[^，,；;。！？\n]){0,28}?)'.$subject.'(?=\h*(?:[,，；;。!?！？]|$|(?:来|再|继续|直接)?(?:做|转|存|导出|设计|制作|生成|画|写|保存|整理)))/u','$1材料',$text);
        $text=preg_replace('/'.$subject.'(?=\h*[,，]\h*(?:再|然后)?(?:整理成|保存成?|存成|导出|转成|制作|做成)\h*(?:为|成|一份)?\h*'.$file.')/iu','材料',$text);
        // A title within a noun phrase or a separate caption is data.
        $title='(?:标题(?:为|叫|是|写着|写上|写|用)|题为|名为)';
        $text=preg_replace('/'.$title.'\h+的(?=[^，,；;。！？\n]{0,14}(?:海报|主视觉|封面|图片|视频|文档|PPT|幻灯片))/iu','',$text);
        $text=preg_replace('/(^|[，,；;。！？\n])\h*(?:主|副)?'.$title.'\h*[：:]?[^，,；;。！？\n]{0,24}?(?:方案|报价|大纲|提纲)(?=\h*(?:[,，；;。!?！？]|$))/u','$1已指定标题',$text);
        // An explicit refusal of a *preview* does not cancel the required
        // result. A separate, additional writing request is not a preview.
        $text=preg_replace('/(^|[，,；;。！？\n])\h*(?:(?:请)?(?:不需要|不要|不用|别|无需)(?:再)?(?:给我|提供|出|看)?方案了?|(?:另外|再|另)(?:给我?|写)(?:一个|一份)[\p{Han}]{1,8}方案)(?=\h*(?:[,，；;。!?！？]|$))/u','$1',$text);
        // "直接出图，给我一张海报" names one artifact. Do not merge
        // separately quantified requests or clauses joined by "再".
        return preg_replace('/^(?:请)?(?:直接|现在|马上)?出图[，,\h]+(?=(?:请|帮我|给我|生成|做|制作)+\h*[一两二三四五六七八九十\d]+\h*[张幅款枚][^，,。；;]{0,12}(?:海报|标志|图片|主视觉|封面|logo))/iu','',$text);
    }

    private static function checklist(string $text): array
    {
        if (($missing=self::missingItems($text))!==null) return $missing;
        $items=[];
        $text=self::receiptWording($text);
        // Split an inline slide outline just like "PPT，包含封面、目录…".
        // Only normalize the checklist, never the original execution citation.
        $text=preg_replace('/(幻灯片|演示文稿|pptx?|\bslide deck)\h*(?=(?:包含|包括|含有|含|分为|包含以下|including\b)\h*[：:]?\h*(?:封面|目录|首页|正文|标题页|cover\b))/iu','$1，',$text);
        $text=preg_replace('/(?:设计|制作|做)(?:一套)?\h*VI\h*[，,]\h*(?:包括|包含|含)/iu','设计',$text);
        $text=preg_replace('/((?:做完|生成完|制作完|写完)[^，,；;。！？\n]{1,40}?)(?:之|以)?后\h*(?=再(?:做|生成|制作|设计|导出|写|画))/u','$1，',$text);
        $text=preg_replace('/(?<=Word|PPT)(?=\h*再(?:做|出|生成|制作))/iu','，',$text);
        $text=preg_replace('/(?<=文档)(?=\h*再(?:做|出|生成|制作))/u','，',$text);
        $text=preg_replace('/(?<=[张款枚个])\h*不同的?(?=\h*(?:logo|海报|标志|封面|图片))/iu',' ',$text);
        $text=str_replace(['请帮忙','带标题的','带有标题的','产品主图','商品主图','小红书笔记','推广语','口号','演讲稿'],
            ['请帮我','','','产品图','商品图','小红书文案','宣传语','宣传语','脚本'],$text);
        $text=preg_replace('/([一二两三四五六七八九十0-9]+)\h*(?:句|枚)(?=[^，。]{0,12}(?:文案|宣传语|广告语|标志|logo))/iu','$1条',$text);
        $carry=false;
        foreach (self::enumeration($text) as [$clause,$start]) {
            if ($start) $carry=false;
            // A quoted caption has already been removed by unquoted().
            // Its preceding label describes the designed object.
            if (preg_match('/^(?:海报上?的?|图上)?(?:文案|宣传语|广告语)(?:为|是|写|用|写成|写上)[：:]?$/uD',$clause)) {
                $carry=false;
                continue;
            }
            if (self::postponed($clause)) {
                $carry=false;
                continue;
            }
            if (in_array('slides',array_column($items,'kind'),true)
                && preg_match('/^(?:给(?:这份)?(?:文稿|ppt))?(?:配|配图|插入|添加)\h*[0-9一二两三四五六七八九十]+\h*张(?:配图|插画|插图|图片|图)(?!表)/iu',$clause)) {
                // Illustrations inside the deck are quoted by the studio.
                $carry=false;
                continue;
            }
            if (preg_match('/^(?:这两|两者|两份|所有|海报|主视觉|图片|视频|短片|宣传片|文案|标志|logo|封面|图文|the posters?|the videos?).{0,32}(?:共用|共享|(?:沿用|使用|要用|都用|用)(?:同一|相同|第一[张步]|上述)|保持一致|统一风格|share the same)/iu',$clause)) {
                $carry=false;
                continue;
            }
            if (preg_match('/或者|二选一|任选|还是|或是|或(?=再|另|一|视频|图片|海报|做)|\b(?:or|either|instead of)\b/iu',$clause)) {
                $carry=false;
                continue;
            }
            $clause=preg_replace('/^(?:请|帮我|请帮我)?(?:沿用|复用|使用)(?=.{1,24}?(?:版|原图|原件).{0,8}?(?:做|设计|生成|制作|导出|写|画))/u','用',$clause);
            $clause=preg_replace('/^(?:先|再|请|请先)?给我(?=\h*[一二两三四五六七八九十\d]+\h*[张条幅支份个篇款])/u','制作',$clause);
            $parts=preg_split('/(?:以及|、|并且|同时|还有|还要|\h+and\h+|(?:和|及|并)(?=[^，。]{0,14}(?:图|海报|主视觉|片|视频|音乐|配乐|试衣|文案|脚本|品牌名|封面|配音|文档|word|txt|标志|logo|ppt|幻灯片|分镜|宣传语|广告语|名片)))/iu',$clause,-1,PREG_SPLIT_NO_EMPTY);
            foreach ($parts as $i=>$part) {
                $part=trim($part);
                // A slide's cover is part of the deck. Stop verb carry into its
                // sections, but keep explicit follow-up orders ("另生成一张封面").
                if ($carry && end($items)['kind']==='slides'
                    && preg_match('/^(?:(?:内容|页面|大纲|结构|章节|第一页|第1页)\h*)?(?:(?:包含|包括|含有|含|分为|包含以下|包括以下|including\b|includes\b)\h*)?[：:]?\h*(?:封面(?:页)?|目录|首页|正文|标题页|cover\b)/iu',$part)) {
                    $carry=false;
                }
                if ($part==='名片' && $carry) {
                    $items[]=['kind'=>'business_card','tool'=>'aigc_image','label'=>'名片','count'=>1];
                    continue;
                }
                $each=$carry && preg_match('/^分别(?:配|写|给)/u',$part) && end($items)['count']>1;
                $part=preg_replace('/^(?:再发我|再出|给我(?=[一两二三四五六七八九十\d]+个品牌名)|(?:分别)?配(?=\h*[一两二三四五六七八九十\d]+条(?:文案|宣传语|广告语)))/u','制作',$part);
                $part=preg_replace('/^(?:把|将).{1,36}?整理成(?=.{0,14}(?:word|txt|ppt|文档|幻灯片))/iu','制作',$part);
                if (preg_match('/^(?:请|再|但|也|先|并|我|还)*(?:不|别|无需|禁止|不要|取消|去掉|删掉|仅讨论|只讨论|假设|比如|例如|如果|是否|可以|怎么|如何|能否)|^(?:no|without|do not|if|can you|how)\b/iu',$part)) {
                    $carry=false;
                    continue;
                }
                if (self::deferred($part) || self::postponed($part)) {
                    $carry=false;
                    continue;
                }
                // Narrowing an earlier campaign is a new scope. Normalize
                // "only" here, never in order() or the execution citation.
                $narrow=self::stripRestriction($part);
                if ($narrow!==$part && preg_match('/^[\d一二两三四五六七八九十]+\h*[张支条幅份篇个款枚]/u',$narrow)) $narrow='制作'.$narrow;
                $part=preg_replace('/([张幅])\h*图(?=$|\h)/u','$1图片',$narrow);
                $part=preg_replace('/^(?:请|帮我|再|然后|最后|并|同时|还|我)*(?:需要|想要|要|来|补上|补齐|加上|另加|整理成|汇总成|打包成|输出|交付|提供|给我一份|做一份)/u','制作',$part);
                // A supplied name is input. Explaining it is a separate
                // written deliverable, even if the image must contain no text.
                if (self::explainsName($part)) {
                    if (!in_array('name',array_column($items,'kind'),true)) $items[]=self::item('name','');
                    $carry=false;
                    continue;
                }
                // These colloquial forms identify requested results only.
                // Do not expand them in a payment citation.
                $part=preg_replace('/^((?:(?:请|帮我|然后|最后|再|继续|接着)\h*)*)拿(?=.{1,32}?(?:做|生成|制作|导出|转成))/u','$1用',$part);
                $part=preg_replace('/存成(?=.{0,12}(?:Word|docx|txt|文档|pptx?|幻灯片))/iu','保存成',$part);
                $item=self::order($part);
                // “设计品牌 Logo、开业海报、15 秒宣传视频、两条社交文案”
                // A bare noun can only inherit a preceding explicit order.
                if (!$item && $carry && mb_strlen($part)<=48
                    && !preg_match('/用于|沿用|使用|依据|参照|作为|引用|基于|同一|参考|共用|没有|需要确认|素材|资料|来自|中的|已有|保持|沿袭|不|别|取消|(?:from|using|same|with|existing)\b/iu',$part)) {
                    $item=self::order('制作 '.$part);
                }
                $carry=$item!==null && $item['count']>0;
                if ($carry) {
                    if ($each && $item['tool']==='text') $item['count']*=end($items)['count'];
                    $items[]=$item;
                }
            }
            if (count($items)>32) break;
        }
        if (!$items && self::reframe($text)) $items[]=self::item('image','');
        return array_slice($items,0,32);
    }

    /** Use only for narrowing a checklist, never for charging against a citation. */
    private static function stripRestriction(string $clause): string
    {
        return preg_replace('/^
            (?:
                (?:(?:请|先|我|帮我|给我|现在|目前|这次|本次|这一轮|本轮|暂时|这一步|就)\h*)*+
                (?:只|仅仅?)(?:先|需要|想要|想|要)?\h*
                (?=(?:给我|要|需要|制作|做|出图|画|创建|设计|创作|生成|渲染|导出|准备|[\d一二两三四五六七八九十]+\h*[张支条幅份篇个款枚]))
                |(?:for\h+now,?\h+)?(?:please\h+)?only\h+(?=(?:create|make|generate|design|render|export)\b)
            )/iux','',$clause,1);
    }

    public static function restricted(string $text): bool
    {
        foreach (CreativeAccess::clauses(CreativeAccess::unquoted($text)) as $clause) {
            if (self::stripRestriction($clause)!==$clause || self::deferred($clause) || self::postponed($clause)) return true;
        }
        return false;
    }

    /** A request to recompose a specific existing image may name no new
     * artifact. Do not turn dimensions alone, examples or questions into orders. */
    public static function reframe(string $text): bool
    {
        $text=CreativeAccess::unquoted($text);
        if (preg_match('/[?？]|(?:怎么|如何|能否|是否|如果|假如|假设|例如|示例|不要改|不用改|别改|不改|或者)|\b(?:if|how|example|do not|instead of|or)\b/iu',$text)) return false;
        foreach (CreativeAccess::clauses($text) as $clause) {
            if (preg_match('/^(?:(?:请|帮我|再|把|将)\h*)*(?:(?:刚才|之前|刚刚)(?:生成的|的)?|选定的|上传的)?(?:这张|那张|上一张|这幅|那幅|原)(?:图像|图片|图|照片|海报|封面)\h*(?:重新)?(?:改|调|调整|换|做|转换|裁剪|裁|扩|变)(?:成|为)\h*(?:竖版|竖屏|横版|横屏|方形|正方形|竖构图|横构图|[0-9]{1,4}\h*[:：x×]\h*[0-9]{1,4})[。.!！\s]*$/iuD',$clause)
                || preg_match('/^(?:please )?(?:make|reframe|change|convert|resize) (?:this|that|the previous|the last) (?:image|picture|poster|photo) (?:to |into )?(?:portrait|landscape|square|vertical|horizontal)(?: format| orientation)?\.?$/iuD',$clause)) return true;
        }
        return false;
    }

    private static function explainsName(string $part): bool
    {
        return (bool)preg_match('/^(?:请|再|并|给我|帮我|然后|用(?:一|两|几|\d+)句(?:话)?|\h)*(?:(?:解释|说明|阐释|讲讲)(?:一下)?(?:这个|该|其|品牌的?)?(?:名称|名字|店名|品牌名|命名)|(?:给出|写出|附上|附带|提供|制作)(?:一句话|一段|一份)?(?:名称|名字|店名|命名|品牌名)(?:说明|寓意|解释|含义))|\bexplain (?:the |this )?(?:brand )?name\b/iu',$part);
    }

    /** Only restrict a closed list. Unknown or open-ended briefs still get
     * the normal planner, and this function never grants payment authority. */
    public static function stageLimits(string $text,array $targets): ?array
    {
        $limits=$kinds=[];
        foreach ($targets as $item) {
            if ($item['tool']==='text') continue;
            $kinds[$item['kind']]=true;
            $limits[$item['tool']]=($limits[$item['tool']]??0)+$item['count'];
        }
        if (!$limits) {
            // Explicit postponement with only prose left permits no media.
            foreach (CreativeAccess::clauses(CreativeAccess::unquoted($text)) as $clause) {
                if (self::postponed($clause)) return [];
            }
            return null;
        }
        if (self::restricted($text)) return $limits;
        $text=CreativeAccess::unquoted($text);
        if (preg_match('/全套|整套|一套|系列|全案|一组|套装|物料|不限于|自行(?:规划|选择|决定)|你来(?:规划|决定)|动画|动图|图集|播客|旁白|录音|试穿|试衣(?!图)|有声|音频|\b(?:bundle|campaign|materials|animation|podcast|audio)\b/iu',$text)) return null;
        foreach (self::OUTPUTS as $kind=>[$tool,,$pattern]) {
            if ($tool==='text' || isset($kinds[$kind])) continue;
            // A noun we did not recognize as a direct command can still
            // indicate another intended stage. Let the user review it.
            if (preg_match('/(?:'.$pattern.')/iu',$text)) return null;
        }
        return $limits;
    }

    public static function assertStages(?array $limits,string $first,array $stages): void
    {
        if ($limits===null || !$stages) return;
        // A native tool can schedule the future before naming stage one.
        if (count($stages)<array_sum($limits)) {
            $codes=array_column($stages,'tool_code');
            if ($first!=='') $codes[]=$first;
            foreach (array_count_values($codes) as $tool=>$count) {
                if (($limits[$tool]??0)<$count) throw new \InvalidArgumentException('请仅安排本轮用户要求的创作工具。');
            }
            return;
        }
        throw new \InvalidArgumentException('后续安排超出了本轮用户要求的作品数量。');
    }

    /** Independent copy can ship in the first decision while a dependent
     * video is waiting. Never turn a writing request into another paid task. */
    public static function writingSchema(array $targets): ?array
    {
        $limits=self::writingLimits($targets);
        if (!$limits) return null;
        return ['type'=>'array','maxItems'=>min(12,array_sum($limits)),
            'description'=>'用户另外要求的文字成品。每项一条完整正文，不能填写制作承诺或进度。',
            'items'=>DecisionTools::object([
                'kind'=>['type'=>'string','enum'=>array_keys($limits)],
                'text'=>['type'=>'string','minLength'=>1,'maxLength'=>2400],
            ],['kind','text'])];
    }

    private static function writingLimits(array $targets): array
    {
        $limits=[];
        $files=false;
        foreach ($targets as $item) {
            if ($item['tool']!=='text') { $files=true;continue; }
            $kind=$item['kind'];
            $limits[$kind]=($limits[$kind]??0)+min(12,$item['count']);
        }
        return $files?$limits:[];
    }

    public static function writing(array $targets,mixed $rows): array
    {
        $limits=self::writingLimits($targets);
        $invalid=new \InvalidArgumentException('请按用户要求提供独立的文字成品。');
        if (!$limits || !is_array($rows) || !array_is_list($rows) || !$rows || count($rows)>12) throw $invalid;
        $out=$seen=[];
        foreach ($rows as $row) {
            $row=(array)$row;
            $kind=$row['kind']??null;
            if (count($row)!==2 || !is_string($kind) || ($limits[$kind]??0)<1 || !is_string($row['text']??null)) throw $invalid;
            $text=trim($row['text']);
            $key=preg_replace('/[\s\p{P}]+/u','',mb_strtolower($text));
            if (!$key || mb_strlen($text)>2400 || isset($seen[$key])
                || preg_match('/^(?:待(?:撰写|生成|补充|定)|稍后提供|占位|todo|tbd|placeholder|文案[一二三\d]+|(?:文案|脚本|品牌名)?(?:已生成|已完成|已提交|制作中|准备中|见上文|请稍候)|(?:我会|稍后|稍等|正在|接下来会|将为您)(?:为你|为您)?(?:提供|撰写|生成|准备|整理|制作).{0,12})$/iuD',$key)) throw $invalid;
            --$limits[$kind];
            $seen[$key]=true;
            $out[]=compact('kind','text');
        }
        return $out;
    }

    /** Only explicit, distinct image outputs may share a renderer. An
     * unrecognized or ambiguous title is insufficient to bind two jobs. */
    public static function imageKind(string $title): ?string
    {
        $found=str_contains($title,'名片')?['business_card']:[];
        foreach (self::OUTPUTS as $kind=>[$tool,,$pattern]) {
            if ($tool==='aigc_image' && preg_match('/(?:'.$pattern.')/iu',$title)) $found[]=$kind;
        }
        return count($found)===1?$found[0]:null;
    }

    /** For a single image a neutral title is allowed, but a specifically
     * different deliverable cannot use another image's authority or receipt. */
    public static function conflictsWithImage(string $requested,string $title): bool
    {
        if ($requested==='image') return false;
        $actual=self::imageKind($title);
        return $actual!==null && $actual!=='image' && $actual!==$requested;
    }

    public static function number(string $word): int
    {
        if (ctype_digit($word)) return (int)$word;
        $word=strtr($word,['一'=>'1','二'=>'2','两'=>'2','三'=>'3','四'=>'4','五'=>'5','六'=>'6','七'=>'7','八'=>'8','九'=>'9']);
        if (preg_match('/^([1-9]?)十([1-9]?)$/uD',$word,$m)) return (int)($m[1]?:1)*10+(int)$m[2];
        return strlen($word)===1?(int)$word:0;
    }

    private static function item(string $kind,string $object): array
    {
        $count=1;
        if (preg_match('/([\d零一二两三四五六七八九十百千]+)\h*(?:张|幅|支|个|条|篇|份|首|段|款|版|组|套)/u',$object,$m)) {
            $count=self::number($m[1]);
        } elseif (preg_match('/\b(\d+)\h+(?:[a-z]+\h+){0,3}(?:posters?|logos?|covers?|images?|videos?|scripts?|songs?)\b/i',$object,$m)) {
            $count=self::number($m[1]);
        }
        return compact('kind','count')+self::describe($kind);
    }
}
