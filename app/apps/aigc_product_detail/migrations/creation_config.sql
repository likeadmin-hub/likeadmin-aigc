CREATE TABLE IF NOT EXISTS `la_aigc_product_detail_creation_config` (
  `tenant_id` int unsigned NOT NULL,
  `config_json` mediumtext NOT NULL,
  `update_time` int unsigned NOT NULL,
  PRIMARY KEY (`tenant_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='A+ 详情页算力和提示词配置';
