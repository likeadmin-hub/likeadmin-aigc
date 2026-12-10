<?php

use app\common\enum\PayEnum;
use app\common\logic\PaymentLogic;
use app\common\model\membership\MembershipPlan;
use app\common\service\membership\MembershipService;
use think\facade\Db;

// Called inside the local suite's rolled-back fixture transaction.
function verifyFreePlanOrders(int $tenant): void
{
    request()->tenantId = $tenant;
    $user = Db::name('user')->insertGetId([
        'tenant_id' => $tenant, 'sn' => 987654318, 'account' => 'free_order_fixture', 'create_time' => time(),
    ]);
    $scope = ['tenant_id' => $tenant, 'user_id' => $user];
    $free = MembershipPlan::create(['tenant_id' => $tenant, 'name' => '免费会员', 'monthly_bonus_points' => 8, 'features' => []]);
    $paid = MembershipPlan::create(['tenant_id' => $tenant, 'name' => '付费测试', 'monthly_price' => 20, 'features' => ['付费权益']]);
    $create = static fn($plan, string $key = '') => MembershipService::createOrder($tenant, $user, 4, $plan->id, 'package', '', $key);
    $membership = static fn() => Db::name('user_membership')->where($scope)->find();
    $balance = static fn() => Db::name('user')->where('id', $user)->value('user_money');

    MembershipService::grantDefaultFreeMembership($tenant, $user);
    verify(MembershipService::status($tenant, $user)['is_active_paid_member'] === false, 'registration grant is free');
    $old = $create($free, 'free-plan-replay-fixture');
    $legacy = Db::name('membership_order')->insertGetId($scope + [
        'plan_id' => $free->id, 'order_sn' => 'legacy-free-membership-fixture', 'duration_months' => 1, 'bonus_points' => 8,
    ]);
    $purchase = $create($paid);
    MembershipService::handlePaid($purchase['order_sn']);
    $before = $membership();
    $money = $balance();
    verify(MembershipService::status($tenant, $user)['is_active_paid_member'] === true, 'paid subscriber identified');
    verify((float)$create($paid)['order_amount'] === 20.0, 'paid renewals still available');
    // The paid entitlement retains its historical price even if the catalog changes.
    $paid->save(['monthly_price' => 0]);
    $count = Db::name('membership_order')->where($scope)->count();
    foreach (['', 'free-plan-replay-fixture'] as $key) {
        try {
            $create($free, $key);
            throw new LogicException('free order unexpectedly accepted');
        } catch (RuntimeException $error) {
            verify($error->getMessage() === MembershipService::FREE_PLAN_BLOCKED, 'new and replayed purchases rejected');
        }
    }
    verify(Db::name('membership_order')->where($scope)->count() === $count, 'rejected purchase creates no order');
    foreach ([$old['order_id'], $legacy] as $id) {
        $order = Db::name('membership_order')->where('id', $id)->find();
        verify(PaymentLogic::pay(PayEnum::BALANCE_PAY, 'membership', $order, 4, '') === false, 'old free checkout rejected');
        verify(PaymentLogic::getError() === MembershipService::FREE_PLAN_BLOCKED, 'checkout explains protection');
        verify((int)Db::name('membership_order')->where('id', $id)->value('pay_status') === 0, 'rejected order remains unpaid');
    }
    verify($membership() === $before && $balance() === $money, 'blocked orders preserve entitlement, expiry and balance');
    verify(Db::name('tenant_package_price_snapshot')->where(['tenant_id' => $tenant, 'biz_type' => 'membership', 'order_id' => $old['order_id']])->value('status') === 'pending', 'snapshot not consumed');
    Db::name('user_membership')->where($scope)->update(['expire_time' => time() - 1]);
    verify(MembershipService::status($tenant, $user)['is_active_paid_member'] === false, 'expired subscription no longer blocks');
    $allowed = $create($free);
    MembershipService::handlePaid($allowed['order_sn']);
    MembershipService::handlePaid($allowed['order_sn']);
    verify((int)$membership()['plan_id'] === (int)$free->id && (float)$balance() === (float)$money + 8, 'free subscription after expiry grants once');
}
