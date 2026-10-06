-- ==================================================================
-- 0005_kds_print_conf.sql  ▸  KDS 打印配置列
-- 来源: dbBAK/2026-10-06_kds_print_conf.sql（2026-10-06）
-- 用途: tbl_kds_devices 增加 print_conf JSON 列（自动打印环节/打印机/份数/按档口分单）
-- 备注: 本脚本原本已用 information_schema 做幂等判断，是样板写法，未作改动
-- ==================================================================

-- KDS 打印配置列（幂等）
-- print_conf 结构：
-- {
--   "auto": {"prep": true, "cook": false, "serve": false},   -- 各环节划菜后自动打印
--   "printerId": 0,                                          -- 指定打印机（0=自动择优）
--   "copies": 1,                                             -- 份数
--   "stallRoute": true                                       -- 按档口分开打印（false=合并成一张）
-- }
SET @col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_kds_devices' AND COLUMN_NAME = 'print_conf'
);
SET @sql := IF(@col = 0,
  'ALTER TABLE `tbl_kds_devices` ADD COLUMN `print_conf` TEXT NULL COMMENT ''KDS 打印配置 JSON'' AFTER `serve_conf`',
  'SELECT ''print_conf 已存在，跳过'' AS msg'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 初始化默认值（仅当为 NULL 时写入）
UPDATE `tbl_kds_devices`
   SET `print_conf` = '{"auto":{"prep":true,"cook":false,"serve":false},"printerId":0,"copies":1,"stallRoute":true}'
 WHERE `print_conf` IS NULL;

SELECT id, shop_code, device_code, name, print_conf FROM tbl_kds_devices;
