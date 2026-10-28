-- License entitlements. Idempotent.
CREATE TABLE IF NOT EXISTS `tbl_license_entitlements` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `license_id` bigint unsigned NOT NULL,
  `entitlement_code` varchar(32) NOT NULL,
  `billing_mode` varchar(32) NOT NULL,
  `quantity` int unsigned NOT NULL DEFAULT 1,
  `valid_from` datetime DEFAULT NULL,
  `valid_until` datetime DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `source_sequence` bigint unsigned NOT NULL DEFAULT 1,
  `config_json` json DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_license_entitlement_source`
    (`license_id`,`entitlement_code`,`source_sequence`),
  KEY `idx_license_entitlement` (`license_id`,`status`),
  CONSTRAINT `fk_license_entitlement_license`
    FOREIGN KEY (`license_id`) REFERENCES `tbl_licenses` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='许可证权益';
