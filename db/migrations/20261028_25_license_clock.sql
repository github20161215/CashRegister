-- Monotonic local clock anchors. The signed clock.state file remains a second anchor.
CREATE TABLE IF NOT EXISTS `tbl_license_clock` (
  `installation_id` varchar(64) NOT NULL,
  `last_trusted_utc` datetime NOT NULL,
  `max_seen_utc` datetime NOT NULL,
  `anomaly_count` int unsigned NOT NULL DEFAULT 0,
  `last_anomaly_at` datetime DEFAULT NULL,
  `last_source` varchar(32) NOT NULL DEFAULT 'system',
  `state_hash` char(64) NOT NULL DEFAULT '',
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`installation_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='离线授权单调时钟锚点';
