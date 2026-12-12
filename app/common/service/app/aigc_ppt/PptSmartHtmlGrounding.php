<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use DOMDocument;
use DOMElement;
use DOMText;
use DOMXPath;

/** Guard model-authored Smart content at publication, before it becomes editable HTML. */
final class PptSmartHtmlGrounding
{
    private const BLOCKS = '~^(?:article|aside|blockquote|dd|div|dl|dt|figcaption|figure|footer|h[1-6]|header|li|main|ol|p|section|table|tbody|td|th|tr|ul|svg|canvas|img|video|br)$~i';
    private const UNSOURCED_DETAILS = '~
        (?:发布(?:地点|时间|日期)|(?:产品名|型号|品牌)\s*[:：]|证书编号)
        |(?:内部|独立|第三方)[^，。；]{0,12}(?:实验室|测试|研究报告)
        |(?:依据|根据|基于)[^，。；]{0,10}(?:原型|样机|样品)[^，。；]{0,10}(?:测试|试验|实测)(?:数据|结果|结论)
        |(?:获|通过|取得|认证于)[^，。；]{0,18}(?:认证|批准)|(?:第三方|官方)认证
        |(?:全球|行业|同类|同级)[^，。；]{0,12}(?:第一|领先|最[高强快])
        |航空级|军规级|量产在即|已向门店发货|旗舰[^，。；]{0,12}正式发布
        |(?:预约|预售|预订|订购)(?:通道|渠道|入口)?(?:现已|已经|已|现正)?(?:开放|启动|开通)
        |(?:立即|马上|现在|即刻|点击|扫码)[^。！？；]{0,10}(?:预约|预订|预购|购买|下单|申领)
        |(?:预约|预订|预购)\s*(?:早期|首批|抢先|优先)\s*体验|主讲人\s*[:：]
        |(?:加入|登记|进入)[^。！？；]{0,8}(?:等待名单|候补名单|体验名单)|(?:首发|首批)(?:权益|专属名额)
        |(?:点击|轻触|滑动|扫码)[^。！？；]{0,12}(?:查看|了解|继续|下一步|详情)
        |(?:发售|发行|开售|上市|价格)[^。！？；]{0,12}(?:将于|随后|会后)[^。！？；]{0,12}(?:公布|发布|确定)
        |(?:每秒|每分钟)?(?:数|约)?[零〇一二两三四五六七八九十百千万亿兆点]+\s*次(?:运算|计算|推理|读写|访问)
        |(?:用|续航|运行)\s*[一二两三四五六七八九十]+(?:整)?天\s*[，,、／/]\s*充(?:电)?\s*[一二两三四五六七八九十]+次
        |(?:毫秒|微秒|纳秒|微米|纳米)级
        |\b(?:book|reserve|order|buy|register|shop)\ now\b|\bready\ in\ (?:minutes|mins)\b
        |\b(?:certified|lab\ test(?:ing)?|available\ now|launch\ (?:date|venue)|in\ stores\ now)\b
    ~iux';
    private const UNSOURCED_IMPLEMENTATION = '~
        (?:我们将展示|今天发布了?|已实现|经过精密计算|深度优化)
        |(?:边框|机身|屏幕|镜头|功耗|延迟|重量|体积)[^。！？；]{0,10}(?:压缩至|收窄至|降低至|提高至|控制在|压缩到|降低到)
        |(?:精确匹配|动态调节|动态调整帧率|延长(?:续航|寿命)|高频采样|同时处理|实时处理|预加载)
        |(?:压缩|零延迟|一键流转|即刻传输|运动补偿算法|加密同步机制|不被第三方截获)
        |(?:先进的封装工艺|全新[^，。；]{0,16}(?:工艺|模组|引擎|架构|均热板))
        |(?:通过|基于|依赖|借助)[^，。！？；]{0,16}(?:算法|技术|协议|引擎|架构|材料)[^。！？；]{0,12}(?:实现|提供|获得|保障|完成)
        |(?:实时|自动)(?:上传|冻结|报警|告警|补偿|跟踪|保存|对焦|隔离|收集|切断|恢复)|异常(?:即刻|实时|自动)提醒
        |(?:需|须|需要|必须)(?:搭配|配合|连接|安装|使用)[^，。；]{0,18}(?:固件|版本|设备|配件|客户端|订阅)
        |(?:提供|承诺|保障|保证|享有|持续)[^，。！？；]{0,22}(?:更新|保修|维保|服务年限|技术支持|终身服务)
        |(?:终身|持续多年|长达多年)[^，。！？；]{0,12}(?:更新|保修|保障|维护|服务)
        |(?:电影级|硬件级|军用级|医疗级|银行级)[^，。；]{0,8}(?:防抖|防护|加密|检测|精度|安全)
        |(?:超感光融合|语义分割人像|语义分割|资源调度|自适应省电|低温快充)(?:算法|模式|引擎|保护|机制)?
        |(?:超宽带(?:技术)?|\b(?:UWB|NFC|eSIM|Bluetooth|Wi[ -]?Fi|RAW(?:[ -]+(?:mode|processing|capture))?)\b)
        |(?:采用|配备|搭载|内置|支持|具备|兼容)[^，。！？；]{0,16}(?:技术|材料|算法|设备|标准|协议|功能|模块|模式|组件)
        |\b(?:requires?\s+(?:compatible|the\ latest)|comes\ with|ships\ with|powered\ by|guarantees?|warranty|security\ updates?|automatic(?:ally)?\s+(?:uploads?|encrypts?|blocks?|detects?))\b
    ~iux';
    private const PROPOSAL = '~^(?:概念(?:示意|方案|演示)?|设想|拟(?:议|采用)?|建议|可(?:考虑|探索|评估|尝试)|设计目标|目标是|有待验证|待(?:确认|核实|验证)|希望|探索|we propose\b|the concept aims\b|(?:concept|proposed)\s+(?:demo|design|feature|use\ case)\b)~iu';
    private const QUALIFIER = '~(?:暂不|不支持|尚未|未确认|待(?:确认|验证|核实)|计划|拟议|仅(?:限|适用|在|用于|针对|供)|前提是|部分(?:设备|版本|地区|情形)|basedon|pending|only|planned|proposed|undertest|notyet|doesnot|nolonger)~iu';
    private const JS_STRING = <<<'REGEX'
(?:"(?:[^"\\\r\n]|\\.)*"|'(?:[^'\\\r\n]|\\.)*')
REGEX;

    public static function deckTitle(string $title, string $evidence): string
    {
        return self::text($title, $evidence, 92);
    }

    public static function apply(string $html, string $evidence, int $index): string
    {
        $document = new DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $root = $document->getElementsByTagName('section')->item(0);
        if (!$root instanceof DOMElement) return $html;

        $changed = false;
        $affectedParents = [];
        $title = $root->getAttribute('data-slide-title');
        if ($title !== '' && ($safeTitle = self::deckTitle($title, $evidence)) !== $title) {
            $changed = true;
            $root->setAttribute('data-slide-title', $safeTitle);
        }
        $xpath = new DOMXPath($document);
        $charts = iterator_to_array($xpath->query('.//script', $root));
        foreach ($charts as $script) {
            if (self::chartIsSourced($script->textContent, $evidence)) continue;
            foreach (iterator_to_array($xpath->query('.//canvas', $root)) as $canvas) {
                $id = $canvas->getAttribute('id');
                if ($id !== '' && str_contains($script->textContent, $id) && $canvas->parentNode instanceof DOMElement) {
                    $affectedParents[] = $canvas->parentNode;
                    $canvas->parentNode->removeChild($canvas);
                }
            }
            $script->parentNode->removeChild($script);
            $changed = true;
        }
        foreach (iterator_to_array($xpath->query('.//table', $root)) as $table) {
            if (!$table->parentNode instanceof DOMElement || !PptStandardCopy::numbers($table->textContent)
                || self::tableIsSourced($table, $evidence)) continue;
            $affectedParents[] = $table->parentNode;
            $table->parentNode->removeChild($table);
            $changed = true;
        }
        self::clean($root, $evidence, $index, $changed, $affectedParents);
        if ($affectedParents && PptSmartGroundedLayout::compact($root, $affectedParents)) $changed = true;
        $visible = '';
        foreach ($xpath->query('.//text()[not(ancestor::script or ancestor::style)]', $root) as $text) {
            $visible .= trim($text->textContent);
        }
        if ($visible === '') throw new PptSmartValidation('slide_evidence', 'Use grounded audience takeaways and qualitative concepts where the source has no concrete details.');
        return $changed ? $document->saveHTML($root) : $html;
    }

    private static function clean(DOMElement $node, string $evidence, int $index, bool &$changed, array &$affectedParents): void
    {
        if (in_array($node->tagName, ['script', 'style'], true)) return;
        foreach (['alt', 'aria-label', 'title'] as $attribute) {
            if (!$node->hasAttribute($attribute)) continue;
            $value = $node->getAttribute($attribute);
            $safe = self::text($value, $evidence, 256);
            if ($safe === trim($value)) continue;
            $node->setAttribute($attribute, $safe);
            $changed = true;
        }

        // Treat inline-formatted sentences as a unit, so splitting a claim across
        // spans cannot evade the same source check applied to an unstyled sentence.
        $elements = $node->getElementsByTagName('*');
        $plain = true;
        foreach ($elements as $child) {
            if (!preg_match(self::BLOCKS, $child->tagName) && !in_array($child->tagName, ['script', 'style'], true)) continue;
            $plain = false;
            break;
        }
        if ($plain && ($value = trim($node->textContent)) !== '') {
            $safe = self::text($value, $evidence, 2000, $index, !in_array($node->tagName, ['h1','h2','h3','h4','h5','h6','svg'], true));
            if ($safe === $value) return;
            $changed = true;
            if ($node->parentNode instanceof DOMElement && preg_match('~\p{L}~u', $value)) $affectedParents[] = $node->parentNode;
            if ($safe === '' && $node->tagName !== 'section') {
                $node->parentNode->removeChild($node);
                return;
            }
            while ($node->firstChild) $node->removeChild($node->firstChild);
            $node->appendChild($node->ownerDocument->createTextNode($safe));
            return;
        }
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child instanceof DOMElement) {
                self::clean($child, $evidence, $index, $changed, $affectedParents);
            } elseif ($child instanceof DOMText && ($value = trim($child->textContent)) !== '') {
                $safe = self::text($value, $evidence, 2000, $index, false);
                if ($safe === $value) continue;
                $changed = true;
                if (preg_match('~\p{L}~u', $value)) $affectedParents[] = $node;
                $child->textContent = $safe;
            }
        }
    }

    private static function text(string $value, string $evidence, int $max, int $index = -1, bool $allowPageNumber = false): string
    {
        $value = trim($value);
        if ($allowPageNumber && preg_match('~^(?:page\s+|第\s*)?0*(\d{1,2})(?:\s*页)?$~iu', $value, $match)
            && (int)$match[1] === $index + 1) return $value;
        $sentenceBoundary = '/(?<=[。！？!?；;])\s*|(?<=[.!?])[ \t]+|\R/u';
        $sentences = preg_split($sentenceBoundary, $value) ?: [];
        $safe = [];
        foreach ($sentences as $sentence) {
            $line = PptStandardCopy::line($sentence, $evidence, $max);
            if ($line === '') continue;
            $proposal = preg_match(self::PROPOSAL, (string)preg_replace('/^[“"「\s]+/u', '', $line));
            $hardFact = preg_match(self::UNSOURCED_DETAILS, $line);
            $implementation = !$proposal && preg_match(self::UNSOURCED_IMPLEMENTATION, $line);
            if (($hardFact || $implementation || !PptStandardCopy::fallbackEvidence($line, $evidence))
                && !self::hasClaim($line, $evidence, $sentenceBoundary)) continue;
            $safe[] = $line;
        }
        if (count($safe) === count($sentences) && self::canonical(implode('', $safe)) === self::canonical($value)) return $value;
        return implode(' ', $safe);
    }

    private static function hasClaim(string $claim, string $evidence, string $sentenceBoundary): bool
    {
        $needle = self::canonical($claim);
        if ($needle === '') return false;
        foreach (preg_split($sentenceBoundary, $evidence) ?: [] as $sentence) {
            $parts = explode($needle, self::canonical($sentence), 2);
            if (count($parts) === 2 && !preg_match('~[不未无]$~u', $parts[0])
                && !preg_match(self::QUALIFIER, implode(' ', $parts))) return true;
        }
        return false;
    }

    private static function chartIsSourced(string $script, string $evidence): bool
    {
        if (!PptStandardCopy::numbers($evidence)) return false;
        $quoted = self::JS_STRING;
        if (!preg_match('~(?:\blabels|[\'"]labels[\'"])\s*:\s*\[\s*((?:'.$quoted.'\s*,\s*)*'.$quoted.')\s*,?\s*]~u', $script, $labelList)) {
            return false;
        }
        preg_match_all('~'.$quoted.'~u', $labelList[1], $labels);
        $labels = array_map(self::chartLabel(...), $labels[0]);
        if (in_array('', $labels, true)) return false;

        // Read literal series, never execute the model's chart script for grounding.
        $data = '(?:\bdata|[\'"]data[\'"])\s*:\s*\[([^\[\]]+)]';
        preg_match_all('~'.$data.'~i', $script, $arrays);
        preg_match_all('~\{([^{}]*'.$data.'[^{}]*)\}~i', $script, $objects, PREG_SET_ORDER);
        if (!$objects || count($objects) !== count($arrays[1])) return false;
        $series = [];
        foreach ($objects as [, $object, $values]) {
            $values = array_map('trim', explode(',', rtrim(trim($values), ',')));
            foreach ($values as $value) {
                if (!preg_match('~^[+-]?(?:\d+(?:\.\d+)?|\.\d+)$~D', $value)) return false;
            }
            if (count($values) !== count($labels)) return false;
            $name = preg_match('~(?:\blabel|[\'"]label[\'"])\s*:\s*('.$quoted.')~u', $object, $match)
                ? self::chartLabel($match[1]) : '';
            if (count($objects) > 1 && $name === '') return false;
            $series[] = ['name'=>$name, 'values'=>array_map('floatval', $values)];
        }
        $points = [];
        foreach ($labels as $i => $label) $points[] = ['label'=>$label, 'value'=>$series[0]['values'][$i]];
        $page = ['chart'=>$points, 'series'=>$series[0]['name'] === '' ? [] : $series];
        return PptStandardEvidence::issue($page, 'chart', $evidence) === '';
    }

    private static function chartLabel(string $literal): string
    {
        return trim(stripcslashes(substr($literal, 1, -1)));
    }

    private static function tableIsSourced(DOMElement $table, string $evidence): bool
    {
        $rows = [];
        foreach ($table->getElementsByTagName('tr') as $row) {
            $cells = [];
            foreach ($row->childNodes as $cell) {
                if (!$cell instanceof DOMElement || !in_array($cell->tagName, ['th','td'], true)) continue;
                if ((int)$cell->getAttribute('colspan') > 1 || (int)$cell->getAttribute('rowspan') > 1) return false;
                $cells[] = trim($cell->textContent);
            }
            if (count($cells) < 2 || in_array('', $cells, true)) return false;
            $rows[] = $cells;
        }
        return count($rows) > 1 && PptStandardEvidence::issue(['rows'=>$rows], 'table', $evidence) === '';
    }

    private static function canonical(string $text): string
    {
        return (string)preg_replace('/[\s\p{P}\p{Z}]+/u', '', mb_strtolower(mb_convert_kana($text, 'as', 'UTF-8')));
    }
}
