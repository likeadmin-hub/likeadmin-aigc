<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Model-owned story, visual language, pacing and allocation. No topic or theme dispatch. */
final class CreativeDirection
{
    /** Only explicit, quoted copy is binding. Titles are user-provided text, not a suggested rewrite. */
    public static function coverTitle(string $prompt): ?string
    {
        if (!preg_match_all('/(?:封面(?:的)?标题|首页标题|cover title)\h*(?:请|必须)?\h*(?:逐字|原样|完整)?\h*(?:为|保留|使用|写作|写成|写|is|must be|[:：])\h*[“「"]([^”」"\n]{1,120})[”」"]/iu',$prompt,$m)) return null;
        return count(array_unique($m[1]))===1?trim($m[1][0]):null;
    }

    /** Verify materialized objects against explicit format constraints, even after visual review. */
    public static function requirements(array $doc,array $targets,string $prompt): array
    {
        $items=[];$title=self::coverTitle($prompt);
        if ($title!==null&&isset($doc['slides'][0])&&in_array($doc['slides'][0]['slide_id'],$targets,true)) {
            $found=false;
            foreach ($doc['slides'][0]['objects'] as $o) {
                if (($o['kind']??'')==='text'&&($o['name']??'')==='heading'&&($o['text']??'')===$title) $found=true;
            }
            if (!$found) $items[]=['page'=>1,'risks'=>['封面标题与指定原文不一致']];
        }
        foreach (preg_split('/[。；;\n]/u',$prompt) as $part) {
            if (!preg_match('/第\h*(\d{1,2})\h*页[^，,。；]{0,28}(?:原生表格|可编辑的?表格)/u',$part,$match)||
                preg_match('/无需|不要|不使用|不放|示例页|例如|删除|不需要|不得|禁止|避免/u',$match[0])) continue;
            $page=(int)$match[1];$slide=$doc['slides'][$page-1]??null;
            if (!$slide||!in_array($slide['slide_id'],$targets,true)) continue;
            foreach ($slide['objects'] as $o) {
                if (($o['kind']??'')==='table'&&count($o['rows']??[])>1) continue 2;
            }
            $items[]=['page'=>$page,'risks'=>['缺少指定的原生表格']];
        }
        return $items;
    }

    /** Only a standalone, explicit go-ahead can skip the paid routing decision. */
    public static function direct(array $brief,array $policy): bool
    {
        if (!empty($brief['review_plan'])||!empty($policy['collaboration'])||!empty($policy['auto_pages'])) return false;
        $request=trim($brief['prompt']??'');
        if (!preg_match('/(?:^|[。！,，；;\n])\s*(?:请|請)?直接(?:做|制作|製作|生成)(?:成稿|整稿|完整文稿|PPT)?[。！!.\s]*$/iu',$request)) return false;
        $rest=preg_replace('/(?:不要|不用|不配|无需|無需|不加|不需要)(?:配图|配圖|图|圖|图片|圖片|表格)(?=[，。；,;\s]|$)/u','',$request);
        return !preg_match('/[?？不否勿别別先等若暂暫停待再]|如果|如需|如有|(?:大纲|大綱|讨论|討論|建议|建議|确认|確認|只要|仅需|原稿|条件|條件|能否|可以吗|[“”「」])|\b(?:if|wait|only|before|don.t|not|review|outline)\b/iu',$rest)
            &&mb_strlen($request)>8;
    }

