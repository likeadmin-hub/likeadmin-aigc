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
use app\common\enum\RefundEnum;
use app\common\logic\BaseLogic;
use app\common\model\recharge\RechargeOrder;
use app\common\model\refund\RefundLog;
use app\common\model\refund\RefundRecord;
use app\common\service\pay\AliPayService;
use app\common\service\pay\WeChatPayService;
use app\common\service\distribution\DistributionService;


/**
 * 订单退款逻辑
 * Class OrderRefundLogic
 * @package app\common\logic
 */
class RefundLogic extends BaseLogic
{

    protected static $refundLog;


    /**
     * @notes 发起退款
     * @param $order
     * @param $refundRecordId
     * @param $refundAmount
     * @param $handleId
     * @return bool
     * @throws \Exception
     * @author 段誉
     * @date 2023/2/28 17:24
     */
    public static function refund($order, $refundRecordId, $refundAmount, $handleId)
    {
        if ((int)$order['pay_way']===PayEnum::VIRTUAL_PAY) throw new \RuntimeException('虚拟支付订单需通过专用退款核对流程处理');
        // 退款前校验
        self::refundBeforeCheck($refundAmount);

        // 添加退款日志
        self::log($order, $refundRecordId, $refundAmount, $handleId);

        // 根据不同支付方式退款
        try {
            switch ($order['pay_way']) {
                //微信退款
                case PayEnum::WECHAT_PAY:
                    self::wechatPayRefund($order, $refundAmount);
                    break;
                // 支付宝退款
                case PayEnum::ALI_PAY:
                    self::aliPayRefund($refundRecordId, $refundAmount);
                    break;
                default:
                    throw new \Exception('支付方式异常');
            }

            // 此处true并不表示退款成功，仅表示退款请求成功，具体成功与否由定时任务查询或通过退款回调得知
            return true;
        } catch (\Exception $e) {
            // 退款请求失败,标记退款记录及日志为失败.在退款记录处重新退款
            self::$error = $e->getMessage();
            self::refundFailHandle($refundRecordId, $e->getMessage());
            return false;
        }
    }


    /**
     * @notes 退款前校验
     * @param $refundAmount
     * @throws \Exception
     * @author 段誉
     * @date 2023/2/28 16:27
     */
    public static function refundBeforeCheck($refundAmount)
    {
        if ($refundAmount <= 0) {
            throw new \Exception('订单金额异常');
        }
    }


    /**
     * @notes 微信支付退款
     * @param $order
     * @param $refundAmount
     * @throws \EasyWeChat\Kernel\Exceptions\InvalidArgumentException
     * @throws \EasyWeChat\Kernel\Exceptions\InvalidConfigException
     * @author 段誉
     * @date 2023/2/28 17:19
     */
    public static function wechatPayRefund($order, $refundAmount)
    {
        // 发起退款。 若发起退款请求返回明确错误，退款日志和记录标记状态为退款失败
        // 退款日志及记录的成功状态目前统一由定时任务查询退款结果为退款成功后才标记成功
        // 也可通过设置退款回调，在退款回调时处理退款记录状态为成功
        (new WeChatPayService($order['order_terminal']))->refund([
            'transaction_id' => $order['transaction_id'],
            'refund_sn' => self::$refundLog['sn'],
            'refund_amount' => $refundAmount,// 退款金额
            'total_amount' => $order['order_amount'],// 订单金额
        ]);
    }

    /**
     * @notes 支付宝退款
     * @param $refundRecordId
     * @param $refundAmount
     * @throws \Exception
     * @author mjf
     * @date 2024/3/18 18:54
     */
    public static function aliPayRefund($refundRecordId, $refundAmount)
    {
        $refundRecord = RefundRecord::where('id', $refundRecordId)->findOrEmpty()->toArray();

        $result = (new AliPayService())->refund($refundRecord['order_sn'], $refundAmount, self::$refundLog['sn']);
        $result = (array)$result;

        if ($result['code'] == '10000' && $result['msg'] == 'Success' && $result['fundChange'] == 'Y') {
            self::markSuccess((int)self::$refundLog['id'], (int)$refundRecordId, [
                'refund_msg' => json_encode($result, JSON_UNESCAPED_UNICODE),
                'refund_transaction_id' => (string)($result['tradeNo'] ?? ''),
            ]);
        }
    }


