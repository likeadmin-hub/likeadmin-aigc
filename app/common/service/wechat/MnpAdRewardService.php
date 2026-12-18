<?php

namespace app\common\service\wechat;

use app\common\service\point\UserPointService;
use app\common\service\PointUnitService;
use app\common\service\SubmitLockService;
use think\facade\Db;

/**
 * Anti-fraud ticket lifecycle for WeChat Mini Program Rewarded Video Ad point grants.
 * Supports flexible global + per-widget reward configuration.
 */
final class MnpAdRewardService
{
    public const STATUS_PREPARED = 0;
    public const STATUS_CLAIMED = 1;
    public const STATUS_EXPIRED = 2;

    private const TICKET_TTL_SECONDS = 300;

    public static function status(int $tenantId, int $userId, ?float $overridePoints = null): array
    {
        MnpSchemaService::ensureTables();
        $cfg = MnpAdConfigService::getConfig($tenantId);
        $rewardCfg = $cfg['rewarded_video'];
        $enabled = (int)$cfg['enabled'] === 1
            && (int)$rewardCfg['enabled'] === 1
            && (int)$rewardCfg['grant_points_enabled'] === 1;

        $rewardPoints = self::effectiveRewardPoints($rewardCfg, $overridePoints);
        $dailyLimit = (int)$rewardCfg['daily_limit'];
        $cooldownSeconds = (int)$rewardCfg['cooldown_seconds'];

        $todayStart = strtotime(date('Y-m-d 00:00:00'));
        $todayCount = 0;
        $lastClaimTime = 0;
        if ($userId > 0) {
            $todayCount = (int)Db::name('tenant_mnp_ad_reward_log')
                ->where([
                    'tenant_id' => $tenantId,
                    'user_id' => $userId,
                    'status' => self::STATUS_CLAIMED,
                ])
                ->where('claim_time', '>=', $todayStart)
                ->count();
            $lastClaimTime = (int)Db::name('tenant_mnp_ad_reward_log')
                ->where([
                    'tenant_id' => $tenantId,
                    'user_id' => $userId,
                    'status' => self::STATUS_CLAIMED,
                ])
                ->order('claim_time desc')
                ->value('claim_time');
        }

        $remainTimes = $dailyLimit > 0 ? max(0, $dailyLimit - $todayCount) : -1;
        $cooldownRemain = ($cooldownSeconds > 0 && $lastClaimTime > 0)
            ? max(0, ($lastClaimTime + $cooldownSeconds) - time())
            : 0;

        return [
            'enabled' => ($enabled && $rewardPoints > 0) ? 1 : 0,
            'reward_points' => $rewardPoints,
            'point_unit' => PointUnitService::unit(),
            'daily_limit' => $dailyLimit,
            'today_count' => $todayCount,
            'remain_times' => $remainTimes,
            'cooldown_seconds' => $cooldownSeconds,
            'cooldown_remain' => $cooldownRemain,
            'min_watch_seconds' => (int)$rewardCfg['min_watch_seconds'],
            'tip_text' => (string)$rewardCfg['tip_text'],
        ];
    }

    public static function prepare(
        int $tenantId,
        int $userId,
        string $adUnitId = '',
        string $slotKey = '',
        ?float $overridePoints = null,
        string $clientIp = ''
    ): array {
        MnpSchemaService::ensureTables();
        if ($userId <= 0) {
            throw new \RuntimeException('请先登录后再领取观看奖励');
        }
        $cfg = MnpAdConfigService::getConfig($tenantId);
        $rewardCfg = $cfg['rewarded_video'];
        if (!(int)$cfg['enabled'] || !(int)$rewardCfg['enabled'] || !(int)$rewardCfg['grant_points_enabled']) {
            throw new \RuntimeException('当前暂未开启激励视频奖励');
        }

        $rewardPoints = self::effectiveRewardPoints($rewardCfg, $overridePoints);
        if ($rewardPoints <= 0) {
            throw new \RuntimeException('奖励额度配置无效');
        }

        $resolvedUnitId = trim($adUnitId);
        if ($resolvedUnitId === '') {
            $resolvedUnitId = MnpAdConfigService::resolveUnitId($cfg, $slotKey ?: (string)$rewardCfg['slot_key'], (string)$rewardCfg['unit_id']);
        }
        if ($resolvedUnitId === '') {
            throw new \RuntimeException('未配置有效的激励视频广告位 ID');
        }

        $st = self::status($tenantId, $userId, $overridePoints);
        if ($st['daily_limit'] > 0 && $st['remain_times'] <= 0) {
            throw new \RuntimeException('今日领取次数已达上限（' . $st['daily_limit'] . '次），请明天再来');
        }
        if ($st['cooldown_remain'] > 0) {
            throw new \RuntimeException('操作过快，请 ' . $st['cooldown_remain'] . ' 秒后再试');
        }

        $now = time();
        $ticket = bin2hex(random_bytes(16));
        Db::name('tenant_mnp_ad_reward_log')->insert([
            'tenant_id' => $tenantId,
            'user_id' => $userId,
            'ad_unit_id' => mb_substr($resolvedUnitId, 0, 128, 'UTF-8'),
            'slot_key' => mb_substr($slotKey, 0, 64, 'UTF-8'),
            'ticket' => $ticket,
            'reward_points' => number_format($rewardPoints, 2, '.', ''),
            'status' => self::STATUS_PREPARED,
            'prepare_time' => $now,
            'claim_time' => 0,
            'watch_seconds' => 0,
            'client_ip' => mb_substr($clientIp, 0, 64, 'UTF-8'),
            'remark' => '',
            'create_time' => $now,
            'update_time' => $now,
        ]);

        return [
            'ticket' => $ticket,
            'reward_points' => $rewardPoints,
            'point_unit' => PointUnitService::unit(),
            'min_watch_seconds' => (int)$rewardCfg['min_watch_seconds'],
            'expires_in' => self::TICKET_TTL_SECONDS,
        ];
    }