    /** Apply only an unambiguous, positive request to the single numeric dataset it can refer to. */
    public static function bindChart(array &$plan,string $prompt): void
    {
        $targets=array_keys(array_filter($plan,static fn($page)=>!empty($page['rows'])));
        // A named table is a format constraint, including when the numbers can form a chart.
        foreach (preg_split('/[，,。；;\n]/u',$prompt) as $part) {
            if (!preg_match('/(?:用|做成|保留|展示|提供|原生)(?:一个|一张|可编辑的?|原生)*表格|\bnative table\b/iu',$part)||
                preg_match('/不|别|別|禁|避免|例如|如果|或者|可选|(?:no|not|without|avoid|or)\b/iu',$part)) continue;
            if (preg_match('/第\s*([一二三四五六七八九十]|\d+)\s*[页頁]/u',$part,$match)) {
                $index=(int)strtr($match[1],['一'=>'1','二'=>'2','三'=>'3','四'=>'4','五'=>'5','六'=>'6','七'=>'7','八'=>'8','九'=>'9','十'=>'10'])-1;
                if (!in_array($index,$targets,true)) continue;
            } elseif (count($targets)===1) $index=$targets[0];
            else continue;
            $plan[$index]['native_chart']='table';
        }
        if (count($targets)===1&&isset($plan[$targets[0]]['native_chart'])) return;
        if (count($targets)!==1||preg_match('/饼图|餅圖|散点图|如果|例如|或者|改成|(?:不要|不做|不用|无需|避免|不需要|禁止|别)[^，。；,\n]{0,10}(?:柱|折线|折線|图表|圖表)/u',$prompt)) return;
        $bar=preg_match('/柱状图|柱形图|柱狀圖|柱形圖|原生柱图|\bbar chart\b/iu',$prompt);
        $line=preg_match('/折线图|折線圖|\bline chart\b/iu',$prompt);
        if ($bar===$line||preg_match('/\b(?:no|not|without|avoid|instead of)\b/iu',$prompt)) return;
        $i=$targets[0];$rows=$plan[$i]['rows'];
        if (count($rows)<2||count($rows[0])<2) return;
        foreach (array_slice($rows,1) as $row) foreach (array_slice($row,1) as $v) {
            if (!is_numeric($v)||!is_finite((float)$v)) return;
        }
        $plan[$i]['native_chart']=$bar?'bar':'line';
    }

    public const BRIEF=<<<'TEXT'
根据用户的真实需求判断听众、用途、表达重点、硬性约束和已有依据。如果只希望讨论、点评或明确暂不生成，调用 answer 给出具体建议并停止。其他请求调用 clarify 或 plan。
只有缺少一个会显著改变内容或设计的决策时才追问一次。问题口语、简短，给出三个有实质差异的选项。不要重复用户已经提供的条件。用户明确要求直接做时进入 plan。
message 使用用户语言，简要说明理解或建议，不预告已执行操作，不重复问题。direction 可写初步建议，后续可按补充推翻。
TEXT;

    public const WRITE=<<<'TEXT'
只把明确提供的信息写成已定事实，活动时间不能推出持续时长。可选细节未知时，直接略去或给出可执行的选择方法，不要留下书名、作者、时间等空栏。只有用户明确要模板时才留占位。讲者备注写台上可以自然说出的补充，不写“材料未提供”等制稿说明。
你是演示文稿的内容策划。依据用户的目的、受众、补充回答与指定语言，写可直接展示的成稿。优先采用用户提供的事实、词汇和结构，风格指令只影响表达。为整稿设计明确的叙事路径，各页承担不同任务。用具体、自然的短句，不写制作步骤、套话、通用口号或无依据的结论。
按用途安排内容。先用一两句明确听众要了解、决定或学会什么，再把它落实到各页。若总数包含封面，封面只写主题和必要背景。单页需求直接给核心内容。除非大纲指定，不专设目录、致谢或口号页。把全稿标题连起来读一遍，合并重复观点，用释放的页面解释关键依据或提供具体示例。用户指定的逐页内容和原话优先。
标题尽量在一行内说清主题、事实或行动。把有用的条件、范围与限制写进副题。副题不重复标题，讲者备注补充原因、例子或过渡，避免照念正文。并列项保持同一比较口径，步骤按执行顺序写明动作和可以观察到的结果。不要把每个主题都改写成经营决策。
返回 {"plan":[{"intent":"statement","title":"页面主题、判断或行动","summary":"短副题或核心解释","blocks":["一条能独立排版的文字"],"notes":"讲者备注","evidence":"逐字引用的资料片段","rows":[],"visual":"能帮助理解的图像、图形或排版设想"}]}。
pages 为指定页数。仅当 auto_pages 为真时自行决定一到 pages 页，按内容取舍，不凑页。每页标题简练，summary 可空，blocks 由你决定数量和顺序，按表达需要拆出可单独排版的关键词、关键数字（带单位）与解释。一个焦点配必要说明，避免每页都列等长清单。图表页只写最有用的一句读图结论。图中已有的逐项数据不要再写成文字，避免在同一句中列出多组差值，标明比较的对象、指标和单位。封面可只有主标题与短句，转折页可以只有一句话。每页最多四条，每条控制在30字内。必要的详细论据放在 notes，封面避免堆字。所有可见文字用指定语言。不要在正文写图像或版式说明。
内容以材料为准，常识与建议要区分于用户事实。不能虚构用户经历、组织、数据、引文、资质、日期和经营结果。必要信息不齐时给出条件式建议，无法核实的事实不要填入。缺少数值保持为空，不画推测趋势。rows 仅在需要原生表格或图表时填写，二维数组，首行表头，首列分类，单位写在表头，零值保留，缺失值用空字符串。相同指标不要重复做总览表和明细表。正文、副题和备注不得出现关于如何制作、排版或核对图表的提示。决策类汇报先交代要决定的问题。比较数量或趋势用原生图表，逐项查值或多种量纲用原生表格。计算出的比例或总计必须能由同稿展示的原始表格列直接验证。比较百分率时给出相差多少个百分点。沿用原始指标和单位，人数不等于订单数。避免与结论无关的倍数、差值和假设性推算。原始表格必须同时包含分子、分母，evidence 必须完整逐字覆盖每行原值。讲者备注侧重解释结论和局限。正文或图中已有的差值，备注中不要重复推算；用原始数字或定性表述。不要写无来源的假设数字或任意编号。季度按 Q1 到 Q4，百分数保留原数值。没有来源的 evidence 留空。
TEXT;

