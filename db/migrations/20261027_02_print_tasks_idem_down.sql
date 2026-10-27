-- ============================================================================
-- 回滚 M-2: tbl_print_tasks 移除幂等列与唯一键（对应 20261027_02_print_tasks_idem.sql）
-- 幂等性：所有 DROP 前先查 information_schema，不存在则跳过（C29-01 同款预检）
-- 注意：status 注释回滚为迁移前原文（pending/claimed/done/failed/expired）
-- ============================================================================

-- ① 唯一键
SET @idx := (SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND INDEX_NAME='uk_event_target');
SET @sql := IF(@idx>0,
  'ALTER TABLE `tbl_print_tasks` DROP INDEX `uk_event_target`',
  'SELECT ''rollback skip: uk_event_target not exists'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ② 逐列删除（12 列，逆序）
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='next_try_at');
SET @sql := IF(@col>0, 'ALTER TABLE `tbl_print_tasks` DROP COLUMN `next_try_at`', 'SELECT ''rollback skip: next_try_at'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='exec_state');
SET @sql := IF(@col>0, 'ALTER TABLE `tbl_print_tasks` DROP COLUMN `exec_state`', 'SELECT ''rollback skip: exec_state'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='payload_version');
SET @sql := IF(@col>0, 'ALTER TABLE `tbl_print_tasks` DROP COLUMN `payload_version`', 'SELECT ''rollback skip: payload_version'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='payload_format');
SET @sql := IF(@col>0, 'ALTER TABLE `tbl_print_tasks` DROP COLUMN `payload_format`', 'SELECT ''rollback skip: payload_format'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='resolved_at');
SET @sql := IF(@col>0, 'ALTER TABLE `tbl_print_tasks` DROP COLUMN `resolved_at`', 'SELECT ''rollback skip: resolved_at'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='resolved_by');
SET @sql := IF(@col>0, 'ALTER TABLE `tbl_print_tasks` DROP COLUMN `resolved_by`', 'SELECT ''rollback skip: resolved_by'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='resolution');
SET @sql := IF(@col>0, 'ALTER TABLE `tbl_print_tasks` DROP COLUMN `resolution`', 'SELECT ''rollback skip: resolution'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='target_agent_id');
SET @sql := IF(@col>0, 'ALTER TABLE `tbl_print_tasks` DROP COLUMN `target_agent_id`', 'SELECT ''rollback skip: target_agent_id'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='split_bucket');
SET @sql := IF(@col>0, 'ALTER TABLE `tbl_print_tasks` DROP COLUMN `split_bucket`', 'SELECT ''rollback skip: split_bucket'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='ticket_type');
SET @sql := IF(@col>0, 'ALTER TABLE `tbl_print_tasks` DROP COLUMN `ticket_type`', 'SELECT ''rollback skip: ticket_type'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='target_key');
SET @sql := IF(@col>0, 'ALTER TABLE `tbl_print_tasks` DROP COLUMN `target_key`', 'SELECT ''rollback skip: target_key'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='event_id');
SET @sql := IF(@col>0, 'ALTER TABLE `tbl_print_tasks` DROP COLUMN `event_id`', 'SELECT ''rollback skip: event_id'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ③ status 注释回滚为迁移前原文（payload/last_error 注释一并还原）
ALTER TABLE `tbl_print_tasks`
  MODIFY COLUMN `payload` mediumtext COMMENT 'base64编码的ESC/POS字节流',
  MODIFY COLUMN `last_error` varchar(255) NOT NULL DEFAULT '' COMMENT '最近一次失败原因',
  MODIFY COLUMN `status` varchar(10) NOT NULL DEFAULT 'pending'
  COMMENT 'pending/claimed/done/failed/expired';

SELECT 'rollback 20261027_02 done' AS note;