    public static function claim(int $tenantId, int $userId, string $ticket, string $clientIp = ''): array
    {
        MnpSchemaService::ensureTables();
        $ticket = trim($ticket);
        if ($userId <= 0 || $ticket === '') {
            throw new \InvalidArgumentException('无效的奖励凭证');
        }

        $lock = SubmitLockService::acquire('mnp.ad.reward.' . $tenantId . '.' . $userId, $tenantId, $userId, true);
        try {
            $cfg = MnpAdConfigService::getConfig($tenantId);
            $rewardCfg = $cfg['rewarded_video'];
            if (!(int)$cfg['enabled'] || !(int)$rewardCfg['enabled'] || !(int)$rewardCfg['grant_points_enabled']) {
                throw new \RuntimeException('当前暂未开启激励视频奖励');
            }

            $now = time();
            return Db::transaction(static function () use ($tenantId, $userId, $ticket, $rewardCfg, $now, $clientIp): array {
                $row = Db::name('tenant_mnp_ad_reward_log')
                    ->where(['tenant_id' => $tenantId, 'user_id' => $userId, 'ticket' => $ticket])
                    ->lock(true)
                    ->find();
                if (!$row) {
                    throw new \RuntimeException('奖励凭证不存在或已失效');
                }
                if ((int)$row['status'] === self::STATUS_CLAIMED) {
                    throw new \RuntimeException('该次激励视频奖励已领取，请勿重复提交');
                }
                if ((int)$row['status'] !== self::STATUS_PREPARED) {
                    throw new \RuntimeException('奖励凭证已过期，请重新观看');
                }

                $watchSeconds = max(0, $now - (int)$row['prepare_time']);
                if ($watchSeconds > self::TICKET_TTL_SECONDS) {
                    Db::name('tenant_mnp_ad_reward_log')->where('id', (int)$row['id'])->update([
                        'status' => self::STATUS_EXPIRED,
                        'remark' => '票据超时失效',
                        'update_time' => $now,
                    ]);
                    throw new \RuntimeException('奖励凭证已超时，请重新观看视频');
                }

                $minWatch = (int)$rewardCfg['min_watch_seconds'];
                if ($minWatch > 0 && $watchSeconds < $minWatch) {
                    throw new \RuntimeException('视频观看时长不足，请完整观看后再领取奖励');
                }

                // Re-verify daily limit and cooldown atomically inside transaction
                $dailyLimit = (int)$rewardCfg['daily_limit'];
                $todayStart = strtotime(date('Y-m-d 00:00:00', $now));
                $todayCount = (int)Db::name('tenant_mnp_ad_reward_log')
                    ->where([
                        'tenant_id' => $tenantId,
                        'user_id' => $userId,
                        'status' => self::STATUS_CLAIMED,
                    ])
                    ->where('claim_time', '>=', $todayStart)
                    ->count();
                if ($dailyLimit > 0 && $todayCount >= $dailyLimit) {
                    throw new \RuntimeException('今日领取次数已达上限（' . $dailyLimit . '次）');
                }

                $cooldownSeconds = (int)$rewardCfg['cooldown_seconds'];
                if ($cooldownSeconds > 0) {
                    $lastClaim = (int)Db::name('tenant_mnp_ad_reward_log')
                        ->where([
                            'tenant_id' => $tenantId,
                            'user_id' => $userId,
                            'status' => self::STATUS_CLAIMED,
                        ])
                        ->order('claim_time desc')
                        ->value('claim_time');
                    if ($lastClaim > 0 && ($now - $lastClaim) < $cooldownSeconds) {
                        $wait = $cooldownSeconds - ($now - $lastClaim);
                        throw new \RuntimeException('领取冷却中，请 ' . $wait . ' 秒后再试');
                    }
                }

                $points = round((float)$row['reward_points'], 2);
                $unit = PointUnitService::unit();
                $sourceSn = 'mnp_ad:' . $ticket;
                $newBalance = UserPointService::grantRewardAdPoints(
                    $tenantId,
                    $userId,
                    $points,
                    $sourceSn,
                    '观看小程序激励视频奖励' . $unit,
                    ['ad_unit_id' => (string)$row['ad_unit_id'], 'slot_key' => (string)$row['slot_key']]
                );

                Db::name('tenant_mnp_ad_reward_log')->where('id', (int)$row['id'])->update([
                    'status' => self::STATUS_CLAIMED,
                    'claim_time' => $now,
                    'watch_seconds' => $watchSeconds,
                    'client_ip' => $clientIp !== '' ? mb_substr($clientIp, 0, 64, 'UTF-8') : (string)$row['client_ip'],
                    'remark' => '已发放 ' . $points . $unit,
                    'update_time' => $now,
                ]);

                $nextToday = $todayCount + 1;
                return [
                    'reward_points' => $points,
                    'point_unit' => $unit,
                    'user_money' => $newBalance,
                    'today_count' => $nextToday,
                    'remain_times' => $dailyLimit > 0 ? max(0, $dailyLimit - $nextToday) : -1,
                ];
            });
        } finally {
            SubmitLockService::release($lock);
        }
    }