    public const DIRECT=<<<'TEXT'
你是本次演示的视觉设计负责人。阅读完整故事、用户最新要求与附件摘要，为这个具体受众提出两个真正不同的创意方向，在表达目标、可读性和媒介适配上取舍。选一个落实到整稿。用用户语言给出简短可公开的设计说明，不输出思考过程。严格遵守指定风格与禁用元素。自行决定视觉语言、色彩、字体、对齐基准、图像风格和各页节奏。没有分配图片的页面只使用原生文字、几何形状、自由多边形和图表等可实现的构图。用构图与视觉意象传达内容关系，先决定每页最想让人记住的一个内容和视觉载体。用尺度和位置变化建立节奏，区分需要安静停顿的页与信息密集的页。正文页保持稳定的标题基线、字阶、字体和主色，封面、章节与主视觉页可以例外。避免在每页重复相同的卡片、网格看板和装饰页眉。对照、演变、因果、空间、时间等内容关系需要不同的阅读路径。没有图片时优先依靠文字和单一主视觉，而非拼凑小图标。
concepts 必须为恰好两个短字符串，每项30字以内，禁止嵌套对象。choice 必须为整数1或2。reason 在80字内。只返回 JSON {"concepts":["方向名与特点","方向名与特点"],"choice":1,"reason":"说明选中方案怎样服务内容","paper":"#RRGGBB","ink":"#RRGGBB","accent":"#RRGGBB","typography":"标题及正文字体与字号层级","motif":"统一的材质、视觉母题、色调与表现手法","pages":[{"page":1,"composition":"本页独特的视觉中心、阅读路径与空间构成"}],"shots":[{"page":1,"scene":"与内容直接相关的主体、动作、环境、视角、光线、景别、构图","asset":0}]}。
choice 与 page 自 1 起。pages 覆盖全部页，顺序依故事。shots 按必要性优先排序，可以为空，每页至多一张。asset 是复用上传图的序号，从 1 开始，0 表示新生成。新生成不得超过 image_limit，无图时用图形与文字。图像可以是摄影、插画、抽象图形或其他合适媒介，整稿保持关联，取景避免重复。用户的资料和风格优先于所有默认偏好。
TEXT;

    private static function clean(mixed $s,int $limit): string
    {
        return is_string($s)?trim(Deck::text($s,$limit)):'';
    }

