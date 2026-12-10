<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

final class PptPrompts
{
    public const VERSION = '2026-12-10.5';

    public const OUTLINE = <<<'TEXT'
策划演示大纲。先判断听众需要做的决定，再安排背景、证据、解释与下一步。每页标题写本页结论，summary 用一句话说明要展示的证据，layout 从 cover/list/compare/timeline/table/chart 选择。用户指定的目录、封面、页序和语言必须满足。没有数字的材料选择定性版式。不堆叠“背景介绍”“成果展示”等空泛标题。
TEXT;

    public const SMART = <<<'TEXT'
直接设计完整演示。先统一整稿的叙事、视觉语气、字体和色彩角色，再逐页根据内容安排版式。每页含 title、summary、layout。封面标题要让听众明确知道讲的是什么；用副标题承接主张。正文标题写可读懂的判断。精确查数选 table，有依据的数值关系选 chart。定性比较优先用有标题和简短解释的 scene 区块；具体形态、操作或使用场景可用一个主图和图注；需要对照多个细节时再用并列图文。把主张和对应证据放在一起，结尾给出可执行的下一步。正文超出区块时精简陈述，细节移至 notes。标题位置 heading_x、heading_y 以画布百分比表示；字号 font_size 16–56，frame 可用 classic/band/rail。
针对每一页先确定听众要理解的一句话，再选最能说明它的证据：照片、并列细节、原生数据图、步骤或纯文字。页序、版式、图片数量由输入决定。资料缺失时用定性判断和待确认项，不虚构参数、奖项或来源。只有简短主题，没有真实数值时，禁止选择 chart；需要参数、预测或横向指标时，改用定性对比。缺少可用的实际表格内容时也不选 table。不要整套重复标题加列表。封面用短主标题和具体副标题；实体产品、地点或可视化主题的封面要提供 image_brief，描述与主题对应的具体视觉主体；预留一侧作主视觉，media_side 为 left 或 right，文字与主视觉分居两侧。没有图也应成立。少用满版网格和厚边条。
当若干对象、场景或步骤各自需要视觉解释时，在 list/compare/timeline 页写 figures 数组（1 至 3 项，按材料需要）。每项含稳定英文 id、简短 heading、解释性 text 和独立配图 brief；全稿同一对象沿用一致的外观描述。无素材时图注本身仍需有意义。figures 与 scene 二选一。单个主视觉使用 image_brief。数据图用 chart 和 metrics；引用文件数字时携带单位、比较口径与 source_label。图表和表格本身不生图。仅当真实场景能补充数据含义时，可为独立图片区写 image_brief。
叙事页、对比页与时间线可用 scene={"version":2,"blocks":[...]} 作独立设计。正文区域为 12 列 6 行，坐标从 0 开始，最多六个互不重叠的区块。每块必填 id（小写英文开头的稳定标识）、col、row、w、h（整数，w 至少 3，h 至少 2）、heading、text、style（plain/card/accent）。优先按内容选两栏对比、左大右小、跨栏结论加底部行动等构图。区块内标题和正文要适合实际占位。示例：左侧重点 col=0,row=0,w=7,h=6；右上结论 col=7,row=0,w=5,h=3；右下行动 col=7,row=3,w=5,h=3。写入 scene 时仍给 points 提供相应的简短文本摘要；数据图和表格使用自身的原生字段。
TEXT;

    // Includes original framework-independent visual and fit rules from Presenton. See presenton/ORIGIN.md.
    public const COMPOSITION = <<<'TEXT'
- Before choosing visuals, identify what each slide needs to communicate:
  a concept, process, product, people story, comparison, hierarchy, timeline,
  quote, qualitative insight, or quantitative relationship.
- Do not force data visualization into decks whose value is strategic,
  educational, narrative, conceptual, operational, or design-oriented. Use
  charts only when quantitative evidence materially improves the slide.
- Use generated images only for genuinely photographic, illustrative, or
  atmospheric storytelling. Do not fill a data-driven deck with decorative
  images while omitting the charts needed to support its conclusions.
- Preserve the user's important facts, evidence, and requested points. When one
  slide is crowded, redistribute content across the fixed deck, simplify
  decoration, or use a clearer multi-column structure; do not silently discard
  substance merely to make the slide sparse.
只有主题时将未给出的销售安排、权益、日期、技术能力与验证结果写成拟议方案或待确认事项。避免把设想叙述成已发生的事实。
正文混排的 scene 必须包含 version=2、blocks、visuals。版心横向 12 列、纵向 6 行。blocks 包含 1–6 个文字区块，每块含稳定 id、heading、text、style（plain/card/accent）和整数 col,row,w,h。visuals 含 1–2 个视觉区域，每项也用 col,row,w,h；所有区域从 (0,0) 起算、互不重叠，至少 3 列 2 行。type=image 表示本页主图，同时提供 image_brief 和不依赖图片的简短 caption；type=chart 或 table 使用本页同名原生数据，至少 6 列 4 行，layout 必须相同。视觉区域各类型只能出现一次。区块分别解释观察、原因、影响或下一步，结论不能仅复述数字。优先依据内容安排占比与顺序，例如用大区域讲趋势，紧邻放解读，或用两块文字比较方案并在另一侧放图。采用混排时不另填 figures 或 metrics。无真实数据可用定位图文和定性比较，有数据但不需要图片时仅安排数据和结论；封面无需 scene。
TEXT;

    public const BODY = <<<'TEXT'
每页提供适用字段。subtitle 在 84 字内点出结论或范围；points 最多四项，各写一个事实或行动；rows 最多五行四列（首行表头）；notes 为口头讲解或限定条件。图表写 chart（最多八个不同的 label 与有限数值 value），多组对比写 series（最多三组 name、values，顺序与类别一致），unit 为资料中的单位，source_label 为可核对的文件名、表名或出处。时间趋势可选 chart_type=line，类别对比选 bar。metrics 最多三个，每项 label、value、detail；与主图互补。保留原始数字、符号、年份、单位和口径，不臆造来源、金额、百分比或未来预测。只有主题时可以提出方案和待验证的问题。图表和表格保留原生可编辑数据，不请求将它们画成一张图。每页只安排能读完的信息。若照片或插画能解释场景，写 image_brief 描述具体主体、环境、构图和留白；纯数据或没有明确用途时留空。配图请求交给工作室，由用户选择算力市场商品后执行。
TEXT;

    public static function image(string $subject, array $slide = [], array $direction = [], string $request = ''): string
    {
        $parts = ['为演示文稿制作一张配图，画面不含文字、数字、图表或水印。', '主题：'.$subject];
        if (!empty($slide['subtitle'])) $parts[] = '页面意图：'.$slide['subtitle'];
        if (!empty($direction['feel'])) $parts[] = '视觉方向：'.$direction['feel'];
        if (!empty($direction['colors'])) $parts[] = '配色参考：'.implode('、',$direction['colors']);
        $parts[] = '主体完整、背景简洁，适于配合独立标题和正文裁切。';
        if ($request !== '') $parts[] = '用户配图要求：'.$request;
        return implode("\n",$parts);
    }
}
