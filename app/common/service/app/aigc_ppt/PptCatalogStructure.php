<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Presenton /prepare: the layout index always refers to the original ordered catalogue. */
final class PptCatalogStructure
{
    public static function markdown(array $page): string
    {
        return trim('## '.$page['title']."\n\n".($page['summary'] ?? ''));
    }

    public static function messages(array $layouts, array $outline, string $instructions, string $request): array
    {
        $intent = [];
        if ($instructions !== '') $intent[] = "# User Instructions:\n".$instructions;
        if ($request !== '') $intent[] = "# Original User Request:\n".$request;
        $catalog = "## Presentation Layout\n\n";
        foreach ($layouts as $i=>$layout) {
            $catalog .= "### Slide Layout: {$i}\n- Name: ".($layout['name'] ?? $layout['id'])
                ."\n- Description: ".$layout['description']."\n\n";
        }
        $brief = '';
        foreach ($outline as $i=>$row) {
            $markdown = self::markdown($row);
            // SlideOutlineModel.__str__ contains Python's quoted representation of content.
            $quote = str_contains($markdown, "'") && !str_contains($markdown, '"') ? '"' : "'";
            $body = strtr($markdown, ["\\"=>"\\\\",$quote=>"\\".$quote,"\n"=>"\\n","\r"=>"\\r","\t"=>"\\t"]);
            $brief .= '## Slide '.($i+1).":\n  - Content: content=".$quote.$body.$quote." \n";
        }
        $count = count($outline);
        return ['system'=>PptStandardPrompts::upstream('structure', ['{n_slides}'=>(string)$count,
            '{user_instruction_header}'=>implode("\n\n",$intent)])."\n",
            'content'=>$catalog."\n\n--------------------------------------\n\n".$brief."\n",
            'schema'=>['properties'=>['slides'=>[
                'description'=>'List of slide layouts','items'=>['type'=>'integer'],'maxItems'=>$count,'minItems'=>$count,
                'title'=>'Slides','type'=>'array']], 'required'=>['slides'],'title'=>'PresentationStructureModelWithNSlides','type'=>'object']];
    }

    public static function normalize(array $choices, int $count, int $layouts, ?callable $fallback = null): array
    {
        if ($layouts < 1) throw new \InvalidArgumentException('当前模板没有可用的版式');
        $plan = [];
        for ($i = 0; $i < $count; ++$i) {
            $index = $choices[$i] ?? null;
            $plan[] = is_int($index) && $index >= 0 && $index < $layouts ? $index : ($fallback ? $fallback($i) : $i % $layouts);
        }
        return $plan;
    }

    public static function contentsLayout(array $layouts): ?int
    {
        foreach (['table\s*of\s*contents','table[- ]?of[- ]?contents','agenda','contents','outline','index','toc',
            '(?:bullet(?:ed)?\s*list|bullets?)','(?:numbered|ordered|unordered)\s*list','list'] as $pattern) {
            foreach ($layouts as $index=>$item) {
                if (preg_match('/\b(?:'.$pattern.')\b/i', implode("\n", [$item['id'],$item['name'] ?? '',$item['description']]))) return $index;
            }
        }
        return null;
    }
}
