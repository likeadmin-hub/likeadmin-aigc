<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Model-owned story, visual language, pacing and allocation. No topic or theme dispatch. */
final class CreativeDirection
{
    public const BRIEF=<<<'TEXT'
根据用户的真实需求判断听众、用途、表达重点、硬性约束和已有依据。调用 clarify 或 plan。
只有缺少一个会显著改变内容或设计的决策时才追问一次。问题口语、简短，给出三个有实质差异的选项。不要重复用户已经提供的条件。用户明确要求直接做时进入 plan。
message 使用用户语言，简要说明理解或建议，不预告已执行操作，不重复问题。direction 可写初步建议，后续可按补充推翻。
TEXT;

    public const WRITE=<<<'TEXT'
你是演示文稿的内容策划。依据用户的目的、受众、补充回答与指定语言，写可直接展示的成稿。优先采用用户提供的事实、词汇和结构，风格指令只影响表达。为整稿设计明确的叙事路径，各页承担不同任务。用具体、自然的短句，不写制作步骤、套话、通用口号或无依据的结论。
返回 {"plan":[{"title":"页面主张","summary":"短副题或核心解释","blocks":["一条能独立排版的文字"],"notes":"讲者备注","evidence":"逐字引用的资料片段","rows":[],"visual":"能帮助理解的图像、图形或排版设想"}]}。
pages 为指定页数。仅当 auto_pages 为真时自行决定一到 pages 页，按内容取舍，不凑页。每页标题简练，summary 可空，blocks 由你决定数量和顺序，最多六条，每条只放一个概念、标签、数据或说明。必要的详细论据放在 notes，封面避免堆字。所有可见文字用指定语言。不要在正文写图像或版式说明。
内容以材料为准，常识与建议要区分于用户事实。不能虚构用户经历、组织、数据、引文、资质、日期和经营结果。若必要信息缺失，使用有意义的具名占位或条件式建议。缺少数值保持为空，不画推测趋势。rows 仅在需要原生表格或图表时填写，二维数组，首行表头，首列分类，单位写在表头，零值保留，缺失值用空字符串。季度按 Q1 到 Q4，百分数保留原数值。没有来源的 evidence 留空。
TEXT;

    public const DIRECT=<<<'TEXT'
你是本次演示的视觉设计负责人。阅读完整故事、用户最新要求与附件摘要，为这个具体受众提出两个真正不同的创意方向，在表达目标、可读性和媒介适配上取舍。选一个落实到整稿。用用户语言给出简短可公开的设计说明，不输出思考过程。严格遵守指定风格与禁用元素。自行决定视觉语言、色彩、字体、对齐基准、图像风格和各页节奏。用构图与视觉意象传达内容关系，拒绝整稿重复同一种布局、无意义的装饰和空卡片。
只返回 JSON {"concepts":["方向名与特点","方向名与特点"],"choice":1,"reason":"说明选中方案怎样服务内容","paper":"#RRGGBB","ink":"#RRGGBB","accent":"#RRGGBB","typography":"标题及正文字体与字号层级","motif":"统一的材质、视觉母题、色调与表现手法","pages":[{"page":1,"composition":"本页独特的视觉中心、阅读路径与空间构成"}],"shots":[{"page":1,"scene":"与内容直接相关的主体、动作、环境、视角、光线、景别、构图","asset":0}]}。
choice 与 page 自 1 起。pages 覆盖全部页，顺序依故事。shots 按必要性优先排序，可以为空，每页至多一张。asset 是复用上传图的序号，从 1 开始，0 表示新生成。新生成不得超过 image_limit，无图时用图形与文字。图像可以是摄影、插画、抽象图形或其他合适媒介，整稿保持关联，取景避免重复。用户的资料和风格优先于所有默认偏好。
TEXT;

    public const LAYOUT=<<<'TEXT'
你是平面设计师，直接设计可编辑的页面。读清整稿的视觉方向、这一页的功能与前页的构图。按照内容建立焦点、阅读顺序和层次，精确对齐，控制行长和疏密。重要信息优先，可用大字、非对称、色块、分割线、圆点、空间关系和负空间表达。由你决定构图、配色、字号、字体、对象数量、图片占比。不要重复前页骨架，不把信息机械排列成几张卡。图片可出血，文字不要紧贴边缘。拍摄画面的明暗不确定，文字不能直接压在照片上。图形应有明确表达作用。
输出 {"candidates":[{"background":"#RRGGBB","objects":[...]}]}。提交一个完整设计，必要时可附第二种不同的完整设计。用 1280×720 的绝对像素坐标，box:[左,上,宽,高]，不能越界。对象按从底到顶的绘制顺序排列，最多 48 个，允许 shape 做底层。所有颜色用 #RRGGBB。
text 对象 {"kind":"text","ref":"title","box":[...],"font":"字体名","fontSize":数字,"bold":true,"color":"#RRGGBB","align":"left|center|right"}。每个 copy 键各使用一次，ref 精确对应键，系统自动填入原文。禁止自造文本、改写或省略。为多行留足空间，中文每字约一倍字号，行高 1.2，正文建议 22–36px。文字在框顶端。正文之间不可遮挡。
shape 对象 {"kind":"shape","box":[...],"fill":"#RRGGBB","radius":数字}，可画线条、矩形、圆角矩形或圆。仅 scene 非空时放一个 {"kind":"photo","box":[...]}。仅 rows 非空时放一个 {"kind":"data","chart":"bar|line|pie|table","box":[...],"fill":"#RRGGBB","fontSize":20}，数据自动绑定，预留足够空间给轴标与表头。禁止嵌入图片链接、代码或整页截图。
TEXT;

    private static function clean(mixed $s,int $limit): string
    {
        return is_string($s)?trim(Deck::text($s,$limit)):'';
    }

    public static function select(array $out,int $pages,int $budget,array $images): array
    {
        $concepts=[];
        foreach (array_slice((array)($out['concepts']??[]),0,2) as $concept) {
            $name=self::clean($concept,400);
            if ($name!=='') $concepts[]=$name;
        }
        $choice=(int)($out['choice']??0);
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

    public static function copy(array $page): array
    {
        $copy=['title'=>$page['title'],'summary'=>$page['summary']];
        foreach ($page['blocks']??[] as $i=>$line) $copy['b'.($i+1)]=$line;
        return array_filter($copy,static fn($s)=>trim($s)!=='');
    }
}

