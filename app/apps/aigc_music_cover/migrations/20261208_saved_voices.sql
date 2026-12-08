CREATE TABLE IF NOT EXISTS `la_aigc_music_cover_voice` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `request_id` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `name` varchar(40) NOT NULL,
  `description` varchar(120) NOT NULL DEFAULT '',
  `reference_asset_id` int unsigned NOT NULL,
  `avatar_uri` varchar(500) NOT NULL DEFAULT '',
  `avatar_storage_scope` varchar(20) NOT NULL DEFAULT '',
  `avatar_storage_engine` varchar(30) NOT NULL DEFAULT '',
  `avatar_storage_domain` varchar(255) NOT NULL DEFAULT '',
  `create_time` int unsigned NOT NULL,
  `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_cover_voice_request` (`tenant_id`,`user_id`,`request_id`),
  KEY `idx_cover_voice_owner` (`tenant_id`,`user_id`,`delete_time`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='用户保存的音乐翻唱音色';
