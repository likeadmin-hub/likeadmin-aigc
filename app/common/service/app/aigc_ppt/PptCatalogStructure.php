<?php

declare(strict_types=1);

namespace app\common\service\app\aigc_ppt;

/** Presenton /prepare: the layout index always refers to the original ordered catalogue. */
final class PptCatalogStructure
{
    public static function markdown(array $page): string
    {
        $markdown = trim('## '.$page['title']."\n\n".($page['summary'] ?? ''));
        return PptPresentonRequest::limitWords($markdown);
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
            $brief .= '## Slide '.($i+1).":\n  - Content: content=".PptPresentonRequest::quoted($markdown)." \n";
        }
        $count = count($outline);
        return ['system'=>PptStandardPrompts::upstream('structure', ['{n_slides}'=>(string)$count,
            '{user_instruction_header}'=>implode("\n\n",$intent)])."\n",
            'content'=>$catalog."\n\n--------------------------------------\n\n".$brief,
            'schema'=>['properties'=>['slides'=>[
                'description'=>'List of slide layouts','items'=>['type'=>'integer'],'maxItems'=>$count,'minItems'=>$count,
                'title'=>'Slides','type'=>'array']], 'required'=>['slides'],'title'=>'PresentationStructureModelWithNSlides','type'=>'object']];
    }

    /** Match /prepare: preserve each valid index and sample only the malformed or missing ones. */
    public static function normalize(array $choices, int $count, int $layouts): array
    {
        if ($layouts < 1) throw new \InvalidArgumentException('当前模板没有可用的版式');
        $plan = [];
        for ($i = 0; $i < $count; ++$i) {
            $index = $choices[$i] ?? null;
            $plan[] = is_int($index) && $index >= 0 && $index < $layouts ? $index : random_int(0, $layouts - 1);
        }
        return $plan;
    }

    /** TOC pages are reserved by the host before the structure request, never sent as body pages. */
    public static function prepare(array $layouts, array $outline, array $options, callable $generate): array
    {
        $tocCount = (int)($options['toc_count'] ?? 0);
        $offset = (int)!empty($options['include_title']);
        $body = $outline;
        if ($tocCount) array_splice($body, $offset, $tocCount);
        $messages = self::messages($layouts, $body, (string)($options['instructions'] ?? ''),
            (string)($options['original_prompt'] ?? ''));
        $plan = $generate($messages);
        $indices = self::normalize(is_array($plan['slides'] ?? null) ? $plan['slides'] : [], count($body), count($layouts));
        if ($tocCount) {
            // The host has already shown and counted these pages. Preserve them on old templates without a TOC.
            $toc = self::contentsLayout($layouts) ?? ($indices[$offset] ?? 0);
            array_splice($indices, $offset, 0, array_fill(0, $tocCount, $toc));
        }
        return array_map(static fn(int $index): string => $layouts[$index]['id'], $indices);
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
