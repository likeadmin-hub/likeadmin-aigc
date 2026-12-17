-- Existing sessions retain their chronological order until pinned by their owner.
SET @agent_pin_sql = (SELECT IF(COUNT(*)=0, 'ALTER TABLE `la_aigc_llm_session` ADD COLUMN `is_pinned` tinyint unsigned NOT NULL DEFAULT 0', 'SELECT 1')
    FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='la_aigc_llm_session' AND COLUMN_NAME='is_pinned');
PREPARE agent_pin_stmt FROM @agent_pin_sql;
EXECUTE agent_pin_stmt;
DEALLOCATE PREPARE agent_pin_stmt;
