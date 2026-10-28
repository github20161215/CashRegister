-- ============================================================================
-- M4: 收银端打印代理（agent）逐机心跳（P0，2026-10-27）
-- 依据：《立收富-统一打印契约-v1.5》§8.4.2 / C44-06
--   问题：原 `print_agent_heartbeat` 是门店级单值（mc|time），多台收银机互相覆盖，
--         无法判断「认领某任务的机器」是否已长期离线 → claimed 任务永久卡住。
--   方案：按 (shop_code, machine_code) 一行记最后心跳；poll 每次 upsert。
--         离线回收据此判定「原认领机心跳缺失 > 10min 且任务认领 > 1h → uncertain」。
-- 幂等性：CREATE TABLE IF NOT EXISTS，可重复执行
-- 回滚：20261027_04_print_agent_heartbeat_down.sql
-- ============================================================================

CREATE TABLE IF NOT EXISTS `tbl_print_agent_heartbeat` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(32) NOT NULL DEFAULT '',
  `machine_code` varchar(64) NOT NULL DEFAULT '' COMMENT '收银机机器码（= tbl_print_tasks.claimed_by）',
  `last_beat_at` datetime NOT NULL COMMENT '最近一次 poll 时间',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_machine` (`shop_code`,`machine_code`),
  KEY `idx_beat` (`last_beat_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='收银端打印代理逐机心跳（C44-06 离线回收依据）';
