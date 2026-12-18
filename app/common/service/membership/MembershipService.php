<?php

namespace app\common\service\membership;

use app\common\enum\PayEnum;
use app\common\enum\user\AccountLogEnum;
use app\common\logic\AccountLogLogic;
use app\common\model\app\App;
use app\common\model\app\TenantApp;
use app\common\model\membership\MembershipOrder;
use app\common\model\membership\MembershipPlan;
use app\common\model\membership\MembershipPlanApp;
use app\common\model\membership\UserMembership;
use app\common\model\user\User;
use app\common\service\PointUnitService;
use app\common\service\point\UserPointService;
use RuntimeException;
use think\facade\Db;

class MembershipService
{
    private const PERMANENT_EXPIRE_TIME = 4294967295;
    public const EXCLUDED_PLAN_APP_CODES = ['system_default'];
    public const STATUS_ENABLED = 1;
    public const STATUS_DISABLED = 0;
    public const CYCLE_PACKAGE = 'package';
    public const CYCLE_MONTHLY = 'monthly';
    public const CYCLE_YEARLY = 'yearly';
    public const ORDER_UNPAID = 0;
    public const ORDER_PAID = 1;
    public const MEMBER_ACTIVE = 'active';
    public const MEMBER_EXPIRED = 'expired';
    public const MEMBER_NONE = 'none';
    public const FREE_PLAN_BLOCKED = '付费会员有效期内不可订阅免费套餐';

    public static function grantDefaultFreeMembership(int $tenantId, int $userId): void
    {
        if ($tenantId <= 0 || $userId <= 0) {
            return;
        }

        Db::transaction(function () use ($tenantId, $userId) {
            // Lock the user so concurrent login and registration requests cannot
            // create two memberships for the same account.
            $user = User::where(['tenant_id' => $tenantId, 'id' => $userId])
                ->lock(true)->findOrEmpty();
            if ($user->isEmpty()) {
                return;
            }
            $existing = UserMembership::where(['tenant_id' => $tenantId, 'user_id' => $userId])
                ->findOrEmpty();
            if (!$existing->isEmpty()) {
                return;
            }
            $plan = MembershipPlan::where([
                'tenant_id' => $tenantId,
                'name' => '免费会员',
                'status' => self::STATUS_ENABLED,
            ])->whereNull('delete_time')->order('id', 'asc')->findOrEmpty();
            if ($plan->isEmpty() || (float)$plan['monthly_price'] > 0 || (float)$plan['yearly_price'] > 0) {
                return;
            }

            $appCodes = MembershipPlanApp::where([
                'tenant_id' => $tenantId,
                'plan_id' => (int)$plan['id'],
            ])->column('app_code');
            $now = time();
            UserMembership::create([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'plan_id' => (int)$plan['id'],
                'plan_name' => (string)$plan['name'],
                'app_codes' => array_values(array_unique($appCodes)),
                'features' => (array)($plan['features'] ?? []),
                'start_time' => $now,
                'expire_time' => self::PERMANENT_EXPIRE_TIME,
                'status' => self::STATUS_ENABLED,
                'source_order_sn' => 'register_free_' . $tenantId . '_' . $userId,
                'create_time' => $now,
                'update_time' => $now,
            ]);
        });
    }

    public static function plans(int $tenantId, bool $onlyEnabled = true): array
    {
        $query = MembershipPlan::where('tenant_id', $tenantId)->order(['sort' => 'desc', 'id' => 'asc']);
        if ($onlyEnabled) {
            $query->where('status', self::STATUS_ENABLED);
        }
        $plans = $query->select()->toArray();
        return self::attachPlanApps($plans);
    }

    public static function detail(int $tenantId, int $planId): array
    {
        $plan = MembershipPlan::where(['tenant_id' => $tenantId, 'id' => $planId])->findOrEmpty();
        if ($plan->isEmpty()) {
            return [];
        }
        $plans = self::attachPlanApps([$plan->toArray()]);
        return $plans[0] ?? [];
    }

