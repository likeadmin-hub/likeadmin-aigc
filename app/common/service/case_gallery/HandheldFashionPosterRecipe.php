<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

final class HandheldFashionPosterRecipe
{
    public const ID = 'handheld-eye-fashion-poster';
    public const PROFILE = 'handheld_poster';
    public const FALLBACKS = [
        'top_brand'=>'按商品图可读品牌',
        'bottom_title'=>'按商品图可读品名',
        'bottom_tagline'=>'不添加副标题',
    ];

    /** Only the named slots vary. The native image model receives the actual photos in role order. */
    public static function render(array $row, array $values, array $ids, string $brief): string
    {
        $defaults = array_column($row['variables'], 'default', 'key');
        $fields = array_replace($defaults, array_intersect_key($values, $defaults));
        $tokens = [];
        foreach ($fields as $key => $value) $tokens['{{'.$key.'}}'] = $value;
        $display = strtr($row['brief'], $tokens);
        if ($ids[0] !== 'template' || !empty($row['reference_file_id'])) {
            $tokens['{{product}}'] = 'the handheld product in reference image 1';
            $tokens['{{product_view}}'] = 'its identifying side as shown in reference image 1';
            $tokens['{{product_details}}'] = 'its actual shape, finish and visible markings';
        }
        if ($ids[1] !== 'template:model' || !empty($row['model_reference_file_id'])) {
            $tokens['{{person}}'] = 'the person in reference image 2 (matching their facial features, skin tone and hairstyle)';
            $tokens['{{possessive}}'] = 'their';
        }
        $brand = $fields['top_brand'] ?? '';
        if ($brand === self::FALLBACKS['top_brand'] || $brand === '') {
            $tokens['{{top_brand}} logo in clean white badge at top center'] = $brand === ''
                ? 'keep the top center free of brand text'
                : 'place only the legible brand mark from reference image 1 in a clean white badge at top center, omitting the badge if no brand is legible';
        }
        $title = $fields['bottom_title'] ?? '';
        $tagline = $fields['bottom_tagline'] ?? '';
        if ($tagline === self::FALLBACKS['bottom_tagline']) $tagline = '';
        $copy = array_filter([$title,$tagline], static fn(string $line): bool => $line !== '');
        $caption = $copy ? "bold white text at bottom reads '".implode(' — ', $copy)."'" : 'leave the bottom free of text';
        if ($title === self::FALLBACKS['bottom_title']) {
            $caption = 'use the product name legible in reference image 1 as the bold white bottom title, omitting that title if no name is legible';
            if ($tagline !== '') $caption .= ", with the exact white subtitle '".$tagline."'";
        }
        $tokens["bold white text at bottom reads '{{bottom_title}} — {{bottom_tagline}}'"] = $caption;
        $prompt = strtr($row['story'], $tokens);
        if (count($ids) > 2) $prompt .= "\nAdditional images only clarify the selected product or person. Reference images 1 and 2 determine their identities.";
        if ($brief !== '' && trim($brief) !== trim($display)) $prompt .= "\n".$brief;
        return $prompt;
    }
}
