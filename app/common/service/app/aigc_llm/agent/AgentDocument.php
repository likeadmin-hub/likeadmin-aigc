<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

use app\common\service\agent\AgentPilot;

/** Formatting and narrow checks for newly authored Word documents, before saving or hashing. */
final class AgentDocument
{
    public const FORMAT_SCHEMA = [
        'type'=>'string', 'enum'=>['docx','txt'],
        'description'=>'按用户要求选择输出格式。TXT 或纯文本文件用 txt，Word 用 docx；未指定格式时默认 docx。',
    ];

    public static function instructions(string $body): string
    {
        return "TXT 只写入原始 UTF-8 正文，title 仅作文件名，保留指定的换行和标点。Word 的 title 是文件内唯一的主标题，{$body} 从正文开始，不要补写第二个主标题。修改已有作品时按资料中 title 和 {$body} 的结构保留未要求修改的部分。保留标题时逐字使用原 title。";
    }

    public static function interpretMarkup(array $run): bool
    {
        return AgentPilot::active(AgentStore::json($run['preferences']))
            &&!preg_match('/原样|原文|不改|逐字|纯文本|保留.{0,6}(?:格式|标记|星号)|Markdown|verbatim|plain text/iu',$run['content']);
    }

    /** Do not silently turn a generic invitation into a promise about admission.
     * Only remove freestanding promotional boilerplate, never quoted or referenced material. */
    public static function body(array $run,string $text,string $instructions): string
    {
        $prefs=AgentStore::json($run['preferences']);
        $request=$run['content'];
        $sources=implode("\n",[$request,$instructions,$prefs['_turn']['guide']??'',$prefs['_turn']['direction']??'']);
        if (!self::interpretMarkup($run)
            ||!preg_match('/报名|邀约|招募|招新|邀请|活动通知/u',$request)
            ||preg_match('/引用|原句|改写|整理|翻译|分析|案例|示例|例子|研究/u',$request)
            ||preg_match('/名额|限额|人数|人满|人选|先到|先报|报满|额满|优先(?:录取|报名|参加)|满员|限量|限时|限[^，。]{0,8}[人位名]|录取|席位|容量/u',
                $sources)) return $text;

        $claim='(?:名额有限|席位有限|先到先得|先报先得|额满为止|报满即止|满员即止)';
        // Remove whole unsupported clauses. Keep both the invitation and its closing
        // sentence whether the model joins them with commas, full stops or line breaks.
        $clean=preg_replace_callback('/(^|[，,。！？；])\h*(?:\*\*)?'.$claim.'(?:[，,、]\h*'.$claim.')*(?:\*\*)?\h*([！!。.,，；]|$)/mu',
            static function(array $match): string {
                [$left,$right]=[$match[1],$match[2]];
                if (!in_array($left,['，',',','；'],true)) return $left;
                return in_array($right,['，',',','；'],true)?$left:($right?:'。');
            },$text);
        // Only a complete, optional contact placeholder on its own line. A template,
        // a real contact, or an incomplete required fact must survive unchanged.
        if (is_string($clean)&&!preg_match('/联系|咨询|电话|邮箱|占位|模板/u',$sources)
            &&!preg_match('/留空|待填|待补|待定|填空/u',$request)) {
            $clean=preg_replace('/^\h*(?:如(?:有|对[^，。！？\r\n]{1,16})(?:其他)?(?:疑问|问题)[，,]\h*)?'
                .'(?:相关)?(?:联系|咨询)(?:方式|电话|邮箱)[：:\h]*(?:待补充|待定|待填写|待提供)[。！]?\h*(?:\r?\n(?:\h*\r?\n)?|\z)/mu','',$clean);
        }
        if (!is_string($clean)||trim($clean)==='') throw new \InvalidArgumentException('请依据用户提供的报名信息撰写，不要自行添加名额限制。');
        return $clean;
    }

    /** Supported subset only. All text, including unsupported markup, is XML-escaped. */
    public static function paragraphs(string $title,string $content,bool $interpretMarkup=true): string
    {
        $xml=self::paragraph($title,1,$interpretMarkup);
        $first=true;
        foreach (preg_split('/\r\n?|\n/',$content) as $line) {
            if (!$interpretMarkup) {
                $xml.=self::paragraph($line,0,false);
                continue;
            }
            $level=0;
            if (preg_match('/^#{1,4}\h+(.+)$/u',$line,$m)) {
                $line=trim($m[1]);
                $level=2;
            } elseif (preg_match('/^\h*[-*]\h+([^\d\s].*)$/u',$line,$m)) {
                $line='• '.$m[1];
            }
            if ($first) {
                if (trim($line)==='') continue;
                $first=false;
                if (trim($line)===trim($title)||trim($line)==='**'.trim($title).'**') continue;
            }
            $xml.=self::paragraph($line,$level);
        }
        return $xml;
    }

    private static function paragraph(string $text,int $level,bool $interpretMarkup=true): string
    {
        $title=$level===1;
        $space=$level?200:80;
        $size=$title?36:($level?28:23);
        $xml='<w:p><w:pPr>'.($level?'<w:keepNext/>':'').'<w:spacing w:after="'.$space.'" w:line="340" w:lineRule="auto"/>'
            .($title?'<w:jc w:val="center"/>':'').'</w:pPr>';
        $parts=$interpretMarkup?preg_split('/(?<!\*)\*\*([^*\r\n]+)\*\*(?!\*)/u',$text,-1,PREG_SPLIT_DELIM_CAPTURE):[$text];
        foreach ($parts as $index=>$part) {
            if ($part==='') continue;
            $xml.='<w:r><w:rPr>'.(($level||$index%2)?'<w:b/>':'').'<w:sz w:val="'.$size.'"/></w:rPr>'
                .'<w:t xml:space="preserve">'.htmlspecialchars($part,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</w:t></w:r>';
        }
        return $xml.'</w:p>';
    }
}
