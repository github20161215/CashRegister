-- Persistent H5 QR-open rate limiting. Idempotent.
CREATE TABLE IF NOT EXISTS `tbl_h5_open_attempts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `subject_hash` char(64) NOT NULL,
  `ip_hash` char(64) NOT NULL,
  `qr_hash` char(64) NOT NULL,
  `success` tinyint unsigned NOT NULL DEFAULT 0,
  `failure_code` varchar(64) NOT NULL DEFAULT '',
  `attempted_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_h5_open_subject_time` (`subject_hash`,`attempted_at`),
  KEY `idx_h5_open_time` (`attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='H5 扫码开会话限频审计';
