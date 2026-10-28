-- License audit. Idempotent.
CREATE TABLE IF NOT EXISTS `tbl_license_audits` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `license_id` bigint unsigned DEFAULT NULL,
  `event_type` varchar(40) NOT NULL,
  `shop_code` varchar(32) NOT NULL DEFAULT '',
  `machine_code` varchar(64) NOT NULL DEFAULT '',
  `operator_no` varchar(64) NOT NULL DEFAULT '',
  `before_json` json DEFAULT NULL,
  `after_json` json DEFAULT NULL,
  `error_code` varchar(64) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_license_audit_license` (`license_id`,`event_type`,`created_at`),
  KEY `idx_license_audit_shop` (`shop_code`,`event_type`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='许可证审计';
