CREATE TABLE IF NOT EXISTS `la_aigc_product_detail_project` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `title` varchar(100) NOT NULL,
  `status` varchar(24) NOT NULL DEFAULT 'draft',
  `revision` int unsigned NOT NULL DEFAULT 1,
  `profile_json` mediumtext NOT NULL,
  `profile_hash` char(64) NOT NULL,
  `plan_hash` char(64) NOT NULL DEFAULT '',
  `confirmed_hash` char(64) NOT NULL DEFAULT '',
  `generation_key` varchar(80) NOT NULL DEFAULT '',
  `render_hash` char(64) NOT NULL DEFAULT '',
  `render_json` mediumtext NOT NULL,
  `active_job_id` bigint unsigned NOT NULL DEFAULT 0,
  `error_code` varchar(48) NOT NULL DEFAULT '',
  `create_time` int unsigned NOT NULL,
  `update_time` int unsigned NOT NULL,
  `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_owner` (`tenant_id`, `user_id`, `delete_time`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='A+ 详情页项目';

CREATE TABLE IF NOT EXISTS `la_aigc_product_detail_section` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `project_id` bigint unsigned NOT NULL,
  `section_key` varchar(32) NOT NULL,
  `position` tinyint unsigned NOT NULL,
  `revision` int unsigned NOT NULL DEFAULT 1,
  `plan_json` mediumtext NOT NULL,
  `layout_json` mediumtext NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_project_position` (`tenant_id`, `project_id`, `position`),
  UNIQUE KEY `uk_project_section` (`tenant_id`, `project_id`, `section_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='A+ 详情页分屏';

CREATE TABLE IF NOT EXISTS `la_aigc_product_detail_job` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `project_id` bigint unsigned NOT NULL,
  `phase` varchar(16) NOT NULL,
  `state` varchar(16) NOT NULL DEFAULT 'pending',
  `idempotency_key` varchar(80) NOT NULL,
  `input_hash` char(64) NOT NULL,
  `input_json` mediumtext NOT NULL,
  `result_json` mediumtext NOT NULL,
  `lease_token` char(32) NOT NULL DEFAULT '',
  `lease_until` int unsigned NOT NULL DEFAULT 0,
  `attempt` int unsigned NOT NULL DEFAULT 0,
  `error_code` varchar(48) NOT NULL DEFAULT '',
  `create_time` int unsigned NOT NULL,
  `update_time` int unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_request` (`tenant_id`, `user_id`, `project_id`, `phase`, `idempotency_key`),
  KEY `idx_queue` (`state`, `lease_until`, `id`),
  KEY `idx_project` (`tenant_id`, `user_id`, `project_id`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='A+ 详情页后台任务';

CREATE TABLE IF NOT EXISTS `la_aigc_product_detail_creation_config` (
  `tenant_id` int unsigned NOT NULL,
  `config_json` mediumtext NOT NULL,
  `update_time` int unsigned NOT NULL,
  PRIMARY KEY (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='A+ 详情页算力和提示词配置';
