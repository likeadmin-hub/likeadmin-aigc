<?php
declare(strict_types=1);

namespace app\common\service\case_gallery;

use InvalidArgumentException;

final class GarmentTryOnRecipe
{
    public const ID = 'pink-dress-try-on';
    public const UNBOXING_ID = 'garment-unboxing-try-on';
    public const IDS = [self::ID, self::UNBOXING_ID];
    public const ACTION_FIELD = '只看商品图，按展示衣物时双手抓握的结构选一项。抹胸填 strapless，细肩带填 straps，有肩线的上衣、外套或连衣裙填 shoulders，单独裤装或半裙填 waistband，成套服装填 set。非衣物或主体不清填 unknown。';
    public const POCKET_FIELD = '服装图中清楚可见可插手的侧兜才填 pockets，未显示或看不清填 unknown。不要把印花、接缝或装饰当成口袋。';

    public static function displayAction(string $shape, bool $submit): string
    {
        return match ($shape) {
            'strapless' => '双手轻捏衣物上沿两端，在胸前完整展开正面。',
            'straps' => '双手各持一侧肩带，将完整衣物垂直展开。',
            'shoulders' => '双手托住左右肩线，在胸前展开衣物的正面。',
            'waistband' => '双手握住腰头两端，提起衣物，让下缘自然垂下。',
            'set' => '在胸前依次展开套装各件，用同一组衣物完成后面的试穿。',
            default => $submit ? throw new InvalidArgumentException('请提供能看清款式的服装商品图') : '',
        };
    }

    /** Preserve each original spoken claim only while its corresponding feature is confirmed. */
    public static function dialogue(string $story, string $features): string
    {
        $points = preg_split('/[、，,；;。\n]+/u', trim($features), -1, PREG_SPLIT_NO_EMPTY);
        $points = array_map('trim', $points);
        $opening = '先直接上身试一下，给你们看看正面';
        $custom = array_diff($points, ['版型舒适', '活动自在', '大幅动作版型不乱', '不添加', '']);
        foreach ($custom as $point) {
            if (mb_strlen($point) <= 13) {
                $opening = '先直接上身试一下，'.$point;
                break;
            }
        }
        $lines = [];
        if ($custom || !in_array('版型舒适', $points, true)) {
            $lines['“先直接上身试一下，这个版型看起来还挺舒服的”'] = '“'.$opening.'”';
        }
        if (!in_array('活动自在', $points, true)) {
            $lines['“蹲下来也不卡”'] = '“蹲下看看”';
            $lines['“活动起来比较自在”'] = '“再看看侧面”';
        }
        if (!in_array('大幅动作版型不乱', $points, true)) {
            $lines['“转一圈抬抬手，版型基本不会乱”'] = '“转一圈，再抬手给你看看”';
        }
        if (!in_array('版型舒适', $points, true)) {
            $lines['“上身之后比想象中更显版型”'] = '“正面和背面都给你看看”';
            $lines['“想要好穿又好看的，真的可以试试它”'] = '“喜欢这个样子的，可以试试它”';
        }
        return strtr($story, $lines);
    }
}
