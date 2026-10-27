-- ============================================================================
-- M-2: tbl_print_tasks 幂等改造（P0，2026-10-27）
-- 依据：《立收富-统一打印契约-v1.5》§6.2 / §6.4（C29-01/C29-04/C33-05/C37-06/C38-02）
-- 幂等性：所有 ADD COLUMN / ADD INDEX 前先查 information_schema（C29-01/I30-04），
--         已存在则跳过并记 skipped_existing；可重复执行
-- 顺序约束：先加列 → 再回填 legacy_<id> → 最后建唯一键（否则历史空串互相冲突）
-- 回滚：20261027_02_print_tasks_idem_down.sql
-- ============================================================================

-- ---------- ① 逐列检查后加列（12 列；claimed_by/claimed_at/lease_until 复用现有列，禁止重复 ADD） ----------

-- event_id
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='event_id');
SET @sql := IF(@col=0,
  'ALTER TABLE `tbl_print_tasks` ADD COLUMN `event_id` varchar(40) NOT NULL DEFAULT '''' COMMENT ''事件ID（由 requestId 派生）'' AFTER `ref`',
  'SELECT ''skipped_existing: tbl_print_tasks.event_id'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- target_key
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='target_key');
SET @sql := IF(@col=0,
  'ALTER TABLE `tbl_print_tasks` ADD COLUMN `target_key` varchar(40) NOT NULL DEFAULT '''' COMMENT ''stall:<id> / printer:<id>'' AFTER `event_id`',
  'SELECT ''skipped_existing: tbl_print_tasks.target_key'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ticket_type
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='ticket_type');
SET @sql := IF(@col=0,
  'ALTER TABLE `tbl_print_tasks` ADD COLUMN `ticket_type` varchar(20) NOT NULL DEFAULT '''' COMMENT ''单据类型 code'' AFTER `target_key`',
  'SELECT ''skipped_existing: tbl_print_tasks.ticket_type'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- split_bucket
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='split_bucket');
SET @sql := IF(@col=0,
  'ALTER TABLE `tbl_print_tasks` ADD COLUMN `split_bucket` varchar(60) NOT NULL DEFAULT ''all'' COMMENT ''拆桶键'' AFTER `ticket_type`',
  'SELECT ''skipped_existing: tbl_print_tasks.split_bucket'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- target_agent_id
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='target_agent_id');
SET @sql := IF(@col=0,
  'ALTER TABLE `tbl_print_tasks` ADD COLUMN `target_agent_id` varchar(64) NOT NULL DEFAULT '''' COMMENT ''local 任务的目标收银机机器码'' AFTER `local_name`',
  'SELECT ''skipped_existing: tbl_print_tasks.target_agent_id'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- payload_format
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='payload_format');
SET @sql := IF(@col=0,
  'ALTER TABLE `tbl_print_tasks` ADD COLUMN `payload_format` varchar(20) NOT NULL DEFAULT ''escpos_raw'' COMMENT ''escpos_raw=RAW字节(net) / receipt_json=结构化票面(local, 类ReceiptDto)'' AFTER `payload`',
  'SELECT ''skipped_existing: tbl_print_tasks.payload_format'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- payload_version
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='payload_version');
SET @sql := IF(@col=0,
  'ALTER TABLE `tbl_print_tasks` ADD COLUMN `payload_version` smallint unsigned NOT NULL DEFAULT 1 COMMENT ''载荷结构版本；agent 不支持的版本必须失败保留，禁止降级当文本打印（C27-06）'' AFTER `payload_format`',
  'SELECT ''skipped_existing: tbl_print_tasks.payload_version'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- exec_state
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='exec_state');
SET @sql := IF(@col=0,
  'ALTER TABLE `tbl_print_tasks` ADD COLUMN `exec_state` varchar(12) NOT NULL DEFAULT ''none'' COMMENT ''none/intent/done/uncertain（agent 执行台账回报，C27-02；direct worker 写前意图见 C38-02）'' AFTER `payload_version`',
  'SELECT ''skipped_existing: tbl_print_tasks.exec_state'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- next_try_at
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='next_try_at');
SET @sql := IF(@col=0,
  'ALTER TABLE `tbl_print_tasks` ADD COLUMN `next_try_at` datetime DEFAULT NULL COMMENT ''下次可重试时间（退避）'' AFTER `exec_state`',
  'SELECT ''skipped_existing: tbl_print_tasks.next_try_at'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- resolution / resolved_by / resolved_at（置于 exec_state 之后加列，避免 AFTER 依赖未建列）
-- resolution
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='resolution');
SET @sql := IF(@col=0,
  'ALTER TABLE `tbl_print_tasks` ADD COLUMN `resolution` varchar(12) NOT NULL DEFAULT '''' COMMENT ''人工处置结果：printed/not_printed（print-task-resolve，C29-02）'' AFTER `next_try_at`',
  'SELECT ''skipped_existing: tbl_print_tasks.resolution'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- resolved_by
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='resolved_by');
SET @sql := IF(@col=0,
  'ALTER TABLE `tbl_print_tasks` ADD COLUMN `resolved_by` varchar(64) NOT NULL DEFAULT '''' COMMENT ''处置人（操作员/机器码）'' AFTER `resolution`',
  'SELECT ''skipped_existing: tbl_print_tasks.resolved_by'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- resolved_at
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND COLUMN_NAME='resolved_at');
SET @sql := IF(@col=0,
  'ALTER TABLE `tbl_print_tasks` ADD COLUMN `resolved_at` datetime DEFAULT NULL COMMENT ''处置时间'' AFTER `resolved_by`',
  'SELECT ''skipped_existing: tbl_print_tasks.resolved_at'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ---------- ② 历史行回填（必须早于唯一键；重跑时无 event_id='' 行，天然幂等） ----------
UPDATE `tbl_print_tasks`
   SET `event_id` = CONCAT('legacy_', `id`),
       `split_bucket` = 'all',
       `ticket_type` = IF(`ticket_type` = '', `doc_type`, `ticket_type`)
 WHERE `event_id` = '';

-- ---------- ③ 唯一键（C33-05：统一命名 uk_event_target；先查 STATISTICS 预检，I30-04） ----------
SET @idx := (SELECT COUNT(DISTINCT INDEX_NAME) FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='tbl_print_tasks' AND INDEX_NAME='uk_event_target');
SET @sql := IF(@idx=0,
  'ALTER TABLE `tbl_print_tasks` ADD UNIQUE KEY `uk_event_target` (`shop_code`,`event_id`,`target_key`,`ticket_type`,`split_bucket`)',
  'SELECT ''skipped_existing: tbl_print_tasks.uk_event_target'' AS note');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ---------- ④ 注释与状态口径对齐（C29-04/C38-05；MODIFY 幂等，保持与 schema.sql 一致） ----------
ALTER TABLE `tbl_print_tasks`
  MODIFY COLUMN `payload` mediumtext COMMENT 'escpos_raw=base64字节流(net) / receipt_json=结构化票面(local)',
  MODIFY COLUMN `last_error` varchar(255) NOT NULL DEFAULT '' COMMENT '最近一次失败原因；失败分类写结构化前缀 error_code:<码>|<详情>（C38-05）',
  MODIFY COLUMN `status` varchar(10) NOT NULL DEFAULT 'pending'
  COMMENT 'pending/claimed/done/failed/uncertain/expired；uncertain=结果不确定，待人工处置（C29-04）';

-- ---------- ⑤ 验收输出：应无任何 event_id='' 行 ----------
SELECT COUNT(*) AS rows_without_event_id FROM `tbl_print_tasks` WHERE `event_id` = '';
