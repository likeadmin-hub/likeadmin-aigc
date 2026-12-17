<?php
declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Fill the writable text frames of the user's actual copy, preserving the rest of deck.v2. */
final class TemplateDraft
{
    public const TEMPLATES = ['profile@1', 'paper@1', 'ink@1', 'moss@1'];

    public static function localEdit(string $instruction): bool
    {
        $target = '(?:第\s*[一二三四五六七八九十百兩两\d]+\s*[页頁]|(?:[当當]前|这|這|本)[页頁]|封面|公司名(?:称|稱)?|副?[标標][题題]|所[选選](?:文字|[对對]象))';
        $edit = '(?:[修更替]?[改换換]|[调調]整|[编編][辑輯]|重[做排]|[优優]化)';
        return (bool)preg_match('/'.$edit.'(?:一下|写|寫)?\s*'.$target.'|'.$target.'[^。；!?！？\n]{0,25}?(?:改成|改为|改為|替换为|替換為)|\b(?:edit|change|modify) (?:only )?(?:the current (?:slide|page)|(?:slide|page) \d+)/iu', $instruction);
    }

    public static function slots(array $document): array
    {
        $slots = [];
        foreach ($document['slides'] as $i => $page) {
            foreach ($page['objects'] as $j => $item) {
                if ($item['kind'] !== 'text' || !str_starts_with($item['name'] ?? '', 'slot:')
                    || !empty($item['locked']) || !empty($item['runs'])
                    || array_intersect(['text', 'created'], $item['manual_fields'] ?? [])) continue;
                [, , $width, $height] = $item['box'];
                $size = max(1, $item['fontSize'] ?? 28);
                $columns = max(1, (int)floor(($width - 12) / $size));
                $lines = max(1, (int)floor(($height - 6) / ($size * 1.25)));
                $slots[] = ['page'=>$i, 'object'=>$j, 'role'=>substr($item['name'], 5),
                    'columns'=>$columns, 'lines'=>$lines];
            }
        }
        return $slots;
    }

    public static function write(array $book, array &$context, callable $ask): string
    {
        $document = $book['document'];
        $slots = self::slots($document);
        if (!$slots || count($slots) > 80) throw new InvalidArgumentException('模板文字栏位已变化，请重新打开文稿');
        $frames = [];
        foreach ($slots as $index => $slot) {
            $slide = $document['slides'][$slot['page']];
            $frames[] = ['id'=>$index + 1, 'page'=>$slot['page'] + 1, 'role'=>$slot['role'],
                'example'=>$slide['objects'][$slot['object']]['text'], 'line_length'=>$slot['columns'], 'lines'=>$slot['lines']];
        }
        $system = '你正在将用户资料写入已选演示模板。样例文字只说明栏位用途，不是用户的事实。按用户语言写作，仅使用本轮或本稿对话里的资料，不借用其他公司资料。'
            .'资料不足以识别主题或用户只是提问时返回 {"question":"一句具体的问题或答复"}。资料充分时直接返回 {"title":"文稿名称","texts":{"1":"文字","2":"文字"}}。'
            .'每个栏位必须提供一条成稿，保留公司专名。第几个服务对应第几栏。不要写占位符、捏造数据或塞入模板以外的条目。'
            .'用户没有提供的价格、周期、服务套餐、合作模式、指标及客户现状，都不能作为事实补写。若栏目需要这些信息，改写为一个待沟通的问题或用户已提供的下一步；不要用宣传常识推断出合同条款。'
            .'除非用户要求硬换行，每个文本框使用连续文字，交给文本框自动折行。公司全称不得插入换行或空格。'
            .'每行最多 line_length 个中文全角字符，最多 lines 行，优先简洁。使用普通文本；数字编号、页脚装饰和样式已由模板定义。';
        $input = ['instruction'=>$context['instruction'], 'frames'=>$frames,
            'history'=>array_slice(\app\common\service\agent\AgentRuntime::dialogue($context['chat']), -8)];
        if (isset($context['template_feedback'])) $input['correction'] = $context['template_feedback'];
        $result = $ask($system, $input);
        if (is_string($result['question'] ?? null) && trim($result['question']) !== '') {
            $context['chat'][] = ['role'=>'assistant', 'text'=>Deck::text($result['question'], 1200)];
            return 'done';
        }
        $values = $result['texts'] ?? null;
        $errors = [];
        foreach ($slots as $i => $slot) {
            $value = is_array($values) ? ($values[$i + 1] ?? null) : null;
            if (!is_string($value) || trim($value) === '' || mb_strlen($value) > 1600) {
                $errors[] = $i + 1;
                continue;
            }
            $value = Deck::text(trim($value), 1600, true);
            $lines = 0;
            foreach (preg_split('/\R/u', $value) as $line) {
                $lines += max(1, (int)ceil(mb_strwidth($line, 'UTF-8') / (2 * $slot['columns'])));
            }
            if ($lines > $slot['lines']) $errors[] = $i + 1;
            $document['slides'][$slot['page']]['objects'][$slot['object']]['text'] = $value;
        }
        if ($errors || !is_array($values) || count($values) !== count($slots)) {
            if (isset($context['template_feedback'])) throw new InvalidArgumentException('模板文字未能完整放入样页，请精简资料后重试');
            $context['template_feedback'] = ['missing_or_too_long'=>$errors, 'expected_ids'=>range(1, count($slots))];
            return 'assist';
        }
        $context['template_result'] = ['document'=>$document,
            'title'=>is_string($result['title'] ?? null) ? mb_substr(trim($result['title']), 0, 80) : ''];
        return 'done';
    }
}
