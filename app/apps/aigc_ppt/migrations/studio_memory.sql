CREATE TABLE IF NOT EXISTS `la_aigc_ppt_memory` (
 tenant_id int unsigned NOT NULL, user_id int unsigned NOT NULL, project_id bigint unsigned NOT NULL,
 version int unsigned NOT NULL, note varchar(600) NOT NULL DEFAULT '', update_time int unsigned NOT NULL,
 PRIMARY KEY (tenant_id,user_id,project_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
