CREATE TABLE IF NOT EXISTS `la_aigc_ppt_workflow` (
  `project_id` bigint unsigned NOT NULL,
  `options` mediumtext NOT NULL,
  `progress` mediumtext NULL,
  PRIMARY KEY (`project_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='演示稿创作设置和模板快照';

CREATE TABLE IF NOT EXISTS `la_aigc_ppt_config` (
  `tenant_id` int unsigned NOT NULL,
  `status` tinyint unsigned NOT NULL DEFAULT 1,
  `workflow` varchar(10) NOT NULL DEFAULT 'both',
  `max_pages` tinyint unsigned NOT NULL DEFAULT 16,
  PRIMARY KEY (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='平台和租户演示稿创作策略';
