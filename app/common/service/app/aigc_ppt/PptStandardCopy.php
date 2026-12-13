<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Audience copy and source checks for generated Standard pages. User edits stay editable. */
final class PptStandardCopy
{
    public const RULES = <<<'TEXT'
Every displayed sentence must be ready for the audience to read. Write the actual takeaway, comparison, decision, or next step. Do not write instructions to a slide author, speaker, or designer (for example, “introduce the features”, “explain the benefits”, “a chart should show”, “本页介绍”, “详细讲解”, “展示以下内容”).
The brief names the topic. It does not establish that a proposed design, service, event, material, capability, component, test result, price, release date, certification, or claim already exists. State concrete details as facts only where they appear in the supplied source or user-authored text. Preserve their wording, values, units, and qualifications. For a brief with no facts, use recognizable audience situations, concrete needs, and design goals. Describe what the concept is meant to make easier in each situation. Do not assert an implementation, existing feature, corporate commitment, certification, or a guaranteed outcome on a concept slide. Use substantive takeaways and complete sentences in each card. A supported option does not establish a requirement, exclusive mechanism, guarantee, measured outcome or causal benefit. Use the actual source sentence when discussing capabilities or outcomes. Keep its subject, conditions and limits. When a field lacks evidence, leave it empty.
TEXT;

    private const DIRECTIVE = '~^[“"「『\s#>*\-•]+~u';
    private const META = '~(?:^(?:本页|本张幻灯片|此页|此幻灯片|这一页|本演示文稿|本簡報)|^(?:(?:详细|简要|重点|逐项|具体|首先|最后|进一步|接下来[，,]?|这里|将会?)[\s，,]*){0,3}(?:介绍|讲解|讲述|说明|分享|探讨|演示|展示|描述|列出|添加|插入|呈现|突出|强调|概述)(?:[\s：:]|.{2})|^(?:我们将(?:深入)?(?:探讨|介绍|讲解)|提供关于.{1,60}的信息|总结(?:核心|主要)(?:观点|理念|内容))|^(?:this|the|next|current)\s+(?:slide|page|deck)\b|^(?:on\s+this\s+(?:slide|page)|here\s+we|we\s+(?:will|are\s+going\s+to)\s+(?:show|discuss|introduce|present|explain))\b|^(?:briefly\s+|in\s+detail\s+)?(?:introduce|showcase|illustrate|describe|explain|highlight|list|include|insert|display|depict|use\s+(?:a|an)\s+(?:chart|image|table))\s|(?:图表应|页面应|使用.{0,12}(?:图表|版式|排版|标题)|speaker\s+should|slide\s+should|chart\s+should|placeholder\s+(?:text|image)))~iu';
    private const ASSERTION = '~(?:采用|配[备有]|搭载|内置|装配|集成(?:了|有)|支持(?:了|的)?|新增|首创|领先于|已(?:实现|验证|上线|发布|推出|完成|达成)|具备|隐藏[于在]|由[^，。；]{1,24}(?:制成|打造)|为[^，。；]{1,24}材质|售价|起售价|定价[为是]|正式开售|(?:已|正在)(?:升级|打磨)|(?:新一代|全新|升级后(?:的)?)[^，。；]{0,16}(?:技术|算法|模组|引擎|协议)|(?:技术|算法|模组|引擎|协议)[^，。；]{0,22}(?:优化|提升|实现|带来)|自动(?:同步|切换|接续|控制|识别|分配)|即时同步|确保[^，。；]{0,32}(?:完成|清晰|稳定|顺滑|流畅|无故障)|(?:^|\b)(?:features?|fitted\s+with|equipped\s+with|is\s+(?:made|built|available)|comes\s+with|ships\s+with|powered\s+by|supports?|delivers?|has\s+achieved|we\s+achieved|launches?\s+on|costs?)\b)~iu';
    private const PROPOSAL = '~(?:拟议|建议|可考虑|值得探索|假设|可选|可探索|可评估|可采用|可通过|待(?:核实|确认|验证)|目标是|预期|概念方案|潜在|\b(?:proposed|proposal|possible|could|might|consider|option|hypothetical|concept|aims?\s+to|to\s+be\s+(?:validated|confirmed))\b)~iu';
    private const PROOF_REQUIRED = '~(?:[A-Z]{2,}\s*认证|(?:获(?:得|颁)|通过|取得)[^，。；]{0,15}(?:认证|批准)|官方认证|(?:现已|现可|即可|现在(?:就)?可以|现正|正式|开放|开启)[^，。；]{0,10}(?:预约|预订|预定|订购|开售|发售)|(?:首批|首发)[^，。；]{0,16}(?:专属权益|专属服务|优惠|赠品)|零(?:学习成本|废弃|排放|故障率|风险|等待)|\b(?:certified\s+by|certified\s+to|[A-Z]{2,}[- ]certified|zero[- ](?:waste|emissions|risk|learning curve)|guaranteed(?:\s+to)?|available\s+(?:now|to\s+(?:pre[- ]?order|book|buy))|(?:pre[- ]?order|book|buy)\s+(?:now|today)|early[- ]buyer\s+(?:bonus|offer))\b)~iu';
    private const CAPABILITY_OUTCOME = '~
        (?:仅|只)在(?:本地|设备端|端侧)(?:完成|处理|保存|存储)|不(?:会)?上传(?:至|到)?云端
        |(?:全天|全场景)[^，。；]{0,16}(?:保障|无忧|在线|续航|电量|稳定|可用)
        |(?:短暂|间隙|片刻)[^，。；]{0,14}(?:即可|即能)[^，。；]{0,18}(?:恢复|延长|补足|充满)
        |自动(?:调整|调节|预载|加载|屏蔽|滤除)|预先(?:加载|下载)
        |\b(?:never\s+(?:uploads?|leaves?\s+the\s+device)|processed\s+(?:only|entirely)\s+on[- ]device|all[- ]day\s+(?:battery|runtime|power))\b
    ~iux';