    /** A provider-confirmed refund and its commission reversal commit together. */
    public static function markSuccess(int $logId, int $recordId, array $metadata = []): void
    {
        $notified = \think\facade\Db::transaction(function () use ($logId, $recordId, $metadata) {
            $record = RefundRecord::where('id', $recordId)->lock(true)->findOrEmpty();
            if ($record->isEmpty()) {
                throw new \RuntimeException('退款记录不存在');
            }
            $log = RefundLog::where(['id' => $logId, 'record_id' => $recordId])->lock(true)->findOrEmpty();
            if ($log->isEmpty()) {
                throw new \RuntimeException('退款流水不存在');
            }
            if ((int)$record->refund_status !== RefundEnum::REFUND_SUCCESS) {
                if ((string)$record->order_type === RefundEnum::ORDER_TYPE_RECHARGE) {
                    DistributionService::reverseRechargeByOrderId((int)$record->order_id);
                    if (isset($metadata['refund_transaction_id'])) {
                        RechargeOrder::update(['refund_transaction_id' => $metadata['refund_transaction_id']], ['id' => $record->order_id]);
                    }
                } elseif ((string)$record->order_type === 'membership') {
                    DistributionService::reverseMembershipByOrderId((int)$record->order_id);
                }
                RefundRecord::update(['refund_status' => RefundEnum::REFUND_SUCCESS], ['id' => $recordId]);
            }
            $fields = ['refund_status' => RefundEnum::REFUND_SUCCESS];
            if (isset($metadata['refund_msg'])) {
                $fields['refund_msg'] = $metadata['refund_msg'];
            }
            RefundLog::update($fields, ['id' => $logId]);
            return [
                'tenant_id' => (int)($record['tenant_id'] ?? 0),
                'user_id' => (int)($record['user_id'] ?? 0),
                'order_sn' => (string)($record['order_sn'] ?? $record['sn'] ?? $recordId),
                'refund_amount' => (float)($record['refund_amount'] ?? 0),
            ];
        });
        if (is_array($notified ?? null)) {
            \app\common\service\wechat\MnpSubscribeEventHook::onRefundResult(
                $notified['tenant_id'],
                $notified['user_id'],
                $notified['order_sn'],
                $notified['refund_amount'],
                true
            );
        }
    }


    /**
     * @notes 退款请求失败处理
     * @param $refundRecordId
     * @author 段誉
     * @date 2023/2/28 16:00
     * @remark 【微信，支付宝】退款接口请求失败时，更新退款记录及日志为失败,在退款记录重新发起
     */
    public static function refundFailHandle($refundRecordId, $msg)
    {
        // 更新退款日志记录
        RefundLog::update([
            'refund_status' => RefundEnum::REFUND_ERROR,
            'refund_msg' => $msg,
        ], ['id' => self::$refundLog['id']]);

        //  更新退款记录状态为退款失败
        RefundRecord::update([
            'refund_status' => RefundEnum::REFUND_ERROR,
            'refund_msg' => $msg,
        ], ['id' => $refundRecordId]);
        $record = RefundRecord::where('id', $refundRecordId)->findOrEmpty();
        if (!$record->isEmpty()) {
            \app\common\service\wechat\MnpSubscribeEventHook::onRefundResult(
                (int)($record['tenant_id'] ?? 0),
                (int)($record['user_id'] ?? 0),
                (string)($record['order_sn'] ?? $record['sn'] ?? $refundRecordId),
                (float)($record['refund_amount'] ?? 0),
                false,
                (string)$msg
            );
        }
    }


    /**
     * @notes 退款日志
     * @param $order
     * @param $refundRecordId
     * @param $refundAmount
     * @param $handleId
     * @param int $refundStatus
     * @author 段誉
     * @date 2023/2/28 15:29
     */
    public static function log($order, $refundRecordId, $refundAmount, $handleId, $refundStatus = RefundEnum::REFUND_ING)
    {
        $sn = generate_sn(RefundLog::class, 'sn');

        self::$refundLog = RefundLog::create([
            'sn' => $sn,
            'record_id' => $refundRecordId,
            'user_id' => $order['user_id'],
            'handle_id' => $handleId,
            'order_amount' => $order['order_amount'],
            'refund_amount' => $refundAmount,
            'refund_status' => $refundStatus
        ]);
    }

}