    public static function savePlan(int $tenantId, array $params): MembershipPlan
    {
        $name = trim((string)($params['name'] ?? ''));
        if ($name === '') {
            throw new RuntimeException('请输入套餐名称');
        }
        $features = $params['features'] ?? [];
        if (is_string($features)) {
            $features = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $features))));
        }
        if (!is_array($features)) {
            $features = [];
        }
        $durationMonths = max(1, (int)($params['duration_months'] ?? 1));
        $monthlyPrice = (float)($params['monthly_price'] ?? $params['price'] ?? 0);
        $yearlyPrice = (float)($params['yearly_price'] ?? $monthlyPrice);
        if ($monthlyPrice < 0 || $yearlyPrice < 0) {
            throw new RuntimeException('套餐价格不能小于0');
        }

        foreach (['monthly', 'yearly'] as $priceCycle) {
            $regular = $priceCycle === 'monthly' ? $monthlyPrice : $yearlyPrice;
            $market = \app\common\service\promotion\PackagePromotionPolicy::cents($params[$priceCycle . '_market_price'] ?? $params['market_price'] ?? '0');
            if ($market > 0 && $market < \app\common\service\promotion\PackagePromotionPolicy::cents($regular)) throw new RuntimeException('划线原价不能低于常规售价');
        }
        $data = [
            'tenant_id' => $tenantId,
            'name' => $name,
            'description' => trim((string)($params['description'] ?? '')),
            'duration_months' => $durationMonths,
            'monthly_price' => self::formatAmount($monthlyPrice),
            'yearly_price' => self::formatAmount($yearlyPrice),
            'monthly_market_price' => self::formatAmount((float)($params['monthly_market_price'] ?? $params['market_price'] ?? 0)),
            'yearly_market_price' => self::formatAmount((float)($params['yearly_market_price'] ?? $params['monthly_market_price'] ?? $params['market_price'] ?? 0)),
            'monthly_bonus_points' => self::formatAmount((float)($params['monthly_bonus_points'] ?? $params['bonus_points'] ?? 0)),
            'yearly_bonus_points' => self::formatAmount((float)($params['yearly_bonus_points'] ?? $params['monthly_bonus_points'] ?? $params['bonus_points'] ?? 0)),
            'features' => array_values($features),
            'is_recommend' => (int)($params['is_recommend'] ?? 0) ? 1 : 0,
            'status' => (int)($params['status'] ?? 1) ? self::STATUS_ENABLED : self::STATUS_DISABLED,
            'sort' => (int)($params['sort'] ?? 0),
            'update_time' => time(),
        ];
        $appCodes = array_values(array_filter(array_unique(array_map('strval', (array)($params['app_codes'] ?? [])))));
        self::assertTenantApps($tenantId, $appCodes);

        return Db::transaction(function () use ($tenantId, $params, $data, $appCodes) {
            $id = (int)($params['id'] ?? 0);
            if ($id > 0) {
                $plan = MembershipPlan::where(['tenant_id' => $tenantId, 'id' => $id])->findOrEmpty();
                if ($plan->isEmpty()) {
                    throw new RuntimeException('套餐不存在');
                }
                $plan->save($data);
            } else {
                $data['create_time'] = time();
                $plan = MembershipPlan::create($data);
            }
            \app\common\service\promotion\PackagePromotionService::validateConfiguredPrice($tenantId, 'membership', (int)$plan['id']);
            self::syncPlanApps($tenantId, (int)$plan['id'], $appCodes);
            // Sync active members' app_codes snapshot so existing VIP subscribers immediately receive updated plan apps.
            UserMembership::where([
                'tenant_id' => $tenantId,
                'plan_id' => (int)$plan['id'],
                'status' => self::STATUS_ENABLED,
            ])->where('expire_time', '>', time())->update([
                'plan_name' => $name,
                'app_codes' => json_encode($appCodes, JSON_UNESCAPED_UNICODE),
                'update_time' => time(),
            ]);
            return $plan;
        });
    }

    public static function deletePlan(int $tenantId, int $planId): void
    {
        Db::transaction(function () use ($tenantId, $planId) {
            // Serialize deletion with checkout; orders and purchased rights are immutable snapshots.
            $plan = MembershipPlan::where(['tenant_id' => $tenantId, 'id' => $planId])->lock(true)->findOrEmpty();
            if ($plan->isEmpty()) {
                throw new RuntimeException('套餐不存在');
            }
            $plan->save(['status' => self::STATUS_DISABLED, 'update_time' => time()]);
            $plan->delete();
        });
    }

    public static function tenantOpenedApps(int $tenantId): array
    {
        $rows = TenantApp::alias('ta')
            ->join('app a', 'a.code = ta.app_code')
            ->where('ta.tenant_id', $tenantId)
            ->where('a.status', 'installed')
            ->field('ta.app_code,a.name,a.icon,a.description,ta.shelf_status,ta.enable_status,ta.expire_time')
            ->order('a.sort', 'desc')
            ->select()
            ->toArray();

        return array_values(array_filter($rows, function ($row) {
            return !in_array((string)($row['app_code'] ?? ''), self::EXCLUDED_PLAN_APP_CODES, true);
        }));
    }

    public static function createOrder(int $tenantId, int $userId, int $terminal, int $planId, string $cycle, string $quoteHash = '', string $requestId = ''): array
    {
        return \app\common\service\promotion\PackagePricingService::create(
            $tenantId, $userId, $terminal, 'membership', $planId, $cycle, $quoteHash, $requestId
        );
    }

    public static function handlePaid(string $orderSn, array $extra = []): void
    {
        Db::transaction(function () use ($orderSn, $extra) {
            $order = MembershipOrder::where('order_sn', $orderSn)->lock(true)->findOrEmpty();
            if ($order->isEmpty()) {
                throw new RuntimeException('会员订单不存在');
            }
            if ((int)$order['pay_status'] === PayEnum::ISPAID) {
                return;
            }
            $scope = ['tenant_id' => (int)$order['tenant_id'], 'user_id' => (int)$order['user_id']];
            // Serialize legacy orders, current checkouts and admin grants on the same account.
            User::where(['tenant_id' => $scope['tenant_id'], 'id' => $scope['user_id']])->lock(true)->findOrEmpty();
            $current = UserMembership::where($scope)->lock(true)->findOrEmpty();
            if ((float)$order['order_amount'] === 0.0 && self::hasActivePaidMembership($current->toArray(), true)) {
                throw new RuntimeException(self::FREE_PLAN_BLOCKED);
            }
            \app\common\service\pay\CashCheckoutService::claimReceipt($order->toArray(), 'membership', $orderSn, $extra);
            $snapshot = \app\common\service\promotion\PackagePricingService::snapshot((int)$order['tenant_id'], 'membership', (int)$order['id']);
            if ($snapshot) {
                $rights = json_decode($snapshot['rights'], true, 512, JSON_THROW_ON_ERROR);
                $appCodes = $rights['app_codes'];
                $features = $rights['features'];
                \app\common\service\promotion\PackagePricingService::consume((int)$order['tenant_id'], 'membership', (int)$order['id']);
            } else {
                // Historical orders retain their original delivery contract.
                $plan = MembershipPlan::withTrashed()->where(['tenant_id' => (int)$order['tenant_id'], 'id' => (int)$order['plan_id']])->findOrEmpty();
                if ($plan->isEmpty()) throw new RuntimeException('会员套餐不存在');
                $features = (array)($plan['features'] ?? []);
                $appCodes = MembershipPlanApp::where(['tenant_id' => (int)$order['tenant_id'], 'plan_id' => (int)$order['plan_id']])->column('app_code');
            }
            $beforeExpireTime = $current->isEmpty() ? 0 : (int)$current['expire_time'];
            $afterExpireTime = self::calcExpire($beforeExpireTime, (int)$order['duration_months']);

            $memberData = [
                'tenant_id' => (int)$order['tenant_id'],
                'user_id' => (int)$order['user_id'],
                'plan_id' => (int)$order['plan_id'],
                'plan_name' => (string)$order['plan_name'],
                'app_codes' => array_values($appCodes),
                'features' => $features,
                'start_time' => time(),
                'expire_time' => $afterExpireTime,
                'status' => self::STATUS_ENABLED,
                'source_order_sn' => $orderSn,
                'update_time' => time(),
            ];
            if ($current->isEmpty()) {
                $memberData['create_time'] = time();
                UserMembership::create($memberData);
            } else {
                $current->save($memberData);
            }

            $bonusPoints = (float)$order['bonus_points'];
            if ($bonusPoints > 0) {
                $user = User::where('id', (int)$order['user_id'])->lock(true)->findOrEmpty();
                if (!$user->isEmpty()) {
                    $user->user_money = self::formatAmount((float)$user['user_money'] + $bonusPoints);
                    $user->save();
                    AccountLogLogic::add(
                        (int)$order['user_id'],
                        AccountLogEnum::UM_INC_MEMBERSHIP_BONUS,
                        AccountLogEnum::INC,
                        $bonusPoints,
                        $orderSn,
                        '会员套餐赠送' . \app\common\service\PointUnitService::unit(),
                        ['plan_id' => (int)$order['plan_id'], 'plan_name' => (string)$order['plan_name']]
                    );
                }
            }

            $order->save([
                'before_expire_time' => $beforeExpireTime,
                'after_expire_time' => $afterExpireTime,
                'transaction_id' => (string)($extra['transaction_id'] ?? ''),
                'pay_status' => PayEnum::ISPAID,
                'pay_time' => time(),
                'update_time' => time(),
            ]);
            \app\common\service\distribution\DistributionService::onMembershipPaid($orderSn);
            \app\common\service\wechat\MnpSubscribeEventHook::onMembershipPaid(
                (int)$order['tenant_id'],
                (int)$order['user_id'],
                $orderSn,
                (string)($order['plan_name'] ?? '会员套餐'),
                (float)($order['order_amount'] ?? 0),
                $afterExpireTime
            );
        });
    }

    /**
     * 由租户管理员直接授予用户会员套餐，不创建支付订单。
     *
     * @return array{plan_id:int, plan_name:string, expire_time:int}
     */
    public static function assignPlan(int $tenantId, int $userId, int $planId, array $grant = []): array
    {
        return Db::transaction(function () use ($tenantId, $userId, $planId, $grant) {
            $user = User::where([
                'tenant_id' => $tenantId,
                'id' => $userId,
            ])->lock(true)->findOrEmpty();
            if ($user->isEmpty()) {
                throw new RuntimeException('用户不存在');
            }

            $snapshot = $grant['snapshot'] ?? null;
            $plan = MembershipPlan::where([
                'tenant_id' => $tenantId,
                'id' => $planId,
                'status' => self::STATUS_ENABLED,
            ])->findOrEmpty();
            if (!$snapshot && $plan->isEmpty()) {
                throw new RuntimeException('会员套餐不存在或已下架');
            }

            $appCodes = MembershipPlanApp::where([
                'tenant_id' => $tenantId,
                'plan_id' => $planId,
            ])->column('app_code');
            if ($snapshot) $plan = $snapshot;
            if ($snapshot) $appCodes = (array)($snapshot['app_codes'] ?? []);
            $now = time();
            $durationMonths = max(1, (int)($grant['duration_months'] ?? $plan['duration_months'] ?? 1));
            $expireTime = self::calcExpire($now, $durationMonths);
            $sourceSn = $grant['source_sn'] ?? ('admin_membership_' . $tenantId . '_' . $userId . '_' . $now . '_' . random_int(1000, 9999));

            $membershipData = [
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'plan_id' => $planId,
                'plan_name' => (string)$plan['name'],
                'app_codes' => array_values($appCodes),
                'features' => (array)($plan['features'] ?? []),
                'start_time' => $now,
                'expire_time' => $expireTime,
                'status' => self::STATUS_ENABLED,
                'source_order_sn' => $sourceSn,
                'update_time' => $now,
            ];
            $membership = UserMembership::where([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
            ])->lock(true)->findOrEmpty();
            if (!empty($grant['redeem_card'])) {
                $before = $membership->isEmpty() ? 0 : (int)$membership['expire_time'];
                if (!$membership->isEmpty() && (string)$membership['source_order_sn'] === (string)$sourceSn) {
                    return ['plan_id' => $planId, 'plan_name' => (string)$membership['plan_name'], 'expire_time' => $before];
                }
                $defaultFree = !$membership->isEmpty() && $before >= self::PERMANENT_EXPIRE_TIME
                    && str_starts_with((string)$membership['source_order_sn'], 'register_free_');
                if (!$membership->isEmpty() && (int)$membership['status'] === self::STATUS_ENABLED && $before > $now
                    && !$defaultFree && ($before >= self::PERMANENT_EXPIRE_TIME || (int)$membership['plan_id'] !== $planId)) {
                    throw new \app\common\service\redeem\RedeemCardException('membership_conflict', '当前仍有其他会员套餐权益，请到期后再兑换此会员卡');
                }
                $memberDataBase = !$defaultFree && !$membership->isEmpty() && (int)$membership['status'] === self::STATUS_ENABLED && (int)$membership['plan_id'] === $planId ? $before : $now;
                $expireTime = self::calcExpire($memberDataBase, $durationMonths);
                $membershipData['expire_time'] = $expireTime;
            }
            if ($membership->isEmpty()) {
                $membershipData['create_time'] = $now;
                UserMembership::create($membershipData);
            } else {
                $membership->save($membershipData);
            }

            $bonusPoints = (float)($plan['monthly_bonus_points'] ?? 0);
            if ($bonusPoints > 0) {
                UserPointService::grantMembershipBonus(
                    $userId,
                    $bonusPoints,
                    $sourceSn,
                    (!empty($grant['redeem_card']) ? '卡密会员赠送' : '后台设置会员套餐赠送') . PointUnitService::unit(),
                    ['plan_id' => $planId, 'plan_name' => (string)$plan['name'], 'source' => !empty($grant['redeem_card']) ? 'redeem_card' : 'admin_assign']
                );
            }

            return [
                'plan_id' => $planId,
                'plan_name' => (string)$plan['name'],
                'expire_time' => $expireTime,
            ];
        });
    }

    public static function status(int $tenantId, int $userId): array
    {
        $current = self::currentMembership($tenantId, $userId);
        if (empty($current) && $tenantId > 0 && $userId > 0) {
            // Restore the default entitlement for accounts created before this fix.
            self::grantDefaultFreeMembership($tenantId, $userId);
            $current = self::currentMembership($tenantId, $userId);
        }
        if (empty($current)) {
            return [
                'is_member' => 0,
                'is_active_paid_member' => false,
                'member_status' => self::MEMBER_NONE,
                'member_status_text' => '非会员',
                'member_plan_id' => 0,
                'membership_plan' => '',
                'member_cycle' => '',
                'member_cycle_text' => '',
                'member_expire_time' => 0,
                'member_expire_time_text' => '--',
                'member_apps' => [],
            ];
        }
        $expireTime = (int)$current['expire_time'];
        $isActive = $expireTime > time() && (int)$current['status'] === self::STATUS_ENABLED;
        $cycle = self::membershipOrderCycle($current);
        $memberApps = [];
        if ($isActive) {
            $memberApps = (array)($current['app_codes'] ?? []);
            $planId = (int)($current['plan_id'] ?? 0);
            if ($planId > 0) {
                $livePlan = MembershipPlan::where([
                    'tenant_id' => $tenantId,
                    'id' => $planId,
                    'status' => self::STATUS_ENABLED,
                ])->field('id')->findOrEmpty();
                if (!$livePlan->isEmpty()) {
                    // Use live plan-app bindings so newly added VIP apps apply immediately to active subscribers.
                    // When a plan is deleted or disabled, fall back to the purchased snapshot in user_membership.
                    $memberApps = MembershipPlanApp::where([
                        'tenant_id' => $tenantId,
                        'plan_id' => $planId,
                    ])->column('app_code');
                }
            }
            $memberApps = array_values(array_unique(array_filter(array_map('strval', $memberApps))));
        }
        return [
            'is_member' => $isActive ? 1 : 0,
            'is_active_paid_member' => $isActive && self::hasActivePaidMembership($current),
            'member_status' => $isActive ? self::MEMBER_ACTIVE : self::MEMBER_EXPIRED,
            'member_status_text' => $isActive ? '有效会员' : '会员已过期',
            'member_plan_id' => (int)$current['plan_id'],
            'membership_plan' => (string)$current['plan_name'],
            'member_cycle' => $cycle['cycle'],
            'member_cycle_text' => $cycle['text'],
            'member_expire_time' => $expireTime,
            'member_expire_time_text' => $expireTime > 0 ? date('Y-m-d H:i:s', $expireTime) : '--',
            'member_apps' => $memberApps,
        ];
    }

    public static function appAccess(int $tenantId, int $userId, string $appCode): array
    {
        $needMembership = self::appRequiresMembership($tenantId, $appCode);
        $status = $userId > 0 ? self::status($tenantId, $userId) : self::status($tenantId, 0);
        $allowed = !$needMembership || in_array($appCode, (array)$status['member_apps'], true);
        $available = \app\common\service\app\AppAccessService::tenantCanUse($tenantId, $appCode, false);
        return [
            'available' => $available ? 1 : 0,
            'app_code' => $appCode,
            'need_membership' => $needMembership ? 1 : 0,
            'allowed' => $available && $allowed ? 1 : 0,
            'member_status' => $status['member_status'],
        ];
    }

    public static function appRequiresMembership(int $tenantId, string $appCode): bool
    {
        if ($tenantId <= 0 || $appCode === '') {
            return false;
        }
        return MembershipPlanApp::alias('mpa')
            ->join('membership_plan mp', 'mp.id = mpa.plan_id')
            ->where('mpa.tenant_id', $tenantId)
            ->where('mpa.app_code', $appCode)
            ->where('mp.tenant_id', $tenantId)
            ->where('mp.status', self::STATUS_ENABLED)
            ->whereNull('mp.delete_time')
            ->count() > 0;
    }

    public static function userCanUseApp(int $tenantId, int $userId, string $appCode): bool
    {
        if (!self::appRequiresMembership($tenantId, $appCode)) {
            return true;
        }
        if ($userId <= 0) {
            return false;
        }
        $status = self::status($tenantId, $userId);
        return in_array($appCode, (array)$status['member_apps'], true);
    }

    public static function formatOrder(array $order): array
    {
        $order['pay_time'] = empty($order['pay_time']) ? '' : date('Y-m-d H:i:s', (int)$order['pay_time']);
        $order['before_expire_time_text'] = empty($order['before_expire_time']) ? '无' : date('Y-m-d H:i:s', (int)$order['before_expire_time']);
        $order['after_expire_time_text'] = empty($order['after_expire_time']) ? '无' : date('Y-m-d H:i:s', (int)$order['after_expire_time']);
        if (($order['cycle'] ?? '') === self::CYCLE_PACKAGE) {
            $order['cycle_text'] = (int)($order['duration_months'] ?? 0) > 0 ? (int)$order['duration_months'] . '个月' : '套餐购买';
        } else {
            $order['cycle_text'] = ($order['cycle'] ?? '') === self::CYCLE_YEARLY ? '按年购买' : '按月购买';
        }
        return $order;
    }

    private static function attachPlanApps(array $plans): array
    {
        if (empty($plans)) {
            return [];
        }
        $planIds = array_column($plans, 'id');
        $apps = MembershipPlanApp::whereIn('plan_id', $planIds)->select()->toArray();
        $appNames = App::whereIn('code', array_column($apps, 'app_code') ?: [''])->column('name', 'code');
        $grouped = [];
        foreach ($apps as $app) {
            $grouped[$app['plan_id']][] = [
                'app_code' => $app['app_code'],
                'name' => $appNames[$app['app_code']] ?? $app['app_code'],
            ];
        }
        foreach ($plans as &$plan) {
            $plan['apps'] = $grouped[$plan['id']] ?? [];
            $plan['app_codes'] = array_column($plan['apps'], 'app_code');
        }
        return $plans;
    }

    private static function syncPlanApps(int $tenantId, int $planId, array $appCodes): void
    {
        MembershipPlanApp::where(['tenant_id' => $tenantId, 'plan_id' => $planId])->delete();
        foreach ($appCodes as $appCode) {
            MembershipPlanApp::create([
                'tenant_id' => $tenantId,
                'plan_id' => $planId,
                'app_code' => $appCode,
                'create_time' => time(),
            ]);
        }
    }

    private static function assertTenantApps(int $tenantId, array $appCodes): void
    {
        if (empty($appCodes)) {
            return;
        }
        $opened = array_column(self::tenantOpenedApps($tenantId), 'app_code');
        foreach ($appCodes as $appCode) {
            if (!in_array($appCode, $opened, true)) {
                throw new RuntimeException('只能关联当前租户已开通的应用');
            }
        }
    }

    public static function assertFreePlanPurchasable(int $tenantId, int $userId, bool $lock = false): void
    {
        if (self::hasActivePaidMembership(self::currentMembership($tenantId, $userId, $lock), $lock)) {
            throw new RuntimeException(self::FREE_PLAN_BLOCKED);
        }
    }

    private static function hasActivePaidMembership(array $current, bool $lock = false): bool
    {
        if (!$current || (int)$current['status'] !== self::STATUS_ENABLED || (int)$current['expire_time'] <= time()) {
            return false;
        }
        $source = (string)$current['source_order_sn'];
        if (str_starts_with($source, 'register_free_')) {
            return false;
        }
        if ($source !== '') {
            // Use the settled amount even if the tenant subsequently reprices or removes the plan.
            $amount = MembershipOrder::where([
                'tenant_id' => $current['tenant_id'], 'user_id' => $current['user_id'],
                'order_sn' => $source, 'pay_status' => PayEnum::ISPAID,
            ])->lock($lock)->value('order_amount');
            if ($amount !== null) {
                return (float)$amount > 0;
            }
        }
        // Admin and card grants can have no purchase order. Preserve orphaned active entitlements.
        $plan = MembershipPlan::withTrashed()->where([
            'tenant_id' => $current['tenant_id'], 'id' => $current['plan_id'],
        ])->field('monthly_price,yearly_price')->lock($lock)->findOrEmpty();
        return $plan->isEmpty() || (float)$plan['monthly_price'] > 0 || (float)$plan['yearly_price'] > 0;
    }

    private static function currentMembership(int $tenantId, int $userId, bool $lock = false): array
    {
        if ($tenantId <= 0 || $userId <= 0) {
            return [];
        }
        $row = UserMembership::where(['tenant_id' => $tenantId, 'user_id' => $userId])
            ->order('id', 'desc')
            ->lock($lock)
            ->findOrEmpty();
        return $row->isEmpty() ? [] : $row->toArray();
    }

    private static function membershipOrderCycle(array $membership): array
    {
        $tenantId = (int)($membership['tenant_id'] ?? 0);
        $userId = (int)($membership['user_id'] ?? 0);
        $sourceOrderSn = trim((string)($membership['source_order_sn'] ?? ''));
        $order = null;

        if ($sourceOrderSn !== '') {
            $order = MembershipOrder::where([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'order_sn' => $sourceOrderSn,
                'pay_status' => PayEnum::ISPAID,
            ])->field('cycle,duration_months')->findOrEmpty();
        }

        if ($order === null || $order->isEmpty()) {
            $order = MembershipOrder::where([
                'tenant_id' => $tenantId,
                'user_id' => $userId,
                'plan_id' => (int)($membership['plan_id'] ?? 0),
                'pay_status' => PayEnum::ISPAID,
            ])->field('cycle,duration_months')->order('id', 'desc')->findOrEmpty();
        }

        if ($order->isEmpty()) {
            return ['cycle' => '', 'text' => ''];
        }

        return self::formatMembershipCycle(
            (string)($order['cycle'] ?? ''),
            (int)($order['duration_months'] ?? 0)
        );
    }

    private static function formatMembershipCycle(string $cycle, int $durationMonths): array
    {
        $cycle = strtolower(trim($cycle));
        if (in_array($cycle, ['daily', 'day'], true)) {
            return ['cycle' => 'daily', 'text' => '日套餐'];
        }
        if (in_array($cycle, [self::CYCLE_YEARLY, 'year'], true)) {
            return ['cycle' => self::CYCLE_YEARLY, 'text' => '年套餐'];
        }
        if (in_array($cycle, [self::CYCLE_MONTHLY, 'month'], true)) {
            return ['cycle' => self::CYCLE_MONTHLY, 'text' => '月套餐'];
        }
        if ($durationMonths > 0 && $durationMonths % 12 === 0) {
            $years = (int)($durationMonths / 12);
            return [
                'cycle' => self::CYCLE_YEARLY,
                'text' => $years === 1 ? '年套餐' : $years . '年套餐',
            ];
        }
        if ($durationMonths === 1) {
            return ['cycle' => self::CYCLE_MONTHLY, 'text' => '月套餐'];
        }
        if ($durationMonths > 1) {
            return ['cycle' => self::CYCLE_PACKAGE, 'text' => $durationMonths . '个月套餐'];
        }
        return ['cycle' => $cycle, 'text' => $cycle === '' ? '' : '套餐'];
    }

    private static function calcExpire(int $beforeExpireTime, int $durationMonths): int
    {
        // The free membership is permanent, but a purchased plan starts now.
        // Extending its sentinel timestamp would exceed the unsigned INT column.
        $baseTime = $beforeExpireTime >= self::PERMANENT_EXPIRE_TIME
            ? time()
            : max($beforeExpireTime, time());
        $afterExpireTime = strtotime('+' . $durationMonths . ' months', $baseTime);
        if (!$afterExpireTime || $afterExpireTime > self::PERMANENT_EXPIRE_TIME) {
            throw new RuntimeException('会员有效期计算失败');
        }
        return $afterExpireTime;
    }

    private static function formatAmount(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }
}
