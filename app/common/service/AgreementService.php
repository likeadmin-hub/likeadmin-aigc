<?php

namespace app\common\service;

class AgreementService
{
    public const TYPE_SERVICE = 'service';
    public const TYPE_PRIVACY = 'privacy';
    public const TYPE_COMMUNITY = 'community';
    public const TYPE_AI_USAGE = 'ai_usage';
    public const TYPE_PAID = 'paid';
    public const TYPE_POINTS_RULE = 'points_rule';
    public const TYPE_VOICEPRINT = 'voiceprint';
    public const TYPE_ACCOUNT_CANCEL = 'account_cancel';

    public const TYPES = [
        self::TYPE_SERVICE,
        self::TYPE_PRIVACY,
        self::TYPE_COMMUNITY,
        self::TYPE_AI_USAGE,
        self::TYPE_PAID,
        self::TYPE_POINTS_RULE,
        self::TYPE_VOICEPRINT,
        self::TYPE_ACCOUNT_CANCEL,
    ];

    private const DEFAULTS = [
        self::TYPE_SERVICE => [
            'title' => '用户服务协议',
            'content' => '<h2>1. 协议范围</h2><p>欢迎使用本平台提供的 AI 创作、素材管理、会员及积分等服务。您注册、登录、访问或使用本平台，即表示您已阅读并同意本协议。</p><h2>2. 账号使用</h2><p>您应妥善保管账号、密码及验证码，不得出租、出借、转让账号。因您主动泄露或保管不当造成的损失，由您自行承担。</p><h2>3. 服务规则</h2><p>您应依法、诚信、合理使用平台服务，不得利用本平台生成、传播违法违规、侵权、虚假、欺诈、低俗或危害他人权益的内容。</p><h2>4. 服务变更</h2><p>平台可根据产品迭代、合规要求或运营安排，对功能、计费、展示方式进行调整，并通过页面提示、公告或站内通知告知。</p><h2>5. 免责声明</h2><p>AI 生成内容受模型能力、输入提示、网络环境等因素影响，平台不保证结果完全符合您的预期。您应对生成内容的使用场景和合规性自行判断。</p>',
        ],
        self::TYPE_PRIVACY => [
            'title' => '隐私政策',
            'content' => '<h2>1. 信息收集</h2><p>为完成账号注册、登录、安全验证、内容生成、订单支付和客户服务，我们可能收集您主动提交的账号信息、联系方式、素材、提示词、订单记录及设备环境信息。</p><h2>2. 信息使用</h2><p>我们仅在实现产品功能、保障账号安全、履行交易、优化服务和满足法律法规要求的范围内使用相关信息。</p><h2>3. 信息存储与保护</h2><p>平台将采取合理的安全措施保护您的个人信息和创作数据，防止未经授权的访问、披露、篡改或丢失。</p><h2>4. 信息共享</h2><p>除完成支付、存储、内容安全审核、模型调用等必要服务外，我们不会向无关第三方出售或非法提供您的个人信息。</p><h2>5. 用户权利</h2><p>您可依法申请查询、更正、删除个人信息，或注销账号。具体处理方式以平台提供的客服或账号管理入口为准。</p>',
        ],
        self::TYPE_COMMUNITY => [
            'title' => '社区自律公约',
            'content' => '<h2>1. 友好创作</h2><p>请尊重他人，保持友善、理性和建设性的表达，不发布侮辱、骚扰、歧视、威胁或煽动对立的内容。</p><h2>2. 尊重版权</h2><p>上传素材、提示词、案例或作品时，请确保您拥有合法权利或已获得授权，不侵犯他人的肖像权、名誉权、著作权、商标权等合法权益。</p><h2>3. 内容边界</h2><p>不得发布违法违规、低俗色情、暴力恐怖、赌博诈骗、虚假宣传、恶意营销或破坏平台秩序的内容。</p><h2>4. 共同维护</h2><p>发现违规内容或异常行为时，可通过平台客服或举报入口反馈。平台有权依据规则进行提醒、下架、限制功能或封禁处理。</p>',
        ],
        self::TYPE_AI_USAGE => [
            'title' => 'AI功能使用须知',
            'content' => '<h2>1. 生成结果说明</h2><p>AI 生成结果由模型根据您的输入自动生成，可能存在不准确、不完整、不稳定或不符合预期的情况，请在使用前自行审核。</p><h2>2. 输入内容要求</h2><p>请勿输入国家法律法规禁止的内容，不得诱导模型生成违法违规、侵权、危险、歧视、色情、暴力或误导性内容。</p><h2>3. 权利与授权</h2><p>您上传的图片、视频、音频、文本等素材应具备合法来源。因素材或生成内容引发的权利争议，由提交和使用该内容的用户承担相应责任。</p><h2>4. 内容审核</h2><p>平台可能对提示词、上传素材和生成结果进行安全审核，并可对风险内容采取拒绝生成、隐藏、删除或限制访问等措施。</p><h2>5. 商用提示</h2><p>如您将 AI 生成结果用于商业用途，请结合实际场景完成版权、肖像、品牌、广告合规等必要审查。</p>',
        ],
        self::TYPE_PAID => [
            'title' => '付费用户协议',
            'content' => '<h2>1. 购买说明</h2><p>积分、会员或其他付费权益属于站内虚拟权益，支付完成后将按页面展示规则充值或开通至当前账号，仅可用于平台指定功能。</p><h2>2. 使用规则</h2><p>虚拟权益不可转赠、不可提现，也不可兑换现金或其他未明确支持的权益。请结合实际需求选择对应套餐或积分包。</p><h2>3. 有效期说明</h2><p>充值积分、赠送积分、会员权益等可能存在不同有效期，具体以购买页、订单页或活动页面展示为准。</p><h2>4. 扣费与消耗</h2><p>使用 AI 生图、生视频、数字人、智能工具等功能时，系统会按页面提示或套餐规则扣减相应积分、次数或权益。</p><h2>5. 退款说明</h2><p>虚拟权益一经充值、开通或消耗，通常不支持无理由退款。若因系统异常导致未到账或重复扣费，可联系平台客服核实处理。</p>',
        ],
        self::TYPE_POINTS_RULE => [
            'title' => '积分规则',
            'content' => '<h2>1. 积分用途</h2><p>积分可用于平台内已开通的 AI 生图、生视频、数字人、智能工具等功能，具体可用范围以页面展示为准。</p><h2>2. 扣费方式</h2><p>不同功能会根据模型、清晰度、比例、时长、数量、输入素材或 Token 用量等参数计算消耗。提交前页面展示的预计消耗仅供参考，实际扣费以任务完成后的记录为准。</p><h2>3. 失败与退回</h2><p>若任务因系统或上游服务异常失败，平台会按实际规则退回未消耗积分。因用户主动取消、素材违规或参数不符合要求导致的处理方式，以页面提示和平台规则为准。</p><h2>4. 有效期</h2><p>充值积分、赠送积分、活动积分可能存在不同有效期，到期后未使用部分将自动失效。请在积分明细或相关页面查看到账和到期记录。</p><h2>5. 规则调整</h2><p>平台可能根据模型成本、供应商规则或运营策略调整积分单价、套餐和权益说明，调整后的规则将在对应页面展示并按最新配置执行。</p>',
        ],
        self::TYPE_VOICEPRINT => [
            'title' => '声纹采集协议',
            'content' => '<h2>1. 采集目的与范围</h2><p>当您使用本平台录音、音色克隆、数字人配音或声音创作功能时，平台将采集您主动录制的语音音频及由其提取的声纹特征，仅用于音色建模、语音合成、试听管理及您主动发起的相关创作任务。</p><h2>2. 合法授权与真实性承诺</h2><p>您承诺所录制或提交的声音为您本人真实声音，或已就他人声音取得合法、充分、明确的书面授权；您不得冒用他人声音，不得侵犯任何第三方的声音权、肖像权、名誉权、著作权及其他合法权益。</p><h2>3. 存储、使用与安全保护</h2><p>平台将采取合理的技术与管理措施妥善保存并保护您的语音音频与声纹数据，防止未经授权的访问、泄露、篡改或丢失。除为完成模型合成、云端存储及内容安全审核所必需的技术服务外，平台不会将您的声纹信息出售或提供给无关第三方。</p><h2>4. 禁止用途</h2><p>您不得将采集的声纹及生成的语音内容用于电信诈骗、虚假信息传播、冒充他人身份、诽谤侮辱、低俗违规或任何违反法律法规及公序良俗的用途。</p><h2>5. 撤回授权与删除</h2><p>您有权随时中止录音、删除已创建的音色或通过平台客服申请删除相关声纹数据。删除或撤回授权后，平台将按规则停止继续使用对应声纹特征，法律法规另有规定的除外。</p><h2>6. 确认与责任说明</h2><p>点击“同意并开始录音”即视为您已充分阅读、理解并同意本协议全部内容。因您未取得合法授权或违规使用声纹及合成内容引发的一切纠纷与法律责任，均由您自行承担。</p>',
        ],
        self::TYPE_ACCOUNT_CANCEL => [
            'title' => '账号注销须知',
            'content' => '<h2>1. 注销说明</h2><p>账号注销为不可逆操作。确认注销后，您的账号将被立即停用并退出所有登录设备，您将无法再使用原账号登录、查看或恢复账号下的任何数据与内容。</p><h2>2. 资产与权益处理</h2><p>注销账号即视为您自愿放弃当前账号内尚未使用的全部权益，包括但不限于剩余积分/点数、会员套餐、优惠权益、分销未结算权益以及历史创作内容、数字人形象与音色资产。</p><h2>3. 第三方绑定解除</h2><p>账号注销后，与当前账号关联的手机号及微信等第三方登录绑定将被解除，您无法再通过原绑定关系找回该账号。</p><h2>4. 重新注册说明</h2><p>注销完成后，您仍可使用原手机号或微信号重新注册新的平台账号，但新账号不包含原账号的任何历史资产、权益或记录。</p><h2>5. 法律责任与信息留存</h2><p>注销账号并不免除您注销前因使用平台服务所应承担的法律责任。对于法律法规要求留存的交易订单、财务结算及安全审计记录，平台将在法定期限内依法留存并采取安全保护措施。</p>',
        ],
    ];

