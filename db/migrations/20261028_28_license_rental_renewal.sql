-- Online rental cache, replay protection and offline revocation. Idempotent.

-- Renewal files keep the same license_no and increase sequence, so license_no
-- must not be globally unique.
SET @idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_licenses'
    AND INDEX_NAME='uk_license_no'
);
SET @sql := IF(@idx>0,
  'ALTER TABLE `tbl_licenses` DROP INDEX `uk_license_no`',
  'SELECT ''skipped_existing: uk_license_no already removed'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_licenses'
    AND INDEX_NAME='idx_license_no'
);
SET @sql := IF(@idx=0,
  'ALTER TABLE `tbl_licenses` ADD KEY `idx_license_no` (`license_no`)',
  'SELECT ''skipped_existing: idx_license_no'' AS note');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

CREATE TABLE IF NOT EXISTS `tbl_license_rentals` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `scope_key` varchar(140) NOT NULL,
  `deployment_mode` varchar(16) NOT NULL,
  `shop_code` varchar(32) NOT NULL DEFAULT '',
  `installation_id` varchar(64) NOT NULL DEFAULT '',
  `license_no` varchar(64) NOT NULL DEFAULT '',
  `device_id` varchar(128) NOT NULL DEFAULT '',
  `channel` varchar(20) NOT NULL DEFAULT '',
  `nonce_hash` char(64) NOT NULL,
  `sequence` bigint unsigned NOT NULL,
  `key_id` varchar(40) NOT NULL,
  `catalog_version` int unsigned NOT NULL,
  `payload_json` mediumtext NOT NULL,
  `payload_hash` char(64) NOT NULL,
  `signature` varchar(512) NOT NULL,
  `rental_issued_at` datetime NOT NULL,
  `not_before` datetime NOT NULL,
  `rental_expires_at` datetime NOT NULL,
  `grace_days` smallint unsigned NOT NULL DEFAULT 0,
  `server_time` datetime NOT NULL,
  `received_at` datetime NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_rental_scope_nonce` (`scope_key`,`nonce_hash`),
  UNIQUE KEY `uk_rental_scope_sequence` (`scope_key`,`sequence`),
  KEY `idx_rental_expiry` (`scope_key`,`rental_expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='签名在线授权租约缓存';

CREATE TABLE IF NOT EXISTS `tbl_license_rental_state` (
  `scope_key` varchar(140) NOT NULL,
  `last_sequence` bigint unsigned NOT NULL DEFAULT 0,
  `last_nonce_hash` char(64) NOT NULL DEFAULT '',
  `trusted_utc` datetime NOT NULL,
  `max_seen_utc` datetime NOT NULL,
  `last_server_time` datetime NOT NULL,
  `last_expires_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`scope_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='在线租约单调序号与时间锚点';

CREATE TABLE IF NOT EXISTS `tbl_license_revocations` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `scope_key` varchar(140) NOT NULL,
  `deployment_mode` varchar(16) NOT NULL,
  `shop_code` varchar(32) NOT NULL DEFAULT '',
  `installation_id` varchar(64) NOT NULL DEFAULT '',
  `license_no` varchar(64) NOT NULL,
  `sequence` bigint unsigned NOT NULL,
  `revoked_at` datetime NOT NULL,
  `nonce_hash` char(64) NOT NULL,
  `key_id` varchar(40) NOT NULL,
  `payload_json` mediumtext NOT NULL,
  `payload_hash` char(64) NOT NULL,
  `signature` varchar(512) NOT NULL,
  `imported_at` datetime NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_revocation_scope_license_sequence`
    (`scope_key`,`license_no`,`sequence`),
  KEY `idx_revocation_scope_nonce` (`scope_key`,`nonce_hash`),
  KEY `idx_revocation_license` (`scope_key`,`license_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='签名离线吊销清单';

CREATE TABLE IF NOT EXISTS `tbl_license_revocation_state` (
  `scope_key` varchar(140) NOT NULL,
  `last_sequence` bigint unsigned NOT NULL DEFAULT 0,
  `last_nonce_hash` char(64) NOT NULL DEFAULT '',
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`scope_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='吊销文件单调序号';
