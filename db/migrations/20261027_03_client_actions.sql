-- ============================================================================
-- M-3: 客户端动作业务幂等表（P0，2026-10-27）
-- 依据：《立收富-统一打印契约-v1.5》§16.9 补充①（C33-01/C37-04）
-- 幂等性：CREATE TABLE IF NOT EXISTS；清理策略由应用层执行（仅删 created_at 超 24h，分批 ≤1000）
-- 回滚：20261027_03_client_actions_down.sql
-- ============================================================================

CREATE TABLE IF NOT EXISTS `tbl_client_actions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(32) NOT NULL DEFAULT '',
  `client_action_id` varchar(64) NOT NULL DEFAULT '' COMMENT '端前缀_uuid：pos_/qr_/waiter_/kds_',
  `action_type` varchar(30) NOT NULL DEFAULT '' COMMENT 'table-order-submit/kds-flag',
  `payload_hash` char(64) NOT NULL DEFAULT '' COMMENT '请求体 SHA-256，冲突检测（三态判定：一致返快照/不一致 400 E_ACTION_CONFLICT）',
  `response_snapshot` text COMMENT '首次成功响应 JSON（最终 {success,message,data}，含 orderKey/pickupNo/orderId，C37-04），命中时原样返回',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_client_action` (`shop_code`,`client_action_id`),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='客户端动作业务幂等表';
