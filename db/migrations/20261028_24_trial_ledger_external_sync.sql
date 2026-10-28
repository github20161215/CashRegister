-- Local observations only. The authoritative trial ledger lives in vendor control plane.
CREATE TABLE IF NOT EXISTS `tbl_license_trial_observations` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `installation_id` varchar(64) NOT NULL,
  `fingerprint_hash` char(64) NOT NULL,
  `trial_license_no` varchar(64) NOT NULL,
  `first_seen_at` datetime NOT NULL,
  `last_seen_at` datetime NOT NULL,
  `observed_sequence` bigint unsigned NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_trial_fingerprint_license`
    (`fingerprint_hash`,`trial_license_no`),
  KEY `idx_trial_installation` (`installation_id`,`last_seen_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='客户侧试用观测，不用于防重置判定';
