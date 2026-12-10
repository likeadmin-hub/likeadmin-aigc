<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

use InvalidArgumentException;

/** Convert model-selected visual arrangements to the native editable canvas. */
final class PptSmartComposer
{
    public const FORMAT = <<<'TEXT'
逐页直接设计成稿，返回 {"slides":[...]}。每页都用同一个简明结构：
{"title":"本页具体主张","subtitle":"一句有用的补充","composition":"image-right","cards":[{"heading":"观察","text":"简短事实"},{"heading":"下一步","text":"可执行的动作"}],"image_brief":"适合右侧的具体画面","notes":"可选讲稿"}
composition 必须是一个字符串：cover（封面）、image-left、image-right（主图和说明）、compare（两个或三个选项）、sequence（步骤）、focus（主张与依据）、chart（原生数值图）、table（原生表）。先想清楚每页最值得展示的一件事，再选构图。正文 cards 写 1–3 块，heading 简短，text 一句话，两者不重复。单侧配图必须写 image_brief，封面按需配图。包括封面时第一页写 cover，标题要点明演示对象。chart 另填 chart:[{"label":"...","value":真实数字}] 和 unit；table 另填 rows 二维数组。不要在标题、图表、卡片、参数表或讲稿中杜撰规格、价格、销量、日期、测评分或百分比。没有事实材料时写体验场景、待验证的比较、行动建议，避免把假设当作事实。按实际内容变化构图；避免整稿重复卡片墙。可以用 scene 自定义有效网格，也可用 figures 表达确实需要多幅图片的对比。
TEXT;

    private const MODES = ['cover','image-left','image-right','compare','sequence','focus','chart','table'];

    public static function page(array $raw, bool $cover, string $source): array
    {
        $mode = $cover ? 'cover' : ($raw['composition'] ?? $raw['layout'] ?? '');
        $mode = is_string($mode) ? $mode : '';
        $plan = PptDeck::outlinePage($raw);
        $raw['subtitle'] = $raw['subtitle'] ?? $raw['summary'] ?? '';
        $cards = $raw['cards'] ?? [];
        if (!is_array($cards)) $cards = [];
        $cards = array_values(array_filter($cards,'is_array'));
        if (in_array($mode,self::MODES,true)) {
            $plan['layout'] = match ($mode) {
                'chart','table','cover','compare' => $mode, 'sequence'=>'timeline', default=>'list'
            };
        }
        if ($plan['layout'] !== 'cover' && $cards && empty($raw['scene']) && empty($raw['figures'])) {
            $raw['scene'] = self::arrange($mode,$cards);
            $raw['points'] = array_map(static fn(array $c): string => trim(($c['heading'] ?? '').' '.($c['text'] ?? '')), $cards);
        }
        if ($plan['layout'] === 'cover' && empty($raw['subtitle'])) $raw['subtitle'] = $plan['summary'];
        foreach (($raw['scene']['visuals'] ?? []) as $v) {
            if (($v['type'] ?? '') === 'image' && empty($raw['image_brief'])) $raw['image_brief'] = $v['caption'] ?? '';
        }
        $raw['heading_x'] = min(12,max(5,(float)($raw['heading_x'] ?? 6)));
        $raw['heading_y'] = $plan['layout'] === 'cover' ? 27 : 7;
        $raw['font_size'] = min((int)($raw['font_size'] ?? ($plan['layout'] === 'cover' ? 44 : 30)),mb_strwidth($plan['title']) > 52 ? 28 : 48);
        return PptDeck::smartSlide($plan,$raw,$source);
    }

    /** Repair only invalid pages in a single bounded market call; never expose draft text as a finished slide. */
    public static function compose(array $raw, callable $project, string $source, callable $repair): array
    {
        $pages = $issues = [];
        foreach ($raw as $i=>$row) {
            try {
                $page = $project(is_array($row) ? $row : [],$i);
                $reason = self::issue($page,$source);
                if ($reason === '') { $pages[$i] = $page; continue; }
            } catch (InvalidArgumentException $error) { $reason = $error->getMessage(); }
            $issues[$i+1] = ['page'=>$i+1,'title'=>PptDeck::text($row['title'] ?? '',100),'reason'=>$reason];
        }
        if ($issues) {
            $replacement = $repair(array_values($issues));
            if (!is_array($replacement)) throw new InvalidArgumentException('组合排版返回格式有误');
            foreach ($replacement as $row) {
                $n = $row['page'] ?? null;
                if (!is_int($n) || !isset($issues[$n])) continue;
                $page = $project($row,$n-1);
                $reason = self::issue($page,$source);
                if ($reason !== '') throw new InvalidArgumentException('第'.$n.'页未通过出稿检查：'.$reason);
                $pages[$n-1] = $page;
                unset($issues[$n]);
            }
            if ($issues) throw new InvalidArgumentException('这些页面未完成组合排版：'.implode('、',array_keys($issues)));
        }
        ksort($pages);
        return array_values($pages);
    }