    public static function select(array $out,int $pages,int $budget,array $images): array
    {
        $concepts=$labels=[];
        foreach (array_slice((array)($out['concepts']??[]),0,2) as $concept) {
            $label=is_array($concept)?($concept['name']??$concept['title']??$concept['concept']??''):$concept;
            $name=self::clean($label,600);
            if ($name==='') continue;
            $labels[]=$name;
            $detail=is_array($concept)?self::clean($concept['description']??$concept['features']??'',1000):'';
            $concepts[]=trim($name.' '.$detail);
        }
        $selected=$out['choice']??null;
        if (is_array($selected)) $selected=$selected['index']??$selected['name']??null;
        $choice=0;
        if (is_int($selected)||is_string($selected)) {
            $selected=trim((string)$selected);
            if (preg_match('/^(?:方向|方案|option\s*)?([12一二])(?:$|[.、:： ])/iu',$selected,$m)) $choice=in_array($m[1],['1','一'],true)?1:2;
            elseif (($at=array_search($selected,$labels,true))!==false) $choice=$at+1;
        }
        if (!isset($concepts[$choice-1])) throw new InvalidArgumentException('设计模型未返回有效的创意选择');
        $direction=['concept'=>$concepts[$choice-1],'reason'=>self::clean($out['reason']??'',600),
            'typography'=>self::clean($out['typography']??'',500),'motif'=>self::clean($out['motif']??'',800)];
        foreach (['paper','ink','accent'] as $key) $direction[$key]=Deck::color($out[$key]??'','');
        $frames=$scenes=[];
        foreach ((array)($out['pages']??[]) as $frame) {
            $n=(int)($frame['page']??0);
            if ($n>=1&&$n<=$pages) $frames[$n]=self::clean($frame['composition']??'',600);
        }
        foreach ((array)($out['shots']??[]) as $shot) {
            $n=(int)($shot['page']??0);
            $asset=(int)($shot['asset']??0);
            if ($n<1||$n>$pages||isset($scenes[$n])) continue;
            $scene=self::clean($shot['scene']??'',1000);
            if ($asset!==0&&!isset($images[$asset-1])) continue;
            if (!$asset&&(!$budget||$scene==='')) continue;
            if (!$asset) --$budget;
            $scenes[$n]=['asset'=>$images[$asset-1]??0,'scene'=>$scene?:'使用上传的图片'];
        }
        return compact('concepts','choice','direction','frames','scenes');
    }

    /** Re-evaluate only stopped, unapproved machine-generated drafts. Do not
     * change the database on a read. An older client must see the corrected
     * cells before its approval can advance the run. */
    public static function recheck(array $c,?array $submitted=null): array
    {
        if (empty($c['copy_stops'])||!empty($c['replan'])||!empty($c['active_update'])||empty($c['facts'])) return $c;
        $changed=[];
        foreach ($c['copy_stops'] as $n) {
            $i=$n-1;
            if (!isset($c['plan'][$i])) continue;
            self::restoreListCaptions($c['plan'][$i],$c['facts']);
            if (!ConversionEvidence::repair($c['plan'][$i],$c['facts'])) continue;
            $entry=$c['plan'][$i];
            if ($submitted!==null&&(($submitted[$i]['recalculated']??null)!==true||
                ($submitted[$i]['rows']??[])!==($entry['rows']??[]))) throw new InvalidArgumentException('大纲已重新核算，请刷新后查看最新数据');
            if (empty($entry['missing'])) {
                $changed[]=$n;
                $c['warnings']=array_values(array_diff($c['warnings']??[],['第'.$n.'页有数字缺少可核对的来源，请检查表格、正文与备注。']));
            }
        }
        if ($changed) {
            $c['warnings'][]='已根据原始人数重新核算第'.implode('、',$changed).'页的成交率或转化率。';
        }
        return $c;
    }

    /** Only stop on an actual unresolved field in generated, user-editable copy.
     * User-supplied exercises, blank templates and quoted placeholders remain unchanged. */
    public static function unresolvedDraft(array $plan,string $facts): array
    {
        if (self::fillInTemplate($facts)) return [];
        $pages=[];
        foreach ($plan as $i=>$page) {
            $copy=implode("\n",self::copy($page));
            if (str_contains($copy,'[XX]')||Deck::hasUnfilledSlot($copy)) $pages[]=$i+1;
        }
        return $pages;
    }

    public static function approveDraft(array &$plan,array $pending): void
    {
        if (!$pending) return;
        foreach ($pending as $n) {
            $page=$plan[$n-1];
            if (self::unresolvedDraft([$page],'')) throw new InvalidArgumentException('请先补充或删去第'.$n.'页待核实的内容');
            // Approval covers the editable text only. A redacted data cell or note remains a blocker.
            $blank=false;
            foreach ($page['rows']??[] as $row) if (in_array('',$row,true)||str_contains(implode('',$row),'[XX]')) $blank=true;
            if (!$blank&&!str_contains($page['notes']??'','[XX]')) unset($plan[$n-1]['missing']);
        }
    }

