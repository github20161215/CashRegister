-- Canonical device registry and entitlement assignments. Idempotent.
CREATE TABLE IF NOT EXISTS `tbl_registered_devices` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(32) NOT NULL,
  `device_type` varchar(16) NOT NULL,
  `device_code` varchar(64) NOT NULL,
  `device_fingerprint_vector` json DEFAULT NULL,
  `device_fingerprint_hash` char(64) DEFAULT NULL,
  `device_name` varchar(80) NOT NULL DEFAULT '',
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `legacy_source_table` varchar(32) DEFAULT NULL,
  `legacy_source_id` bigint unsigned DEFAULT NULL,
  `first_seen_at` datetime NOT NULL,
  `last_seen_at` datetime NOT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_registered_device_code` (`shop_code`,`device_type`,`device_code`),
  UNIQUE KEY `uk_registered_device_fingerprint`
    (`shop_code`,`device_type`,`device_fingerprint_hash`),
  UNIQUE KEY `uk_registered_device_legacy`
    (`legacy_source_table`,`legacy_source_id`),
  KEY `idx_registered_device_status` (`shop_code`,`device_type`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='统一设备注册表';

CREATE TABLE IF NOT EXISTS `tbl_license_device_assignments` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `license_id` bigint unsigned NOT NULL,
  `entitlement_id` bigint unsigned NOT NULL,
  `registered_device_id` bigint unsigned NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `activated_at` datetime NOT NULL,
  `released_at` datetime DEFAULT NULL,
  `replaced_by_assignment_id` bigint unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_license_device_assignment`
    (`license_id`,`entitlement_id`,`registered_device_id`),
  KEY `idx_assignment_active`
    (`entitlement_id`,`status`),
  CONSTRAINT `fk_assignment_license`
    FOREIGN KEY (`license_id`) REFERENCES `tbl_licenses` (`id`),
  CONSTRAINT `fk_assignment_entitlement`
    FOREIGN KEY (`entitlement_id`) REFERENCES `tbl_license_entitlements` (`id`),
  CONSTRAINT `fk_assignment_device`
    FOREIGN KEY (`registered_device_id`) REFERENCES `tbl_registered_devices` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='许可证设备点位分配';
