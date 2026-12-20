-- Platform-level AI Skill registry (platform standards + tenant customizations + imported skills).
CREATE TABLE IF NOT EXISTS `la_ai_skill` (
    `id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '主键',
    `tenant_id` int unsigned NOT NULL DEFAULT '0' COMMENT '租户ID（0=平台公共）',
    `app_code` varchar(64) NOT NULL DEFAULT '*' COMMENT '适用应用标识（*=全平台通用，如 aigc_motion/aigc_ppt）',
    `code` varchar(64) NOT NULL DEFAULT '' COMMENT 'Skill 唯一编码（小写字母/数字/-/_）',
    `name` varchar(128) NOT NULL DEFAULT '' COMMENT 'Skill 名称',
    `category` varchar(64) NOT NULL DEFAULT '' COMMENT '分类（如 品牌营销/知识讲解/视觉特效/通用）',
    `summary` varchar(500) NOT NULL DEFAULT '' COMMENT '摘要（供 Agent 判断是否按需加载）',
    `content_md` longtext COMMENT 'Markdown 规范正文（不含执行脚本）',
    `source` varchar(24) NOT NULL DEFAULT 'platform' COMMENT '来源：builtin/platform/tenant/import',
    `source_path` varchar(255) NOT NULL DEFAULT '' COMMENT '内置目录相对路径或导入来源标识',
    `parent_id` int unsigned NOT NULL DEFAULT '0' COMMENT '克隆/覆写来源 Skill ID',
    `version` varchar(32) NOT NULL DEFAULT '1.0.0' COMMENT '版本号',
    `is_public` tinyint unsigned NOT NULL DEFAULT '1' COMMENT '平台 Skill 是否对租户开放可见（1=开放 0=仅平台）',
    `status` tinyint unsigned NOT NULL DEFAULT '1' COMMENT '状态：1=启用 0=停用/待审核',
    `risk_status` varchar(24) NOT NULL DEFAULT 'clean' COMMENT '安全扫描状态：clean/warning',
    `sort` int NOT NULL DEFAULT '0' COMMENT '排序（越大越靠前）',
    `meta_json` json DEFAULT NULL COMMENT '扩展元数据（封面/预览视频/作者/license/source_url/风险提示等）',
    `create_time` int unsigned NOT NULL DEFAULT '0' COMMENT '创建时间',
    `update_time` int unsigned NOT NULL DEFAULT '0' COMMENT '更新时间',
    `delete_time` int unsigned DEFAULT NULL COMMENT '软删除时间',
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_tenant_app_code` (`tenant_id`, `app_code`, `code`),
    KEY `idx_app_status_sort` (`app_code`, `status`, `sort`),
    KEY `idx_tenant_status` (`tenant_id`, `status`),
    KEY `idx_source` (`source`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='平台级 AI Skill 规范与模板表';

-- Platform admin menu: 技能库 under 系统/AI 应用管理 if ai_skill_platform does not exist.
INSERT INTO `la_system_menu` (pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
SELECT parent.id,'C','技能库','el-icon-Collection',35,'ai_skill/lists','ai_skill','ai_skill/index','','',0,1,0,'aigc_llm','app','ai_skill_platform',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_system_menu` parent
WHERE parent.app_code='aigc_llm' AND parent.source='app' AND parent.source_menu_key='aigc_llm_platform'
AND NOT EXISTS (SELECT 1 FROM `la_system_menu` existing WHERE existing.source_menu_key='ai_skill_platform');

-- Tenant admin menu: 技能库 under aigc_llm if ai_skill_tenant does not exist.
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
SELECT parent.tenant_id,parent.id,'C','技能库','el-icon-Collection',35,'ai_skill/lists','ai_skill','ai_skill/index','','',0,1,0,'aigc_llm','app','ai_skill_tenant',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu` parent
WHERE parent.app_code='aigc_llm' AND parent.source='app' AND parent.source_menu_key='aigc_llm'
AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` existing WHERE existing.tenant_id=parent.tenant_id AND existing.source_menu_key='ai_skill_tenant');