    public static function logs(int $tenantId, array $filters = []): array
    {
        MnpSchemaService::ensureTables();
        $page = max(1, (int)($filters['page_no'] ?? $filters['page'] ?? 1));
        $size = max(1, min(100, (int)($filters['page_size'] ?? $filters['size'] ?? 20)));

        $query = Db::name('tenant_mnp_ad_reward_log')->alias('l')
            ->leftJoin('user u', 'u.id = l.user_id')
            ->where('l.tenant_id', $tenantId);
        if (isset($filters['status']) && $filters['status'] !== '' && $filters['status'] !== null) {
            $query->where('l.status', (int)$filters['status']);
        }
        $count = (int)(clone $query)->count();
        $lists = $query
            ->field('l.*, u.nickname, u.sn as user_sn')
            ->order('l.id desc')
            ->page($page, $size)
            ->select()
            ->toArray();

        $todayStart = strtotime(date('Y-m-d 00:00:00'));
        $todayClaimed = (int)Db::name('tenant_mnp_ad_reward_log')
            ->where(['tenant_id' => $tenantId, 'status' => self::STATUS_CLAIMED])
            ->where('claim_time', '>=', $todayStart)
            ->count();
        $todayPoints = (float)Db::name('tenant_mnp_ad_reward_log')
            ->where(['tenant_id' => $tenantId, 'status' => self::STATUS_CLAIMED])
            ->where('claim_time', '>=', $todayStart)
            ->sum('reward_points');
        $totalPoints = (float)Db::name('tenant_mnp_ad_reward_log')
            ->where(['tenant_id' => $tenantId, 'status' => self::STATUS_CLAIMED])
            ->sum('reward_points');

        return [
            'lists' => $lists,
            'count' => $count,
            'page_no' => $page,
            'page_size' => $size,
            'summary' => [
                'today_claimed_count' => $todayClaimed,
                'today_reward_points' => round($todayPoints, 2),
                'total_reward_points' => round($totalPoints, 2),
                'point_unit' => PointUnitService::unit(),
            ],
        ];
    }

    private static function effectiveRewardPoints(array $rewardCfg, ?float $overridePoints): float
    {
        $base = round(max(0.0, (float)($rewardCfg['reward_points'] ?? 0)), 2);
        if ($overridePoints !== null && $overridePoints > 0 && (int)($rewardCfg['allow_widget_override'] ?? 0) === 1) {
            // Cap widget override at reasonable upper bound (10x global or 10000) to prevent abuse
            $cap = max($base > 0 ? $base * 10 : 1000.0, 1000.0);
            return round(min($cap, $overridePoints), 2);
        }
        return $base;
    }
}