    public static function arrange(string $mode, array $cards): array
    {
        if (!$cards || count($cards)>3) throw new InvalidArgumentException('每页需要一至三个简短内容区块');
        $photo = in_array($mode,['image-left','image-right'],true);
        $data = in_array($mode,['chart','table'],true);
        $left = $mode==='image-left' ? 7 : ($data ? 8 : 0);
        $width = $photo ? 5 : ($data ? 4 : 12);
        $count = count($cards);
        $blocks = [];
        foreach ($cards as $i=>$card) {
            $col = $left;
            $row = $i*intdiv(6,$count);
            $w = $width;
            $h = intdiv(6,$count);
            if (!$photo && !$data && in_array($mode,['compare','sequence'],true)) {
                $w = intdiv(12,$count); $h = 6; $col = $i*$w; $row = 0;
            } elseif (!$photo && !$data && $count > 1) {
                $w = $i === 0 ? 7 : 5; $col = $i === 0 ? 0 : 7;
                $h = $i === 0 ? 6 : intdiv(6,$count-1); $row = $i === 0 ? 0 : ($i-1)*$h;
            }
            $blocks[] = compact('col','row','w','h') + ['id'=>'item-'.($i+1),
                'heading'=>PptDeck::text($card['heading'] ?? '',48,true),'text'=>PptDeck::text($card['text'] ?? '',160),
                'style'=>$i===0 && $mode==='focus' ? 'accent' : ($mode==='sequence' ? 'plain' : 'card')];
        }
        $scene = ['version'=>2,'blocks'=>$blocks];
        if ($photo || $data) {
            $scene['visuals'] = [['type'=>$photo ? 'image' : $mode,'col'=>$mode === 'image-right' ? 5 : 0,'row'=>0,'w'=>$photo ? 7 : 8,
                'h'=>6,'caption'=>$photo ? $blocks[0]['heading'] : '']];
        }
        return $scene;
    }

    /** A broken model response must never become a streamed bullet-only slide. */
    public static function issue(array $page, string $source): string
    {
        if ($page['layout'] !== 'cover' && !$page['chart'] && !$page['rows'] && empty($page['scene']) && empty($page['figures'])) {
            return '缺少能渲染的版面，请提供 composition 和 cards';
        }
        if ($page['layout'] === 'list' && empty($page['scene']) && empty($page['figures'])) return '正文缺少可见的视觉结构';
        $fields = array_intersect_key($page,array_flip(['title','subtitle','points','scene','figures','metrics','rows','notes']));
        $content = '';
        array_walk_recursive($fields, static function($v) use (&$content){if (is_string($v)) $content .= ' '.$v;});
        $units = '%|％|TOPS|mAh|Hz|GHz|W|GB|TB|mm|MP|英寸|毫安时|瓦|亿元|万元|元|美元|小时|分钟|毫秒|年|倍|万像素';
        preg_match_all('/(?<![\d.])\d+(?:\.\d+)?\s*(?:'.$units.')(?![a-z])/iu',$content,$matches);
        // Written and numeric quantities in offers or admission limits also need source evidence.
        preg_match_all('/(?:首批|首轮|首|前)\s*(?:[零〇一二两三四五六七八九十百千万亿]+|[0-9][0-9,]*)\s*(?:名|位|席|份|台|套|件)/u',$content,$quotas);
        $matches[0] = array_merge($matches[0],$quotas[0]);
        $normalize = static fn(string $v): string => strtolower(str_replace([' ','％'],['','%'],$v));
        $available = $normalize($source);
        foreach (array_unique($matches[0]) as $value) {
            if (!preg_match('/(?<![\d.])'.preg_quote($normalize($value),'/').'/u',$available)) return '材料无法证实 '.$value.'，请改用可核实的定性表述';
        }
        return '';
    }
}