    // Changes of scope, mechanism and certainty need evidence in any subject area.
    private const STRONGER_CLAIM = '~
        无需|無需|不必|无须|毋须|毋須|从不|從不|绝不|絕不|永不|一律|必然|均可确保
        |(?:完全|全部|全程|始终|始終|仅|僅|只)(?:都)?(?:由|在|于|於|依靠|依赖|依賴|使用|通过|透過|依托)
        |(?:数据|資料|资料|數據|信息|记录|紀錄)[^。！？；]{0,12}(?:不出|不离开|不離開|不外传|不外傳)
        |(?:确保|確保|保障|保证|保證|杜绝|杜絕|直接决定|直接決定|经实测|經實測|实测|實測)
        |(?:因此|从而|從而|进而|進而)[^。！？；]{0,24}(?:提升|减少|減少|降低|提高|延长|延長|实现|實現)
        |\b(?:always|never|entirely|exclusively|automatically|only\s+(?:on|in|by)|without\s+(?:any\s+)?(?:need|requiring|using|sending|sharing|uploading)|no\s+.{0,32}\s+required|does\s+not\s+require|eliminates?|ensures?|guarantees?|proven|verified)\b
    ~iux';

    public static function conceptBrief(array $options, string $source): bool
    {
        $brief = trim((string)($options['original_prompt'] ?? ''));
        if ($brief === '' || trim($source) !== $brief) return false;
        $instructions = (string)($options['instructions'] ?? '');
        return mb_strlen($brief) <= 72 && !preg_match('/\R/u', $brief)
            && !preg_match(self::ASSERTION, $brief."\n".$instructions);
    }

    public static function conceptLabel(string $language, string $title): string
    {
        if (stripos($language, 'Traditional') !== false) return '概念提案';
        if (stripos($language, 'Chinese') !== false || preg_match('/\p{Han}/u', $title)) return '概念提案';
        return 'Concept proposal';
    }

    public static function line(mixed $value, string $evidence, int $max = 500): string
    {
        $value = is_string($value) ? trim($value) : '';
        // A slot limit must not strip a trailing condition from a factual claim.
        if ($value === '') return '';
        $statements = preg_split('/[。！？!?；;|\t]|(?<=\.)\s+|\R/u', $evidence) ?: [];
        $statements = array_map(self::canonical(...), $statements);
        $allowed = self::numbers($evidence);
        $allowedMeasures = self::writtenMeasures($evidence);
        $items = preg_split('/(?<=[。！？!?])\s*|(?<=[.!?])[ \t]+|\R/u', $value) ?: [];
        $safe = [];
        foreach ($items as $item) {
            $phrase = trim((string)preg_replace(self::DIRECTIVE, '', trim($item)));
            if ($phrase === '' || preg_match(self::META, $phrase) || PptSourcePassages::productionInstruction($phrase)) continue;
            if (array_diff(self::numbers($phrase), $allowed) || array_diff(self::writtenMeasures($phrase), $allowedMeasures)) continue;
            $exact = self::canonical($phrase);
            $statedGoal = preg_match('/^(?:目标是|目標是|设计目标是|the goal is to|we aim to)[^，,；;。!?]+[。.!！]?$/iuD', $phrase);
            $sourceRequired = (preg_match(self::STRONGER_CLAIM, $phrase) && !$statedGoal) || preg_match(self::PROOF_REQUIRED, $phrase)
                || ((preg_match(self::ASSERTION, $phrase) || preg_match(self::CAPABILITY_OUTCOME, $phrase))
                    && !preg_match(self::PROPOSAL, $phrase));
            if ($sourceRequired && (!in_array($exact, $statements, true) || mb_strlen($phrase) > $max)) {
                continue;
            }
            $safe[] = trim($item);
        }
        $copy = implode("\n", $safe);
        if (mb_strlen($copy) <= $max) return $copy;
        // Prefer complete sentences when several individually valid statements exceed a slot.
        while (count($safe) > 1 && mb_strlen(implode("\n", $safe)) > $max) array_pop($safe);
        return mb_strlen(implode("\n", $safe)) <= $max ? implode("\n", $safe) : '';
    }

