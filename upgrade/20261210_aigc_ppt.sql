CREATE TABLE IF NOT EXISTS `la_aigc_ppt_project` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `request_key` varchar(88) NOT NULL,
  `title` varchar(100) NOT NULL DEFAULT '',
  `mode` varchar(12) NOT NULL,
  `theme` varchar(20) NOT NULL,
  `page_count` int unsigned NOT NULL,
  `model` varchar(100) NOT NULL,
  `file_id` varchar(100) NOT NULL DEFAULT '',
  `file_name` varchar(180) NOT NULL DEFAULT '',
  `source` mediumtext NOT NULL,
  `image_model` varchar(100) NOT NULL DEFAULT '',
  `image_id` bigint unsigned NOT NULL DEFAULT 0,
  `cover` text NOT NULL,
  `outline` mediumtext NOT NULL,
  `slides` mediumtext NOT NULL,
  `result` text NOT NULL,
  `status` varchar(12) NOT NULL,
  `stage` varchar(12) NOT NULL,
  `phase` varchar(12) NOT NULL DEFAULT '',
  `attempt` int unsigned NOT NULL DEFAULT 1,
  `target_page` smallint NOT NULL DEFAULT -1,
  `parse_id` bigint unsigned NOT NULL DEFAULT 0,
  `error` varchar(255) NOT NULL DEFAULT '',
  `create_time` int unsigned NOT NULL,
  `update_time` int unsigned NOT NULL,
  `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_owner_request` (`tenant_id`,`user_id`,`request_key`),
  KEY `idx_owner_updated` (`tenant_id`,`user_id`,`delete_time`,`update_time`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI PPT 工作室项目';

INSERT IGNORE INTO `la_app` (`code`,`name`,`icon`,`description`,`category`,`cover`,`client_tags`,`install_count`,`view_count`,`is_builtin`,`sort`,`current_version`,`status`,`expire_policy`,`install_time`,`update_time`) VALUES
('aigc_ppt','AI PPT 工作室','resource/image/common/menu_generator.png','从主题、文本或文档生成可编辑的演示文稿。','aigc','','pc',0,0,1,879,'1.0.0','installed','allow',1796860800,1796860800);
INSERT IGNORE INTO `la_app_version` (`app_code`,`version`,`require_core`,`package_path`,`manifest_json`,`changelog`,`status`,`create_time`) VALUES
('aigc_ppt','1.0.0','>=1.0.0','local','{"code":"aigc_ppt","name":"AI PPT 工作室","version":"1.0.0","require_core":">=1.0.0","description":"从主题、文本或文档生成可编辑的演示文稿。","changelog":"1. 支持主题、文本、文档生成演示文稿。\\n2. 支持大纲编辑、逐页预览和 PPTX 下载。","icon":"resource/image/common/menu_generator.png","category":"aigc","cover":"","is_builtin":1,"expire_policy":"allow","sort":879,"frontends":["pc"],"api_prefix":"/app/aigc_ppt","migrations":"migrations","frontend_entries":[{"terminal":"pc","entry_key":"aigc_ppt","name":"AI PPT 工作室","path":"/app/aigc_ppt","icon":"resource/image/common/menu_generator.png","sort":94,"status":1}]}','1. 支持主题、文本、文档生成演示文稿。 2. 支持大纲编辑、逐页预览和 PPTX 下载。',1,1796860800);
INSERT IGNORE INTO `la_app_frontend_entry` (`app_code`,`terminal`,`entry_key`,`name`,`path`,`icon`,`sort`,`status`,`meta`,`update_time`) VALUES
('aigc_ppt','pc','aigc_ppt','AI PPT 工作室','/app/aigc_ppt','resource/image/common/menu_generator.png',94,1,'{}',1796860800);
INSERT IGNORE INTO `la_app_api` (`app_code`,`api_path`,`api_method`,`permission_key`,`scene`,`need_login`,`need_role_permission`,`status`,`create_time`,`update_time`) VALUES
('aigc_ppt','app.aigc_ppt.config/detail','GET','aigc_ppt:config:detail','user',0,0,1,1796860800,1796860800),
('aigc_ppt','app.aigc_ppt.task/upload','POST','aigc_ppt:task:upload','user',1,0,1,1796860800,1796860800),
('aigc_ppt','app.aigc_ppt.task/create','POST','aigc_ppt:task:create','user',1,0,1,1796860800,1796860800),
('aigc_ppt','app.aigc_ppt.task/render','POST','aigc_ppt:task:render','user',1,0,1,1796860800,1796860800),
('aigc_ppt','app.aigc_ppt.task/retry','POST','aigc_ppt:task:retry','user',1,0,1,1796860800,1796860800),
('aigc_ppt','app.aigc_ppt.task/detail','GET','aigc_ppt:task:detail','user',1,0,1,1796860800,1796860800),
('aigc_ppt','app.aigc_ppt.task/lists','GET','aigc_ppt:task:lists','user',1,0,1,1796860800,1796860800),
('aigc_ppt','app.aigc_ppt.task/delete','POST','aigc_ppt:task:delete','user',1,0,1,1796860800,1796860800);
INSERT IGNORE INTO `la_tenant_app` (`tenant_id`,`app_code`,`version`,`buy_status`,`shelf_status`,`enable_status`,`expire_time`,`create_time`,`update_time`)
SELECT `id`,'aigc_ppt','1.0.0','paid','on','enabled',0,1796860800,1796860800 FROM `la_tenant`;