    public static function normalizeType(string $type): string
    {
        $type = strtolower(trim($type));
        return in_array($type, self::TYPES, true) ? $type : self::TYPE_SERVICE;
    }

    public static function getPolicy(string $type): array
    {
        $type = self::normalizeType($type);
        $default = self::DEFAULTS[$type];
        $title = trim((string)ConfigService::get('agreement', $type . '_title', ''));
        $content = trim((string)ConfigService::get('agreement', $type . '_content', ''));
        $defaultTitle = self::applyPointUnit($default['title']);
        $defaultContent = self::applyPointUnit($default['content']);

        return [
            'type' => $type,
            'title' => $title !== '' ? $title : $defaultTitle,
            'content' => get_file_domain($content !== '' ? $content : $defaultContent),
        ];
    }

    private static function applyPointUnit(string $text): string
    {
        $unit = PointUnitService::unit();
        return str_replace(['积分规则', '积分包', '积分明细', '积分'], [$unit . '规则', $unit . '包', $unit . '明细', $unit], $text);
    }

    public static function getAgreementConfig(): array
    {
        $config = [];
        foreach (self::TYPES as $type) {
            $policy = self::getPolicy($type);
            $config[$type . '_title'] = $policy['title'];
            $config[$type . '_content'] = $policy['content'];
        }
        return $config;
    }

    public static function saveAgreementConfig(array $params): void
    {
        foreach (self::TYPES as $type) {
            $titleKey = $type . '_title';
            $contentKey = $type . '_content';
            if (array_key_exists($titleKey, $params)) {
                ConfigService::set('agreement', $titleKey, $params[$titleKey] ?? '');
            }
            if (array_key_exists($contentKey, $params)) {
                ConfigService::set('agreement', $contentKey, clear_file_domain($params[$contentKey] ?? ''));
            }
        }
    }
}
