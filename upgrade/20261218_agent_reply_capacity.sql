-- Widen the existing run snapshot to MEDIUMTEXT for long multibyte replies.
ALTER TABLE `la_aigc_llm_agent_run` MODIFY COLUMN `preferences` MEDIUMTEXT;
