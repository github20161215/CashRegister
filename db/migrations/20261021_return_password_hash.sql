-- =====================================================================
-- 退菜密码哈希列（收银端「退菜需密码」功能）
--   背景：该列此前直接加在生产库与 schema.sql 快照里，漏了迁移文件，
--         只按迁移链搭建的新环境会缺列（员工保存/退菜校验直接 SQL 报错）。
-- 幂等：列已存在则跳过，可重复执行
-- =====================================================================

SET NAMES utf8mb4;
SET @db := DATABASE();

-- ---------- tbl_cashiers.return_password_hash ----------
SET @sql := (
  SELECT IF(COUNT(*) = 0,
    'ALTER TABLE `tbl_cashiers` ADD COLUMN `return_password_hash` VARCHAR(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT ''收银退菜密码哈希（NULL=未设置）'' AFTER `password_hash`',
    'SELECT ''skip: tbl_cashiers.return_password_hash already exists''')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tbl_cashiers' AND COLUMN_NAME = 'return_password_hash');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
