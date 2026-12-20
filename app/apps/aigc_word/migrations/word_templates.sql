CREATE TABLE IF NOT EXISTS `la_aigc_word_config` (
  tenant_id int unsigned NOT NULL,
  status tinyint unsigned NOT NULL DEFAULT 1,
  PRIMARY KEY (tenant_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `la_aigc_word_template` (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  tenant_id int unsigned NOT NULL,
  title varchar(80) NOT NULL,
  revision int unsigned NOT NULL,
  digest char(64) NOT NULL,
  fields text NOT NULL,
  source_docx mediumblob NOT NULL,
  published tinyint unsigned NOT NULL DEFAULT 1,
  create_time int unsigned NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY tenant_revision (tenant_id,title,revision),
  KEY tenant_visible (tenant_id,published,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
