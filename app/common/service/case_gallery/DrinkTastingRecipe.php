<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class DrinkTastingRecipe
{
    public const ID = 'kitchen-drink-tasting';
    public const ACTION_FIELD = '只看饮品图可识别的饮用结构，易拉罐填 pull_tab，旋盖饮料瓶填 screw_cap，吸管饮品填 straw，敞口饮品填 open_cup。非饮品或结构无法判断填 unknown。';
    public const SURFACE_FIELD = '饮品容器外表肉眼可见冷凝水珠才填 condensation；未显示或不清楚填 dry。不要把印刷图案当成水珠。';

    public static function drink(string $opening, bool $submit): string
    {
        return match ($opening) {
            'pull_tab' => '右手持罐，左手拉开拉环，从原有饮口喝一口。',
            'screw_cap' => '右手持瓶，左手拧开瓶盖，从原有瓶口喝一口。',
            'straw' => '右手持饮品，用包装原有的吸管喝一口。',
            'open_cup' => '右手稳稳端起杯子，从敞开的杯沿喝一口。',
            default => $submit ? throw new InvalidArgumentException('请提供能看清饮品容器或开口结构的商品图') : '右手举起饮品喝一口。',
        };
    }

    public static function surface(string $finish): string
    {
        return $finish === 'condensation'
            ? '包装上的细小冷凝水珠清楚可见，三个镜头保持一致。'
            : '三个镜头保持包装本身的表面纹理和干净高光。';
    }
}
