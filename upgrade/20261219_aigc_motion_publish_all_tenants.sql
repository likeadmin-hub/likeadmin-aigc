-- Publish aigc_motion to all tenants (matching 20261218_aigc_ppt_publish_all_tenants.sql pattern).
INSERT INTO `la_app_plan` (`app_code`,`name`,`duration_months`,`open_points`,`renew_points`,`status`,`sort`,`create_time`,`update_time`)
SELECT 'aigc_motion','默认套餐',12,0.00,0.00,1,0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()
FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM `la_app_plan` WHERE `app_code`='aigc_motion');

INSERT INTO `la_tenant_app` (`tenant_id`,`app_code`,`version`,`buy_status`,`shelf_status`,`enable_status`,`expire_time`,`create_time`,`update_time`)
SELECT `id`,'aigc_motion','1.0.0','paid','on','enabled',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP() FROM `la_tenant`
ON DUPLICATE KEY UPDATE
    `version`='1.0.0',
    `buy_status`='paid',
    `shelf_status`='on',
    `enable_status`='enabled',
    `expire_time`=0,
    `update_time`=UNIX_TIMESTAMP();

INSERT INTO `la_tenant_app` (`tenant_id`,`app_code`,`version`,`buy_status`,`shelf_status`,`enable_status`,`expire_time`,`create_time`,`update_time`)
VALUES (0,'aigc_motion','1.0.0','paid','on','enabled',0,UNIX_TIMESTAMP(),UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE
    `version`='1.0.0',
    `buy_status`='paid',
    `shelf_status`='on',
    `enable_status`='enabled',
    `expire_time`=0,
    `update_time`=UNIX_TIMESTAMP();
