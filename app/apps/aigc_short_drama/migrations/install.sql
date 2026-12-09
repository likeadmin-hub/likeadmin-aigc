-- AI short drama user-facing app tables.

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_config` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `config_json` text,
  `status` tinyint NOT NULL DEFAULT 1,
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tenant` (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧配置';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_project` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `user_id` int unsigned NOT NULL DEFAULT 0,
  `title` varchar(120) NOT NULL DEFAULT '',
  `prompt` text,
  `ratio` varchar(20) NOT NULL DEFAULT '9:16',
  `multi_episode` tinyint NOT NULL DEFAULT 0,
  `episode_count` int unsigned NOT NULL DEFAULT 1,
  `target_duration_seconds` int unsigned NOT NULL DEFAULT 0,
  `input_asset_ids` text,
  `generation_settings_json` text COMMENT '项目生成配置',
  `cover_url` varchar(500) NOT NULL DEFAULT '',
  `status` varchar(30) NOT NULL DEFAULT 'draft',
  `last_task_id` varchar(64) NOT NULL DEFAULT '',
  `current_version_id` int unsigned NOT NULL DEFAULT 0,
  `current_agent_run_id` varchar(64) NOT NULL DEFAULT '',
  `timeline_json` mediumtext,
  `final_video_asset_id` int unsigned NOT NULL DEFAULT 0,
  `publish_id` int unsigned NOT NULL DEFAULT 0,
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_tenant_user` (`tenant_id`,`user_id`,`delete_time`),
  KEY `idx_status_update` (`tenant_id`,`status`,`update_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧项目';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_script_task` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `app_task_id` int unsigned NOT NULL DEFAULT 0 COMMENT '统一应用任务ID',
  `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `user_id` int unsigned NOT NULL DEFAULT 0,
  `project_id` int unsigned NOT NULL DEFAULT 0,
  `task_id` varchar(64) NOT NULL DEFAULT '',
  `parent_task_id` varchar(64) NOT NULL DEFAULT '',
  `status` varchar(30) NOT NULL DEFAULT 'pending',
  `progress` tinyint unsigned NOT NULL DEFAULT 0,
  `current_step` varchar(120) NOT NULL DEFAULT '',
  `prompt` text,
  `skill_id` int unsigned NOT NULL DEFAULT 0,
  `skill_version` int unsigned NOT NULL DEFAULT 0,
  `skill_source` varchar(16) NOT NULL DEFAULT 'none',
  `skill_snapshot_json` longtext,
  `request_json` mediumtext,
  `config_snapshot` text,
  `pricing_snapshot` text,
  `result_json` longtext,
  `error` varchar(500) NOT NULL DEFAULT '',
  `operator_error` text,
  `billing_status` varchar(30) NOT NULL DEFAULT 'none',
  `tenant_cost_points` decimal(10,2) NOT NULL DEFAULT 0.00,
  `user_charge_points` decimal(10,2) NOT NULL DEFAULT 0.00,
  `provider` varchar(50) NOT NULL DEFAULT 'mock',
  `provider_request_id` varchar(100) NOT NULL DEFAULT '',
  `provider_task_id` varchar(100) NOT NULL DEFAULT '',
  `idempotency_key` varchar(100) NOT NULL DEFAULT '',
  `retry_count` int unsigned NOT NULL DEFAULT 0,
  `started_at` int unsigned NOT NULL DEFAULT 0,
  `finished_at` int unsigned NOT NULL DEFAULT 0,
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_task_id` (`task_id`),
  KEY `idx_app_task` (`app_task_id`),
  KEY `idx_tenant_user` (`tenant_id`,`user_id`,`delete_time`),
  KEY `idx_project` (`tenant_id`,`project_id`),
  KEY `idx_status` (`tenant_id`,`status`,`update_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧剧本策划任务';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_storyboard` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `user_id` int unsigned NOT NULL DEFAULT 0,
  `project_id` int unsigned NOT NULL DEFAULT 0,
  `task_id` varchar(64) NOT NULL DEFAULT '',
  `shot_id` varchar(40) NOT NULL DEFAULT '',
  `act` varchar(160) NOT NULL DEFAULT '',
  `title` varchar(120) NOT NULL DEFAULT '',
  `scene_name` varchar(100) NOT NULL DEFAULT '',
  `time_of_day` varchar(40) NOT NULL DEFAULT '',
  `interior_exterior` varchar(20) NOT NULL DEFAULT 'exterior',
  `visual_description` text,
  `composition` varchar(500) NOT NULL DEFAULT '',
  `camera_movement` varchar(500) NOT NULL DEFAULT '',
  `shot_type` varchar(80) NOT NULL DEFAULT '',
  `angle` varchar(80) NOT NULL DEFAULT '',
  `action` text,
  `result` varchar(500) NOT NULL DEFAULT '',
  `atmosphere` varchar(300) NOT NULL DEFAULT '',
  `image_prompt` text,
  `video_prompt` text,
  `bgm_prompt` varchar(500) NOT NULL DEFAULT '',
  `sound_effect` varchar(500) NOT NULL DEFAULT '',
  `scene_ref_id` varchar(80) NOT NULL DEFAULT '',
  `subject_ref_ids` text,
  `selected_image_asset_id` int unsigned NOT NULL DEFAULT 0,
  `selected_video_asset_id` int unsigned NOT NULL DEFAULT 0,
  `voice_role` varchar(100) NOT NULL DEFAULT '',
  `dialogue` text,
  `frame_type` varchar(20) NOT NULL DEFAULT 'normal',
  `recommended_duration_seconds` decimal(5,2) NOT NULL DEFAULT 5.00,
  `sort` int unsigned NOT NULL DEFAULT 0,
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_task_shot` (`tenant_id`,`task_id`,`shot_id`,`delete_time`),
  KEY `idx_task_sort` (`tenant_id`,`task_id`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧分镜';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_subject` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `user_id` int unsigned NOT NULL DEFAULT 0,
  `name` varchar(80) NOT NULL DEFAULT '',
  `image` varchar(500) NOT NULL DEFAULT '',
  `three_view_image` varchar(500) NOT NULL DEFAULT '',
  `description` varchar(500) NOT NULL DEFAULT '',
  `category` varchar(40) NOT NULL DEFAULT 'character',
  `gender` varchar(20) NOT NULL DEFAULT 'unknown',
  `age_stage` varchar(30) NOT NULL DEFAULT 'unknown',
  `voice_id` int unsigned NOT NULL DEFAULT 0 COMMENT '绑定音色ID',
  `voice_name` varchar(80) NOT NULL DEFAULT '' COMMENT '绑定音色名称',
  `voice_label` varchar(160) NOT NULL DEFAULT '' COMMENT '绑定音色标签',
  `voice_source` varchar(20) NOT NULL DEFAULT '' COMMENT '音色来源 official/mine',
  `source` varchar(20) NOT NULL DEFAULT 'public',
  `status` tinyint NOT NULL DEFAULT 1,
  `sort` int NOT NULL DEFAULT 0,
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_tenant_source` (`tenant_id`,`source`,`status`,`sort`),
  KEY `idx_subject_filters` (`tenant_id`,`category`,`gender`,`age_stage`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧主体库';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_style` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `name` varchar(80) NOT NULL DEFAULT '',
  `image` varchar(500) NOT NULL DEFAULT '',
  `description` varchar(500) NOT NULL DEFAULT '',
  `is_new` tinyint NOT NULL DEFAULT 0,
  `status` tinyint NOT NULL DEFAULT 1,
  `sort` int NOT NULL DEFAULT 0,
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_tenant_status` (`tenant_id`,`status`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧风格库';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_inspiration` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `title` varchar(120) NOT NULL DEFAULT '',
  `video_url` varchar(500) NOT NULL DEFAULT '',
  `cover_url` varchar(500) NOT NULL DEFAULT '',
  `width` int unsigned NOT NULL DEFAULT 0,
  `height` int unsigned NOT NULL DEFAULT 0,
  `duration` decimal(8,2) NOT NULL DEFAULT 0.00,
  `prompt` text,
  `author_json` text,
  `config_json` text,
  `status` tinyint NOT NULL DEFAULT 1,
  `sort` int NOT NULL DEFAULT 0,
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_tenant_status` (`tenant_id`,`status`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧灵感广场';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_agent_run` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `user_id` int unsigned NOT NULL DEFAULT 0,
  `project_id` int unsigned NOT NULL DEFAULT 0,
  `agent_run_id` varchar(64) NOT NULL DEFAULT '',
  `task_id` varchar(64) NOT NULL DEFAULT '',
  `run_type` varchar(40) NOT NULL DEFAULT 'initial_plan',
  `status` varchar(30) NOT NULL DEFAULT 'pending',
  `input_summary` varchar(500) NOT NULL DEFAULT '',
  `skill_id` int unsigned NOT NULL DEFAULT 0,
  `skill_version` int unsigned NOT NULL DEFAULT 0,
  `skill_source` varchar(16) NOT NULL DEFAULT 'none',
  `skill_snapshot_json` longtext,
  `request_json` mediumtext,
  `output_summary` varchar(500) NOT NULL DEFAULT '',
  `output_version_id` int unsigned NOT NULL DEFAULT 0,
  `model_json` text,
  `error_code` varchar(80) NOT NULL DEFAULT '',
  `error_msg` varchar(500) NOT NULL DEFAULT '',
  `started_at` int unsigned NOT NULL DEFAULT 0,
  `finished_at` int unsigned NOT NULL DEFAULT 0,
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_agent_run` (`tenant_id`,`agent_run_id`),
  KEY `idx_project` (`tenant_id`,`project_id`,`delete_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧Agent运行记录';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_agent_step_log` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `user_id` int unsigned NOT NULL DEFAULT 0,
  `project_id` int unsigned NOT NULL DEFAULT 0,
  `agent_run_id` varchar(64) NOT NULL DEFAULT '',
  `step_key` varchar(80) NOT NULL DEFAULT '',
  `step_name` varchar(120) NOT NULL DEFAULT '',
  `status` varchar(30) NOT NULL DEFAULT 'pending',
  `skill_id` int unsigned NOT NULL DEFAULT 0,
  `skill_version` int unsigned NOT NULL DEFAULT 0,
  `skill_source` varchar(16) NOT NULL DEFAULT 'none',
  `skill_snapshot_json` longtext,
  `input_json` mediumtext,
  `output_json` mediumtext,
  `error_msg` varchar(500) NOT NULL DEFAULT '',
  `started_at` int unsigned NOT NULL DEFAULT 0,
  `finished_at` int unsigned NOT NULL DEFAULT 0,
  `sort` int unsigned NOT NULL DEFAULT 0,
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_run_sort` (`tenant_id`,`agent_run_id`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧Agent步骤日志';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_plan_version` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `user_id` int unsigned NOT NULL DEFAULT 0,
  `project_id` int unsigned NOT NULL DEFAULT 0,
  `task_id` varchar(64) NOT NULL DEFAULT '',
  `agent_run_id` varchar(64) NOT NULL DEFAULT '',
  `parent_version_id` int unsigned NOT NULL DEFAULT 0,
  `version_no` int unsigned NOT NULL DEFAULT 1,
  `version_type` varchar(40) NOT NULL DEFAULT 'agent_initial',
  `title` varchar(120) NOT NULL DEFAULT '',
  `story_bible_json` mediumtext,
  `continuity_json` mediumtext,
  `plan_json` longtext,
  `storyboard_json` longtext,
  `is_current` tinyint NOT NULL DEFAULT 0,
  `status` varchar(30) NOT NULL DEFAULT 'ready',
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_project_version` (`tenant_id`,`project_id`,`version_no`,`delete_time`),
  KEY `idx_current` (`tenant_id`,`project_id`,`is_current`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧策划版本';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_asset` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `user_id` int unsigned NOT NULL DEFAULT 0,
  `project_id` int unsigned NOT NULL DEFAULT 0,
  `canvas_id` int unsigned NOT NULL DEFAULT 0 COMMENT '短剧画布项目ID',
  `task_id` varchar(64) NOT NULL DEFAULT '',
  `shot_id` varchar(40) NOT NULL DEFAULT '',
  `asset_type` varchar(40) NOT NULL DEFAULT 'reference_image',
  `title` varchar(120) NOT NULL DEFAULT '',
  `uri` varchar(500) NOT NULL DEFAULT '',
  `cover_uri` varchar(500) NOT NULL DEFAULT '',
  `storage_scope` varchar(30) NOT NULL DEFAULT 'tenant',
  `storage_engine` varchar(30) NOT NULL DEFAULT 'local',
  `storage_domain` varchar(255) NOT NULL DEFAULT '',
  `mime_type` varchar(120) NOT NULL DEFAULT '',
  `file_size` bigint unsigned NOT NULL DEFAULT 0,
  `width` int unsigned NOT NULL DEFAULT 0,
  `height` int unsigned NOT NULL DEFAULT 0,
  `duration` decimal(8,2) NOT NULL DEFAULT 0.00,
  `checksum` varchar(100) NOT NULL DEFAULT '',
  `meta_json` text,
  `status` varchar(30) NOT NULL DEFAULT 'ready',
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_project_type` (`tenant_id`,`project_id`,`asset_type`,`delete_time`),
  KEY `idx_canvas_type` (`tenant_id`,`canvas_id`,`asset_type`,`delete_time`),
  KEY `idx_task` (`tenant_id`,`task_id`,`shot_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧项目资产';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_generation_task` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `app_task_id` int unsigned NOT NULL DEFAULT 0 COMMENT '统一应用任务ID',
  `consumption_id` int unsigned NOT NULL DEFAULT 0 COMMENT '统一消耗日志ID',
  `market_product_id` int unsigned NOT NULL DEFAULT 0 COMMENT '算力市场商品ID',
  `market_sku_id` int unsigned NOT NULL DEFAULT 0 COMMENT '算力市场SKU ID',
  `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `user_id` int unsigned NOT NULL DEFAULT 0,
  `project_id` int unsigned NOT NULL DEFAULT 0,
  `canvas_id` int unsigned NOT NULL DEFAULT 0 COMMENT '短剧画布项目ID',
  `shot_id` varchar(40) NOT NULL DEFAULT '',
  `task_id` varchar(64) NOT NULL DEFAULT '',
  `parent_task_id` varchar(64) NOT NULL DEFAULT '',
  `source_task_id` varchar(64) NOT NULL DEFAULT '',
  `source_app_code` varchar(40) NOT NULL DEFAULT '',
  `task_type` varchar(40) NOT NULL DEFAULT 'shot_image',
  `skill_id` int unsigned NOT NULL DEFAULT 0,
  `skill_version` int unsigned NOT NULL DEFAULT 0,
  `skill_source` varchar(16) NOT NULL DEFAULT 'none',
  `skill_snapshot_json` longtext,
  `status` varchar(30) NOT NULL DEFAULT 'pending',
  `progress` tinyint unsigned NOT NULL DEFAULT 0,
  `provider` varchar(50) NOT NULL DEFAULT 'pending',
  `provider_task_id` varchar(100) NOT NULL DEFAULT '',
  `provider_request_id` varchar(100) NOT NULL DEFAULT '',
  `model_json` text,
  `request_json` mediumtext,
  `result_json` longtext,
  `input_asset_ids` text,
  `output_asset_ids` text,
  `pricing_snapshot` text,
  `billing_status` varchar(30) NOT NULL DEFAULT 'none',
  `tenant_cost_points` decimal(10,2) NOT NULL DEFAULT 0.00,
  `user_charge_points` decimal(10,2) NOT NULL DEFAULT 0.00,
  `idempotency_key` varchar(100) NOT NULL DEFAULT '',
  `retry_count` int unsigned NOT NULL DEFAULT 0,
  `error_code` varchar(80) NOT NULL DEFAULT '',
  `error_msg` varchar(500) NOT NULL DEFAULT '',
  `operator_error` text,
  `safety_status` varchar(30) NOT NULL DEFAULT 'pending',
  `started_at` int unsigned NOT NULL DEFAULT 0,
  `finished_at` int unsigned NOT NULL DEFAULT 0,
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_task_id` (`tenant_id`,`task_id`),
  KEY `idx_app_task` (`app_task_id`),
  KEY `idx_consumption` (`consumption_id`),
  KEY `idx_project_type` (`tenant_id`,`project_id`,`task_type`,`status`),
  KEY `idx_canvas_type` (`tenant_id`,`canvas_id`,`task_type`,`status`),
  KEY `idx_shot` (`tenant_id`,`project_id`,`shot_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧生成任务';

-- Short-drama free canvas documents and task projection with isolated storage.
CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_canvas` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `user_id` int unsigned NOT NULL DEFAULT 0,
  `title` varchar(40) NOT NULL DEFAULT '无标题空间',
  `nodes_json` longtext,
  `edges_json` longtext,
  `viewport_json` text,
  `removed_node_ids_json` mediumtext,
  `graph_revision` int unsigned NOT NULL DEFAULT 0,
  `schema_version` int unsigned NOT NULL DEFAULT 1,
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_owner` (`tenant_id`,`user_id`,`delete_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧画布';

-- Conversation-only persistence. No provider submission or graph mutation on message acceptance.
CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_canvas_agent_thread` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL, `user_id` int unsigned NOT NULL, `canvas_id` int unsigned NOT NULL,
  `request_key` varchar(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `request_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `title` varchar(160) NOT NULL DEFAULT '', `settings_json` longtext NOT NULL,
  `settings_revision` int unsigned NOT NULL DEFAULT 1,
  `next_message_sequence` int unsigned NOT NULL DEFAULT 1, `active_run_id` bigint unsigned NOT NULL DEFAULT 0,
  `create_time` int unsigned NOT NULL, `update_time` int unsigned NOT NULL, `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`), UNIQUE KEY `uk_create` (`tenant_id`,`user_id`,`canvas_id`,`request_key`),
  KEY `idx_threads` (`tenant_id`,`user_id`,`canvas_id`,`delete_time`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧画布Agent会话';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_canvas_agent_message` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL, `user_id` int unsigned NOT NULL, `canvas_id` int unsigned NOT NULL,
  `thread_id` bigint unsigned NOT NULL, `run_id` bigint unsigned NOT NULL,
  `sequence` int unsigned NOT NULL, `role` varchar(20) NOT NULL,
  `content_json` longtext NOT NULL, `attachments_json` longtext NOT NULL,
  `create_time` int unsigned NOT NULL, `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`), UNIQUE KEY `uk_sequence` (`thread_id`,`sequence`),
  KEY `idx_messages` (`tenant_id`,`user_id`,`thread_id`,`delete_time`,`sequence`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧画布Agent消息';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_canvas_agent_run` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL, `user_id` int unsigned NOT NULL, `canvas_id` int unsigned NOT NULL,
  `thread_id` bigint unsigned NOT NULL,
  `request_key` varchar(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `request_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `status` varchar(32) NOT NULL, `version` int unsigned NOT NULL DEFAULT 1,
  `context_snapshot` longtext NOT NULL, `skill_snapshot` longtext NOT NULL, `settings_snapshot` longtext NOT NULL,
  `ack_json` longtext NOT NULL, `error_code` varchar(64) NOT NULL DEFAULT '',
  `create_time` int unsigned NOT NULL, `update_time` int unsigned NOT NULL, `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`), UNIQUE KEY `uk_send` (`tenant_id`,`user_id`,`canvas_id`,`request_key`),
  KEY `idx_run_state` (`tenant_id`,`status`,`update_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧画布Agent运行';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_canvas_agent_event` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL, `user_id` int unsigned NOT NULL, `canvas_id` int unsigned NOT NULL,
  `thread_id` bigint unsigned NOT NULL, `run_id` bigint unsigned NOT NULL,
  `sequence` int unsigned NOT NULL, `kind` varchar(64) NOT NULL, `payload_json` longtext NOT NULL,
  `create_time` int unsigned NOT NULL,
  PRIMARY KEY (`id`), UNIQUE KEY `uk_run_sequence` (`run_id`,`sequence`),
  KEY `idx_cursor` (`tenant_id`,`user_id`,`canvas_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧画布Agent事件';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_canvas_agent_outbox` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL, `user_id` int unsigned NOT NULL, `canvas_id` int unsigned NOT NULL,
  `run_id` bigint unsigned NOT NULL, `event_key` varchar(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `state` varchar(32) NOT NULL DEFAULT 'pending', `available_at` int unsigned NOT NULL,
  `attempts` int unsigned NOT NULL DEFAULT 0, `lease_token` char(48) NOT NULL DEFAULT '',
  `lease_until` int unsigned NOT NULL DEFAULT 0, `fencing_version` int unsigned NOT NULL DEFAULT 0,
  `create_time` int unsigned NOT NULL, `update_time` int unsigned NOT NULL,
  PRIMARY KEY (`id`), UNIQUE KEY `uk_event` (`tenant_id`,`user_id`,`canvas_id`,`event_key`),
  KEY `idx_delivery` (`state`,`available_at`,`lease_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧画布Agent持久化投递';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_canvas_agent_preference` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL, `user_id` int unsigned NOT NULL,
  `preferences_json` text NOT NULL, `revision` int unsigned NOT NULL DEFAULT 1,
  `create_time` int unsigned NOT NULL, `update_time` int unsigned NOT NULL,
  PRIMARY KEY (`id`), UNIQUE KEY `uk_account` (`tenant_id`,`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧画布Agent账户默认偏好';

-- Minimum, app-scoped safety audit. Raw prompts and replies are never stored.
CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_canvas_agent_safety_audit` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL, `user_id` int unsigned NOT NULL, `canvas_id` int unsigned NOT NULL,
  `thread_id` bigint unsigned NOT NULL, `run_id` bigint unsigned NOT NULL,
  `app_code` varchar(50) NOT NULL DEFAULT 'aigc_short_drama',
  `request_key` varchar(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  `direction` varchar(16) NOT NULL, `policy_version` varchar(64) NOT NULL,
  `decision` varchar(24) NOT NULL, `reason_code` varchar(64) NOT NULL DEFAULT '',
  `content_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `content_length` int unsigned NOT NULL DEFAULT 0, `provider_submitted` tinyint unsigned NOT NULL DEFAULT 0,
  `expires_at` int unsigned NOT NULL DEFAULT 0, `create_time` int unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_decision` (`tenant_id`,`user_id`,`canvas_id`,`thread_id`,`run_id`,`direction`,`request_key`),
  KEY `idx_expiry` (`tenant_id`,`expires_at`,`id`),
  KEY `idx_scope_run` (`tenant_id`,`user_id`,`canvas_id`,`run_id`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧画布Agent最小内容安全审计';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_canvas_generation_intent` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL, `user_id` int unsigned NOT NULL, `canvas_id` int unsigned NOT NULL,
  `request_key` varchar(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `request_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `canvas_run_id` int unsigned NOT NULL, `node_id` varchar(64) NOT NULL,
  `snapshot_json` longtext NOT NULL, `state` varchar(32) NOT NULL,
  `fencing_version` int unsigned NOT NULL DEFAULT 0, `claim_token` char(48) NOT NULL DEFAULT '',
  `lease_until` int unsigned NOT NULL DEFAULT 0, `provider_task_id` varchar(100) NOT NULL DEFAULT '',
  `error_code` varchar(64) NOT NULL DEFAULT '',
  `create_time` int unsigned NOT NULL, `update_time` int unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_scope_key` (`tenant_id`,`user_id`,`canvas_id`,`request_key`),
  UNIQUE KEY `uk_canvas_run` (`canvas_run_id`), KEY `idx_recovery` (`state`,`lease_until`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧画布生成提交意图';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_canvas_mutation_receipt` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `canvas_id` int unsigned NOT NULL,
  `request_key` varchar(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `request_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `base_revision` int unsigned NOT NULL,
  `result_revision` int unsigned NOT NULL,
  `result_json` longtext NOT NULL,
  `create_time` int unsigned NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_scope_key` (`tenant_id`,`user_id`,`canvas_id`,`request_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧画布图操作回执';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_canvas_run` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `user_id` int unsigned NOT NULL DEFAULT 0,
  `canvas_id` int unsigned NOT NULL DEFAULT 0,
  `node_id` varchar(64) NOT NULL DEFAULT '',
  `node_type` varchar(16) NOT NULL DEFAULT '',
  `provider_task_id` varchar(100) NOT NULL DEFAULT '',
  `status` varchar(20) NOT NULL DEFAULT 'running',
  `progress` tinyint unsigned NOT NULL DEFAULT 0,
  `request_json` longtext,
  `result_json` longtext,
  `error` varchar(500) NOT NULL DEFAULT '',
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_canvas_node` (`tenant_id`,`user_id`,`canvas_id`,`node_id`,`delete_time`),
  KEY `idx_status` (`tenant_id`,`status`,`delete_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧画布生成任务';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_canvas_quote` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL, `user_id` int unsigned NOT NULL, `canvas_id` int unsigned NOT NULL,
  `node_id` varchar(64) NOT NULL, `request_key` varchar(100) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `quote_token` char(48) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `input_hash` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `request_json` longtext NOT NULL, `quote_json` longtext NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'quoted', `expires_at` int unsigned NOT NULL,
  `confirmed_at` int unsigned NOT NULL DEFAULT 0, `create_time` int unsigned NOT NULL, `update_time` int unsigned NOT NULL,
  PRIMARY KEY (`id`), UNIQUE KEY `uk_token` (`quote_token`),
  KEY `idx_scope` (`tenant_id`,`user_id`,`canvas_id`,`node_id`,`request_key`,`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='短剧画布视频报价确认';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_published_work` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `user_id` int unsigned NOT NULL DEFAULT 0,
  `project_id` int unsigned NOT NULL DEFAULT 0,
  `final_video_asset_id` int unsigned NOT NULL DEFAULT 0,
  `cover_asset_id` int unsigned NOT NULL DEFAULT 0,
  `title` varchar(120) NOT NULL DEFAULT '',
  `intro` varchar(500) NOT NULL DEFAULT '',
  `script_description` text,
  `social_link` varchar(500) NOT NULL DEFAULT '',
  `cover_uri` varchar(500) NOT NULL DEFAULT '',
  `video_uri` varchar(500) NOT NULL DEFAULT '',
  `activity_tags_json` text,
  `audit_status` varchar(30) NOT NULL DEFAULT 'reviewing',
  `audit_reason` varchar(500) NOT NULL DEFAULT '',
  `status` tinyint NOT NULL DEFAULT 0,
  `submitted_at` int unsigned NOT NULL DEFAULT 0,
  `audited_at` int unsigned NOT NULL DEFAULT 0,
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_project` (`tenant_id`,`project_id`,`delete_time`),
  KEY `idx_audit` (`tenant_id`,`audit_status`,`status`,`delete_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧发布作品';

INSERT INTO `la_aigc_short_drama_config`
(`tenant_id`, `config_json`, `status`, `create_time`, `update_time`)
SELECT 0, '{"script_plan_points":0,"home_style":"imagine","episode_duration_rule":{"enabled":true,"target_seconds":120,"min_seconds":110,"max_seconds":130},"background":{"type":"video","items":[{"url":"https://aigclikeadmin.oss-cn-shenzhen.aliyuncs.com/uploads/video/20260702/20260702030949da9924540.mp4","poster_url":""},{"url":"https://aigclikeadmin.oss-cn-shenzhen.aliyuncs.com/uploads/video/20260601/20260601112012e02b49571.mov","poster_url":""}]},"ratios":[{"label":"9:16","width":9,"height":16},{"label":"16:9","width":16,"height":9},{"label":"3:4","width":3,"height":4},{"label":"4:3","width":4,"height":3},{"label":"21:9","width":21,"height":9},{"label":"1:1","width":1,"height":1}],"models":[{"id":"script-planner-default","name":"剧本策划模型","description":"用于故事扩写、剧本策划与分镜文本生成","image":"https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/d/menu_generator.png","enabled":true,"sort":10}]}', 1, UNIX_TIMESTAMP(), UNIX_TIMESTAMP()
WHERE NOT EXISTS (SELECT 1 FROM `la_aigc_short_drama_config` WHERE `tenant_id` = 0);

-- Seed default AI short drama style library from backend-cleaned style fields.
INSERT INTO `la_aigc_short_drama_style`
(`tenant_id`, `name`, `image`, `description`, `is_new`, `status`, `sort`, `create_time`, `update_time`, `delete_time`)
SELECT 0, seed.`name`, seed.`image`, seed.`description`, seed.`is_new`, seed.`status`, seed.`sort`, UNIX_TIMESTAMP(), UNIX_TIMESTAMP(), 0
FROM (
    SELECT '复古科幻原子朋克' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/5974329a3289136e21726036882d7aea8e1a68e54cba21ed5f02f9f4c4cb364d.webp' AS `image`, '60年代复古科幻原子朋克美学，复古未来主义影像风格，真人写实风格，摄影作品，画面具有60年代复古科幻质感，色调以复古暖橙、海盐蓝、高对比低饱和胶片色彩为主，带明显胶片颗粒、轻微复古胶片柔光和自然日光光晕。光影上使用自然日光、强直射日光和清晰投影，画面明暗对比强烈，高光不过曝，暗部保留完整细节，明暗过渡自然，整体呈现自然立体、怀旧、精致的原子朋克电影感。' AS `description`, 0 AS `is_new`, 1 AS `status`, 1 AS `sort`
    UNION ALL SELECT '宫斗权谋冷峻风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/8bc0abae6ee7024ab0d8f6e936c16f548fc21e1a4fd06ca406a17af03c9f7f8d.webp' AS `image`, '宫廷权谋剧影像风格，古装宫斗冷峻摄影风格，真人写实风格，摄影作品，画面庄重克制，空间秩序感强，色调以低饱和金棕、暗红、冷灰、深木色为主，光影上使用低调照明、烛光感、侧光和深阴影，构图端正严整，整体具有宫廷权力压迫感和古装权谋剧质感。' AS `description`, 0 AS `is_new`, 1 AS `status`, 2 AS `sort`
    UNION ALL SELECT '国产悬疑冷调' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/33c136048ba2169e33d68c1c014aaf0c921d0e0b081271b6060399f1813c6929.webp' AS `image`, '国产现实悬疑剧影像风格，冷调现实主义摄影风格，真人写实风格，摄影作品，整体氛围紧张压抑，色调以低饱和、冷灰、暗绿色调为主，光影上使用低调照明、环境光、深阴影，构图克制，画面具有真实城市悬疑剧质感。' AS `description`, 0 AS `is_new`, 1 AS `status`, 3 AS `sort`
    UNION ALL SELECT '古偶唯美柔光' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/8bc0abae6ee7024ab0d8f6e936c16f548fc21e1a4fd06ca406a17af03c9f7f8d.webp' AS `image`, '精品古装偶像剧影像风格，古偶剧柔光摄影风格，真人写实风格，摄影作品，画面柔和唯美，色调以暖白、淡金、浅青、低饱和粉色为主，光影上使用柔光、逆光、轻微辉光、浅景深，构图端正精致，整体具有古装爱情剧的精致梦幻感。' AS `description`, 0 AS `is_new`, 1 AS `status`, 4 AS `sort`
    UNION ALL SELECT '日式青春胶片' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/26ba6b5409e48a475b1713bf51485543c4010d193b11ca42f09e7e73d61be0fc.webp' AS `image`, '参考电影为《情书》，岩井俊二式日式青春电影影像风格，90年代日式胶片摄影风格，真人写实风格，摄影作品，画面清透、柔和、带有回忆感，具有明显胶片颗粒、轻微噪点、柔焦质感和低对比影调，色调以低饱和、冷白、淡蓝、浅绿、柔灰为主，光影上使用自然光、逆光、窗光、轻微过曝、柔和高光和空气感眩光，构图轻盈留白，带有手持摄影般的生活化瞬间感，整体氛围纯净、忧伤、朦胧、诗意。' AS `description`, 0 AS `is_new`, 1 AS `status`, 5 AS `sort`
    UNION ALL SELECT '日式生活自然' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/53210465aa48b8d92df7ed640ac936973f70a7993af704cf1861cf820e6b55b1.webp' AS `image`, '日式生活剧影像风格，自然主义摄影风格，真人写实风格，摄影作品，真实生活质感，画面安静克制，构图留白，色调以低饱和、淡青灰、冷绿色调为主，光影上使用自然光、窗光、环境光、柔和阴影，强调真实空间和日常气息。' AS `description`, 0 AS `is_new`, 1 AS `status`, 6 AS `sort`
    UNION ALL SELECT '韩剧都市柔光' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/53210465aa48b8d92df7ed640ac936973f70a7993af704cf1861cf820e6b55b1.webp' AS `image`, '韩国都市爱情剧影像风格，韩剧柔光摄影风格，真人写实风格，摄影作品，画面干净精致，色调以低饱和、柔和冷暖平衡为主，光影上使用柔光、环境光、浅景深，整体氛围细腻、浪漫、克制。' AS `description`, 0 AS `is_new`, 1 AS `status`, 7 AS `sort`
    UNION ALL SELECT '国产都市写实' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/53210465aa48b8d92df7ed640ac936973f70a7993af704cf1861cf820e6b55b1.webp' AS `image`, '现代国产都市电视剧影像风格，生活化都市剧摄影风格，真人写实风格，摄影作品，画面自然克制，真实生活质感，色调以中性暖调、低饱和为主，光影上使用自然光、柔和室内光，构图规整，整体质感接近国产现实题材都市剧。' AS `description`, 0 AS `is_new`, 1 AS `status`, 8 AS `sort`
    UNION ALL SELECT '武侠江湖写实摄影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/5f785c1d547374e584f3f35cb360745c95ff49a59c79b479e5e1d01df76333ac.webp' AS `image`, '武侠江湖剧影像风格，古装动作写实摄影风格，真人写实风格，摄影作品，画面具有江湖气和动作感，色调以低饱和青灰、墨绿、土黄、冷暖对比为主，光影上使用自然光、侧光、逆光和环境阴影，构图开阔有纵深，粗粝真实的武侠剧质感。' AS `description`, 0 AS `is_new`, 1 AS `status`, 9 AS `sort`
    UNION ALL SELECT '90年代写实电影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/26ba6b5409e48a475b1713bf51485543c4010d193b11ca42f09e7e73d61be0fc.webp' AS `image`, '1990s realistic cinematic film photography style，1990s，真人写实风格，摄影作品。' AS `description`, 0 AS `is_new`, 1 AS `status`, 10 AS `sort`
    UNION ALL SELECT '复古叙事电影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/26ba6b5409e48a475b1713bf51485543c4010d193b11ca42f09e7e73d61be0fc.webp' AS `image`, '参考电影为《Titane》，真人写实风格，摄影作品，整体风格包含混乱感，色调以低调、暖调、黄色辉光、冷蓝光为主，光影上使用低调照明。' AS `description`, 0 AS `is_new`, 1 AS `status`, 11 AS `sort`
    UNION ALL SELECT '美式复古好莱坞' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/26ba6b5409e48a475b1713bf51485543c4010d193b11ca42f09e7e73d61be0fc.webp' AS `image`, '参考电影为《Demons》，真人写实风格，摄影作品，整体风格包含复古，色调以低调、去饱和为主，光影上使用柔光。' AS `description`, 0 AS `is_new`, 1 AS `status`, 12 AS `sort`
    UNION ALL SELECT '霓虹赛博电影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/5974329a3289136e21726036882d7aea8e1a68e54cba21ed5f02f9f4c4cb364d.webp' AS `image`, '参考电影为《Mind》，真人写实风格，摄影作品，整体风格包含粗粝、复古，色调以低调、霓虹色调、暖调为主，光影上使用逆光、轮廓光。' AS `description`, 0 AS `is_new`, 1 AS `status`, 13 AS `sort`
    UNION ALL SELECT '90 年代中国农村电影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/26ba6b5409e48a475b1713bf51485543c4010d193b11ca42f09e7e73d61be0fc.webp' AS `image`, '90s Chinese rural cinematic style，真人写实风格，摄影作品。' AS `description`, 0 AS `is_new`, 1 AS `status`, 14 AS `sort`
    UNION ALL SELECT '中式暖调蓝辉风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/53210465aa48b8d92df7ed640ac936973f70a7993af704cf1861cf820e6b55b1.webp' AS `image`, '参考电影为《OneHourPhoto》，真人写实风格，摄影作品，色调以暖调和蓝辉光为主，营造出戏剧性的明暗对比。' AS `description`, 0 AS `is_new`, 1 AS `status`, 15 AS `sort`
    UNION ALL SELECT '老式工业影视风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/53210465aa48b8d92df7ed640ac936973f70a7993af704cf1861cf820e6b55b1.webp' AS `image`, '参考电影为《NineteenEighty-Four》，真人写实风格，摄影作品，整体风格包含复古、工业感，色调以低调、微弱amber辉光为主。' AS `description`, 0 AS `is_new`, 1 AS `status`, 16 AS `sort`
    UNION ALL SELECT '日本黑白胶片摄影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/796811699bbe90364afae663128ceb8276eae2f3fec98cfc00f80ce4307c265b.webp' AS `image`, 'Japanese black and white film photography style，black and white，真人写实风格，摄影作品。' AS `description`, 0 AS `is_new`, 1 AS `status`, 17 AS `sort`
    UNION ALL SELECT '韩国冷淡风电影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/33c136048ba2169e33d68c1c014aaf0c921d0e0b081271b6060399f1813c6929.webp' AS `image`, '参考电影为《MemoriesMurder》，真人写实风格，摄影作品，整体风格包含紧张、粗粝，色调以去饱和、低饱和柔和色调、低调为主，光影上使用环境光、柔和阴影。' AS `description`, 0 AS `is_new`, 1 AS `status`, 18 AS `sort`
    UNION ALL SELECT '荒野电影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/53210465aa48b8d92df7ed640ac936973f70a7993af704cf1861cf820e6b55b1.webp' AS `image`, '参考电影为《OnceUponTime在West》，真人写实风格，摄影作品，整体风格包含紧张，色调以低饱和、棕色色调、单色调、暖调为主。' AS `description`, 0 AS `is_new`, 1 AS `status`, 19 AS `sort`
    UNION ALL SELECT '橙黄色电影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/53210465aa48b8d92df7ed640ac936973f70a7993af704cf1861cf820e6b55b1.webp' AS `image`, '参考电影为《Kubi》，真人写实风格，摄影作品，整体风格包含紧张、混乱感，色调以橙黄色为主。' AS `description`, 0 AS `is_new`, 1 AS `status`, 20 AS `sort`
    UNION ALL SELECT '复古战争电影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/26ba6b5409e48a475b1713bf51485543c4010d193b11ca42f09e7e73d61be0fc.webp' AS `image`, '参考电影为《300》，真人写实风格，摄影作品，整体风格包含粗粝，色调以高对比、低调、去饱和、单色调为主，光影上使用主光、逆光、戏剧性阴影、伦勃朗式布光。' AS `description`, 0 AS `is_new`, 1 AS `status`, 21 AS `sort`
    UNION ALL SELECT '恐怖电影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/33c136048ba2169e33d68c1c014aaf0c921d0e0b081271b6060399f1813c6929.webp' AS `image`, '参考电影为《AutopsyJaneDoe》，真人写实风格，摄影作品，整体风格包含紧张，色调以单色调、肉色调为主，光影上使用戏剧性阴影。' AS `description`, 0 AS `is_new`, 1 AS `status`, 22 AS `sort`
    UNION ALL SELECT '复古电影摄影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/26ba6b5409e48a475b1713bf51485543c4010d193b11ca42f09e7e73d61be0fc.webp' AS `image`, 'Retro film photography style，真人写实风格，摄影作品，Retro，人物肖像，摄影作品。' AS `description`, 0 AS `is_new`, 1 AS `status`, 23 AS `sort`
    UNION ALL SELECT '美式复古怪异影视风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/26ba6b5409e48a475b1713bf51485543c4010d193b11ca42f09e7e73d61be0fc.webp' AS `image`, '参考电影为《HumanHighway》，真人写实风格，摄影作品，整体风格包含怪异、复古、超现实主义、末世感，色调以单色调、高饱和、霓虹色调为主。' AS `description`, 0 AS `is_new`, 1 AS `status`, 24 AS `sort`
    UNION ALL SELECT '荒诞高调白色色调电影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/53210465aa48b8d92df7ed640ac936973f70a7993af704cf1861cf820e6b55b1.webp' AS `image`, '参考电影为《SlackBay》，真人写实风格，摄影作品，整体风格包含怪诞、超现实、黑色幽默，色调以high-key、高饱和为主，光影上使用natural light。' AS `description`, 0 AS `is_new`, 1 AS `status`, 25 AS `sort`
    UNION ALL SELECT '高品质动画渲染风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '这是一张3D渲染风格（影视级CG概念艺术风格）图片，3DCG渲染风格，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 26 AS `sort`
    UNION ALL SELECT '3D风格化渲染' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '3D角色（风格化渲染），3D风格化，展示了，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 27 AS `sort`
    UNION ALL SELECT '蓝橙色调影视风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/53210465aa48b8d92df7ed640ac936973f70a7993af704cf1861cf820e6b55b1.webp' AS `image`, '参考电影为《Wanted》，真人写实风格，摄影作品，色调以蓝色调、暖调为主，光影上使用低调照明。' AS `description`, 0 AS `is_new`, 1 AS `status`, 28 AS `sort`
    UNION ALL SELECT '工业电影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/53210465aa48b8d92df7ed640ac936973f70a7993af704cf1861cf820e6b55b1.webp' AS `image`, '参考电影为《Substance》，真人写实风格，摄影作品，人物肖像，色调以高饱和Monochromatic、高调、白色调为主，光影上使用Key Light。' AS `description`, 0 AS `is_new`, 1 AS `status`, 29 AS `sort`
    UNION ALL SELECT '美式经济上行风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/26ba6b5409e48a475b1713bf51485543c4010d193b11ca42f09e7e73d61be0fc.webp' AS `image`, '参考电影为《Pain&Gain》，真人写实风格，摄影作品，色调以高饱和为主。' AS `description`, 0 AS `is_new`, 1 AS `status`, 30 AS `sort`
    UNION ALL SELECT '90年代港片风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/26ba6b5409e48a475b1713bf51485543c4010d193b11ca42f09e7e73d61be0fc.webp' AS `image`, '参考电影为《FlowersShanghai》，色调以暖调、黄色辉光为主，真人写实风格，摄影作品，色调以暖调、黄色辉光为主。' AS `description`, 0 AS `is_new`, 1 AS `status`, 31 AS `sort`
    UNION ALL SELECT '科技感电影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/5974329a3289136e21726036882d7aea8e1a68e54cba21ed5f02f9f4c4cb364d.webp' AS `image`, '参考电影为《TrueLies》，真人写实风格，摄影作品，人物肖像，整体风格包含紧张，色调以低调、冷调为主，光影上使用主光。' AS `description`, 0 AS `is_new`, 1 AS `status`, 32 AS `sort`
    UNION ALL SELECT '悬疑电影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/33c136048ba2169e33d68c1c014aaf0c921d0e0b081271b6060399f1813c6929.webp' AS `image`, '参考电影为《Nun》，真人写实风格，摄影作品，色调以去饱和为主。' AS `description`, 0 AS `is_new`, 1 AS `status`, 33 AS `sort`
    UNION ALL SELECT '希腊神话电影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/8bc0abae6ee7024ab0d8f6e936c16f548fc21e1a4fd06ca406a17af03c9f7f8d.webp' AS `image`, '参考电影为《FlashGordon》，真人写实风格，摄影作品，整体风格包含超现实，色调以柔和蓝辉光为主。' AS `description`, 0 AS `is_new`, 1 AS `status`, 34 AS `sort`
    UNION ALL SELECT '美式复古影视风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/26ba6b5409e48a475b1713bf51485543c4010d193b11ca42f09e7e73d61be0fc.webp' AS `image`, '参考电影为《Tron》，真人写实风格，摄影作品，整体风格包含复古，色调以低调、高饱和、霓虹色调为主，光影上使用轮廓光。' AS `description`, 0 AS `is_new`, 1 AS `status`, 35 AS `sort`
    UNION ALL SELECT '好莱坞黑白电影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/796811699bbe90364afae663128ceb8276eae2f3fec98cfc00f80ce4307c265b.webp' AS `image`, '参考电影为《男人WhoWasn》，真人写实风格，摄影作品，色调以高对比、单色调、低调为主，光影上使用伦勃朗式布光、深阴影。' AS `description`, 0 AS `is_new`, 1 AS `status`, 36 AS `sort`
    UNION ALL SELECT '3D卡通微缩景观' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '3D渲染风格（卡通微缩景观）的单个场景，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 37 AS `sort`
    UNION ALL SELECT '3D西方卡通风格的绘制' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '美式奇幻插画风格，3D西方卡通风格的绘制，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 38 AS `sort`
    UNION ALL SELECT '欧美风格化3D渲染' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '3D角色（欧美风格化3D渲染），欧美风格化3D渲染风格，展示了，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 39 AS `sort`
    UNION ALL SELECT '3D数字雕刻风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '3D 渲染的角色（具有电影般的写实风格），3D高精渲染风格，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 40 AS `sort`
    UNION ALL SELECT '二次元概念艺术风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/1bad564b192a7521fac0f85fb26262f52e307202ad2dd99f1cef36145eb38f56.webp' AS `image`, '2D anime character (concept art style），2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 41 AS `sort`
    UNION ALL SELECT '3D国风高清渲染风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '该图片展示了一幅3D高清渲染风格，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 42 AS `sort`
    UNION ALL SELECT '紫色色调电影风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/53210465aa48b8d92df7ed640ac936973f70a7993af704cf1861cf820e6b55b1.webp' AS `image`, '参考电影为《Thin红Line》，真人写实风格，摄影作品，色调以紫色色调为主。' AS `description`, 0 AS `is_new`, 1 AS `status`, 43 AS `sort`
    UNION ALL SELECT '3D美式卡通游戏美术' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '3D卡通渲染风格，3D渲染风格，3D拟人化，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 44 AS `sort`
    UNION ALL SELECT '3D盲盒涂装风' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '3D盲盒涂装风、皮克斯3D动画风格，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 45 AS `sort`
    UNION ALL SELECT '动漫三渲二风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/53210465aa48b8d92df7ed640ac936973f70a7993af704cf1861cf820e6b55b1.webp' AS `image`, '三渲二二次元卡通风格，3D 立体卡通风格绘制，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 46 AS `sort`
    UNION ALL SELECT '超现实3D渲染风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '超现实3D渲染风格，高清写实渲染，3D建模，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 47 AS `sort`
    UNION ALL SELECT 'UE5写实渲染' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/53210465aa48b8d92df7ed640ac936973f70a7993af704cf1861cf820e6b55b1.webp' AS `image`, '写实CG渲染，3D高清渲染，画面展示了，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 48 AS `sort`
    UNION ALL SELECT '国风3D高清渲染风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '国漫3D渲染风格，高清3D渲染，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 49 AS `sort`
    UNION ALL SELECT '3D卡通渲染风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '皮克斯的 3D 动画风格，该画面呈现了，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 50 AS `sort`
    UNION ALL SELECT '美国卡通3D渲染风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '3D 渲染的奇幻风格，图片中，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 51 AS `sort`
    UNION ALL SELECT '3D厚涂风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/1bad564b192a7521fac0f85fb26262f52e307202ad2dd99f1cef36145eb38f56.webp' AS `image`, '3D渲染风格，原画CG风格，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 52 AS `sort`
    UNION ALL SELECT '3D真实感PBR渲染风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '这是一张3D渲染风格（写实PBR渲染）风格图片，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 53 AS `sort`
    UNION ALL SELECT '3D游戏渲染风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '3D游戏渲染风格，3D高清渲染，画面展示了，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 54 AS `sort`
    UNION ALL SELECT '3D人物(简约卡通风）' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '3D角色（美式卡通3D渲染风格），图片展示了，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 55 AS `sort`
    UNION ALL SELECT '3D卡通动画风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '图片展示了3D卡通渲染风格。3D卡通，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 56 AS `sort`
    UNION ALL SELECT '美国游戏概念艺术风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/1bad564b192a7521fac0f85fb26262f52e307202ad2dd99f1cef36145eb38f56.webp' AS `image`, '2D anime character (American game concept art style), Overwatch fan art style，美国游戏概念艺术风格，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 57 AS `sort`
    UNION ALL SELECT '复古Y2K奇幻风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/26ba6b5409e48a475b1713bf51485543c4010d193b11ca42f09e7e73d61be0fc.webp' AS `image`, 'Extrasensory world portraiture, Y2K retro surrealist style，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 58 AS `sort`
    UNION ALL SELECT '日系平涂插画风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/1bad564b192a7521fac0f85fb26262f52e307202ad2dd99f1cef36145eb38f56.webp' AS `image`, '日系赛璐珞，日系平涂插画风格，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 59 AS `sort`
    UNION ALL SELECT '插画蒸汽波风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/1bad564b192a7521fac0f85fb26262f52e307202ad2dd99f1cef36145eb38f56.webp' AS `image`, '80年代复古动漫插画蒸汽波风格，插画蒸汽波风格，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 60 AS `sort`
    UNION ALL SELECT '3D魔幻角色扮演游戏' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '暗黑哥特风写实CG渲染，高清3D渲染，描绘了，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 61 AS `sort`
    UNION ALL SELECT '赛博朋克数字插画风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/1bad564b192a7521fac0f85fb26262f52e307202ad2dd99f1cef36145eb38f56.webp' AS `image`, '赛博朋克数字插画风格，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 62 AS `sort`
    UNION ALL SELECT '游戏概念艺术风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/1bad564b192a7521fac0f85fb26262f52e307202ad2dd99f1cef36145eb38f56.webp' AS `image`, '2D anime-style character (game concept art style），2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 63 AS `sort`
    UNION ALL SELECT '国漫二次元常用风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/b0b47aa4e67327959c37f5b3519278284a9493fbf2cbbfbea58abf9566cb07c0.webp' AS `image`, '二次元动漫风格（百妖谱风格），画面展示了，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 64 AS `sort`
    UNION ALL SELECT '粘土动画风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/5597a8fdaae188e1e2dc4c062f69eebb9bbbc81dd37b3b2be004bb4ecd205f2d.webp' AS `image`, '粘土动画风格，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 65 AS `sort`
    UNION ALL SELECT '3D加强版卡通渲染风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '3D卡通渲染风格，整体具有平滑细腻的3D建模质感，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 66 AS `sort`
    UNION ALL SELECT '3D中国奇幻动画' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '3D渲染风格，画面展示，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 67 AS `sort`
    UNION ALL SELECT '3D光泽乳胶渲染风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/01e9cec6d4c37158e1585badb68243ee5c406cdc3cff1cce925c5d161d49ba11.webp' AS `image`, '3D角色（高清渲染风格），3D乳胶渲染风格，展示了，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 68 AS `sort`
    UNION ALL SELECT '3D果冻状塑料风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/2d99980322c5f530339e331da6b342196848a1674e18a938fc45301b472e0e81.webp' AS `image`, '3D Jelly-like plastic style，3D，渐变天空。' AS `description`, 0 AS `is_new`, 1 AS `status`, 69 AS `sort`
    UNION ALL SELECT '达利风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/53210465aa48b8d92df7ed640ac936973f70a7993af704cf1861cf820e6b55b1.webp' AS `image`, '萨尔瓦多·达利风格的超现实主义写实风格，画面展示了，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 70 AS `sort`
    UNION ALL SELECT '定格动画风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/5597a8fdaae188e1e2dc4c062f69eebb9bbbc81dd37b3b2be004bb4ecd205f2d.webp' AS `image`, '定格动画风格，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 71 AS `sort`
    UNION ALL SELECT '黑白水墨风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/db0204097e8d5494684d2eef13900d78b544f0e16af6bfe8a41e5591ac24cf2c.webp' AS `image`, 'Ghost of Tsushima black and white ink conceptual illustration style，黑白水墨风格，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 72 AS `sort`
    UNION ALL SELECT '3D西方卡通风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/ef986edd382e69b40089f3b793b088bdebdd702108a324e75b2ef54dcbecccac.webp' AS `image`, '图片展示了3D卡通渲染风格，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 73 AS `sort`
    UNION ALL SELECT '高清3D真实渲染风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/01e9cec6d4c37158e1585badb68243ee5c406cdc3cff1cce925c5d161d49ba11.webp' AS `image`, 'High-definition 3D realistic rendering style，3D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 74 AS `sort`
    UNION ALL SELECT '美国漫画动画插画风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/1bad564b192a7521fac0f85fb26262f52e307202ad2dd99f1cef36145eb38f56.webp' AS `image`, 'American comic animation illustration style，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 75 AS `sort`
    UNION ALL SELECT '复古肌理迷幻插画风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/1bad564b192a7521fac0f85fb26262f52e307202ad2dd99f1cef36145eb38f56.webp' AS `image`, '复古肌理迷幻插画风格，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 76 AS `sort`
    UNION ALL SELECT '儿童蜡笔手绘插画风' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/b0b47aa4e67327959c37f5b3519278284a9493fbf2cbbfbea58abf9566cb07c0.webp' AS `image`, '西方扁平插画风格，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 77 AS `sort`
    UNION ALL SELECT '黑白二维漫画动画风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/796811699bbe90364afae663128ceb8276eae2f3fec98cfc00f80ce4307c265b.webp' AS `image`, 'Black and white 2D graphic novel animation style (Persepolis IP style），黑白二维漫画动画风格，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 78 AS `sort`
    UNION ALL SELECT '高质量2D热血漫风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/b0b47aa4e67327959c37f5b3519278284a9493fbf2cbbfbea58abf9566cb07c0.webp' AS `image`, '高质量2D热血漫风格，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 79 AS `sort`
    UNION ALL SELECT '大友克洋风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/b0b47aa4e67327959c37f5b3519278284a9493fbf2cbbfbea58abf9566cb07c0.webp' AS `image`, '经典的大友克洋（Akira）二次元动漫风格，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 80 AS `sort`
    UNION ALL SELECT '暗色调厚涂风格插画' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/1bad564b192a7521fac0f85fb26262f52e307202ad2dd99f1cef36145eb38f56.webp' AS `image`, '2D Hand-drawn Character (Dark Impasto Illustration Style），2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 81 AS `sort`
    UNION ALL SELECT '手冢治虫时代卡通画风' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/b0b47aa4e67327959c37f5b3519278284a9493fbf2cbbfbea58abf9566cb07c0.webp' AS `image`, '手冢治虫时代卡通画风，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 82 AS `sort`
    UNION ALL SELECT '上美画风' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/b0b47aa4e67327959c37f5b3519278284a9493fbf2cbbfbea58abf9566cb07c0.webp' AS `image`, '二次元动漫风格（上海美术电影制片厂风格），2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 83 AS `sort`
    UNION ALL SELECT '中国神话风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/8bc0abae6ee7024ab0d8f6e936c16f548fc21e1a4fd06ca406a17af03c9f7f8d.webp' AS `image`, '2D hand-drawn character, Chinese mythology style，中国神话风格，描金线条插画，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 84 AS `sort`
    UNION ALL SELECT '二维卡通插画风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/b0b47aa4e67327959c37f5b3519278284a9493fbf2cbbfbea58abf9566cb07c0.webp' AS `image`, 'Stylized 2D cartoon illustration style，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 85 AS `sort`
    UNION ALL SELECT '黑暗原画概念风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/1bad564b192a7521fac0f85fb26262f52e307202ad2dd99f1cef36145eb38f56.webp' AS `image`, 'Black Myth Wukong style, dark fantasy original art thick impasto style，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 86 AS `sort`
    UNION ALL SELECT '皮影戏插画风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/73a3f54628e6779ec2b771c14dffd48ebec53fef8e10804197f973edd368c21e.webp' AS `image`, 'Shadow puppetry illustration style，皮影戏插画风格，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 87 AS `sort`
    UNION ALL SELECT '美式黑暗插画风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/1bad564b192a7521fac0f85fb26262f52e307202ad2dd99f1cef36145eb38f56.webp' AS `image`, '美国漫画风格，欧美漫画风格，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 88 AS `sort`
    UNION ALL SELECT '黑暗奇幻插画风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/1bad564b192a7521fac0f85fb26262f52e307202ad2dd99f1cef36145eb38f56.webp' AS `image`, '黑暗奇幻插画风格，美式复古原画风格，画面展示了，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 89 AS `sort`
    UNION ALL SELECT '暗黑漫画风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/1bad564b192a7521fac0f85fb26262f52e307202ad2dd99f1cef36145eb38f56.webp' AS `image`, '2D anime character (dark manga style），2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 90 AS `sort`
    UNION ALL SELECT '简洁插画风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/b0b47aa4e67327959c37f5b3519278284a9493fbf2cbbfbea58abf9566cb07c0.webp' AS `image`, 'Flat modern illustration style，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 91 AS `sort`
    UNION ALL SELECT '复古半色调暗色调哥特风格' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/1bad564b192a7521fac0f85fb26262f52e307202ad2dd99f1cef36145eb38f56.webp' AS `image`, 'Retro halftone dark gothic illustration style，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 92 AS `sort`
    UNION ALL SELECT '东方水墨画风' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/db0204097e8d5494684d2eef13900d78b544f0e16af6bfe8a41e5591ac24cf2c.webp' AS `image`, 'Eastern ink decorative illustration style，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 93 AS `sort`
    UNION ALL SELECT '像素风' AS `name`, 'https://aigclikeadmin-1304073946.cos.ap-guangzhou.myqcloud.com/uploads/builtin/site-defaults/d9bd586ce91f9452ee7a07cb1a6b003fa39da770af0c6471d1b61743eb7fe25e.webp' AS `image`, '16-bit retro pixel art style，2D。' AS `description`, 0 AS `is_new`, 1 AS `status`, 94 AS `sort`
) AS seed
WHERE NOT EXISTS (
    SELECT 1 FROM `la_aigc_short_drama_style` existing
    WHERE existing.`tenant_id` = 0 AND existing.`name` = seed.`name` AND existing.`delete_time` = 0
);

-- Inspiration entries are managed by tenants; no bundled demo is seeded.

INSERT INTO `la_app_api` (`app_code`,`api_path`,`api_method`,`permission_key`,`scene`,`need_login`,`need_role_permission`,`status`,`create_time`,`update_time`)
VALUES ('aigc_short_drama','app.aigc_short_drama.generation/delete','POST','aigc_short_drama:generation:delete:user','user',1,0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE `permission_key`=VALUES(`permission_key`),`need_login`=1,`need_role_permission`=0,`status`=1,`update_time`=VALUES(`update_time`);

INSERT INTO `la_app_api` (`app_code`,`api_path`,`api_method`,`permission_key`,`scene`,`need_login`,`need_role_permission`,`status`,`create_time`,`update_time`)
VALUES ('aigc_short_drama','app.aigc_short_drama.script_plan/saveDraft','POST','aigc_short_drama:script_plan:save_draft:user','user',1,0,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE `permission_key`=VALUES(`permission_key`),`need_login`=1,`need_role_permission`=0,`status`=1,`update_time`=VALUES(`update_time`);

INSERT INTO `la_app_api` (`app_code`,`api_path`,`api_method`,`permission_key`,`scene`,`need_login`,`need_role_permission`,`status`,`create_time`,`update_time`)
VALUES
('aigc_short_drama','app.aigc_short_drama.inspiration/save','POST','aigc_short_drama:inspiration:save','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP()),
('aigc_short_drama','app.aigc_short_drama.inspiration/delete','POST','aigc_short_drama:inspiration:delete','tenant_admin',1,1,1,UNIX_TIMESTAMP(),UNIX_TIMESTAMP())
ON DUPLICATE KEY UPDATE `permission_key`=VALUES(`permission_key`),`need_login`=1,`need_role_permission`=1,`status`=1,`update_time`=VALUES(`update_time`);
CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_planning_unit` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL,
  `user_id` int unsigned NOT NULL,
  `task_id` varchar(64) NOT NULL,
  `unit_key` varchar(100) NOT NULL,
  `status` varchar(24) NOT NULL DEFAULT 'pending',
  `attempt` int unsigned NOT NULL DEFAULT 0,
  `request_json` mediumtext,
  `result_json` mediumtext,
  `error` text,
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `tenant_task_unit` (`tenant_id`,`task_id`,`unit_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_skill_category` (
  `id` int unsigned NOT NULL AUTO_INCREMENT, `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `name` varchar(60) NOT NULL DEFAULT '', `icon` varchar(120) NOT NULL DEFAULT '', `sort` int NOT NULL DEFAULT 0,
  `status` tinyint unsigned NOT NULL DEFAULT 1, `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0, `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`), KEY `idx_tenant_status_sort` (`tenant_id`,`status`,`sort`,`delete_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧Skill分类';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_skill` (
  `id` int unsigned NOT NULL AUTO_INCREMENT, `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `creator_admin_id` int unsigned NOT NULL DEFAULT 0, `skill_key` varchar(80) NOT NULL DEFAULT '',
  `name` varchar(120) NOT NULL DEFAULT '', `description` varchar(600) NOT NULL DEFAULT '',
  `invocation_rule` varchar(200) NOT NULL DEFAULT '', `category_ids_json` text,
  `cover_asset_id` int unsigned NOT NULL DEFAULT 0, `cover_url` varchar(500) NOT NULL DEFAULT '',
  `cover_type` varchar(12) NOT NULL DEFAULT 'image', `definition_json` longtext,
  `model_policy_json` text, `execution_policy_json` text, `status` tinyint unsigned NOT NULL DEFAULT 1,
  `home_recommended` tinyint unsigned NOT NULL DEFAULT 0,
  `release_status` varchar(24) NOT NULL DEFAULT 'draft', `version` int unsigned NOT NULL DEFAULT 1,
  `published_version` int unsigned NOT NULL DEFAULT 0, `published_at` int unsigned NOT NULL DEFAULT 0,
  `sort` int NOT NULL DEFAULT 0, `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0, `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`), UNIQUE KEY `uk_tenant_key_deleted` (`tenant_id`,`skill_key`,`delete_time`),
  KEY `idx_tenant_visible` (`tenant_id`,`status`,`release_status`,`delete_time`),
  KEY `idx_tenant_home_recommended` (`tenant_id`,`home_recommended`,`status`,`release_status`,`delete_time`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧Skill主表';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_skill_version` (
  `id` int unsigned NOT NULL AUTO_INCREMENT, `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `skill_id` int unsigned NOT NULL DEFAULT 0, `version` int unsigned NOT NULL DEFAULT 1,
  `release_status` varchar(24) NOT NULL DEFAULT 'draft', `snapshot_json` longtext,
  `created_by` int unsigned NOT NULL DEFAULT 0,
  `published_by` int unsigned NOT NULL DEFAULT 0, `published_at` int unsigned NOT NULL DEFAULT 0,
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  `delete_time` int unsigned NOT NULL DEFAULT 0, PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tenant_skill_version` (`tenant_id`,`skill_id`,`version`),
  KEY `idx_tenant_skill_release` (`tenant_id`,`skill_id`,`release_status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧Skill版本';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_user_skill` (
  `id` int unsigned NOT NULL AUTO_INCREMENT, `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `user_id` int unsigned NOT NULL DEFAULT 0, `skill_id` int unsigned NOT NULL DEFAULT 0,
  `enabled` tinyint unsigned NOT NULL DEFAULT 0, `last_enabled_at` int unsigned NOT NULL DEFAULT 0,
  `create_time` int unsigned NOT NULL DEFAULT 0, `update_time` int unsigned NOT NULL DEFAULT 0,
  `delete_time` int unsigned NOT NULL DEFAULT 0, PRIMARY KEY (`id`),
  UNIQUE KEY `uk_tenant_user_skill` (`tenant_id`,`user_id`,`skill_id`),
  KEY `idx_tenant_user_enabled` (`tenant_id`,`user_id`,`enabled`,`delete_time`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧用户Skill设置';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_template` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `tenant_id` int unsigned NOT NULL,
  `title` varchar(120) NOT NULL DEFAULT '',
  `description` varchar(1200) NOT NULL DEFAULT '',
  `category` varchar(60) NOT NULL DEFAULT '',
  `cover_asset_id` int unsigned NOT NULL DEFAULT 0,
  `cover_url` varchar(500) NOT NULL DEFAULT '',
  `cover_type` varchar(12) NOT NULL DEFAULT 'image',
  `workflow_nodes_json` longtext,
  `workflow_edges_json` longtext,
  `input_slots_json` longtext,
  `show_on_home` tinyint unsigned NOT NULL DEFAULT 1,
  `sort` int NOT NULL DEFAULT 0,
  `status` tinyint unsigned NOT NULL DEFAULT 1,
  `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0,
  `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_tenant_home` (`tenant_id`,`status`,`show_on_home`,`delete_time`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧首页工作流模板';

CREATE TABLE IF NOT EXISTS `la_aigc_short_drama_skill_usage` (
  `id` int unsigned NOT NULL AUTO_INCREMENT, `tenant_id` int unsigned NOT NULL DEFAULT 0,
  `user_id` int unsigned NOT NULL DEFAULT 0, `project_id` int unsigned NOT NULL DEFAULT 0,
  `task_id` varchar(64) NOT NULL DEFAULT '', `skill_id` int unsigned NOT NULL DEFAULT 0,
  `skill_version` int unsigned NOT NULL DEFAULT 0, `skill_source` varchar(16) NOT NULL DEFAULT 'manual',
  `skill_name` varchar(120) NOT NULL DEFAULT '', `status` varchar(24) NOT NULL DEFAULT 'submitted',
  `snapshot_json` longtext, `create_time` int unsigned NOT NULL DEFAULT 0,
  `update_time` int unsigned NOT NULL DEFAULT 0, `delete_time` int unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`), KEY `idx_tenant_user_time` (`tenant_id`,`user_id`,`create_time`,`delete_time`),
  UNIQUE KEY `idx_task` (`tenant_id`,`task_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='AI短剧Skill使用记录';
