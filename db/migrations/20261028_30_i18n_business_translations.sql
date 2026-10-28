-- Per-shop business data translations. Idempotent.
CREATE TABLE IF NOT EXISTS `tbl_i18n_translations` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(32) NOT NULL,
  `entity_type` varchar(32) NOT NULL,
  `entity_id` bigint unsigned NOT NULL,
  `field_name` varchar(32) NOT NULL,
  `locale` varchar(16) NOT NULL,
  `value` varchar(500) NOT NULL,
  `version` bigint unsigned NOT NULL DEFAULT 1,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `updated_by` varchar(64) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_i18n_entity_locale`
    (`shop_code`,`entity_type`,`entity_id`,`field_name`,`locale`),
  KEY `idx_i18n_locale` (`shop_code`,`locale`,`entity_type`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='门店业务数据多语言翻译';
