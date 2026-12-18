<?php

namespace app\common\service\wechat;

/**
 * Lightweight, non-blocking event bridge from business terminal hooks to MnpSubscribeService.
 * All methods catch Throwable so notification failures never disturb payments, refunds, or AI tasks.
 */
final class MnpSubscribeEventHook
{
    public static function onRechargePaid(int $tenantId, int $userId, string $orderSn, float $amount, float $points): void
    {
        try {
            $unit = MnpSubscribeService::formatPoints($tenantId, $points);
            MnpSubscribeService::enqueue($tenantId, $userId, MnpSubscribeSceneCatalog::SCENE_PAY_SUCCESS, 'recharge', $orderSn, [
                'order_sn' => $orderSn,
                'goods_name' => '充值' . $unit,
                'pay_amount' => '¥' . number_format($amount, 2, '.', ''),
                'pay_time' => date('Y年m月d日 H:i'),
                'remark' => $unit . '已到账，快去体验吧',
            ]);
        } catch (\Throwable) {
        }
    }

    public static function onMembershipPaid(int $tenantId, int $userId, string $orderSn, string $planName, float $amount, int $expireTime = 0): void
    {
        try {
            $remark = $expireTime > 0
                ? ('会员已开通，有效期至' . date('Y-m-d', $expireTime))
                : '会员权益已生效，感谢支持';
            MnpSubscribeService::enqueue($tenantId, $userId, MnpSubscribeSceneCatalog::SCENE_PAY_SUCCESS, 'membership', $orderSn, [
                'order_sn' => $orderSn,
                'goods_name' => $planName !== '' ? $planName : '会员套餐',
                'pay_amount' => '¥' . number_format($amount, 2, '.', ''),
                'pay_time' => date('Y年m月d日 H:i'),
                'remark' => $remark,
            ], '/packages/pages/membership/membership');
        } catch (\Throwable) {
        }
    }

    public static function onRefundResult(int $tenantId, int $userId, string $orderSn, float $refundAmount, bool $success, string $remark = ''): void
    {
        try {
            MnpSubscribeService::enqueue($tenantId, $userId, MnpSubscribeSceneCatalog::SCENE_REFUND_RESULT, 'refund', $orderSn . ':' . ($success ? 'ok' : 'fail'), [
                'order_sn' => $orderSn,
                'refund_amount' => '¥' . number_format($refundAmount, 2, '.', ''),
                'refund_status' => $success ? '退款成功' : '退款失败',
                'refund_time' => date('Y年m月d日 H:i'),
                'remark' => $remark !== '' ? $remark : ($success ? '款项将原路退回您的账户' : '退款处理失败，请联系客服核对'),
            ]);
        } catch (\Throwable) {
        }
    }

    public static function onAiTaskTerminal(array $consumption, string $businessTable = ''): void
    {
        try {
            $tenantId = (int)($consumption['tenant_id'] ?? 0);
            $userId = (int)($consumption['user_id'] ?? 0);
            $consumptionId = (int)($consumption['id'] ?? 0);
            if ($tenantId <= 0 || $userId <= 0 || $consumptionId <= 0) {
                return;
            }
            $runStatus = strtolower(trim((string)($consumption['run_status'] ?? '')));
            $isSuccess = in_array($runStatus, ['success', 'succeeded', 'completed', 'complete', 'done', 'finished'], true);
            $isFailed = in_array($runStatus, ['failed', 'fail', 'error', 'cancelled', 'canceled', 'timeout'], true);
            if (!$isSuccess && !$isFailed) {
                return;
            }

            $appCode = trim((string)($consumption['app_code'] ?? ''));
            $taskName = self::taskTitleByApp($appCode, $businessTable);
            $page = self::taskPageByApp($appCode, $businessTable, $isSuccess);

            if ($isSuccess) {
                MnpSubscribeService::enqueue($tenantId, $userId, MnpSubscribeSceneCatalog::SCENE_AI_TASK_SUCCESS, 'ai_task', (string)$consumptionId, [
                    'task_name' => $taskName,
                    'task_status' => '已完成',
                    'finish_time' => date('Y年m月d日 H:i'),
                    'remark' => '作品已生成，点击立即查看下载',
                ], $page);
            } else {
                $reason = trim((string)($consumption['error_msg'] ?? $consumption['fail_reason'] ?? ''));
                MnpSubscribeService::enqueue($tenantId, $userId, MnpSubscribeSceneCatalog::SCENE_AI_TASK_FAILED, 'ai_task', (string)$consumptionId, [
                    'task_name' => $taskName,
                    'task_status' => '生成失败',
                    'fail_reason' => $reason !== '' ? $reason : '任务执行异常，已退回预扣额度',
                    'finish_time' => date('Y年m月d日 H:i'),
                ], $page);
            }
        } catch (\Throwable) {
        }
    }

