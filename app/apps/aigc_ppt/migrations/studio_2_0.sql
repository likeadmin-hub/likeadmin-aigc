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
