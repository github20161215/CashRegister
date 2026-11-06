-- Vendor-signed clock-sync documents and their replay-protection state. Idempotent.
CREATE TABLE IF NOT EXISTS `tbl_license_clock_syncs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `scope_key` varchar(140) NOT NULL,
  `deployment_mode` varchar(16) NOT NULL,
  `shop_code` varchar(32) NOT NULL DEFAULT '',
  `installation_id` varchar(64) NOT NULL DEFAULT '',
  `sequence` bigint unsigned NOT NULL,
  `trusted_utc` datetime NOT NULL,
  `nonce_hash` char(64) NOT NULL,
  `key_id` varchar(40) NOT NULL,
  `payload_json` mediumtext NOT NULL,
  `payload_hash` char(64) NOT NULL,
  `signature` varchar(512) NOT NULL,
  `imported_at` datetime NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_clock_sync_scope_sequence` (`scope_key`,`sequence`),
  KEY `idx_clock_sync_scope_nonce` (`scope_key`,`nonce_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='厂商签名时钟纠偏文件';

CREATE TABLE IF NOT EXISTS `tbl_license_clock_sync_state` (
  `scope_key` varchar(140) NOT NULL,
  `last_sequence` bigint unsigned NOT NULL DEFAULT 0,
  `last_nonce_hash` char(64) NOT NULL DEFAULT '',
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`scope_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='时钟纠偏文件单调序号';
