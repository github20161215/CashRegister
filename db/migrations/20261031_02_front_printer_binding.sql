-- 2026-10-31 前台 USB 小票机绑定收银机机器码
-- 来源：Codex 复核补充项 6
-- 内容：tbl_printers.bound_machine_code（USB 小票机由哪台收银机代理执行 local 任务）
-- 依赖基线表：tbl_printers；幂等：information_schema 守卫。
SET @db = DATABASE();
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tbl_printers' AND COLUMN_NAME = 'bound_machine_code') = 0,
  'ALTER TABLE `tbl_printers` ADD COLUMN `bound_machine_code` varchar(64) NOT NULL DEFAULT '''' COMMENT ''绑定的收银机机器码（USB local 任务目标代理）'' AFTER `local_name`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
