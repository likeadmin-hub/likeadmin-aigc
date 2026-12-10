CREATE TABLE IF NOT EXISTS `la_tenant_builtin_media` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL,
  `destination` char(64) NOT NULL,
  `asset_id` char(64) NOT NULL,
  `object_key` varchar(512) NOT NULL DEFAULT '',
  `status` varchar(12) NOT NULL DEFAULT 'pending',
  `attempts` int unsigned NOT NULL DEFAULT 0,
  `available_at` bigint unsigned NOT NULL DEFAULT 0,
  `lease` char(32) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `tenant_destination_asset` (`tenant_id`,`destination`,`asset_id`),
  KEY `due` (`status`,`available_at`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `la_dev_crontab` (`name`,`type`,`system`,`remark`,`command`,`params`,`status`,`expression`,`error`,`last_time`,`time`,`max_time`,`create_time`,`update_time`,`delete_time`)
SELECT '租户内置素材同步',1,1,'将已启用应用的内置素材复制并校验到租户对象存储','storage:sync-builtin','',1,'* * * * *','',0,0,0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP(),NULL
WHERE NOT EXISTS (SELECT 1 FROM `la_dev_crontab` WHERE `command`='storage:sync-builtin' AND (`delete_time` IS NULL OR `delete_time`=0));
