INSERT IGNORE INTO `la_app_api` (`app_code`,`api_path`,`api_method`,`permission_key`,`scene`,`need_login`,`need_role_permission`,`status`,`create_time`,`update_time`) VALUES ('aigc_poster_remake','app.aigc_poster_remake.template/lists','GET','aigc_poster_remake:template:lists','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP());
INSERT IGNORE INTO `la_app_api` (`app_code`,`api_path`,`api_method`,`permission_key`,`scene`,`need_login`,`need_role_permission`,`status`,`create_time`,`update_time`) VALUES ('aigc_poster_remake','app.aigc_poster_remake.template/save','POST','aigc_poster_remake:template:save','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP());
INSERT IGNORE INTO `la_app_api` (`app_code`,`api_path`,`api_method`,`permission_key`,`scene`,`need_login`,`need_role_permission`,`status`,`create_time`,`update_time`) VALUES ('aigc_poster_remake','app.aigc_poster_remake.template/delete','POST','aigc_poster_remake:template:delete','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP());

UPDATE `la_tenant_system_menu` m
JOIN `la_tenant_system_menu` p ON p.tenant_id=m.tenant_id AND p.app_code='aigc_poster_remake' AND p.source='app' AND p.source_menu_key='aigc_poster_remake'
SET m.pid=p.id,m.type='C',m.name='灵感模板',m.sort=5,m.paths='template',m.component='apps/aigc_poster_remake/template',m.update_time=UNIX_TIMESTAMP()
WHERE m.app_code='aigc_poster_remake' AND m.source='app' AND m.source_menu_key='aigc_poster_remake_template_lists';

INSERT INTO `la_tenant_system_menu` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
SELECT p.tenant_id,p.id,'C','灵感模板','',5,'app.aigc_poster_remake.template/lists','template','apps/aigc_poster_remake/template','','',0,1,0,'aigc_poster_remake','app','aigc_poster_remake_template_lists',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu` p
WHERE p.app_code='aigc_poster_remake' AND p.source_menu_key='aigc_poster_remake' AND p.source='app'
  AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` m WHERE m.tenant_id=p.tenant_id AND m.app_code='aigc_poster_remake' AND m.source_menu_key='aigc_poster_remake_template_lists' AND m.source='app');

UPDATE `la_tenant_system_menu` m
JOIN `la_tenant_system_menu` p ON p.tenant_id=m.tenant_id AND p.app_code='aigc_poster_remake' AND p.source='app' AND p.source_menu_key='aigc_poster_remake_template_lists'
SET m.pid=p.id,m.type='A',m.name='保存灵感模板',m.sort=0,m.paths='',m.component='',m.update_time=UNIX_TIMESTAMP()
WHERE m.app_code='aigc_poster_remake' AND m.source='app' AND m.source_menu_key='aigc_poster_remake_template_save';

INSERT INTO `la_tenant_system_menu` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
SELECT p.tenant_id,p.id,'A','保存灵感模板','',0,'app.aigc_poster_remake.template/save','','','','',0,1,0,'aigc_poster_remake','app','aigc_poster_remake_template_save',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu` p
WHERE p.app_code='aigc_poster_remake' AND p.source_menu_key='aigc_poster_remake_template_lists' AND p.source='app'
  AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` m WHERE m.tenant_id=p.tenant_id AND m.app_code='aigc_poster_remake' AND m.source_menu_key='aigc_poster_remake_template_save' AND m.source='app');

UPDATE `la_tenant_system_menu` m
JOIN `la_tenant_system_menu` p ON p.tenant_id=m.tenant_id AND p.app_code='aigc_poster_remake' AND p.source='app' AND p.source_menu_key='aigc_poster_remake_template_lists'
SET m.pid=p.id,m.type='A',m.name='删除灵感模板',m.sort=0,m.paths='',m.component='',m.update_time=UNIX_TIMESTAMP()
WHERE m.app_code='aigc_poster_remake' AND m.source='app' AND m.source_menu_key='aigc_poster_remake_template_delete';

INSERT INTO `la_tenant_system_menu` (`tenant_id`,`pid`,`type`,`name`,`icon`,`sort`,`perms`,`paths`,`component`,`selected`,`params`,`is_cache`,`is_show`,`is_disable`,`app_code`,`source`,`source_menu_key`,`is_core`,`create_time`,`update_time`)
SELECT p.tenant_id,p.id,'A','删除灵感模板','',0,'app.aigc_poster_remake.template/delete','','','','',0,1,0,'aigc_poster_remake','app','aigc_poster_remake_template_delete',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu` p
WHERE p.app_code='aigc_poster_remake' AND p.source_menu_key='aigc_poster_remake_template_lists' AND p.source='app'
  AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` m WHERE m.tenant_id=p.tenant_id AND m.app_code='aigc_poster_remake' AND m.source_menu_key='aigc_poster_remake_template_delete' AND m.source='app');
