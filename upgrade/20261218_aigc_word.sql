CREATE TABLE IF NOT EXISTS `la_aigc_word_config` (
  tenant_id int unsigned NOT NULL,
  status tinyint unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `la_aigc_word_template` (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  tenant_id int unsigned NOT NULL,
  title varchar(80) NOT NULL,
  revision int unsigned NOT NULL,
  digest char(64) NOT NULL,
  fields text NOT NULL,
  source_docx mediumblob NOT NULL,
  published tinyint unsigned NOT NULL DEFAULT 1,
  create_time int unsigned NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY tenant_revision (tenant_id,title,revision),
  KEY tenant_visible (tenant_id,published,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT IGNORE INTO `la_app` (`code`,`name`,`icon`,`description`,`category`,`cover`,`client_tags`,`is_builtin`,`sort`,`current_version`,`status`,`expire_policy`,`install_time`,`update_time`) VALUES
('aigc_word','AI 文档','resource/image/common/menu_generator.png','从 Agent 文档创作生成可编辑 Word，支持内置和租户专属模板。','aigc','','tenant,pc',1,878,'1.0.0','installed','allow',UNIX_TIMESTAMP(),UNIX_TIMESTAMP());
INSERT IGNORE INTO `la_app_version` (`app_code`,`version`,`require_core`,`package_path`,`manifest_json`,`changelog`,`status`,`create_time`) VALUES
('aigc_word','1.0.0','>=1.0.0','local','{"code":"aigc_word","name":"AI 文档","version":"1.0.0","require_core":">=1.0.0","description":"从 Agent 文档创作生成可编辑 Word，支持内置和租户专属模板。","changelog":"1. 新增放假通知、会议纪要和租户专属文档模板。","icon":"resource/image/common/menu_generator.png","category":"aigc","cover":"","is_builtin":1,"expire_policy":"allow","sort":878,"frontends":["tenant","pc"],"api_prefix":"/app/aigc_word","migrations":"migrations","frontend_entries":[{"terminal":"tenant","entry_key":"aigc_word_tenant","name":"AI 文档","path":"/admin/aigc-word/templates","icon":"el-icon-Document","sort":93,"status":1},{"terminal":"pc","entry_key":"aigc_word","name":"AI 文档","path":"/app/aigc_llm?agent=chat&tool=document","icon":"resource/image/common/menu_generator.png","sort":93,"status":1}],"menus":"menus/tenant.json","permissions":"permissions/tenant.json"}','1. 新增放假通知、会议纪要和租户专属文档模板。',1,UNIX_TIMESTAMP());
INSERT IGNORE INTO `la_app_frontend_entry` (`app_code`,`terminal`,`entry_key`,`name`,`path`,`icon`,`sort`,`status`,`meta`,`update_time`) VALUES
('aigc_word','tenant','aigc_word_tenant','AI 文档','/admin/aigc-word/templates','el-icon-Document',93,1,'{}',UNIX_TIMESTAMP()),
('aigc_word','pc','aigc_word','AI 文档','/app/aigc_llm?agent=chat&tool=document','resource/image/common/menu_generator.png',93,1,'{}',UNIX_TIMESTAMP());
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT t.id,0,'M','AI 文档',93,'el-icon-Document','','aigc-word','','aigc_word_tenant','app','aigc_word',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM  `la_tenant` t WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_word_tenant' AND app_code='aigc_word' AND tenant_id=t.id);
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT t.id,(SELECT id FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_word_tenant' AND app_code='aigc_word' AND tenant_id=t.id LIMIT 1),'C','文档模板',30,'','app.aigc_word.manage/templates','templates','apps/aigc_word/templates','aigc_word_tenant_templates','app','aigc_word',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM  `la_tenant` t WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_word_tenant_templates' AND app_code='aigc_word' AND tenant_id=t.id);
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT t.id,(SELECT id FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_word_tenant_templates' AND app_code='aigc_word' AND tenant_id=t.id LIMIT 1),'A','上传模板',10,'','app.aigc_word.manage/upload','','','aigc_word_tenant_upload','app','aigc_word',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM  `la_tenant` t WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_word_tenant_upload' AND app_code='aigc_word' AND tenant_id=t.id);
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT t.id,(SELECT id FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_word_tenant_templates' AND app_code='aigc_word' AND tenant_id=t.id LIMIT 1),'A','下架模板',10,'','app.aigc_word.manage/withdraw','','','aigc_word_tenant_withdraw','app','aigc_word',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM  `la_tenant` t WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_word_tenant_withdraw' AND app_code='aigc_word' AND tenant_id=t.id);
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT t.id,(SELECT id FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_word_tenant' AND app_code='aigc_word' AND tenant_id=t.id LIMIT 1),'C','创作配置',20,'','app.aigc_word.manage/detail','detail','apps/aigc_word/detail','aigc_word_tenant_detail','app','aigc_word',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM  `la_tenant` t WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_word_tenant_detail' AND app_code='aigc_word' AND tenant_id=t.id);
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT t.id,(SELECT id FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_word_tenant_detail' AND app_code='aigc_word' AND tenant_id=t.id LIMIT 1),'A','保存配置',10,'','app.aigc_word.manage/setup','','','aigc_word_tenant_setup','app','aigc_word',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM  `la_tenant` t WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_word_tenant_setup' AND app_code='aigc_word' AND tenant_id=t.id);
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT t.id,(SELECT id FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_word_tenant' AND app_code='aigc_word' AND tenant_id=t.id LIMIT 1),'C','创作记录',10,'','app.aigc_word.manage/lists','lists','apps/aigc_word/lists','aigc_word_tenant_lists','app','aigc_word',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM  `la_tenant` t WHERE NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_word_tenant_lists' AND app_code='aigc_word' AND tenant_id=t.id);
INSERT IGNORE INTO `la_app_api` (`app_code`,`api_path`,`api_method`,`permission_key`,`scene`,`need_login`,`need_role_permission`,`status`,`create_time`,`update_time`) VALUES
('aigc_word','app.aigc_word.template/lists','GET','aigc_word:template:lists','user',1,0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_word','app.aigc_word.manage/templates','GET','aigc_word:manage:templates','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_word','app.aigc_word.manage/upload','POST','aigc_word:manage:upload','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_word','app.aigc_word.manage/withdraw','POST','aigc_word:manage:withdraw','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_word','app.aigc_word.manage/detail','GET','aigc_word:manage:detail','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_word','app.aigc_word.manage/setup','POST','aigc_word:manage:setup','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_word','app.aigc_word.manage/lists','GET','aigc_word:manage:lists','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP());
INSERT IGNORE INTO `la_tenant_app` (tenant_id,app_code,version,buy_status,shelf_status,enable_status,expire_time,create_time,update_time) SELECT id,'aigc_word','1.0.0','paid','on','enabled',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant`;
