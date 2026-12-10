<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

final class PptPrompts
{
    public const VERSION = '2026-12-10.1';

    public const OUTLINE = <<<'TEXT'
策划演示大纲。先判断听众需要做的决定，再安排背景、证据、解释与下一步。每页标题写本页结论，summary 用一句话说明要展示的证据，layout 从 cover/list/compare/timeline/table/chart 选择。用户指定的目录、封面、页序和语言必须满足。没有数字的材料选择定性版式。不堆叠“背景介绍”“成果展示”等空泛标题。
TEXT;

    public const SMART = <<<'TEXT'
直接设计完整演示。先统一整稿的叙事、视觉语气、字体和色彩角色，再逐页根据内容安排版式。每页含 title、summary、layout。封面写项目主题和副标题，主体可提供短 eyebrow（栏目或章节名）。并列观点选 compare、时间顺序选 timeline、精确查数选 table、数值关系选 chart。不同功能的页面用不同构图，保留文字和图表的留白。标题位置 heading_x、heading_y 以画布百分比表示，非封面标题应位于内容区上方；字号 font_size 16–56，frame 可用 classic/band/rail。不要用装饰文本填满空间。
TEXT;

    public const BODY = <<<'TEXT'
每页提供适用字段。subtitle 在 84 字内点出结论或范围；points 最多四项，各写一个事实或行动；rows 最多五行四列（首行表头）；notes 为口头讲解或限定条件。图表写 chart（最多八个不同的 label 与有限数值 value），多组对比写 series（最多三组 name、values，顺序与类别一致），unit 为资料中的单位，source_label 为可核对的文件名、表名或出处。时间趋势可选 chart_type=line，类别对比选 bar。metrics 最多三个，每项 label、value、detail；与主图互补。保留原始数字、符号、年份、单位和口径，不臆造来源、金额、百分比或未来预测。只有主题时可以提出方案和待验证的问题。图表和表格保留原生可编辑数据，不请求将它们画成一张图。每页只安排能读完的信息。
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
