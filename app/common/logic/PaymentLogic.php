<?php
// +----------------------------------------------------------------------
// | likeadmin快速开发前后端分离管理后台（PHP版）
// +----------------------------------------------------------------------
// | 欢迎阅读学习系统程序代码，建议反馈是我们前进的动力
// | 开源版本可自由商用，可去除界面版权logo
// | gitee下载：https://gitee.com/likeshop_gitee/likeadmin
// | github下载：https://github.com/likeshop-github/likeadmin
// | 访问官网：https://www.likeadmin.cn
// | likeadmin团队 版权所有 拥有最终解释权
// +----------------------------------------------------------------------
// | author: likeadminTeam
// +----------------------------------------------------------------------

namespace app\common\logic;


use app\common\enum\PayEnum;
use app\common\enum\YesNoEnum;
use app\common\enum\user\UserTerminalEnum;
use app\common\logic\BaseLogic;
use app\common\model\brand\TenantBrandOrder;
use app\common\model\brand\TenantBrandQuotaOrder;
use app\common\model\membership\MembershipOrder;
use app\common\model\pay\PayWay;
use app\common\model\pay\TenantPayWay;
use app\common\model\power\TenantPowerOrder;
use app\common\model\recharge\RechargeOrder;
use app\common\logic\PayNotifyLogic;
use app\common\model\user\User;
use app\common\service\pay\AliPayService;
use app\common\service\pay\MembershipPaymentReconcileService;
use app\common\service\pay\TenantPowerPaymentReconcileService;
use app\common\service\pay\WeChatPayService;
use app\common\service\brand\TenantBrandService;
use app\common\service\power\TenantPowerMallService;
use think\facade\Log;


/**
 * 支付逻辑
 * Class PaymentLogic
 * @package app\common\logic
 */
class PaymentLogic extends BaseLogic
{