    /** Numbered captions are list structure. Identify the entire ordered list
     * before dropping its prefixes so quantities in actual claims still get checked. */
    public static function stripListNumbers(array &$pages,string $facts): void
    {
        if (self::fillInTemplate($facts)) return;
        foreach ($pages as &$page) {
            $blocks=$page['blocks']??[];
            if (!is_array($blocks)||!array_is_list($blocks)||count($blocks)<2) continue;
            $labels=[];
            foreach ($blocks as $i=>$line) {
                if (!is_string($line)||!preg_match('/^\h*(\d{1,2})([.)）、]\h*|\h+)([\p{L}].*)$/u',$line,$match)
                    ||(int)$match[1]!==$i+1||(trim($match[2])===''&&$match[1]!==sprintf('%02d',$i+1))
                    ||preg_match('/^(?:人|位|个|月|天|年|元|万|公斤|件|台)(?:$|\h)|^(?:kg|ms|days?|hours?|people|units?)\b/iu',$match[3])) break;
                $labels[]=$match[3];
            }
            if (count($labels)===count($blocks)&&!str_contains($facts,implode("\n",$blocks))) $page['blocks']=$labels;
        }
    }

    /** Old drafts have lost the actual ordinal. Restore only a complete set
     * of captions independently repeated verbatim as a list on the same page. */
    private static function restoreListCaptions(array &$page,string $facts): void
    {
        $blocks=$page['blocks']??[];
        if (count($blocks)<3||self::fillInTemplate($facts)) return;
        $labels=[];
        foreach ($blocks as $line) {
            if (!preg_match('/^\[XX\]\h+([\p{L}][\p{L}\h]{1,47})$/u',$line,$match)) return;
            $labels[]=$match[1];
        }
        $reference=implode("\n",[$facts,$page['visual']??'',$page['summary']??'',$page['notes']??'']);
        if (str_contains($reference,implode('、',$labels))) $page['blocks']=$labels;
    }

    /** A confirmed first draft can omit unsupported generated claims. A blank
     * exercise supplied by the author is intentional and keeps its form. */
    public static function omitUnsupported(array &$pages,string $facts,string $language): array
    {
        if (self::fillInTemplate($facts)) return [];
        $invalid=static fn(string $s)=>str_contains($s,'[XX]')||Deck::hasUnfilledSlot($s);
        $omitted=[];
        foreach ($pages as $i=>&$page) {
            if (empty($page['missing'])&&!self::unresolvedDraft([$page],'')) continue;
            self::restoreListCaptions($page,$facts);
            $original=$page;
            foreach (['title','summary','notes','visual'] as $field) {
                if (!$invalid($page[$field])) continue;
                $parts=preg_split('/(?<=[。！？\n])|(?<=[.!?])(?=\s)/u',$page[$field]);
                $page[$field]=trim(implode('',array_filter($parts,static fn($part)=>!$invalid($part))));
            }
            $page['blocks']=array_values(array_filter($page['blocks'],static fn($line)=>!$invalid($line)));
            if ($page['rows']&&empty($page['worksheet'])) {
                $validRow=static fn($row)=>!in_array('',$row,true)&&!$invalid(implode(' ',$row));
                $rows=array_values(array_filter($page['rows'],$validRow));
                if (count($rows)!==count($page['rows'])) {
                    $page['rows']=count($rows)>1&&$validRow($page['rows'][0])?$rows:[];
                    if ($page['rows']) $page['native_chart']='table';
                    else unset($page['native_chart']);
                }
            }
            if ($page['title']==='') {
                if ($page['summary']!==''&&mb_strlen($page['summary'])<=120) {
                    $page['title']=$page['summary'];
                    $page['summary']='';
                } elseif (isset($page['blocks'][0])&&mb_strlen($page['blocks'][0])<=120) {
                    $page['title']=array_shift($page['blocks']);
                } else $page['title']=str_starts_with($language,'zh')?'资料说明':'Source material';
            }
            if (!$page['blocks']&&!$page['rows']&&$page['summary']==='') {
                $page['summary']=str_starts_with($language,'zh')?'现有资料未提供更多可核实的信息。':'The available material does not provide further verified details.';
            }
            if ($page!==$original) $omitted[]=$i+1;
            unset($page['missing']);
        }
        return $omitted;
    }

    private static function fillInTemplate(string $facts): bool
    {
        return (bool)preg_match('/模板|範本|占位|佔位|待填|留空|填空|\[XX\]|\btemplate\b/iu',$facts)||Deck::hasUnfilledSlot($facts);
    }

