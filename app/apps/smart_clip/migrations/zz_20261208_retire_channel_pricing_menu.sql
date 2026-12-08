UPDATE `la_system_menu`
SET `is_show` = 0, `is_disable` = 1
WHERE `app_code` = 'smart_clip' AND `source` = 'app' AND `source_menu_key` = 'smart_clip_platform_spec';

UPDATE `la_tenant_system_menu`
SET `is_show` = 0, `is_disable` = 1
WHERE `app_code` = 'smart_clip' AND `source` = 'app' AND `source_menu_key` = 'smart_clip_channel_price';