    /** Convert the upstream Markdown outline into the editor's existing title and summary fields. */
    public static function reviewedOutline(array $raw, string $evidence, array $passages, string $coverTitle = '', bool $cover = false): array
    {
        $heading = $raw['title'] ?? '';
        $body = $raw['summary'] ?? '';
        if (is_string($raw['content'] ?? null)) {
            $lines = preg_split('/\R/u', trim(str_replace('\n', "\n", $raw['content'])), 2);
            $heading = preg_replace('/^#{1,6}\s*/u', '', $lines[0]);
            $body = $lines[1] ?? '';
        }
        $heading = is_string($heading) ? trim($heading) : '';
        $heading = PptSourcePassages::resolve($heading, $passages, 100) ?: $heading;
        $heading = self::line($coverTitle ?: $heading, $evidence, 100);
        $body = is_string($body) ? preg_replace('/^\s*[-*•]\s+/mu', '', $body) : '';
        $refs = [];
        foreach ((array)($raw['source_refs'] ?? []) as $ref) {
            if (!is_string($ref) && !is_int($ref)) continue;
            $id = '@'.ltrim(trim((string)$ref), '@');
            if (isset($passages[$id])) $refs[$id] = $passages[$id];
        }
        $summary = $refs
            ? PptCatalogCopyReview::summary($refs, PptCatalogCopyReview::readings($evidence), 500)
            : PptSourcePassages::resolve($body, $passages, 500);
        if ($summary === '' && $passages) {
            // Providers which only support JSON objects sometimes omit the citation array.
            // Recover original statements from individual bullets; never publish the proposed paraphrase.
            $matches = [];
            foreach (preg_split('/\R/u', $body) ?: [] as $line) {
                if (trim($line) === '' || str_contains($line, '|')) continue;
                $literal = PptSourcePassages::slot($line, $passages, 500, 'description');
                if ($literal !== '' && in_array($literal, $passages, true)) $matches[$literal] = $literal;
            }
            $summary = PptCatalogCopyReview::summary($matches, PptCatalogCopyReview::readings($evidence), 500);
        }
        $summary = self::line($summary, $evidence);
        // A cover mentioning the comparison axes does not itself request a second data page.
        if (!$cover && !PptStandardEvidence::tables($body)) {
            $summary = PptSourcePassages::outlineEvidence($summary,$heading,$body,$passages,$evidence);
        }
        // Keep original Markdown tables visible to the structure model and to the outline editor.
        // Never promote a provider-created table or a swapped source cell into reviewed evidence.
        foreach (PptStandardEvidence::tables($body) as $table) {
            $sourceTables = PptStandardEvidence::tables($evidence);
            // Presenton can pivot a comparison in Markdown. Require a full matrix match,
            // including the corner header, before retaining that orientation.
            if (!in_array($table, $sourceTables, true)
                && !in_array(array_map(null, ...$table), $sourceTables, true)) continue;
            $lines = array_map(static fn(array $row): string => '| '.implode(' | ', $row).' |', $table);
            array_splice($lines, 1, 0, ['| '.implode(' | ', array_fill(0,count($table[0]),'---')).' |']);
            $markdown = implode("\n", $lines);
            if (mb_strlen($markdown) <= 500) {
                $summary = $summary !== $markdown && mb_strlen($markdown."\n".$summary) <= 500 ? trim($markdown."\n".$summary) : $markdown;
            }
            break;
        }
        return ['title'=>$heading, 'summary'=>$summary, 'layout'=>'list'];
    }

    public static function outline(array $raw, string $evidence, array $passages = []): array
    {
        // The title must remain usable even if a model-proposed claim or directive is removed.
        $summary = self::line(PptSourcePassages::resolve($raw['summary'] ?? '', $passages, 500), $evidence);
        $title = self::line(PptSourcePassages::resolve($raw['title'] ?? '', $passages, 100), $evidence, 100);
        if ($title === '' && $summary !== '') {
            $first = preg_split('/[。！？；\r\n]|[.!?]\s/u', $summary, 2)[0];
            if (mb_strwidth($first) <= 76) $title = rtrim($first, ' .!?;,');
        }
        if ($title === '') {
            $subject = trim((string)strtok($evidence, "\r\n"));
            $title = PptDeck::text($subject, 92);
        }
        return PptDeck::outlinePage(['title'=>$title, 'summary'=>$summary, 'layout'=>'list']);
    }

