-- ============================================================================
-- M-1: 打印 Outbox 与台账建表（P0，2026-10-27）
-- 依据：《立收富-统一打印契约-v1.5》§4.1 / §4.1.1 / §4.1.3（C33-05/C27-01/C27-04）
-- 幂等性：CREATE TABLE IF NOT EXISTS，可重复执行
-- 回滚：20261027_01_print_outbox_down.sql
-- ============================================================================

-- ① 打印事件表（Outbox）
CREATE TABLE IF NOT EXISTS `tbl_print_events` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(32) NOT NULL DEFAULT '',
  `request_id` varchar(64) NOT NULL DEFAULT '' COMMENT '客户端幂等键',
  `event_id` varchar(40) NOT NULL DEFAULT '' COMMENT '服务端事件ID',
  `event_type` varchar(20) NOT NULL DEFAULT '',
  `source_code` varchar(10) NOT NULL DEFAULT 'unknown',
  `device` varchar(60) NOT NULL DEFAULT '' COMMENT '原始展示名',
  `biz_type` varchar(20) NOT NULL DEFAULT 'order' COMMENT 'order/recharge/storage/shift/reserve/none',
  `biz_no` varchar(64) NOT NULL DEFAULT '' COMMENT '非订单票的业务单据号',
  `order_id` int unsigned NOT NULL DEFAULT 0,
  `payload` text COMMENT '原始事件 JSON',
  `payload_hash` char(64) NOT NULL DEFAULT '' COMMENT '请求体 SHA-256，幂等冲突比对（I30-01/C33-05）',
  `plan_status` varchar(10) NOT NULL DEFAULT 'pending' COMMENT 'pending/claimed/planned/failed/skipped',
  `plan_attempts` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '规划重试次数',
  `plan_lease_until` datetime DEFAULT NULL COMMENT '规划租约到期时间',
  `plan_error` varchar(255) NOT NULL DEFAULT '',
  `plan_summary` varchar(255) NOT NULL DEFAULT '' COMMENT '计数摘要：{"planned":3,"skipped":2}；明细见 tbl_print_plan_items（C27-01）',
  `created_at` datetime NOT NULL,
  `planned_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_request` (`shop_code`,`request_id`),
  KEY `idx_event` (`shop_code`,`event_id`) COMMENT 'print-plan 按 eventId 查询（I30-02；唯一性仍由 uk_request 保证）',
  KEY `idx_plan_status` (`plan_status`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='打印事件表（Outbox）';

-- ② 规划结果逐目标台账（C27-01）
CREATE TABLE IF NOT EXISTS `tbl_print_plan_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(32) NOT NULL DEFAULT '',
  `event_id` varchar(40) NOT NULL DEFAULT '',
  `target_key` varchar(40) NOT NULL DEFAULT '' COMMENT 'stall:<id> / printer:<id>',
  `ticket_type` varchar(20) NOT NULL DEFAULT '',
  `split_bucket` varchar(60) NOT NULL DEFAULT 'all',
  `decision` varchar(10) NOT NULL DEFAULT 'planned' COMMENT 'planned=已生成任务 / skipped=规则跳过',
  `skip_reason` varchar(40) NOT NULL DEFAULT '' COMMENT 'auto_print_off/stall_closed/no_printer/printer_disabled/source_filtered/no_target/zero_copies/set_menu_same',
  `printer_id` int unsigned NOT NULL DEFAULT 0,
  `route` varchar(10) NOT NULL DEFAULT '' COMMENT 'net/local',
  `copies` tinyint unsigned NOT NULL DEFAULT 1,
  `task_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT 'decision=planned 时对应的任务ID',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_item` (`shop_code`,`event_id`,`target_key`,`ticket_type`,`split_bucket`),
  KEY `idx_event` (`shop_code`,`event_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='打印计划逐目标台账（含跳过原因）';

-- ③ Outbox worker 心跳（C27-04/C28-02；契约 §4.1.3 DDL 原文，C37-02）
CREATE TABLE IF NOT EXISTS `tbl_print_worker_heartbeat` (
  `shop_code` varchar(32) NOT NULL DEFAULT '' COMMENT '门店代码；全局行固定 _global_（C28-02）',
  `worker_id` varchar(64) NOT NULL DEFAULT '' COMMENT '主机名+pid',
  `last_beat_at` datetime NOT NULL,
  `last_batch_no` bigint unsigned NOT NULL DEFAULT 0,
  `processed_total` bigint unsigned NOT NULL DEFAULT 0,
  `version` varchar(20) NOT NULL DEFAULT '',
  PRIMARY KEY (`shop_code`,`worker_id`),
  KEY `idx_beat` (`last_beat_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Outbox worker 心跳（全局一行 + 可选每店一行）';