    /**
     * @notes 支付方式
     * @param $userId
     * @param $terminal
     * @param $params
     * @return array|false
     * @author 段誉
     * @date 2023/2/24 17:53
     */
    public static function getPayWay($userId, $terminal, $params)
    {
        try {
            if ($params['from'] == 'recharge') {
                // 充值
                $order = \app\common\service\virtualpay\VirtualPayService::order((int)$params['tenant_id'],(int)$userId,'recharge',(int)$params['order_id'])->toArray();
            }
            if ($params['from'] == 'membership') {
                // 会员购买
                $order = \app\common\service\virtualpay\VirtualPayService::order((int)$params['tenant_id'],(int)$userId,'membership',(int)$params['order_id'])->toArray();
            }
            if ($params['from'] == TenantPowerMallService::FROM) {
                $order = TenantPowerOrder::findOrEmpty($params['order_id'])->toArray();
                if (!empty($order) && (int)($params['tenant_id'] ?? 0) > 0 && (int)$order['tenant_id'] !== (int)$params['tenant_id']) {
                    $order = [];
                }
            }
            if ($params['from'] == TenantBrandService::FROM_QUOTA) {
                $order = TenantBrandQuotaOrder::findOrEmpty($params['order_id'])->toArray();
                if (!empty($order) && (int)($params['tenant_id'] ?? 0) > 0 && (int)$order['tenant_id'] !== (int)$params['tenant_id']) {
                    $order = [];
                }
            }
            if ($params['from'] == TenantBrandService::FROM_ORDER) {
                $order = TenantBrandOrder::findOrEmpty($params['order_id'])->toArray();
                if (!empty($order) && (int)($params['tenant_id'] ?? 0) > 0 && (int)$order['tenant_id'] !== (int)$params['tenant_id']) {
                    $order = [];
                }
                if (!empty($order) && (int)$userId > 0 && (int)$order['user_id'] !== (int)$userId) {
                    $order = [];
                }
            }

            if (empty($order)) {
                throw new \Exception('待支付订单不存在');
            }
            if (in_array($params['from'], ['recharge','membership'], true) && !(int)$order['pay_status']) {
                \app\common\service\promotion\PackagePurchaseAvailability::assertOrder($params['from'], $order);
            }

            $snapshot=in_array($params['from'],['recharge','membership'],true)?\app\common\service\promotion\PackagePricingService::snapshot((int)$order['tenant_id'],$params['from'],(int)$order['id']):null;
            $summary=\app\common\service\promotion\PackageCheckoutSummary::fromOrder($params['from'],$order,$snapshot);
            if (in_array($params['from'], ['recharge','membership'], true) && $terminal === UserTerminalEnum::WECHAT_MMP && (float)$order['order_amount'] > 0) {
                $virtual=(int)$order['pay_way']===PayEnum::VIRTUAL_PAY;
                if (!$virtual && $snapshot && (int)$snapshot['package_id'] > 0) {
                    try { $config=\app\common\service\virtualpay\VirtualPayConfigService::detail((int)$order['tenant_id'],0);$virtual=\app\common\service\virtualpay\VirtualPayConfigService::enabledFor($config,(string)($params['platform']??'')); } catch (\Exception $e) { $virtual=false; }
                }
                if ($virtual) return ['summary'=>$summary,'package_snapshot'=>(bool)$snapshot,'locked_channel'=>$virtual && trim((string)$order['pay_sn'])!==''?PayEnum::VIRTUAL_PAY:0,'lists'=>[['id'=>0,'name'=>'微信支付','pay_way'=>PayEnum::VIRTUAL_PAY,'is_default'=>1,'icon'=>'weixin-fill','extra'=>'']], 'order_amount'=>$order['order_amount'],'expires_at'=>(int)($snapshot['expires_at']??0)];
            }

            if (in_array($params['from'],['recharge','membership'],true) && (int)$order['pay_way']===PayEnum::VIRTUAL_PAY && $terminal!==UserTerminalEnum::WECHAT_MMP) throw new \RuntimeException('该订单已在微信小程序发起支付，请在原小程序核对结果');
            // 租户购买平台算力必须使用平台侧收款配置，不能读取租户给终端用户收款的配置。
            $pay_way = in_array($params['from'],[TenantBrandService::FROM_ORDER,TenantBrandService::FROM_QUOTA],true) && (int)($order['flow_version']??1)===2
                ? (new \app\common\service\brand\BrandChannelGateway())->ways($params['from'],$order,(int)$terminal)
                : (in_array($params['from'], [TenantPowerMallService::FROM, TenantBrandService::FROM_QUOTA], true)
                ? self::getTenantPowerPayWayByTerminal((int)$terminal)
                : self::getPayWayByTerminal((int)$terminal));

            foreach ($pay_way as $k => &$item) {
                if ($item['pay_way'] == PayEnum::WECHAT_PAY) {
                    $item['extra'] = '微信快捷支付';
                }
                if ($item['pay_way'] == PayEnum::ALI_PAY) {
                    $item['extra'] = '支付宝快捷支付';
                }
                if ($item['pay_way'] == PayEnum::BALANCE_PAY) {
                    $user_money = User::where(['id' => $userId])->value('user_money');
                    $item['extra'] = '可用' . \app\common\service\PointUnitService::unit() . ':' . $user_money;
                }
                // 现金订单去除点数支付
                if (in_array($params['from'], ['recharge', 'membership', TenantPowerMallService::FROM, TenantBrandService::FROM_QUOTA, TenantBrandService::FROM_ORDER], true) && $item['pay_way'] == PayEnum::BALANCE_PAY) {
                    unset($pay_way[$k]);
                }
            }

            $packageSnapshot=in_array($params['from'],['recharge','membership'],true)?\app\common\service\promotion\PackagePricingService::snapshot((int)$order['tenant_id'],$params['from'],(int)$order['id']):null;
            return [
                'summary' => $summary,
                'locked_channel' => $packageSnapshot && trim((string)$order['pay_sn'])!=='' ? (int)$order['pay_way'] : 0,
                'package_snapshot' => (bool)$packageSnapshot,
                'lists' => array_values($pay_way),
                'order_amount' => $order['order_amount'],
                'expires_at' => $packageSnapshot ? (int)$packageSnapshot['expires_at'] : ((int)($order['flow_version']??1)===2 ? (int)($order['reserve_expire_time']??((int)$order['create_time']+1800)) : 0),
            ];

        } catch (\Exception $e) {
            if (in_array($params['from']??'',[TenantBrandService::FROM_ORDER,TenantBrandService::FROM_QUOTA],true)) {
                Log::error('OEM payment: '.$e->getMessage());
                self::setError(\app\common\service\brand\BrandOrderPolicy::error($e));
            } else self::setError($e->getMessage());
            return false;
        }
    }