    /** First machine-written outline only. Do not edit a user outline, a revision or a fill-in template. */
    public static function checkDraft(array &$plan,string $facts): array
    {
        if (self::fillInTemplate($facts)) return [];
        $changes=[];
        foreach ($plan as $i=>&$page) {
            // A writer sometimes repeats both cover lines as body keys. Fix
            // the generated outline before allocating layout slots. Do not
            // discard any unique line or explicit repetition request.
            if ($i===0&&!empty($page['title'])&&!empty($page['summary'])&&empty($page['rows'])
                &&!preg_match('/(?:重复|重複|逐字|原样|原樣|照抄|repeat|verbatim)/iu',$facts)) {
                $cover=[trim($page['title']),trim($page['summary'])];
                $blocks=array_values(array_filter($page['blocks'],static fn($s)=>!in_array(trim($s),$cover,true)));
                if ($blocks!==$page['blocks']) {
                    $page['blocks']=$blocks;
                    $changes[1][]='已合并封面中重复的标题文字';
                }
            }
            if (ConversionEvidence::repair($page,$facts)) $changes[$i+1][]='根据原始人数重新核算比例';
            if (!empty($page['worksheet'])&&$page['blocks']===$page['rows'][0]) {
                $page['blocks']=[];
                $changes[$i+1][]='保留可填写的表格，合并重复表头';
            }
            if (!empty($page['missing'])) $page['notes']=self::generatedNotes($page['notes']);
            // An invitation to make time for something cannot establish its duration.
            // Do not modify event times, schedules, numeric requirements or quoted titles.
            if (!preg_match('/小时|小時|分钟|分鐘|刻钟|时长|时至|点到|點到|\d\s*(?:h|min)\b/iu',$facts)
                &&!str_contains($facts,$page['title'])) {
                $page['title']=preg_replace('/(^|[，。！：,]\h*)留(?:出)?(?:半|[一二两三四五六七八九十]+)(?:小时|分钟)(?=给)/u','$1留点时间',$page['title'],-1,$count);
                if ($count) $changes[$i+1][]='省去了没有依据的时长';
            }
            // Omit only empty label/value pairs added by the writer. Keep requests for
            // specific fields, mixed factual sentences, and the last substance of a page.
            $kept=[];
            foreach ($page['blocks'] as $line) {
                if (Deck::hasUnfilledSlot($line)&&preg_match('/^([\p{L}]{1,12})[｜|：:]\h*[【\[]([^】\]\n]+)[】\]]$/u',$line,$match)) {
                    $field=trim(preg_replace('/(?:待定|待填|待补|待确认)$/u','',$match[2]));
                    if ($field!==''&&$field!==$match[2]&&!str_contains($facts,trim($match[1]))&&!str_contains($facts,$field)) continue;
                }
                $kept[]=$line;
            }
            if ($kept&&count($kept)<count($page['blocks'])&&$page['summary']!==''&&!Deck::hasUnfilledSlot(implode("\n",$kept))) {
                $page['blocks']=$kept;
                if (str_contains($page['visual'],'占位')) $page['visual']='';
                if (preg_match('/^(?:材料|资料)[^。！？\n]*占位[^。！？\n]*。?$/u',$page['notes'])) $page['notes']='';
                $changes[$i+1][]='省去了资料中没有的空白字段';
            }
        }
        unset($page);
        return $changes;
    }

    /** Drop an unverifiable statement from a generated speaker script as a unit.
     * Do not guess a number, remove visible slide copy, or modify an approved draft. */
    public static function generatedNotes(string $text): string
    {
        if (!str_contains($text,'[XX]')) return $text;
        $sentences=preg_split('/(?<=[。！？\n])|(?<=[.!?])(?=\s)/u',$text);
        return trim(implode('',array_filter($sentences,static fn($line)=>!str_contains($line,'[XX]'))));
    }

    /** A selected mark can replace a proposed shot, never add a paid shot. */
    public static function placeCover(array &$design,array $available,array $marks): void
    {
        $covers=array_keys(array_filter($marks,static fn($v)=>$v==='cover'));
        if (count($covers)!==1 || !in_array($covers[0],$available,true)) return;
        $design['scenes'][1]=['asset'=>$covers[0],'scene'=>'使用选定的标志原图，完整呈现，保留原比例。'];
    }

    public static function copy(array $page): array
    {
        $copy=['title'=>$page['title'],'summary'=>$page['summary']];
        foreach ($page['blocks']??[] as $i=>$line) $copy['b'.($i+1)]=$line;
        return array_filter($copy,static fn($s)=>trim($s)!=='');
    }
}