    public static function page(array $row, string $evidence, array $passages = []): array
    {
        $copy = static fn(mixed $v, int $max): string => self::line(PptSourcePassages::resolve($v, $passages, $max), $evidence, $max);
        foreach (['subtitle'=>84, 'eyebrow'=>45, 'notes'=>1500, 'image_caption'=>42] as $key=>$max) {
            $row[$key] = $copy($row[$key] ?? '', $max);
        }
        $points = is_array($row['points'] ?? null) ? $row['points'] : [];
        $row['points'] = array_values(array_filter(array_map(
            static fn(mixed $value): string => $copy($value, 100), array_slice($points, 0, 4)
        )));
        $blocks = is_array($row['blocks'] ?? null) ? $row['blocks'] : [];
        $row['blocks'] = [];
        foreach (array_slice($blocks, 0, 6) as $block) {
            if (!is_array($block)) continue;
            $heading = $copy($block['heading'] ?? '', 48);
            // Normalize compatible provider aliases before checking or composing the text slot.
            $text = $copy($block['text'] ?? $block['body'] ?? $block['description'] ?? '', 240);
            if ($heading !== '' && $text !== '') $row['blocks'][] = ['heading'=>$heading, 'text'=>$text];
            elseif ($text !== '') $row['points'][] = $text;
        }
        if (is_array($row['rows'] ?? null)) {
            $row['rows'] = array_values(array_filter(array_map(
                static fn(mixed $cells): array => is_array($cells) ? array_map(
                    static fn(mixed $value): string => self::line($value, $evidence, 30), $cells
                ) : [], $row['rows']
            ), static fn(array $cells): bool => count(array_filter($cells, static fn(string $v): bool => $v !== '')) === count($cells)));
        } else $row['rows'] = [];
        if (is_array($row['chart'] ?? null)) {
            foreach ($row['chart'] as &$entry) {
                if (is_array($entry)) $entry['label'] = self::line($entry['label'] ?? '', $evidence, 21);
            }
            unset($entry);
        } else $row['chart'] = [];
        unset($row['scene'], $row['figures']);
        return $row;
    }

    public static function fallback(array $first, array $repair, array $outline, string $evidence): array
    {
        $dataPage = in_array($outline['layout'], ['chart', 'table'], true);
        $matches = static fn(string $line): bool => !$dataPage || self::fallbackEvidence($line, $evidence);
        $subtitle = $repair['subtitle'] ?: $first['subtitle'];
        $notes = $repair['notes'] ?: $first['notes'];
        if ($outline['layout'] === 'cover') return ['subtitle'=>$subtitle, 'notes'=>$notes];

        $points = static function (array $copy) use ($matches): array {
            return array_values(array_unique(array_filter([
                ...array_column($copy['blocks'], 'text'), ...$copy['points'],
            ], static fn(string $point): bool => mb_strlen($point) <= 100 && $matches($point))));
        };
        $initial = $points($first);
        $repaired = $points($repair);
        // Keep a single coherent draft rather than combining competing corrections.
        $chosen = count($initial) > count($repaired) ? $initial : $repaired;
        return [
            'subtitle'=>$matches($subtitle) ? $subtitle : '',
            'notes'=>$matches($notes) ? $notes : '',
            'points'=>array_slice($chosen, 0, 4),
        ];
    }

    public static function fallbackEvidence(string $line, string $evidence): bool
    {
        return (!self::numbers($line) && !self::writtenMeasures($line))
            || str_contains(self::canonical($evidence), self::canonical($line));
    }

    public static function numbers(string $text): array
    {
        preg_match_all('/[+-]?\d+(?:[.,]\d+)*/u', mb_convert_kana($text, 'n', 'UTF-8'), $matches);
        return array_values(array_unique(array_map(static fn(string $number): string =>
            (string)(float)str_replace(',', '', $number), $matches[0])));
    }

    private static function canonical(string $text): string
    {
        return (string)preg_replace('/[\s\p{P}\p{Z}]+/u', '', mb_strtolower(mb_convert_kana($text, 'as', 'UTF-8')));
    }

    private static function writtenMeasures(string $text): array
    {
        preg_match_all('/百分之[零一二三四五六七八九十百千两点]+|[零一二三四五六七八九十百千两点]+\s*(?:倍|毫米|厘米|公里|英寸|瓦|毫安|赫兹|分钟|小时|万元|亿元)/u', $text, $matches);
        return $matches[0];
    }
}