    private static function getPayWayByTerminal(int $terminal, bool $forcePlatform = false): array
    {
        $tenantId = (int)(request()->tenantId ?? 0);
        $tenantPayWay = [];
        if ($tenantId > 0 && !$forcePlatform) {
            $tenantPayWay = self::queryTenantPayWay($terminal);
            if (!empty($tenantPayWay)) {
                return $tenantPayWay;
            }
            if ($terminal === UserTerminalEnum::PC) {
                $tenantPayWay = self::queryTenantPayWay(UserTerminalEnum::H5);
                if (!empty($tenantPayWay)) {
                    return $tenantPayWay;
                }
            }
        }

        $payWay = self::queryPlatformPayWay($terminal);
        if (empty($payWay) && $terminal === UserTerminalEnum::PC) {
            return self::queryPlatformPayWay(UserTerminalEnum::H5);
        }

        return $payWay;
    }

    private static function getTenantPowerPayWayByTerminal(int $terminal): array
    {
        return self::getPayWayByTerminal($terminal, true);
    }

    private static function queryTenantPayWay(int $terminal): array
    {
        return TenantPayWay::alias('pw')
            ->join('tenant_pay_config dp', 'pw.pay_config_id = dp.id')
            ->where(['pw.scene' => $terminal, 'pw.status' => YesNoEnum::YES])
            ->field('dp.id,dp.name,dp.pay_way,dp.icon,dp.sort,dp.remark,pw.is_default')
            ->order('pw.is_default desc,dp.sort desc,dp.id asc')
            ->select()
            ->toArray();
    }

    private static function queryPlatformPayWay(int $terminal): array
    {
        return PayWay::alias('pw')
            ->join('pay_config dp', 'pw.pay_config_id = dp.id')
            ->where(['pw.scene' => $terminal, 'pw.status' => YesNoEnum::YES])
            ->field('dp.id,dp.name,dp.pay_way,dp.icon,dp.sort,dp.remark,pw.is_default')
            ->order('pw.is_default desc,dp.sort desc,dp.id asc')
            ->select()
            ->toArray();
    }