    public static function onWithdrawalReviewed(int $tenantId, int $userId, string $sn, float $amount, string $action, string $reason = ''): void
    {
        try {
            $statusMap = [
                'approve' => '审核通过',
                'paid' => '已打款',
                'reject' => '已驳回',
                'failed' => '打款失败',
            ];
            $remarkMap = [
                'approve' => '您的提现已审核通过，等待打款',
                'paid' => '提现款项已打款，请注意查收',
                'reject' => $reason !== '' ? $reason : '提现申请已驳回，佣金已退回余额',
                'failed' => $reason !== '' ? $reason : '打款失败，佣金已退回余额',
            ];
            MnpSubscribeService::enqueue($tenantId, $userId, MnpSubscribeSceneCatalog::SCENE_WITHDRAW_AUDIT, 'withdrawal', $sn . ':' . $action, [
                'withdraw_amount' => '¥' . number_format($amount, 2, '.', ''),
                'audit_status' => $statusMap[$action] ?? '已更新',
                'audit_time' => date('Y年m月d日 H:i'),
                'remark' => $remarkMap[$action] ?? '提现状态已更新',
            ]);
        } catch (\Throwable) {
        }
    }

    public static function onCommissionSettled(int $tenantId, int $userId, string $bizId, float $amount, string $sourceDesc = '订单分销佣金'): void
    {
        try {
            MnpSubscribeService::enqueue($tenantId, $userId, MnpSubscribeSceneCatalog::SCENE_COMMISSION_SETTLED, 'commission', $bizId, [
                'commission_amount' => '¥' . number_format($amount, 2, '.', ''),
                'source_desc' => $sourceDesc,
                'settle_time' => date('Y年m月d日 H:i'),
                'remark' => '佣金已结算到可提现余额',
            ]);
        } catch (\Throwable) {
        }
    }

    public static function onQuotaLowAlert(int $tenantId, int $userId, string $roundId, float $balance, float $threshold, string $unit = '算力'): void
    {
        try {
            if ($userId <= 0) {
                return;
            }
            MnpSubscribeService::enqueue($tenantId, $userId, MnpSubscribeSceneCatalog::SCENE_QUOTA_LOW_ALERT, 'point_alert', $roundId, [
                'balance' => rtrim(rtrim(number_format($balance, 2, '.', ''), '0'), '.') . $unit,
                'threshold' => rtrim(rtrim(number_format($threshold, 2, '.', ''), '0'), '.') . $unit,
                'alert_time' => date('Y年m月d日 H:i'),
                'remark' => '您的' . $unit . '余额偏低，请及时补充',
            ]);
        } catch (\Throwable) {
        }
    }

    private static function taskTitleByApp(string $appCode, string $businessTable): string
    {
        $map = [
            'aigc_image' => 'AI图像生成',
            'aigc_video' => 'AI视频生成',
            'aigc_music' => 'AI音乐生成',
            'aigc_music_cover' => 'AI音乐翻唱',
            'aigc_digital_human' => '数字人视频',
            'aigc_pic_lipsync' => '图片对口型',
            'image_human' => '图像数字人',
            'aigc_motion_sync' => '动作同步视频',
            'aigc_animate_replace' => '视频人物替换',
            'aigc_store_visit' => '探店视频生成',
            'aigc_story_commerce' => '剧情带货视频',
            'aigc_product_video' => '商品视频生成',
            'aigc_short_drama' => 'AI短剧制作',
            'aigc_watermark_removal' => '视频去水印',
        ];
        if (isset($map[$appCode])) {
            return $map[$appCode];
        }
        if (str_contains($businessTable, 'image')) {
            return 'AI图像生成';
        }
        if (str_contains($businessTable, 'video')) {
            return 'AI视频生成';
        }
        if (str_contains($businessTable, 'music')) {
            return 'AI音乐生成';
        }
        if (str_contains($businessTable, 'digital_human')) {
            return '数字人视频';
        }
        return 'AI创作任务';
    }

    private static function taskPageByApp(string $appCode, string $businessTable, bool $isSuccess): string
    {
        return match ($appCode) {
            'aigc_image' => $isSuccess ? '/apps/aigc_image/pages/results/results' : '/apps/aigc_image/pages/tasks/tasks',
            'aigc_video' => $isSuccess ? '/apps/aigc_video/pages/results/results' : '/apps/aigc_video/pages/tasks/tasks',
            'aigc_music_cover' => '/apps/aigc_music_cover/pages/tasks/tasks',
            'aigc_digital_human' => $isSuccess ? '/apps/aigc_digital_human/pages/results/results' : '/apps/aigc_digital_human/pages/tasks/tasks',
            'aigc_pic_lipsync' => '/apps/aigc_pic_lipsync/pages/tasks/tasks',
            'image_human' => $isSuccess ? '/apps/image_human/pages/results/results' : '/apps/image_human/pages/tasks/tasks',
            'aigc_motion_sync' => '/apps/aigc_motion_sync/pages/tasks/index',
            'aigc_animate_replace' => '/apps/aigc_animate_replace/pages/tasks/index',
            'aigc_store_visit' => '/apps/aigc_store_visit/pages/tasks/index',
            'aigc_story_commerce' => '/apps/aigc_story_commerce/pages/tasks/index',
            'aigc_product_video' => '/apps/aigc_product_video/pages/tasks/index',
            default => '/packages/pages/asset_center/index',
        };
    }
}
