CREATE TABLE IF NOT EXISTS `la_aigc_ppt_studio_template` (
  id bigint unsigned NOT NULL AUTO_INCREMENT,
  tenant_id int unsigned NOT NULL,
  template_id varchar(40) NOT NULL,
  name varchar(80) NOT NULL,
  style varchar(16) NOT NULL,
  fields text NOT NULL,
  revision int unsigned NOT NULL,
  state varchar(16) NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY tenant_template (tenant_id,template_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
