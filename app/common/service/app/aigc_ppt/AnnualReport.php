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
内页 title 用12–19字提出具体的判断依据或决策问题，避免只有栏目名称，禁止竖线或目录式前缀，不写口号。不用“赋能、抓手、闭环、作战、起盘、提效、攻坚”等套话。summary 直接写给听众，单句不超过36字，避免“围绕、聚焦、通过、先用、复盘…、本页…”这类写作过程说明，notes 为演讲者提供具体讲述思路和所需底稿。evidence 只能逐字摘自材料。只使用有依据的业绩数字和事实。资料不足时用可讨论的具体问题、衡量标准、条件与下一步建议，不能断言增长、下滑或完成项目，不能虚构人名机构、日期、承诺或示例业绩。不要写排版说明、填表指南、“指标一”“行动一”。缺失的量值用 [XX] 加恰当单位，其他信息用具名方括号。不要照抄指令。
各类型字段约定如下。
cover 标题写为年份加年度，再加四到六字的报告主题。summary 是一行8–16字的核心议题，不重复标题或年份，不列目录。items 两项，label 对应汇报单位和汇报人，detail 放原文或具名占位。
metrics 四个各有意义的指标（经营场景优先营业收入、净利润、毛利率和经营现金流），label 名称，value 数值和单位，detail 为分析口径或需关注的关系。insights 是两个角度各一句32–44字的业务解读，说明两项指标出现背离时如何判断原因。
market 标题不超过20字，选两项可以量化的具体业务信号，items 写指标、值与含义，禁止用客户质量、结构等抽象维度代替可计算的指标。仅有可核对的真实季度数据时 rows 写表头和各季度数值，否则 []。首列为季度 Q1 到 Q4，数值单位放在列名中，百分比按原文数值填写，缺季留空字符串，零值写 0。insights 第一项是能按季度填写的指标名称和单位，不超10字。
timeline 标题9–12字，items 对应四个季度，分别写短标题、举措或关键复盘问题、核验凭据名称。不编造已发生的事件。季度名由版面添加。
compare 两组对照，insights 是两个组名，items 每组各两条，按组排列。每条 label 为具体风险，value 填自然完整的触发信号（如“续约率下降”，不加“触发”前缀），detail 用22–34字说明若发生该风险应如何应对。
action 标题含下一年和具体行动方向，items 四项优先行动，包括可执行的动作、交付物或验收标准，value 为负责人角色建议。focus 适合其他议题，items 两到四项。
除特别说明外，每项 label 不超9字，detail 不超28字，value 不超10字，非必要字段可以省去。
TEXT;

    public const ART=<<<'TEXT'
你是年报美术总监，负责整稿图像叙事和镜头设计。只返回 JSON {"motif":"同一实物、材质、环境、光线和色调","shots":[{"page":1,"scene":"当前镜头的真实摄影构图"}]}。shots 只输出 frames 中要求拍摄的页面，page 必须是原始页码。严禁生成图表、文字、页面设计说明。默认公司年报用深铜色石材立柱、烟灰玻璃与零星暖光的现代办公楼，细密竖向节奏、阴天克制低饱和的建筑杂志摄影。个人或专业场景贴合职业与主题选物件。保持同一主体、同一时间和材质，按照每页镜头要求变化景别。不可增加人物、商标。
TEXT;

    public static function shot(string $type): string
    {
        return match ($type) {
            'cover'=>'低机位仰视，主体棱角与留白天空构成大对角线，画面下方不出现地面',
            'action'=>'面向主体，正面收束的对称构图，入口或开口透出暖光',
            'market'=>'贴近主体，细节特写，局部垂直线条和材质占满画面，不要天空和地面',
            default=>'侧视中景，强调细部与主体之间的空间关系'
        };
    }

    public static function shots(array $out,array $frames): array
    {
        $result=[];
        $indexes=array_column($frames,'page');
        foreach ((array)($out['shots']??[]) as $i=>$shot) {
            if (!is_array($shot)) continue;
            $page=$shot['page']??($indexes[$i]??0);
            if (!is_int($page)||!in_array($page,$indexes,true)||isset($result[$page])) continue;
            $result[$page]=Deck::text($shot['scene']??'',800);
        }
        return $result;
    }

    /** Quarter labels identify positions, never evidence for numbers in the series. */
    private static function quarterly(array $rows,string $facts): array
    {
        $header=$rows[0]??null;
        if (!is_array($header)||!array_is_list($header)||count($header)<2||count($header)>7||count($rows)>5) return [];
        foreach ($header as $label) {
            if (!is_string($label)||mb_strlen($label)>100||!ArtDirection::supported($label,$facts)) return [];
        }
        $source=preg_replace('/Q[1-4](?!\d)|第?[1-4]季度|(?:19|20)\d{2}年/iu',' ',str_replace('％','%',$facts));
        $seen=$data=[];
        for ($q=1;$q<=4;++$q) $data[$q]=['Q'.$q,...array_fill(0,count($header)-1,'')];
        foreach (array_slice($rows,1) as $row) {
            if (!is_array($row)||!array_is_list($row)||count($row)!==count($header)||!is_string($row[0])) return [];
            if (!preg_match('/^(?:Q([1-4])|第?([一二三四1-4])季度)$/iu',trim($row[0]),$m)) return [];
            $q=(int)strtr($m[1]?:$m[2],['一'=>'1','二'=>'2','三'=>'3','四'=>'4']);
            if (isset($seen[$q])) return [];
            $seen[$q]=true;
            for ($i=1;$i<count($header);++$i) {
                if (!is_string($row[$i])&&!is_numeric($row[$i])) continue;
                $value=trim(str_replace('％','%',(string)$row[$i]));
                $percent=preg_match('/[%％]/u',$header[$i]);
                if ($percent) $value=preg_replace('/%$/','',$value);
                if (!preg_match('/^[+-]?\d+(?:\.\d+)?$/D',$value)||strlen($value)>32) continue;
                if (ArtDirection::supported($value.($percent?'%':''),$source)) $data[$q][$i]=$value;
            }
        }
        return [$header,...array_values($data)];
    }

    public static function plan(array $raw,string $facts,int $count,int $year): array
    {
        $copy=$raw;
        foreach ($copy as $i=>$page) {
            if (($page['type']??'')==='market') $copy[$i]['rows']=[];
        }
        $pages=ArtDirection::evidence($copy,$facts,$count,$year);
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
            if ($type==='market') {
                $p['rows']=self::quarterly((array)($data['rows']??[]),$facts);
                if (!$p['rows']) $p['missing']=true;
                foreach (array_slice($p['rows'],1) as $row) {
                    if (in_array('',$row,true)) $p['missing']=true;
                }
            } elseif ($p['rows']) {
                if (count($p['rows'])<2) $p['rows']=[];
                foreach (array_slice($p['rows'],1) as $row) {
                    foreach (array_slice($row,1) as $cell) {
                        if (!is_numeric($cell)||!is_finite((float)$cell)) { $p['rows']=[];break 2; }
                    }
                }
            }
            foreach ($p['items'] as $item) {
                if (preg_match('/\[[^]]+\]|待填|待补/u',implode("\n",$item))) $p['missing']=true;
            }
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
