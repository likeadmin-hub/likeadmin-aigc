-- Only widen the existing run snapshot. Already migrated and fresh installations are no-ops.
SET @agent_reply_sql = (SELECT IF(COUNT(*)>0, 'ALTER TABLE `la_aigc_llm_agent_run` MODIFY COLUMN `preferences` mediumtext NOT NULL', 'SELECT 1')
    FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='la_aigc_llm_agent_run' AND COLUMN_NAME='preferences' AND DATA_TYPE='text');
PREPARE agent_reply_stmt FROM @agent_reply_sql;
EXECUTE agent_reply_stmt;
DEALLOCATE PREPARE agent_reply_stmt;
