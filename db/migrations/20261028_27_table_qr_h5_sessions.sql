-- Per-table non-enumerable QR token and H5 sessions. Idempotent.
CREATE TABLE IF NOT EXISTS `tbl_table_qr_tokens` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(32) NOT NULL,
  `table_id` bigint unsigned NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `active_table_id` bigint GENERATED ALWAYS AS
    (IF(`status`='active', `table_id`, NULL)) STORED,
  `token_hash` char(64) NOT NULL,
  `token_ciphertext` json NOT NULL,
  `rotated_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_qr_token_hash` (`token_hash`),
  UNIQUE KEY `uk_active_table_token` (`shop_code`,`active_table_id`),
  KEY `idx_qr_table` (`shop_code`,`table_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='桌台二维码不可枚举凭据';

CREATE TABLE IF NOT EXISTS `tbl_h5_sessions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `session_hash` char(64) NOT NULL,
  `qr_token_id` bigint unsigned NOT NULL,
  `shop_code` varchar(32) NOT NULL,
  `table_id` bigint unsigned NOT NULL,
  `order_id` int unsigned NOT NULL DEFAULT 0,
  `order_key_hash` char(64) NOT NULL DEFAULT '',
  `nonce` varchar(64) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `issued_at` datetime NOT NULL,
  `expires_at` datetime NOT NULL,
  `last_seen_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h5_session_hash` (`session_hash`),
  KEY `idx_h5_session_order` (`shop_code`,`order_id`),
  KEY `idx_h5_session_cleanup` (`status`,`expires_at`),
  CONSTRAINT `fk_h5_session_qr`
    FOREIGN KEY (`qr_token_id`) REFERENCES `tbl_table_qr_tokens` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='顾客 H5 会话';
