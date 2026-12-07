<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class SnackBagRecipe
{
    public const ID = 'giant-snack-bag-burst';
    private const FIELD = 'burst_contents';

    public static function visionPlan(array $row, array $ids, array $roles, bool $enhance): array
    {
        if ($ids === ['template'] && empty($row['reference_file_id']) && !$enhance) return [[], []];
        return [[self::FIELD => '只描述主商品内可确认的独立零食（种类、可见形状、颜色、表面质地）。同款补图能明确展示实物时可补全。仅有口味名称、装饰插画、场景道具，或资料冲突时不推断内馅、配料或具体外观，无法确定内容物填 null。'], $roles];
    }

    public static function contents(array $row, array $values, array $parts, array $facts, bool $replaced, bool $submit): array
    {
        if (!str_contains($row['story'], '{{burst_contents}}')) return $values;
        $default = array_column($row['variables'], 'default', 'key')[self::FIELD];
        $fallback = $row['product_replacement_fallbacks'][self::FIELD] ?? '';
        $edited = trim((string)($values[self::FIELD] ?? ''));
        // The editor serializes an explicitly edited chip as literal text.
        $manual = $edited !== '' && $edited !== $fallback && in_array($edited, $parts, true);
        $contents = $manual ? $edited : trim((string)($facts[self::FIELD] ?? ''));
        if ($contents === $fallback) $contents = '';
        if ($contents === '' && !$replaced) $contents = $default;
        if ($submit && $contents === '') {
            throw new InvalidArgumentException('请填写喷涌内容物，或补充一张能看清同款零食的实物图');
        }
        $values[self::FIELD] = $contents ?: $fallback;
        return $values;
    }
}
