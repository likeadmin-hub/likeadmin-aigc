CREATE TABLE IF NOT EXISTS `la_aigc_ppt_config` (
 tenant_id int unsigned NOT NULL, status tinyint unsigned NOT NULL DEFAULT 1, max_pages int unsigned NOT NULL DEFAULT 50,
 PRIMARY KEY(tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `la_aigc_ppt_policy` (
 tenant_id int unsigned NOT NULL, version int unsigned NOT NULL, admin_id int unsigned NOT NULL,
 settings mediumtext NOT NULL, create_time int unsigned NOT NULL, PRIMARY KEY(tenant_id,version)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `la_aigc_ppt_book` (
 id bigint unsigned NOT NULL AUTO_INCREMENT, tenant_id int unsigned NOT NULL, user_id int unsigned NOT NULL,
 request_key varchar(88) NOT NULL, fingerprint char(64) NOT NULL, title varchar(180) NOT NULL, revision int unsigned NOT NULL DEFAULT 0,
 document longtext NOT NULL, brief mediumtext NOT NULL, active_run bigint unsigned NOT NULL DEFAULT 0, page_count int unsigned NOT NULL DEFAULT 0,
 create_time int unsigned NOT NULL, update_time int unsigned NOT NULL, delete_time int unsigned NOT NULL DEFAULT 0,
 PRIMARY KEY(id), UNIQUE KEY owner_key(tenant_id,user_id,request_key), KEY owner_recent(tenant_id,user_id,delete_time,update_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `la_aigc_ppt_run` (
 id bigint unsigned NOT NULL AUTO_INCREMENT, tenant_id int unsigned NOT NULL, user_id int unsigned NOT NULL, project_id bigint unsigned NOT NULL,
 state varchar(30) NOT NULL, step int unsigned NOT NULL DEFAULT 0, base_revision int unsigned NOT NULL,
 policy mediumtext NOT NULL, context longtext NOT NULL, events mediumtext NOT NULL, error varchar(255) NOT NULL DEFAULT '',
 create_time int unsigned NOT NULL, update_time int unsigned NOT NULL,
 PRIMARY KEY(id), KEY project_runs(tenant_id,user_id,project_id,id), KEY admin_runs(tenant_id,state,create_time)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `la_aigc_ppt_change` (
 id bigint unsigned NOT NULL AUTO_INCREMENT, tenant_id int unsigned NOT NULL, user_id int unsigned NOT NULL,
 project_id bigint unsigned NOT NULL, command_id varchar(100) NOT NULL, fingerprint char(64) NOT NULL,
 revision int unsigned NOT NULL, action varchar(40) NOT NULL, document longtext NULL, create_time int unsigned NOT NULL,
 PRIMARY KEY(id), UNIQUE KEY project_command(project_id,command_id), KEY history(tenant_id,user_id,project_id,revision)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `la_aigc_ppt_asset` (
 id bigint unsigned NOT NULL AUTO_INCREMENT, tenant_id int unsigned NOT NULL, user_id int unsigned NOT NULL, kind varchar(24) NOT NULL,
 name varchar(180) NOT NULL, data mediumtext NOT NULL, create_time int unsigned NOT NULL,
 PRIMARY KEY(id), KEY owner_assets(tenant_id,user_id,kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `la_app` (`code`,`name`,`icon`,`description`,`category`,`cover`,`client_tags`,`install_count`,`view_count`,`is_builtin`,`sort`,`current_version`,`status`,`expire_policy`,`install_time`,`update_time`) VALUES
('aigc_ppt','AI PPT 工作室','resource/image/common/menu_generator.png','对话生成演示文稿，在线编辑并导出可编辑的 PowerPoint。','aigc','','platform,tenant,pc',0,0,1,879,'2.0.0','installed','allow',1796860800,1796860800);
INSERT IGNORE INTO `la_app_version` (`app_code`,`version`,`require_core`,`package_path`,`manifest_json`,`changelog`,`status`,`create_time`) VALUES
('aigc_ppt','2.0.0','>=1.0.0','local','{"code":"aigc_ppt","name":"AI PPT 工作室","version":"2.0.0","require_core":">=1.0.0","description":"对话生成演示文稿，在线编辑并导出可编辑的 PowerPoint。","changelog":"统一创作入口，按环节配置模型，支持对象编辑和文稿版本。","icon":"resource/image/common/menu_generator.png","category":"aigc","cover":"","is_builtin":1,"expire_policy":"allow","sort":879,"frontends":["platform","tenant","pc"],"api_prefix":"/app/aigc_ppt","migrations":"migrations","frontend_entries":[{"terminal":"tenant","entry_key":"aigc_ppt_tenant","name":"AI PPT 工作室","path":"/admin/aigc-ppt/detail","icon":"el-icon-Document","sort":94,"status":1},{"terminal":"platform","entry_key":"aigc_ppt_platform","name":"AI PPT 工作室","path":"/platform/aigc-ppt/detail","icon":"el-icon-Document","sort":94,"status":1},{"terminal":"pc","entry_key":"aigc_ppt","name":"AI PPT 工作室","path":"/app/aigc_ppt","icon":"resource/image/common/menu_generator.png","sort":94,"status":1}],"menus":"menus/tenant.json","platform_menus":"menus/platform.json","permissions":"permissions/tenant.json"}','统一创作入口，按环节配置模型，支持对象编辑和文稿版本。',1,UNIX_TIMESTAMP());
INSERT IGNORE INTO `la_app_frontend_entry` (`app_code`,`terminal`,`entry_key`,`name`,`path`,`icon`,`sort`,`status`,`meta`,`update_time`) VALUES
('aigc_ppt','tenant','aigc_ppt_tenant','AI PPT 工作室','/admin/aigc-ppt/detail','el-icon-Document',94,1,'{}',UNIX_TIMESTAMP()),
('aigc_ppt','platform','aigc_ppt_platform','AI PPT 工作室','/platform/aigc-ppt/detail','el-icon-Document',94,1,'{}',UNIX_TIMESTAMP()),
('aigc_ppt','pc','aigc_ppt','AI PPT 工作室','/app/aigc_ppt','resource/image/common/menu_generator.png',94,1,'{}',UNIX_TIMESTAMP());
INSERT IGNORE INTO `la_app_api` (`app_code`,`api_path`,`api_method`,`permission_key`,`scene`,`need_login`,`need_role_permission`,`status`,`create_time`,`update_time`) VALUES
('aigc_ppt','app.aigc_ppt.config/detail','GET','aigc_ppt:config:detail','user',0,0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.asset/upload','POST','aigc_ppt:asset:upload','user',1,0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.asset/image','GET','aigc_ppt:asset:image','user',1,0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.asset/references','GET','aigc_ppt:asset:references','user',1,0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.project/create','POST','aigc_ppt:project:create','user',1,0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.project/detail','GET','aigc_ppt:project:detail','user',1,0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.project/lists','GET','aigc_ppt:project:lists','user',1,0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.project/events','GET','aigc_ppt:project:events','user',1,0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.project/manage','POST','aigc_ppt:project:manage','user',1,0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.run/estimate','POST','aigc_ppt:run:estimate','user',1,0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.run/command','POST','aigc_ppt:run:command','user',1,0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.document/commit','POST','aigc_ppt:document:commit','user',1,0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.document/history','GET','aigc_ppt:document:history','user',1,0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.file/export','POST','aigc_ppt:file:export','user',1,0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.manage/detail','GET','aigc_ppt:manage:detail','platform_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.manage/models','GET','aigc_ppt:manage:models','platform_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.manage/preview','POST','aigc_ppt:manage:preview','platform_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.manage/setup','POST','aigc_ppt:manage:setup','platform_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.manage/lists','GET','aigc_ppt:manage:lists','platform_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.manage/record','GET','aigc_ppt:manage:record','platform_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.manage/detail','GET','aigc_ppt:manage:detail','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.manage/models','GET','aigc_ppt:manage:models','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.manage/preview','POST','aigc_ppt:manage:preview','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.manage/setup','POST','aigc_ppt:manage:setup','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.manage/lists','GET','aigc_ppt:manage:lists','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.manage/record','GET','aigc_ppt:manage:record','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP());
INSERT IGNORE INTO `la_tenant_app` (`tenant_id`,`app_code`,`version`,`buy_status`,`shelf_status`,`enable_status`,`expire_time`,`create_time`,`update_time`)
SELECT `id`,'aigc_ppt','2.0.0','paid','on','enabled',0,1796860800,1796860800 FROM `la_tenant`;
INSERT INTO `la_system_menu` (pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT 0,'M','AI PPT 工作室','94','el-icon-Document','','aigc-ppt','','aigc_ppt_platform','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_system_menu` WHERE source_menu_key='aigc_ppt_platform' AND app_code='aigc_ppt');
INSERT INTO `la_system_menu` (pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT (SELECT id FROM `la_system_menu` WHERE source_menu_key='aigc_ppt_platform' AND app_code='aigc_ppt' LIMIT 1),'C','创作配置','20','','app.aigc_ppt.manage/detail','detail','apps/aigc_ppt/detail','aigc_ppt_platform_detail','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_system_menu` WHERE source_menu_key='aigc_ppt_platform_detail' AND app_code='aigc_ppt');
INSERT INTO `la_system_menu` (pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT (SELECT id FROM `la_system_menu` WHERE source_menu_key='aigc_ppt_platform_detail' AND app_code='aigc_ppt' LIMIT 1),'A','保存配置','10','','app.aigc_ppt.manage/setup','','','aigc_ppt_platform_setup','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_system_menu` WHERE source_menu_key='aigc_ppt_platform_setup' AND app_code='aigc_ppt');
INSERT INTO `la_system_menu` (pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT (SELECT id FROM `la_system_menu` WHERE source_menu_key='aigc_ppt_platform_detail' AND app_code='aigc_ppt' LIMIT 1),'A','查看模型','10','','app.aigc_ppt.manage/models','','','aigc_ppt_platform_models','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_system_menu` WHERE source_menu_key='aigc_ppt_platform_models' AND app_code='aigc_ppt');
INSERT INTO `la_system_menu` (pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT (SELECT id FROM `la_system_menu` WHERE source_menu_key='aigc_ppt_platform_detail' AND app_code='aigc_ppt' LIMIT 1),'A','费用试算','10','','app.aigc_ppt.manage/preview','','','aigc_ppt_platform_preview','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_system_menu` WHERE source_menu_key='aigc_ppt_platform_preview' AND app_code='aigc_ppt');
INSERT INTO `la_system_menu` (pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT (SELECT id FROM `la_system_menu` WHERE source_menu_key='aigc_ppt_platform' AND app_code='aigc_ppt' LIMIT 1),'C','创作记录','10','','app.aigc_ppt.manage/lists','lists','apps/aigc_ppt/lists','aigc_ppt_platform_lists','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_system_menu` WHERE source_menu_key='aigc_ppt_platform_lists' AND app_code='aigc_ppt');
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT t.id,0,'M','AI PPT 工作室','94','el-icon-Document','','aigc-ppt','','aigc_ppt_tenant','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant` t WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant' AND tenant_id=t.id AND app_code='aigc_ppt');
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT t.id,(SELECT id FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant' AND tenant_id=t.id AND app_code='aigc_ppt' LIMIT 1),'C','创作配置','20','','app.aigc_ppt.manage/detail','detail','apps/aigc_ppt/detail','aigc_ppt_tenant_detail','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant` t WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant_detail' AND tenant_id=t.id AND app_code='aigc_ppt');
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT t.id,(SELECT id FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant_detail' AND tenant_id=t.id AND app_code='aigc_ppt' LIMIT 1),'A','保存配置','10','','app.aigc_ppt.manage/setup','','','aigc_ppt_tenant_setup','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant` t WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant_setup' AND tenant_id=t.id AND app_code='aigc_ppt');
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT t.id,(SELECT id FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant_detail' AND tenant_id=t.id AND app_code='aigc_ppt' LIMIT 1),'A','查看模型','10','','app.aigc_ppt.manage/models','','','aigc_ppt_tenant_models','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant` t WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant_models' AND tenant_id=t.id AND app_code='aigc_ppt');
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT t.id,(SELECT id FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant_detail' AND tenant_id=t.id AND app_code='aigc_ppt' LIMIT 1),'A','费用试算','10','','app.aigc_ppt.manage/preview','','','aigc_ppt_tenant_preview','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant` t WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant_preview' AND tenant_id=t.id AND app_code='aigc_ppt');
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT t.id,(SELECT id FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant' AND tenant_id=t.id AND app_code='aigc_ppt' LIMIT 1),'C','创作记录','10','','app.aigc_ppt.manage/lists','lists','apps/aigc_ppt/lists','aigc_ppt_tenant_lists','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant` t WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant_lists' AND tenant_id=t.id AND app_code='aigc_ppt');
INSERT INTO `la_system_menu` (pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT (SELECT id FROM `la_system_menu` WHERE source_menu_key='aigc_ppt_platform_lists' AND app_code='aigc_ppt' LIMIT 1),'A','查看详情','10','','app.aigc_ppt.manage/record','','','aigc_ppt_platform_record','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM `la_system_menu` WHERE source_menu_key='aigc_ppt_platform_record' AND app_code='aigc_ppt');
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT t.id,(SELECT id FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant_lists' AND tenant_id=t.id AND app_code='aigc_ppt' LIMIT 1),'A','查看详情','10','','app.aigc_ppt.manage/record','','','aigc_ppt_tenant_record','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant` t WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant_record' AND tenant_id=t.id AND app_code='aigc_ppt');
DELETE FROM `la_app_api` WHERE app_code='aigc_ppt' AND (api_path LIKE 'app.aigc_ppt.task/%' OR api_path LIKE 'app.aigc_ppt.template%');
DELETE FROM `la_system_menu` WHERE app_code='aigc_ppt' AND (perms LIKE 'app.aigc_ppt.template%' OR component='apps/aigc_ppt/templates');
UPDATE `la_app` SET current_version='2.0.0',client_tags='platform,tenant,pc',description='对话生成演示文稿，在线编辑并导出可编辑的 PowerPoint。' WHERE code='aigc_ppt';
UPDATE `la_tenant_app` SET version='2.0.0' WHERE app_code='aigc_ppt';
