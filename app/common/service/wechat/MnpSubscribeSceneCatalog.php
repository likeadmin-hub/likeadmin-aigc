<?php

namespace app\common\service\wechat;

/**
 * Standard business scenes and semantic matching rules for mini-program subscribe messages.
 */
final class MnpSubscribeSceneCatalog
{
    public const SCENE_PAY_SUCCESS = 'pay_success';
    public const SCENE_REFUND_RESULT = 'refund_result';
    public const SCENE_AI_TASK_SUCCESS = 'ai_task_success';
    public const SCENE_AI_TASK_FAILED = 'ai_task_failed';
    public const SCENE_WITHDRAW_AUDIT = 'withdraw_audit';
    public const SCENE_COMMISSION_SETTLED = 'commission_settled';
    public const SCENE_QUOTA_LOW_ALERT = 'quota_low_alert';
    public const SCENE_MEMBER_EXPIRE = 'member_expire';

    public const GROUP_PAYMENT = 'payment';
    public const GROUP_AI_TASK = 'ai_task';
    public const GROUP_DISTRIBUTION = 'distribution';
    public const GROUP_ACCOUNT_ALERT = 'account_alert';

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function all(): array
    {
        return [
            self::SCENE_PAY_SUCCESS => [
                'scene_key' => self::SCENE_PAY_SUCCESS,
                'group_key' => self::GROUP_PAYMENT,
                'group_name' => '支付与订单组',
                'name' => '支付成功通知',
                'description' => '算力充值、会员套餐或虚拟支付订单支付成功后通知用户',
                'default_page' => '/packages/pages/recharge_record/recharge_record',
                'subscribe_trigger_hint' => '用户在充值页点击「立即支付」或会员页点击「立即开通」时自动触发订阅',
                'title_keywords' => ['支付成功', '付款成功', '订单支付成功', '充值成功', '购买成功'],
                'available_vars' => [
                    ['key' => 'order_sn', 'label' => '订单编号', 'example' => 'RC202612180001', 'rule' => 'character_string'],
                    ['key' => 'goods_name', 'label' => '商品/套餐名称', 'example' => '100算力充值包', 'rule' => 'thing'],
                    ['key' => 'pay_amount', 'label' => '支付金额', 'example' => '¥19.90', 'rule' => 'amount'],
                    ['key' => 'pay_time', 'label' => '支付时间', 'example' => '2026年12月18日 15:30', 'rule' => 'time'],
                    ['key' => 'remark', 'label' => '备注说明', 'example' => '算力已到账，快去创作吧', 'rule' => 'thing'],
                ],
                'semantic_slots' => [
                    ['var' => 'order_sn', 'match' => ['订单号', '订单编号', '单号', '交易单号', '流水号']],
                    ['var' => 'goods_name', 'match' => ['商品', '名称', '套餐', '项目', '内容', '服务']],
                    ['var' => 'pay_amount', 'match' => ['金额', '费用', '实付', '价格', '支付']],
                    ['var' => 'pay_time', 'match' => ['时间', '日期']],
                    ['var' => 'remark', 'match' => ['备注', '提示', '说明', '温馨提示']],
                ],
            ],
            self::SCENE_REFUND_RESULT => [
                'scene_key' => self::SCENE_REFUND_RESULT,
                'group_key' => self::GROUP_PAYMENT,
                'group_name' => '支付与订单组',
                'name' => '退款结果通知',
                'description' => '订单退款成功或退款处理结果变更时通知用户',
                'default_page' => '/packages/pages/recharge_record/recharge_record',
                'subscribe_trigger_hint' => '与「支付成功通知」同组，在支付下单时一并引导订阅（单次最多3条）',
                'title_keywords' => ['退款通知', '退款结果', '退款成功', '售后退款'],
                'available_vars' => [
                    ['key' => 'order_sn', 'label' => '订单编号', 'example' => 'RC202612180001', 'rule' => 'character_string'],
                    ['key' => 'refund_amount', 'label' => '退款金额', 'example' => '¥19.90', 'rule' => 'amount'],
                    ['key' => 'refund_status', 'label' => '退款状态', 'example' => '已退款', 'rule' => 'phrase'],
                    ['key' => 'refund_time', 'label' => '退款时间', 'example' => '2026年12月18日 16:00', 'rule' => 'time'],
                    ['key' => 'remark', 'label' => '退款说明', 'example' => '款项将原路退回您的支付账户', 'rule' => 'thing'],
                ],
                'semantic_slots' => [
                    ['var' => 'order_sn', 'match' => ['订单号', '订单编号', '退款单号', '单号']],
                    ['var' => 'refund_amount', 'match' => ['退款金额', '金额', '费用']],
                    ['var' => 'refund_status', 'match' => ['状态', '结果']],
                    ['var' => 'refund_time', 'match' => ['时间', '日期']],
                    ['var' => 'remark', 'match' => ['原因', '备注', '说明', '商品', '温馨提示']],
                ],
            ],
            self::SCENE_AI_TASK_SUCCESS => [
                'scene_key' => self::SCENE_AI_TASK_SUCCESS,
                'group_key' => self::GROUP_AI_TASK,
                'group_name' => 'AI创作任务组',
                'name' => 'AI任务完成通知',
                'description' => '生图、生视频、音乐、数字人、声音克隆及AI工具异步任务完成时通知用户',
                'default_page' => '/packages/pages/asset_center/index',
                'subscribe_trigger_hint' => '用户在生图/视频/音乐/数字人等页面点击「立即生成 / 提交任务」时同步触发订阅',
                'title_keywords' => ['任务完成', '生成完成', '制作完成', '任务进度', '作品生成', '处理完成', '服务进度'],
                'available_vars' => [
                    ['key' => 'task_name', 'label' => '任务名称', 'example' => 'AI图像生成', 'rule' => 'thing'],
                    ['key' => 'task_status', 'label' => '任务状态', 'example' => '已完成', 'rule' => 'phrase'],
                    ['key' => 'finish_time', 'label' => '完成时间', 'example' => '2026年12月18日 15:40', 'rule' => 'time'],
                    ['key' => 'remark', 'label' => '备注提示', 'example' => '作品已生成，点击立即查看下载', 'rule' => 'thing'],
                ],
                'semantic_slots' => [
                    ['var' => 'task_name', 'match' => ['任务', '名称', '项目', '作品', '内容', '类型', '服务']],
                    ['var' => 'task_status', 'match' => ['状态', '结果', '进度']],
                    ['var' => 'finish_time', 'match' => ['时间', '日期']],
                    ['var' => 'remark', 'match' => ['备注', '提示', '说明', '详情', '温馨提示']],
                ],
            ],
            self::SCENE_AI_TASK_FAILED => [
                'scene_key' => self::SCENE_AI_TASK_FAILED,
                'group_key' => self::GROUP_AI_TASK,
                'group_name' => 'AI创作任务组',
                'name' => 'AI任务失败/退费通知',
                'description' => '异步创作任务执行失败并退回算力时及时通知用户',
                'default_page' => '/packages/pages/asset_center/index',
                'subscribe_trigger_hint' => '与「AI任务完成通知」同组，用户点击「立即生成」时一次弹窗同时订阅',
                'title_keywords' => ['任务失败', '处理结果', '任务状态', '任务进度', '制作结果', '生成结果'],
                'available_vars' => [
                    ['key' => 'task_name', 'label' => '任务名称', 'example' => 'AI视频生成', 'rule' => 'thing'],
                    ['key' => 'task_status', 'label' => '任务状态', 'example' => '生成失败', 'rule' => 'phrase'],
                    ['key' => 'fail_reason', 'label' => '失败说明', 'example' => '生成超时，已退回预扣算力', 'rule' => 'thing'],
                    ['key' => 'finish_time', 'label' => '处理时间', 'example' => '2026年12月18日 15:45', 'rule' => 'time'],
                ],
                'semantic_slots' => [
                    ['var' => 'task_name', 'match' => ['任务', '名称', '项目', '作品', '内容', '类型']],
                    ['var' => 'task_status', 'match' => ['状态', '结果', '进度']],
                    ['var' => 'fail_reason', 'match' => ['原因', '备注', '提示', '说明', '详情', '温馨提示']],
                    ['var' => 'finish_time', 'match' => ['时间', '日期']],
                ],
            ],
            self::SCENE_WITHDRAW_AUDIT => [
                'scene_key' => self::SCENE_WITHDRAW_AUDIT,
                'group_key' => self::GROUP_DISTRIBUTION,
                'group_name' => '分销与收益组',
                'name' => '提现审核结果通知',
                'description' => '分销佣金提现审核通过、打款完成或驳回时通知用户',
                'default_page' => '/pages/distribution/withdrawal',
                'subscribe_trigger_hint' => '用户在分销提现页点击「申请提现」按钮时触发订阅',
                'title_keywords' => ['提现审核', '提现结果', '提现通知', '提现到账', '审核结果'],
                'available_vars' => [
                    ['key' => 'withdraw_amount', 'label' => '提现金额', 'example' => '¥100.00', 'rule' => 'amount'],
                    ['key' => 'audit_status', 'label' => '审核状态', 'example' => '审核通过', 'rule' => 'phrase'],
                    ['key' => 'audit_time', 'label' => '审核时间', 'example' => '2026年12月18日 16:10', 'rule' => 'time'],
                    ['key' => 'remark', 'label' => '审核说明', 'example' => '提现已打款，请注意查收', 'rule' => 'thing'],
                ],
                'semantic_slots' => [
                    ['var' => 'withdraw_amount', 'match' => ['金额', '提现']],
                    ['var' => 'audit_status', 'match' => ['状态', '结果']],
                    ['var' => 'audit_time', 'match' => ['时间', '日期']],
                    ['var' => 'remark', 'match' => ['原因', '备注', '说明', '提示', '方式']],
                ],
            ],
            self::SCENE_COMMISSION_SETTLED => [
                'scene_key' => self::SCENE_COMMISSION_SETTLED,
                'group_key' => self::GROUP_DISTRIBUTION,
                'group_name' => '分销与收益组',
                'name' => '分销佣金到账通知',
                'description' => '下级订单分销佣金结算入账时通知推广员',
                'default_page' => '/pages/distribution/distribution',
                'subscribe_trigger_hint' => '与「提现审核结果通知」同组，或在分销中心点击「开启收益提醒」时触发',
                'title_keywords' => ['佣金到账', '收益到账', '分销佣金', '返利到账', '收益通知', '入账通知'],
                'available_vars' => [
                    ['key' => 'commission_amount', 'label' => '到账佣金', 'example' => '¥15.00', 'rule' => 'amount'],
                    ['key' => 'source_desc', 'label' => '收益来源', 'example' => '好友充值订单返佣', 'rule' => 'thing'],
                    ['key' => 'settle_time', 'label' => '到账时间', 'example' => '2026年12月18日 16:20', 'rule' => 'time'],
                    ['key' => 'remark', 'label' => '备注说明', 'example' => '佣金已计入可提现余额', 'rule' => 'thing'],
                ],
                'semantic_slots' => [
                    ['var' => 'commission_amount', 'match' => ['金额', '佣金', '收益', '返利']],
                    ['var' => 'source_desc', 'match' => ['来源', '类型', '项目', '商品', '内容', '名称']],
                    ['var' => 'settle_time', 'match' => ['时间', '日期']],
                    ['var' => 'remark', 'match' => ['备注', '说明', '提示', '余额']],
                ],
            ],
            self::SCENE_QUOTA_LOW_ALERT => [
                'scene_key' => self::SCENE_QUOTA_LOW_ALERT,
                'group_key' => self::GROUP_ACCOUNT_ALERT,
                'group_name' => '算力与会员提醒组',
                'name' => '算力不足提醒',
                'description' => '用户剩余算力低于预警阈值时推送提醒（联动点数提醒模块）',
                'default_page' => '/packages/pages/recharge/recharge',
                'subscribe_trigger_hint' => '用户在「点数提醒」页或个人中心点击「开启微信提醒」时触发订阅',
                'title_keywords' => ['余额不足', '余额变动', '账户余额', '额度不足', '点数不足', '余量提醒', '消费提醒', '积分变动', '账户变动'],
                'available_vars' => [
                    ['key' => 'balance', 'label' => '当前余额', 'example' => '5.00算力', 'rule' => 'thing'],
                    ['key' => 'threshold', 'label' => '预警阈值', 'example' => '10.00算力', 'rule' => 'thing'],
                    ['key' => 'alert_time', 'label' => '提醒时间', 'example' => '2026年12月18日 17:00', 'rule' => 'time'],
                    ['key' => 'remark', 'label' => '提醒说明', 'example' => '您的算力余额不足，请及时补充', 'rule' => 'thing'],
                ],
                'semantic_slots' => [
                    ['var' => 'balance', 'match' => ['余额', '剩余', '当前', '数量', '额度']],
                    ['var' => 'threshold', 'match' => ['阈值', '下限', '类型', '名称', '项目']],
                    ['var' => 'alert_time', 'match' => ['时间', '日期']],
                    ['var' => 'remark', 'match' => ['备注', '提示', '说明', '温馨提示', '内容']],
                ],
            ],
            self::SCENE_MEMBER_EXPIRE => [
                'scene_key' => self::SCENE_MEMBER_EXPIRE,
                'group_key' => self::GROUP_ACCOUNT_ALERT,
                'group_name' => '算力与会员提醒组',
                'name' => '会员到期提醒',
                'description' => '用户付费会员即将到期（默认提前3天）时推送续费提醒',
                'default_page' => '/packages/pages/membership/membership',
                'subscribe_trigger_hint' => '用户在会员页开通/点击「开启到期提醒」或与算力不足提醒同组订阅',
                'title_keywords' => ['会员到期', '服务到期', '套餐到期', '到期提醒', '续费提醒'],
                'available_vars' => [
                    ['key' => 'plan_name', 'label' => '会员套餐名称', 'example' => '专业版会员', 'rule' => 'thing'],
                    ['key' => 'expire_time', 'label' => '到期时间', 'example' => '2026年12月21日 23:59', 'rule' => 'time'],
                    ['key' => 'remain_days', 'label' => '剩余天数', 'example' => '3天', 'rule' => 'thing'],
                    ['key' => 'remark', 'label' => '温馨提示', 'example' => '续费即可持续享受会员专属权益', 'rule' => 'thing'],
                ],
                'semantic_slots' => [
                    ['var' => 'plan_name', 'match' => ['会员', '套餐', '名称', '等级', '服务', '项目']],
                    ['var' => 'expire_time', 'match' => ['到期时间', '有效期', '截止', '时间', '日期']],
                    ['var' => 'remain_days', 'match' => ['剩余', '天数', '状态']],
                    ['var' => 'remark', 'match' => ['备注', '提示', '说明', '温馨提示', '内容']],
                ],
            ],
        ];
    }

    public static function get(string $sceneKey): ?array
    {
        return self::all()[$sceneKey] ?? null;
    }

    /**
     * @return string[]
     */
    public static function sceneKeys(): array
    {
        return array_keys(self::all());
    }
}
