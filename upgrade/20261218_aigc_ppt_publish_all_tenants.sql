INSERT INTO `la_app` (`code`,`name`,`icon`,`description`,`category`,`cover`,`client_tags`,`install_count`,`view_count`,`is_builtin`,`sort`,`current_version`,`status`,`expire_policy`,`install_time`,`update_time`)
VALUES ('aigc_ppt','AI 幻灯片','resource/image/common/menu_generator.png','Agent 创作工具，支持生成、导入、编辑和导出 PowerPoint 演示文稿。','aigc','','platform,tenant,pc',0,0,1,879,'2.0.2','installed','allow',UNIX_TIMESTAMP(),UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE
    `name`='AI 幻灯片',
    `description`='Agent 创作工具，支持生成、导入、编辑和导出 PowerPoint 演示文稿。',
    `client_tags`='platform,tenant,pc',
    `is_builtin`=1,
    `current_version`='2.0.2',
    `status`='installed',
    `expire_policy`='allow',
    `update_time`=UNIX_TIMESTAMP();

INSERT IGNORE INTO `la_app_version` (`app_code`,`version`,`require_core`,`package_path`,`manifest_json`,`changelog`,`status`,`create_time`)
VALUES (
    'aigc_ppt',
    '2.0.2',
    '>=1.0.0',
    'local',
    '{"code":"aigc_ppt","name":"AI 幻灯片","version":"2.0.2","require_core":">=1.0.0","description":"Agent 创作工具，支持生成、导入、编辑和导出 PowerPoint 演示文稿。","changelog":"1. 支持从首页对话确认方案并持续编辑多页幻灯片。\\n2. 全面上架并开放至所有租户，支持生成、导入、在线编辑与导出演示文稿。","icon":"resource/image/common/menu_generator.png","category":"aigc","cover":"","is_builtin":1,"expire_policy":"allow","sort":879,"frontends":["platform","tenant","pc"],"api_prefix":"/app/aigc_ppt","migrations":"migrations","frontend_entries":[{"terminal":"tenant","entry_key":"aigc_ppt_tenant","name":"AI 幻灯片","path":"/admin/aigc-ppt/detail","icon":"el-icon-Document","sort":94,"status":1},{"terminal":"platform","entry_key":"aigc_ppt_platform","name":"AI 幻灯片","path":"/platform/aigc-ppt/detail","icon":"el-icon-Document","sort":94,"status":1},{"terminal":"pc","entry_key":"aigc_ppt","name":"AI 幻灯片","path":"/app/aigc_ppt","icon":"resource/image/common/menu_generator.png","sort":94,"status":1}],"menus":"menus/tenant.json","platform_menus":"menus/platform.json","permissions":"permissions/tenant.json"}',
    '1. 支持从首页对话确认方案并持续编辑多页幻灯片。\n2. 全面上架并开放至所有租户，支持生成、导入、在线编辑与导出演示文稿。',
    1,
    UNIX_TIMESTAMP()
);

INSERT INTO `la_app_frontend_entry` (`app_code`,`terminal`,`entry_key`,`name`,`path`,`icon`,`sort`,`status`,`meta`,`update_time`) VALUES
('aigc_ppt','tenant','aigc_ppt_tenant','AI 幻灯片','/admin/aigc-ppt/detail','el-icon-Document',94,1,'{}',UNIX_TIMESTAMP()),
('aigc_ppt','platform','aigc_ppt_platform','AI 幻灯片','/platform/aigc-ppt/detail','el-icon-Document',94,1,'{}',UNIX_TIMESTAMP()),
('aigc_ppt','pc','aigc_ppt','AI 幻灯片','/app/aigc_ppt','resource/image/common/menu_generator.png',94,1,'{}',UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE
    `name`=VALUES(`name`),
    `path`=VALUES(`path`),
    `icon`=VALUES(`icon`),
    `sort`=VALUES(`sort`),
    `status`=1,
    `update_time`=UNIX_TIMESTAMP();

INSERT INTO `la_app_plan` (`app_code`,`name`,`duration_months`,`open_points`,`renew_points`,`status`,`sort`,`create_time`,`update_time`)
SELECT 'aigc_ppt','默认套餐',12,0.00,0.00,1,0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `la_app_plan` WHERE `app_code`='aigc_ppt');

INSERT INTO `la_tenant_app` (`tenant_id`,`app_code`,`version`,`buy_status`,`shelf_status`,`enable_status`,`expire_time`,`create_time`,`update_time`)
SELECT `id`,'aigc_ppt','2.0.2','paid','on','enabled',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant`
ON DUPLICATE KEY UPDATE
    `version`='2.0.2',
    `buy_status`='paid',
    `shelf_status`='on',
    `enable_status`='enabled',
    `expire_time`=0,
    `update_time`=UNIX_TIMESTAMP();

INSERT INTO `la_tenant_app` (`tenant_id`,`app_code`,`version`,`buy_status`,`shelf_status`,`enable_status`,`expire_time`,`create_time`,`update_time`)
VALUES (0,'aigc_ppt','2.0.2','paid','on','enabled',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE
    `version`='2.0.2',
    `buy_status`='paid',
    `shelf_status`='on',
    `enable_status`='enabled',
    `expire_time`=0,
    `update_time`=UNIX_TIMESTAMP();

INSERT IGNORE INTO `la_aigc_ppt_config` (`tenant_id`,`status`,`max_pages`)
SELECT `id`,1,50 FROM `la_tenant`;

UPDATE `la_aigc_ppt_config` SET `status`=1 WHERE `status`=0;

UPDATE `la_tenant_app_config` SET `status`=1, `update_time`=UNIX_TIMESTAMP()
WHERE `app_code`='aigc_ppt' AND `status`=0;

UPDATE `la_system_menu` SET `name`='AI 幻灯片', `is_show`=1, `is_disable`=0, `update_time`=UNIX_TIMESTAMP()
WHERE `app_code`='aigc_ppt' AND `source_menu_key`='aigc_ppt_platform';

UPDATE `la_tenant_system_menu` SET `name`='AI 幻灯片', `is_show`=1, `is_disable`=0, `update_time`=UNIX_TIMESTAMP()
WHERE `app_code`='aigc_ppt' AND `source_menu_key`='aigc_ppt_tenant';
