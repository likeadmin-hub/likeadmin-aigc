CREATE TABLE IF NOT EXISTS `la_aigc_ppt_template` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `fingerprint` char(64) NOT NULL,
  `definition` text NOT NULL,
  `update_time` int unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `owner_design` (`tenant_id`,`user_id`,`fingerprint`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='用户导入的演示模板';