    /**
     * @notes 获取支付状态
     * @param $params
     * @return array|false
     * @author 段誉
     * @date 2023/3/1 16:23
     */
    public static function getPayStatus($params)
    {
        try {
            if (in_array($params['from'],['recharge','membership'],true)) {
                $owned=\app\common\service\virtualpay\VirtualPayService::order((int)$params['tenant_id'],(int)$params['user_id'],$params['from'],(int)$params['order_id']);
                $snapshot=\app\common\service\promotion\PackagePricingService::snapshot((int)$params['tenant_id'],$params['from'],(int)$params['order_id']);
                if ($snapshot && (int)$owned['pay_way']!==PayEnum::VIRTUAL_PAY) {
                    if ((int)$owned['pay_way']>0 && trim((string)$owned['pay_sn'])!=='') {
                        try { (new \app\common\service\promotion\PackagePaymentService())->reconcile((int)$params['tenant_id'],(int)$params['user_id'],$params['from'],(int)$params['order_id']); }
                        catch (\Throwable $e) { Log::warning('Package payment reconciliation: '.\app\common\service\virtualpay\VirtualPayPolicy::error($e)); }
                    }
                    $owned=\app\common\service\virtualpay\VirtualPayService::order((int)$params['tenant_id'],(int)$params['user_id'],$params['from'],(int)$params['order_id']);
                    $snapshot=\app\common\service\promotion\PackagePricingService::snapshot((int)$params['tenant_id'],$params['from'],(int)$params['order_id']);
                    return ['pay_status'=>(int)$owned['pay_status'],'pay_way'=>(int)$owned['pay_way'],'payment_status'=>$snapshot['status'],'closed_time'=>(int)$snapshot['closed_at'],'expires_at'=>(int)$snapshot['expires_at'],'order'=>['order_id'=>(int)$owned['id'],'order_sn'=>$snapshot['order_sn'],'order_amount'=>$owned['order_amount']]];
                }
                if ((int)$owned['pay_way']===PayEnum::VIRTUAL_PAY) {
                    $status=(new \app\common\service\virtualpay\VirtualPayService())->status((int)$params['tenant_id'],(int)$params['user_id'],$params['from'],(int)$params['order_id']);
                    return $status+['pay_status'=>($status['delivery_status']==='granted'&&$status['refund_status']==='none')?1:0,'pay_way'=>PayEnum::VIRTUAL_PAY,'order'=>['order_id'=>(int)$owned['id'],'order_sn'=>(string)($owned['sn']??$owned['order_sn']),'pay_time'=>(int)$owned['pay_time']>0?date('Y-m-d H:i:s',(int)$owned['pay_time']):'','pay_way'=>'微信虚拟支付','order_amount'=>$owned['order_amount']]];
                }
            }
            $order = [];
            $orderInfo = [];
            switch ($params['from']) {
                case 'recharge':
                    $order = RechargeOrder::where(['user_id' => $params['user_id'], 'id' => $params['order_id']])
                        ->findOrEmpty();
                    $payTime = empty($order['pay_time']) ? '' : date('Y-m-d H:i:s', $order['pay_time']);
                    $orderInfo = [
                        'order_id' => $order['id'],
                        'order_sn' => $order['sn'],
                        'order_amount' => $order['order_amount'],
                        'pay_way' => PayEnum::getPayDesc($order['pay_way']),
                        'pay_status' => PayEnum::getPayStatusDesc($order['pay_status']),
                        'pay_time' => $payTime,
                    ];
                    break;
                case 'membership':
                    $order = MembershipOrder::where(['user_id' => $params['user_id'], 'id' => $params['order_id']])
                        ->findOrEmpty();
                    if ($order->isEmpty()) {
                        throw new \Exception('会员订单不存在');
                    }
                    if ((int)$order['pay_status'] !== PayEnum::ISPAID) {
                        try {
                            MembershipPaymentReconcileService::reconcile($order);
                            $order = MembershipOrder::where([
                                'tenant_id' => (int)$order['tenant_id'],
                                'user_id' => (int)$order['user_id'],
                                'id' => (int)$order['id'],
                            ])->findOrEmpty();
                        } catch (\Throwable $e) {
                            Log::write('会员订单支付状态同步失败-' . $order['order_sn'] . '-' . $e->getMessage());
                        }
                    }
                    $payTime = empty($order['pay_time']) ? '' : date('Y-m-d H:i:s', $order['pay_time']);
                    $orderInfo = [
                        'order_id' => $order['id'],
                        'order_sn' => $order['order_sn'],
                        'order_amount' => $order['order_amount'],
                        'pay_way' => PayEnum::getPayDesc($order['pay_way']),
                        'pay_status' => PayEnum::getPayStatusDesc($order['pay_status']),
                        'pay_time' => $payTime,
                        'plan_name' => $order['plan_name'] ?? '',
                        'cycle' => $order['cycle'] ?? '',
                        'bonus_points' => $order['bonus_points'] ?? '0.00',
                    ];
                    break;
                case TenantPowerMallService::FROM:
                    $order = TenantPowerOrder::where(['id' => $params['order_id']])->findOrEmpty();
                    if ((int)($params['tenant_id'] ?? 0) > 0) {
                        $order = TenantPowerOrder::where(['tenant_id' => (int)$params['tenant_id'], 'id' => $params['order_id']])->findOrEmpty();
                    }
                    if ($order->isEmpty()) {
                        throw new \Exception('算力订单不存在');
                    }
                    if ((int)$order['pay_status'] !== PayEnum::ISPAID) {
                        try {
                            TenantPowerPaymentReconcileService::reconcile($order);
                            $order = TenantPowerOrder::where(['tenant_id' => (int)$order['tenant_id'], 'id' => (int)$order['id']])->findOrEmpty();
                        } catch (\Throwable $e) {
                            Log::write('算力订单支付状态同步失败-' . $order['order_sn'] . '-' . $e->getMessage());
                        }
                    }
                    $payTime = empty($order['pay_time']) ? '' : date('Y-m-d H:i:s', $order['pay_time']);
                    $orderInfo = [
                        'order_id' => $order['id'],
                        'order_sn' => $order['order_sn'],
                        'order_amount' => $order['order_amount'],
                        'pay_way' => PayEnum::getPayDesc($order['pay_way']),
                        'pay_status' => PayEnum::getPayStatusDesc($order['pay_status']),
                        'pay_time' => $payTime,
                        'package_name' => $order['package_name'] ?? '',
                        'package_type' => $order['package_type'] ?? '',
                        'points' => $order['points'] ?? '0.00',
                    ];
                    break;
                case TenantBrandService::FROM_QUOTA:
                    $order = TenantBrandQuotaOrder::where(['id' => $params['order_id']])->findOrEmpty();
                    if ((int)($params['tenant_id'] ?? 0) > 0) {
                        $order = TenantBrandQuotaOrder::where(['tenant_id' => (int)$params['tenant_id'], 'id' => $params['order_id']])->findOrEmpty();
                    }
                    if ($order->isEmpty()) {
                        throw new \app\common\service\brand\BrandUserException('额度订单不存在');
                    }
                    if ((int)$order['flow_version']===2) {
                        \app\common\service\brand\BrandPaymentService::reconcile($params['from'],(int)$order['id']);
                        $model=$params['from']===TenantBrandService::FROM_QUOTA?TenantBrandQuotaOrder::class:TenantBrandOrder::class;
                        $order=$model::where(['id'=>$order['id'],'tenant_id'=>$order['tenant_id']])->findOrEmpty();
                    }
                    $payTime = empty($order['pay_time']) ? '' : date('Y-m-d H:i:s', $order['pay_time']);
                    $orderInfo = [
                        'order_id' => $order['id'],
                        'order_sn' => $order['order_sn'],
                        'order_amount' => $order['order_amount'],
                        'pay_way' => PayEnum::getPayDesc($order['pay_way']),
                        'pay_status' => PayEnum::getPayStatusDesc($order['pay_status']),
                        'pay_time' => $payTime,
                        'package_name' => $order['package_name'] ?? '',
                        'quantity' => $order['quantity'] ?? 0,
                    ];
                    break;
                case TenantBrandService::FROM_ORDER:
                    $where = ['id' => $params['order_id']];
                    if ((int)($params['tenant_id'] ?? 0) > 0) {
                        $where['tenant_id'] = (int)$params['tenant_id'];
                    }
                    if ((int)($params['user_id'] ?? 0) > 0) {
                        $where['user_id'] = (int)$params['user_id'];
                    }
                    $order = TenantBrandOrder::where($where)->findOrEmpty();
                    if ($order->isEmpty()) {
                        throw new \app\common\service\brand\BrandUserException('贴牌订单不存在');
                    }
                    if ((int)$order['flow_version']===2) {
                        \app\common\service\brand\BrandPaymentService::reconcile($params['from'],(int)$order['id']);
                        $model=$params['from']===TenantBrandService::FROM_QUOTA?TenantBrandQuotaOrder::class:TenantBrandOrder::class;
                        $order=$model::where(['id'=>$order['id'],'tenant_id'=>$order['tenant_id']])->findOrEmpty();
                    }
                    $payTime = empty($order['pay_time']) ? '' : date('Y-m-d H:i:s', $order['pay_time']);
                    $orderInfo = [
                        'order_id' => $order['id'],
                        'order_sn' => $order['order_sn'],
                        'order_amount' => $order['order_amount'],
                        'pay_way' => PayEnum::getPayDesc($order['pay_way']),
                        'pay_status' => PayEnum::getPayStatusDesc($order['pay_status']),
                        'pay_time' => $payTime,
                        'package_name' => $order['package_name'] ?? '',
                        'child_tenant_name' => $order['child_tenant_name'] ?? '',
                    ];
                    break;
            }

            if (empty($order)) {
                throw new \Exception('订单不存在');
            }

            return [
                'pay_status' => $order['pay_status'],
                'pay_way' => $order['pay_way'],
                'closed_time' => (int)($order['closed_time']??0),
                'expires_at' => (int)($order['flow_version']??1)===2 ? (int)($order['reserve_expire_time']??((int)$order['create_time']+1800)) : 0,
                'order' => $orderInfo
            ];
        } catch (\Exception $e) {
            if (in_array($params['from']??'',[TenantBrandService::FROM_ORDER,TenantBrandService::FROM_QUOTA],true)) {
                Log::error('OEM payment: '.$e->getMessage());
                self::setError(\app\common\service\brand\BrandOrderPolicy::error($e));
            } else self::setError($e->getMessage());
            return false;
        }
    }


