-- Keep app identity, grants, display choices, service switches and custom labels.
UPDATE `la_app` SET name='AI 幻灯片',update_time=UNIX_TIMESTAMP() WHERE code='aigc_ppt' AND name='AI PPT 工作室';
UPDATE `la_app` SET description='Agent 创作工具，支持生成、导入、编辑和导出 PowerPoint 演示文稿。' WHERE code='aigc_ppt' AND description='对话生成演示文稿，在线编辑并导出可编辑的 PowerPoint。';
UPDATE `la_app_frontend_entry` SET name='AI 幻灯片',update_time=UNIX_TIMESTAMP() WHERE app_code='aigc_ppt' AND name='AI PPT 工作室';
UPDATE `la_system_menu` SET name='AI 幻灯片',update_time=UNIX_TIMESTAMP() WHERE app_code='aigc_ppt' AND source='app' AND source_menu_key='aigc_ppt_platform' AND name='AI PPT 工作室';
UPDATE `la_tenant_system_menu` SET name='AI 幻灯片',update_time=UNIX_TIMESTAMP() WHERE app_code='aigc_ppt' AND source='app' AND source_menu_key='aigc_ppt_tenant' AND name='AI PPT 工作室';

-- Agent tool inventory uses the existing config read permission.
UPDATE `la_system_menu` SET sort=50 WHERE app_code='aigc_llm' AND source='app' AND source_menu_key='aigc_llm_platform_config' AND sort=0;
INSERT INTO `la_system_menu` (pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
SELECT parent.id,'C','工具管理','el-icon-Grid',30,'app.aigc_llm.config/detail','tools','apps/aigc_llm/tools','','',0,1,0,'aigc_llm','app','aigc_llm_platform_tools',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_system_menu` parent
WHERE parent.app_code='aigc_llm' AND parent.source='app' AND parent.source_menu_key='aigc_llm_platform'
AND NOT EXISTS (SELECT 1 FROM `la_system_menu` existing WHERE existing.app_code='aigc_llm' AND existing.source_menu_key='aigc_llm_platform_tools');
INSERT INTO `la_tenant_system_menu` (tenant_id,pid,type,name,icon,sort,perms,paths,component,selected,params,is_cache,is_show,is_disable,app_code,source,source_menu_key,is_core,create_time,update_time)
SELECT parent.tenant_id,parent.id,'C','工具管理','el-icon-Grid',30,'app.aigc_llm.config/detail','tools','apps/aigc_llm/tools','','',0,1,0,'aigc_llm','app','aigc_llm_tools',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM `la_tenant_system_menu` parent
WHERE parent.app_code='aigc_llm' AND parent.source='app' AND parent.source_menu_key='aigc_llm'
AND NOT EXISTS (SELECT 1 FROM `la_tenant_system_menu` existing WHERE existing.tenant_id=parent.tenant_id AND existing.app_code='aigc_llm' AND existing.source_menu_key='aigc_llm_tools');
