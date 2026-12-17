<?php
declare(strict_types=1);
namespace app\common\service\app\aigc_llm\agent;

/** A single ordered document outline for the editable file and its reading pane. */
final class WordLayout
{
    public const SCHEMA = [
        'type'=>'object', 'additionalProperties'=>false,
        'properties'=>[
            'genre'=>['type'=>'string','enum'=>['notice','report','minutes','general']],
            'signatures'=>['type'=>'array','maxItems'=>4,'items'=>['type'=>'string'],
                'description'=>'通知或信函的署名和日期，照用户提供的内容逐行填写。写入正文之后，不要编造。'],
        ],
        'required'=>['genre'],
    ];

    /** Providers may give a closing in the body, the layout, or both. */
    public static function withSignatures(string $content, array $signatures): string
    {
        $closing = [];
        foreach ($signatures as $line) {
            if (!is_string($line) || trim($line)==='') continue;
            if (count($closing)>=4 || mb_strlen($line)>200 || preg_match('/\R/u',$line)) {
                throw new \InvalidArgumentException('文档署名须为简短的单行文字。');
            }
            $closing[] = trim($line);
        }
        if (!$closing) return $content;
        $body = preg_split('/\R/u', rtrim($content));
        $tail = array_values(array_filter(array_map('trim',$body),static fn($line)=>$line!==''));
        for ($overlap=count($closing); $overlap>0; $overlap--) {
            if (array_slice($tail,-$overlap)===array_slice($closing,0,$overlap)) break;
        }
        $missing = array_slice($closing,$overlap);
        return $missing ? rtrim($content)."\n".implode("\n",$missing) : $content;
    }

    public static function outline(string $title, string $content, bool $markup, array $layout = []): array
    {
        $genre = $layout['genre'] ?? match (true) {
            (bool)preg_match('/纪要|会議録|meeting minutes/iu', $title) => 'minutes',
            (bool)preg_match('/通知|函$|通告|notice|letter/iu', $title) => 'notice',
            (bool)preg_match('/报告|報告|方案|report|proposal/iu', $title) => 'report',
            default => 'general',
        };
        $lines = preg_split('/\R/u', $content);
        $blocks = [];
        $signatures = [];
        $remaining = $layout['signatures'] ?? [];
        for ($i=count($lines)-1; $i>=0 && $remaining; $i--) {
            $line = trim($lines[$i]);
            if ($line === '') continue;
            if ($line !== trim(end($remaining))) break;
            $signatures[$i] = true;
            array_pop($remaining);
        }
        for ($i=0, $count=count($lines); $i<$count; $i++) {
            $line = $lines[$i];
            $role = $genre==='notice' ? 'prose' : 'body';
            if ($markup) {
                if (trim($line)==='') continue;
                if (!$blocks && trim(preg_replace('/^#{1,6}\h+/u','',trim($line)), "* \t") === $title) continue;
                $header = self::cells($line);
                $rule = self::cells($lines[$i+1] ?? '');
                if ($header && count($header)<=32 && count($rule)===count($header)
                    && !array_filter($rule, static fn($cell)=>!preg_match('/^:?-{2,}:?$/D', $cell))) {
                    $rows = [$header];
                    $i++;
                    while ($i+1<$count && count($row=self::cells($lines[$i+1]))===count($header)) {
                        $rows[] = $row;
                        $i++;
                    }
                    $blocks[] = ['role'=>'table','rows'=>$rows];
                    continue;
                }
                if (preg_match('/^(#{1,6})\h+(.+)$/u', trim($line), $match)) {
                    $role = strlen($match[1])>2 ? 'subheading' : 'heading';
                    $line = $match[2];
                    if ($genre==='notice' && !$blocks && preg_match('/[：:]$/u',$line)) $role='recipient';
                } elseif (preg_match('/^\h*[-*]\h+([^\d\s].*)$/u', $line, $match)) {
                    $role = 'list';
                    $line = '• '.$match[1];
                } elseif (isset($signatures[$i])) {
                    $role = 'signature';
                } elseif ($genre==='notice' && !$blocks && preg_match('/[：:]$/u',trim($line))) {
                    $role = 'recipient';
                }
            }
            $blocks[] = ['role'=>$role,'text'=>$line];
        }
        return ['genre'=>$genre,'markup'=>$markup,'blocks'=>$blocks];
    }