    /**
     * @notes 获取预支付订单信息
     * @param $params
     * @return RechargeOrder|array|false|\think\Model
     * @author 段誉
     * @date 2023/2/27 15:19
     */
    public static function getPayOrderInfo($params)
    {
        try {
            switch ($params['from']) {
                case 'recharge':
                    $order = \app\common\service\virtualpay\VirtualPayService::order((int)$params['tenant_id'],(int)$params['user_id'],'recharge',(int)$params['order_id']);
                    if ($order->isEmpty()) {
                        throw new \Exception('充值订单不存在');
                    }
                    break;
                case 'membership':
                    $order = \app\common\service\virtualpay\VirtualPayService::order((int)$params['tenant_id'],(int)$params['user_id'],'membership',(int)$params['order_id']);
                    if ($order->isEmpty()) {
                        throw new \Exception('会员订单不存在');
                    }
                    $order['sn'] = $order['order_sn'];
                    break;
                case TenantPowerMallService::FROM:
                    $order = TenantPowerOrder::findOrEmpty($params['order_id']);
                    if ($order->isEmpty()) {
                        throw new \Exception('算力订单不存在');
                    }
                    if ((int)($params['tenant_id'] ?? 0) > 0 && (int)$order['tenant_id'] !== (int)$params['tenant_id']) {
                        throw new \Exception('算力订单不存在');
                    }
                    $order['sn'] = $order['order_sn'];
                    break;
                case TenantBrandService::FROM_QUOTA:
                    $order = TenantBrandQuotaOrder::findOrEmpty($params['order_id']);
                    if ($order->isEmpty()) {
                        throw new \app\common\service\brand\BrandUserException('额度订单不存在');
                    }
                    if ((int)($params['tenant_id'] ?? 0) > 0 && (int)$order['tenant_id'] !== (int)$params['tenant_id']) {
                        throw new \app\common\service\brand\BrandUserException('额度订单不存在');
                    }
                    $order['sn'] = $order['order_sn'];
                    break;
                case TenantBrandService::FROM_ORDER:
                    $where = ['id' => $params['order_id']];
                    if ((int)($params['tenant_id'] ?? 0) > 0) {
                        $where['tenant_id'] = (int)$params['tenant_id'];
                    }
                    if ((int)($params['user_id'] ?? 0) > 0) {
                        $where['user_id'] = (int)$params['user_id'];
                    }
                    $order = TenantBrandOrder::where($where)->findOrEmpty();
                    if ($order->isEmpty()) {
                        throw new \app\common\service\brand\BrandUserException('贴牌订单不存在');
                    }
                    if ((int)$order['pay_status'] !== PayEnum::ISPAID && (((int)$order['flow_version']===1 && (int)$order['reserve_status'] !== TenantBrandService::RESERVE_ACTIVE) || (int)$order['reserve_expire_time'] <= time() || (int)($order['closed_time']??0)>0)) {
                        throw new \app\common\service\brand\BrandUserException('贴牌订单已过期，请重新创建订单');
                    }
                    $order['sn'] = $order['order_sn'];
                    break;
            }

            if ($order['pay_status'] == PayEnum::ISPAID) {
                throw new \app\common\service\brand\BrandUserException('订单已支付');
            }
            return $order;
        } catch (\Exception $e) {
            if (in_array($params['from']??'',[TenantBrandService::FROM_ORDER,TenantBrandService::FROM_QUOTA],true)) {
                Log::error('OEM payment: '.$e->getMessage());
                self::setError(\app\common\service\brand\BrandOrderPolicy::error($e));
            } else self::setError($e->getMessage());
            return false;
        }
    }

