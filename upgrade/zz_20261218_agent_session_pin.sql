-- Existing sessions retain their chronological order until pinned by their owner.
ALTER TABLE `la_aigc_llm_session` ADD COLUMN `is_pinned` tinyint unsigned NOT NULL DEFAULT 0;
