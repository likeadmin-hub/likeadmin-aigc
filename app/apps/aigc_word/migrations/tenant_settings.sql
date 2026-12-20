CREATE TABLE IF NOT EXISTS `la_aigc_word_template_setting` (
  tenant_id int unsigned NOT NULL,
  family varchar(80) NOT NULL,
  name varchar(80) NOT NULL,
  state varchar(16) NOT NULL,
  PRIMARY KEY (tenant_id,family)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