    /**
     * @notes 支付
     * @param $payWay
     * @param $from
     * @param $order
     * @param $terminal
     * @param $redirectUrl
     * @return array|false|mixed|string|string[]
     * @throws \Exception
     * @author mjf
     * @date 2024/3/18 16:49
     */
    public static function pay($payWay, $from, $order, $terminal, $redirectUrl, string $platform = '')
    {
        if (in_array($from,[TenantBrandService::FROM_ORDER,TenantBrandService::FROM_QUOTA],true) && (int)($order['flow_version']??1)===2) {
            try {
                return \app\common\service\brand\BrandPaymentService::prepay($from,$order instanceof \think\Model?$order->toArray():$order,(int)$payWay,(string)$redirectUrl);
            } catch (\Throwable $e) {
                Log::error('OEM prepay: '.$e->getMessage());
                self::setError(\app\common\service\brand\BrandOrderPolicy::error($e));
                return false;
            }
        }
        if (in_array($from, [TenantPowerMallService::FROM, TenantBrandService::FROM_QUOTA], true) && !self::isTenantPowerPayWayEnabled((int)$payWay, (int)$terminal)) {
            self::setError('支付方式不可用');
            return false;
        }

        if (in_array($from,['recharge','membership'],true)) {
            try { \app\common\service\promotion\PackagePurchaseAvailability::assertOrder($from,$order instanceof \think\Model?$order->toArray():$order); }
            catch (\RuntimeException $e) { self::setError($e->getMessage());return false; }
            $snapshot=\app\common\service\promotion\PackagePricingService::snapshot((int)$order['tenant_id'],$from,(int)$order['id']);
            if ($snapshot && ($snapshot['status']!=='pending'||(int)$snapshot['expires_at']<=time())) { self::setError('订单已过期或关闭，请先核对支付结果');return false; }
            if ((int)$order['pay_way']===PayEnum::VIRTUAL_PAY) { self::setError('该订单已发起虚拟支付，请核对原交易后操作');return false; }
            if ($terminal===UserTerminalEnum::WECHAT_MMP && $snapshot && (int)$snapshot['package_id']>0 && (float)$order['order_amount']>0) {
                try { $config=\app\common\service\virtualpay\VirtualPayConfigService::detail((int)$order['tenant_id'],0); }
                catch (\Exception $e) { $config=['enabled'=>0]; }
                if (\app\common\service\virtualpay\VirtualPayConfigService::enabledFor($config,$platform)) { self::setError('请使用微信小程序虚拟支付');return false; }
            }
        }

        if (!empty($snapshot) && (float)$order['order_amount']>0) {
            try { return (new \app\common\service\promotion\PackagePaymentService())->prepay($from,$order instanceof \think\Model?$order->toArray():$order,(int)$payWay,(int)$terminal,(string)$redirectUrl); }
            catch (\Throwable $e) { self::setError(\app\common\service\virtualpay\VirtualPayPolicy::error($e));return false; }
        }

        // 支付编号-仅为微信支付预置(同一商户号下不同客户端支付需使用唯一订单号)
        $paySn = $order['sn'] ?? $order['order_sn'];
        if ($payWay == PayEnum::WECHAT_PAY) {
            $paySn = self::formatOrderSn($paySn, $terminal);
        }
        $order['sn'] = $order['sn'] ?? $order['order_sn'];
        $order['pay_sn'] = $paySn;

        // Legacy and zero-price purchases also serialize availability with the local payment claim.
        if (in_array($from, ['recharge', 'membership'], true)) {
            try {
                $order = \think\facade\Db::transaction(static function () use ($from, $order, $payWay, $paySn) {
                    $owned = \app\common\service\virtualpay\VirtualPayService::order((int)$order['tenant_id'], (int)$order['user_id'], $from, (int)$order['id'], true);
                    if ((int)$owned['pay_status']) throw new \RuntimeException('订单已支付，请查看交付结果');
                    \app\common\service\promotion\PackagePurchaseAvailability::assertOrder($from, $owned->toArray(), true);
                    $owned->save(['pay_way'=>$payWay, 'pay_sn'=>$paySn]);
                    if ((float)$owned['order_amount'] === 0.0) {
                        $result = PayNotifyLogic::handle($from, (string)($owned['sn'] ?? $owned['order_sn']));
                        if ($result === \app\common\service\membership\MembershipService::FREE_PLAN_BLOCKED) {
                            throw new \RuntimeException($result);
                        }
                        if ($result !== true) {
                            throw new \RuntimeException('订单权益发放失败，请重试');
                        }
                    }
                    return $owned->toArray();
                });
            } catch (\Throwable $e) {
                self::setError(\app\common\service\virtualpay\VirtualPayPolicy::error($e));
                return false;
            }
            $order['sn'] = $order['sn'] ?? $order['order_sn'];
            if ((float)$order['order_amount'] === 0.0) return ['pay_way'=>PayEnum::BALANCE_PAY];
        } else switch ($from) {
            case TenantPowerMallService::FROM:
                TenantPowerOrder::update(['pay_way' => $payWay, 'pay_sn' => $paySn], ['id' => $order['id']]);
                break;
            case TenantBrandService::FROM_QUOTA:
                TenantBrandQuotaOrder::update(['pay_way' => $payWay, 'pay_sn' => $paySn], ['id' => $order['id']]);
                break;
            case TenantBrandService::FROM_ORDER:
                TenantBrandOrder::update(['pay_way' => $payWay, 'pay_sn' => $paySn], ['id' => $order['id']]);
                break;
        }

        if ($order['order_amount'] == 0) {
            PayNotifyLogic::handle($from, $order['sn']);
            return ['pay_way' => PayEnum::BALANCE_PAY];
        }

        $payService = null;
        switch ($payWay) {
            case PayEnum::WECHAT_PAY:
                $payService = (new WeChatPayService($terminal, $order['user_id'] ?? null, in_array($from, [TenantPowerMallService::FROM, TenantBrandService::FROM_QUOTA], true)));
                $order['pay_sn'] = $paySn;
                $order['redirect_url'] = $redirectUrl;
                $result = $payService->pay($from, $order);
                break;
            case PayEnum::ALI_PAY:
                $payService = (new AliPayService($terminal));
                $order['redirect_url'] = $redirectUrl;
                $result = $payService->pay($from, $order);
                break;
            default:
                self::$error = '订单异常';
                $result = false;
        }

        if (false === $result && !self::hasError()) {
            self::setError($payService->getError());
        }
        return $result;
    }

    /**
     * @notes 设置订单号 支付回调时截取前面的单号 18个
     * @param $orderSn
     * @param $terminal
     * @return string
     * @author 段誉
     * @date 2023/3/1 16:31
     * @remark 回调时使用了不同的回调地址,导致跨客户端支付时(例如小程序,公众号)可能出现201,商户订单号重复错误
     */
    public static function formatOrderSn($orderSn, $terminal)
    {
        if (preg_match('/^[RMTQB][a-f0-9]{30}$/D', (string)$orderSn)) return $orderSn;
        $suffix = mb_substr(time(), -4);
        return $orderSn . $terminal . $suffix;
    }

    private static function isTenantPowerPayWayEnabled(int $payWay, int $terminal): bool
    {
        foreach (self::getTenantPowerPayWayByTerminal($terminal) as $item) {
            if ((int)$item['pay_way'] === $payWay) {
                return true;
            }
        }
        return false;
    }

}
