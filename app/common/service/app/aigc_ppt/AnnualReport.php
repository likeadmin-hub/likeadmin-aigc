<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_ppt;

/** Semantic art direction for Chinese year-in-review decks. Users choose the subject, not a template. */
final class AnnualReport
{
    public static function year(array $brief,string $answer,int $current): ?int
    {
        $intent=$brief['prompt']."\n".$answer;
        // Respect bespoke palettes, languages and decks whose structure comes from files.
        if (trim($brief['style']??'')!=='' || !empty($brief['asset_ids']) ||
            preg_match('/配色|风格|主色|底色|背景|白底|浅色|暖色|蓝色|红色|卡通|插画|极简|科技感|水彩|模板|按以下|严格按照/u',$intent)) return null;
        if (!preg_match('/^(?:zh|中文|简体)/i',$brief['language']) ||
            preg_match('/^zh[-_]?(?:TW|HK|Hant)|繁體/i',$brief['language']) ||
            !preg_match('/年终|年度|全年|年末|年报|年工作总结/u',$intent) ||
            !preg_match('/汇报|复盘|回顾|年报|总结|述职|经营报告/u',$intent) ||
            preg_match('/(?:英文|英语|日语|韩语|繁体|双语|English|不要月份|不要时间轴|不要年报|不使用年报)/iu',$intent)) return null;
        if (preg_match('/(?<!\d)((?:19|20)\d{2})\s*(?=年|财年|[^\d]{0,4}年度)/u',$intent,$m)) return (int)$m[1];
        return $current+(str_contains($intent,'去年')?-1:(str_contains($intent,'明年')?1:0));
    }

    public const WRITE=<<<'TEXT'
根据用户的补充重新判断汇报主体和受众，写一份可以在会上直接讲的中文年报。遵守指定页数、范围、语言、数据、章节顺序和自定义风格。报告年由 year 给出。输出 JSON {"plan":[{"type":"…","title":"…","summary":"…","notes":"…","evidence":"","items":[{"label":"…","detail":"…","value":"…"}],"insights":[],"rows":[]}]}。
每页选择最能传达其观点的 type，开场 cover，收束 action，中间按内容选 metrics、market、timeline、compare、focus。不限于固定顺序，短稿合并论点，长稿深入不同主题。公司经营复盘通常先看财务质量，再看客户和业务、季度节点、内外风险与次年决策。个人述职围绕个人职责、可验证贡献、项目进程、成长和下年行动，不套财务口径。以用户明确要求为先。
title 短而具体，禁止竖线或目录式前缀，不写空泛口号。summary 一句话不超过36字，notes 为演讲者提供具体讲述思路和所需底稿。evidence 只能逐字摘自材料。只使用有依据的业绩数字和事实。资料不足时用可讨论的具体问题、衡量标准、条件与下一步建议，不能断言增长、下滑或完成项目，不能虚构人名机构、日期、承诺或示例业绩。不要写排版说明、填表指南、“指标一”“行动一”。缺失的量值用 [XX] 加恰当单位，其他信息用具名方括号。不要照抄指令。
各类型字段约定如下。
cover 标题含年和报告主题，副题概括核心议题。items 两项，label 对应汇报单位和汇报人，detail 放原文或具名占位。
metrics 四个各有意义的指标（经营场景优先营业收入、净利润、毛利率和经营现金流），label 名称，value 数值和单位，detail 为分析口径或需关注的关系。insights 为两个角度各一句40字以内的业务解读。
market 标题不超过20字，选两项业务信号，items 写指标、值与含义。仅有可核对的真实季度数据时 rows 写表头和各季度数值，否则 []。insights 第一项是季度观察的指标名称，不超10字。
timeline 标题不超12字，items 对应四个季度，分别写短标题、举措或关键复盘问题、核验凭据名称。不编造已发生的事件。季度名由版面添加。
compare 两组对照，insights 是两个组名，items 每组各两条，按组排列。各给出具体风险、触发信号和应对办法。
action 标题含下一年，items 四项优先行动，包括可执行的动作、交付物或验收标准，value 为负责人角色建议。focus 适合其他议题，items 两到四项。
除特别说明外，每项 label 不超9字，detail 不超28字，value 不超10字，非必要字段可以省去。
TEXT;

    public const ART=<<<'TEXT'
你是年报摄影与版式总监。根据真实内容和用户风格统一整套视觉。只输出 JSON {"motif":"同一实物、环境、光线、材质和镜头色调","pages":[{"scene":"仅摄影构图","months":[1,2],"caption":"栏目名"}]}。严格按页序，每页一项。caption 是精炼中文页眉，最多12字，不含数字。months 是本页呼应的月份数字，全年、季末、年中、半年复盘和展望区分处理，仅用作导航。
配图页使用同一建筑或物件的不同视角。无指定风格的公司年报用深铜色竖向石材立柱、烟灰玻璃与零星暖光的现代办公楼，封面仰视楼角和天空，中段窗格与立柱近景，收尾正面入口及暖光。个人或专业场景贴合职业与主题选物件。严禁图表、信息图、文字和页面设计说明。不可擅自增加人物或商标。
TEXT;

    public static function plan(array $raw,string $facts,int $count,int $year): array
    {
        $pages=ArtDirection::evidence($raw,$facts,$count,$year);
        foreach ($pages as $i=>&$p) {
            $data=$raw[$i];
            $type=$data['type']??'';
            $p['type']=in_array($type,['cover','metrics','market','timeline','compare','action','focus'],true)?$type:'focus';
            $p['items']=$p['insights']=[];
            $safe=static function($s,int $max) use($facts,$year,&$p):string{
                if (!is_string($s)&&!is_numeric($s)) return '';
                $s=trim(Deck::text((string)$s,600));
                if (!ArtDirection::supported($s,$facts,$year)) {
                    $p['missing']=true;
                    return '';
                }
                return mb_substr($s,0,$max);
            };
            foreach (array_slice((array)($data['items']??[]),0,4) as $item) {
                if (!is_array($item)) continue;
                $p['items'][]=['label'=>$safe($item['label']??'',48),'detail'=>$safe($item['detail']??'',160),'value'=>$safe($item['value']??'',40)];
            }
            foreach (array_slice((array)($data['insights']??[]),0,2) as $line) $p['insights'][]=$safe($line,150);
            if ($p['rows']) {
                if (count($p['rows'])<2) $p['rows']=[];
                foreach (array_slice($p['rows'],1) as $row) {
                    foreach (array_slice($row,1) as $cell) {
                        if (!is_numeric($cell)||!is_finite((float)$cell)) { $p['rows']=[];break 2; }
                    }
                }
            }
            if (preg_match('/\[XX|待填|待补/i',Deck::encode($p['items']))) $p['missing']=true;
        }
        unset($p);
        return $pages;
    }

    /** Keep the first and last frame related, spend remaining images only on narrative pages. */
    public static function photos(array $plan,int $limit): array
    {
        $priority=['cover'=>0,'action'=>1,'market'=>2,'focus'=>3];
        $pool=[];
        foreach ($plan as $i=>$page) {
            if (isset($priority[$page['type']])) $pool[$i]=$priority[$page['type']];
        }
        asort($pool);
        return array_slice(array_keys($pool),0,$limit);
    }
}