    private static function cells(string $line): array
    {
        $line = trim($line);
        if (!str_contains($line,'|')) return [];
        $cells = preg_split('/(?<!\\\\)\|/u', trim($line,'|'));
        return array_map(static fn($cell)=>str_replace('\\|','|',trim($cell)), $cells);
    }

    public static function xml(string $title, array $outline): string
    {
        $xml = self::paragraph($title,'title',$outline['markup']);
        foreach ($outline['blocks'] as $block) {
            $xml .= $block['role']==='table'
                ? self::table($block['rows'])
                : self::paragraph($block['text'],$block['role'],$outline['markup']);
        }
        return $xml;
    }

    private static function paragraph(string $text, string $role, bool $markup): string
    {
        $style = match ($role) {
            'title'=>'Title','heading'=>'Heading1','subheading'=>'Heading2',default=>'',
        };
        $properties = $style!=='' ? '<w:pStyle w:val="'.$style.'"/><w:keepNext/>' : '';
        $properties .= '<w:spacing w:after="'.($style!==''?200:80).'" w:line="340" w:lineRule="auto"/>';
        if ($role==='prose') $properties .= '<w:ind w:firstLineChars="200"/>';
        if ($role==='title' || $role==='signature') $properties .= '<w:jc w:val="'.($role==='title'?'center':'right').'"/>';
        $size = match ($role) {'title'=>36,'heading'=>28,'subheading'=>25,default=>23};
        $parts = $markup ? preg_split('/(?<!\*)\*\*([^*\r\n]+)\*\*(?!\*)/u',$text,-1,PREG_SPLIT_DELIM_CAPTURE) : [$text];
        $xml = '<w:p><w:pPr>'.$properties.'</w:pPr>';
        foreach ($parts as $index=>$part) {
            if ($part==='') continue;
            $bold = $style!=='' || $role==='tableHeader' || $index%2!==0;
            $xml .= '<w:r><w:rPr>'.($bold?'<w:b/>':'').'<w:sz w:val="'.$size.'"/></w:rPr><w:t xml:space="preserve">'
                .htmlspecialchars($part,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</w:t></w:r>';
        }
        return $xml.'</w:p>';
    }

    private static function table(array $rows): string
    {
        $width = intdiv(9026,count($rows[0]));
        $borders = '';
        foreach (['top','left','bottom','right','insideH','insideV'] as $edge) {
            $borders .= '<w:'.$edge.' w:val="single" w:sz="4" w:color="D1D5DB"/>';
        }
        $xml = '<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/><w:tblBorders>'.$borders
            .'</w:tblBorders></w:tblPr><w:tblGrid>'.str_repeat('<w:gridCol w:w="'.$width.'"/>',count($rows[0])).'</w:tblGrid>';
        foreach ($rows as $index=>$row) {
            $xml .= $index===0 ? '<w:tr><w:trPr><w:tblHeader/></w:trPr>' : '<w:tr>';
            foreach ($row as $cell) {
                $xml .= '<w:tc><w:tcPr><w:tcW w:w="'.$width.'" w:type="dxa"/>'
                    .($index===0?'<w:shd w:val="clear" w:fill="EDF0F3"/>':'').'</w:tcPr>'
                    .self::paragraph($cell,$index===0?'tableHeader':'cell',true).'</w:tc>';
            }
            $xml .= '</w:tr>';
        }
        return $xml.'</w:tbl>';
    }

    public static function styles(): string
    {
        $xml = '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:name w:val="Normal"/></w:style>';
        foreach (['Title'=>'Title','Heading1'=>'heading 1','Heading2'=>'heading 2'] as $id=>$name) {
            $level = $id==='Title' ? '' : '<w:pPr><w:outlineLvl w:val="'.($id==='Heading1'?0:1).'"/></w:pPr>';
            $xml .= '<w:style w:type="paragraph" w:styleId="'.$id.'"><w:name w:val="'.$name.'"/><w:basedOn w:val="Normal"/><w:next w:val="Normal"/><w:qFormat/>'.$level.'</w:style>';
        }
        return $xml.'</w:styles>';
    }
}
