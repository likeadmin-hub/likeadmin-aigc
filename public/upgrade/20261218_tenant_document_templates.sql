CREATE TABLE IF NOT EXISTS `la_aigc_word_template_setting` (
  tenant_id int unsigned NOT NULL,
  family varchar(80) NOT NULL,
  name varchar(80) NOT NULL,
  state varchar(16) NOT NULL,
  PRIMARY KEY (tenant_id,family)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `la_aigc_ppt_studio_template` (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  tenant_id int unsigned NOT NULL,
  template_id varchar(40) NOT NULL,
  name varchar(80) NOT NULL,
  style varchar(16) NOT NULL,
  fields text NOT NULL,
  revision int unsigned NOT NULL,
  state varchar(16) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY tenant_template (tenant_id,template_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT t.id,(SELECT id FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_word_tenant_templates' AND app_code='aigc_word' AND tenant_id=t.id LIMIT 1),'A','删除模板',10,'','app.aigc_word.manage/remove','','','aigc_word_tenant_remove','app','aigc_word',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM  `la_tenant` t WHERE EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_word_tenant_templates' AND app_code='aigc_word' AND tenant_id=t.id) AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_word_tenant_remove' AND app_code='aigc_word' AND tenant_id=t.id);
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT t.id,(SELECT id FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant' AND app_code='aigc_ppt' AND tenant_id=t.id LIMIT 1),'C','幻灯片模板',30,'','app.aigc_ppt.manage/templates','templates','apps/aigc_ppt/templates','aigc_ppt_tenant_templates','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM  `la_tenant` t WHERE EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant' AND app_code='aigc_ppt' AND tenant_id=t.id) AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant_templates' AND app_code='aigc_ppt' AND tenant_id=t.id);
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT t.id,(SELECT id FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant_templates' AND app_code='aigc_ppt' AND tenant_id=t.id LIMIT 1),'A','保存模板',10,'','app.aigc_ppt.manage/savetemplate','','','aigc_ppt_tenant_savetemplate','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM  `la_tenant` t WHERE EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant_templates' AND app_code='aigc_ppt' AND tenant_id=t.id) AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant_savetemplate' AND app_code='aigc_ppt' AND tenant_id=t.id);
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,sort,icon,perms,paths,component,source_menu_key,source,app_code,is_core,is_show,create_time,update_time) SELECT t.id,(SELECT id FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant_templates' AND app_code='aigc_ppt' AND tenant_id=t.id LIMIT 1),'A','模板上下架与删除',10,'','app.aigc_ppt.manage/templatestatus','','','aigc_ppt_tenant_templatestatus','app','aigc_ppt',0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM  `la_tenant` t WHERE EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant_templates' AND app_code='aigc_ppt' AND tenant_id=t.id) AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` WHERE source_menu_key='aigc_ppt_tenant_templatestatus' AND app_code='aigc_ppt' AND tenant_id=t.id);
INSERT IGNORE INTO `la_app_api` (`app_code`,`api_path`,`api_method`,`permission_key`,`scene`,`need_login`,`need_role_permission`,`status`,`create_time`,`update_time`) VALUES
('aigc_word','app.aigc_word.manage/remove','POST','aigc_word:manage:remove','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.manage/templates','GET','aigc_ppt:manage:templates','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.manage/savetemplate','POST','aigc_ppt:manage:savetemplate','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_ppt','app.aigc_ppt.manage/templatestatus','POST','aigc_ppt:manage:templatestatus','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP());
