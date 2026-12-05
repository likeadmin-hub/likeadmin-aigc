<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

final class FrostedProductPhotoRecipe
{
    public const ID = 'frosted-glass-floating-product';
    private const LEGACY_STORY_HASH = '165a40c89c38fa023cb93b70a727e5b86dcc2f95f72b15d539c67643e21ff71b';
    private const LEGACY_BRIEF = '用我的商品图制作一张悬浮海报。商品清晰居中，白色背景留出空间，两只手在后方的磨砂玻璃后若隐若现。';

    public static function upgrade(array $row, array $default): array
    {
        // A site may have saved the old bundled story along with its own media or settings.
        if (hash('sha256', $row['story']) === self::LEGACY_STORY_HASH) {
            $row['story'] = $default['story'];
            if ($row['brief'] === self::LEGACY_BRIEF) $row['brief'] = $default['brief'];
            ++$row['version'];
        }
        if ($row['story'] === $default['story']) $row['allow_prompt_enhancement'] = false;
        return $row;
    }

    public static function render(string $source, string $productNote, int $referenceCount): string
    {
        if ($productNote === '' && $referenceCount <= 1) return $source;

        $recipe = json_decode($source, true, 512, JSON_THROW_ON_ERROR);
        if ($productNote !== '') $recipe['input']['product_identification_notes'] = $productNote;
        if ($referenceCount > 1) {
            $recipe['input']['product_detail_references'] = 'The first image identifies the product. Additional images show details of the same product.';
        }
        return json_encode($recipe, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
