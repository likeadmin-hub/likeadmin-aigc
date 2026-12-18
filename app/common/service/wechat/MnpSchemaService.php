<?php

namespace app\common\service\wechat;

use think\facade\Db;

/**
 * Ensures tables for mini-program subscribe messages and traffic-master ad rewards exist.
 */
final class MnpSchemaService
{
    private static bool $ensured = false;

    public static function ensureTables(): void
    {
        if (self::$ensured) {
            return;
        }
        $prefix = (string)config('database.connections.mysql.prefix', 'la_');
        if (!preg_match('/^[a-zA-Z0-9_]*$/D', $prefix)) {
            $prefix = 'la_';
        }

        foreach (self::ddlStatements($prefix) as $sql) {
            Db::execute($sql);
        }
        self::$ensured = true;
    }

    public static function resetCache(): void
    {
        self::$ensured = false;
    }

    /**
     * @return string[]
     */
    public static function ddlStatements(string $prefix = 'la_'): array
    {
        return [
            "CREATE TABLE IF NOT EXISTS `{$prefix}tenant_mnp_subscribe_template` (
                `id` int unsigned NOT NULL AUTO_INCREMENT,
                `tenant_id` int unsigned NOT NULL DEFAULT 0 COMMENT '租户ID',
                `appid` varchar(64) NOT NULL DEFAULT '' COMMENT '所属小程序AppID',
                `scene_key` varchar(64) NOT NULL DEFAULT '' COMMENT '业务场景标识',
                `group_key` varchar(32) NOT NULL DEFAULT '' COMMENT '订阅分组标识',
                `status` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '状态:0关闭,1开启',
                `source_mode` varchar(16) NOT NULL DEFAULT 'manual' COMMENT '来源:auto/sync/manual',
                `tmpl_id` varchar(128) NOT NULL DEFAULT '' COMMENT '微信订阅模板ID',
                `wechat_tid` varchar(64) NOT NULL DEFAULT '' COMMENT '微信公共模板库TID',
                `title` varchar(128) NOT NULL DEFAULT '' COMMENT '模板标题',
                `template_content` text COMMENT '微信模板原始内容',
                `field_mapping_json` text COMMENT '字段映射JSON',
                `page_path` varchar(255) NOT NULL DEFAULT '' COMMENT '点击跳转页面路径',
                `miniprogram_state` varchar(16) NOT NULL DEFAULT 'formal' COMMENT '跳转小程序版本:formal/trial/developer',
                `create_time` int unsigned NOT NULL DEFAULT 0,
                `update_time` int unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_tenant_app_scene` (`tenant_id`, `appid`, `scene_key`),
                KEY `idx_tenant_group` (`tenant_id`, `appid`, `group_key`, `status`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='租户小程序订阅消息模板配置'",

            "CREATE TABLE IF NOT EXISTS `{$prefix}tenant_mnp_subscribe_quota` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `tenant_id` int unsigned NOT NULL DEFAULT 0 COMMENT '租户ID',
                `appid` varchar(64) NOT NULL DEFAULT '' COMMENT '所属小程序AppID',
                `user_id` int unsigned NOT NULL DEFAULT 0 COMMENT '用户ID',
                `openid` varchar(128) NOT NULL DEFAULT '' COMMENT '用户小程序OpenID',
                `scene_key` varchar(64) NOT NULL DEFAULT '' COMMENT '业务场景标识',
                `tmpl_id` varchar(128) NOT NULL DEFAULT '' COMMENT '微信模板ID',
                `remain_count` int unsigned NOT NULL DEFAULT 0 COMMENT '剩余可发送次数',
                `last_status` varchar(24) NOT NULL DEFAULT '' COMMENT '最近授权状态:accept/reject/ban/filter',
                `last_subscribe_time` int unsigned NOT NULL DEFAULT 0 COMMENT '最近订阅时间',
                `last_send_time` int unsigned NOT NULL DEFAULT 0 COMMENT '最近发送时间',
                `create_time` int unsigned NOT NULL DEFAULT 0,
                `update_time` int unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_user_scene_tmpl` (`tenant_id`, `appid`, `user_id`, `scene_key`, `tmpl_id`),
                KEY `idx_tenant_user_scene` (`tenant_id`, `user_id`, `scene_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='租户小程序用户一次性订阅配额'",

            "CREATE TABLE IF NOT EXISTS `{$prefix}tenant_mnp_subscribe_log` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `tenant_id` int unsigned NOT NULL DEFAULT 0 COMMENT '租户ID',
                `appid` varchar(64) NOT NULL DEFAULT '' COMMENT '所属小程序AppID',
                `user_id` int unsigned NOT NULL DEFAULT 0 COMMENT '用户ID',
                `openid` varchar(128) NOT NULL DEFAULT '' COMMENT '接收者OpenID',
                `scene_key` varchar(64) NOT NULL DEFAULT '' COMMENT '场景标识',
                `tmpl_id` varchar(128) NOT NULL DEFAULT '' COMMENT '模板ID',
                `biz_type` varchar(48) NOT NULL DEFAULT '' COMMENT '业务类型',
                `biz_id` varchar(96) NOT NULL DEFAULT '' COMMENT '业务单号/ID',
                `idempotency_key` varchar(64) NOT NULL DEFAULT '' COMMENT '幂等去重键',
                `page_path` varchar(255) NOT NULL DEFAULT '' COMMENT '跳转路径',
                `miniprogram_state` varchar(16) NOT NULL DEFAULT 'formal' COMMENT '小程序版本',
                `payload_json` text COMMENT '发送data载荷JSON',
                `status` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '状态:0待发送,1发送中,2已送达,3失败,4已跳过',
                `attempts` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '尝试次数',
                `next_retry_time` int unsigned NOT NULL DEFAULT 0 COMMENT '下次重试时间戳',
                `wechat_errcode` int NOT NULL DEFAULT 0 COMMENT '微信错误码',
                `wechat_errmsg` varchar(255) NOT NULL DEFAULT '' COMMENT '微信返回说明',
                `sent_time` int unsigned NOT NULL DEFAULT 0 COMMENT '发送完成时间',
                `create_time` int unsigned NOT NULL DEFAULT 0,
                `update_time` int unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_idempotency` (`idempotency_key`),
                KEY `idx_dispatch` (`status`, `next_retry_time`, `id`),
                KEY `idx_tenant_scene` (`tenant_id`, `scene_key`, `create_time`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='租户小程序订阅消息发送日志'",

            "CREATE TABLE IF NOT EXISTS `{$prefix}tenant_mnp_ad_reward_log` (
                `id` bigint unsigned NOT NULL AUTO_INCREMENT,
                `tenant_id` int unsigned NOT NULL DEFAULT 0 COMMENT '租户ID',
                `user_id` int unsigned NOT NULL DEFAULT 0 COMMENT '用户ID',
                `ad_unit_id` varchar(128) NOT NULL DEFAULT '' COMMENT '激励广告位ID',
                `slot_key` varchar(64) NOT NULL DEFAULT '' COMMENT '广告位标识',
                `ticket` varchar(64) NOT NULL DEFAULT '' COMMENT '一次性核销票据',
                `reward_points` decimal(12,2) NOT NULL DEFAULT 0.00 COMMENT '奖励点数',
                `status` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '状态:0待核销,1已发放,2已过期作废',
                `prepare_time` int unsigned NOT NULL DEFAULT 0 COMMENT '开始观看时间戳',
                `claim_time` int unsigned NOT NULL DEFAULT 0 COMMENT '核销发放时间戳',
                `watch_seconds` int unsigned NOT NULL DEFAULT 0 COMMENT '观看耗时秒',
                `client_ip` varchar(64) NOT NULL DEFAULT '' COMMENT '客户端IP',
                `remark` varchar(255) NOT NULL DEFAULT '' COMMENT '备注',
                `create_time` int unsigned NOT NULL DEFAULT 0,
                `update_time` int unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_ticket` (`ticket`),
                KEY `idx_tenant_user_day` (`tenant_id`, `user_id`, `status`, `claim_time`),
                KEY `idx_tenant_created` (`tenant_id`, `create_time`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci COMMENT='租户小程序激励视频算力发放日志'",
        ];
    }
}
