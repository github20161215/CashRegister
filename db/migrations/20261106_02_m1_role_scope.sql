-- ==================================================================
-- 20261106_02_m1_role_scope.sql  ▸  M1-R1 角色门店归属
-- 来源: Codex M1 复验 P0-2（角色表全局导致店长跨门店影响）
-- 内容:
--   1) tbl_roles 增加 shop_code：''=全局模板（老板维护），非空=门店自定义角色
--   2) 角色名唯一性从全局 name 改为 (shop_code,name)
--   3) 旧数据保持 shop_code=''，即升级后旧角色仍是全局模板；
--      旧员工 role 文本不变，登录与权限解析继续可用（按员工 shop_code 先找门店角色，再回落全局模板）
-- 依赖: tbl_roles（20261106_01 已存在 created_by/updated_by）
-- 幂等: 列/索引均先查 information_schema
-- ==================================================================

SET NAMES utf8mb4;

-- 1) shop_code
SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_roles' AND COLUMN_NAME = 'shop_code'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_roles` ADD COLUMN `shop_code` varchar(30) NOT NULL DEFAULT '''' COMMENT ''门店编号：空=全局模板，非空=门店自定义角色'' AFTER `name`',
  'SELECT ''skipped_existing: tbl_roles.shop_code''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2) 删除旧的全局唯一 name
SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_roles' AND INDEX_NAME = 'name'
);
SET @sql := IF(@has_idx > 0,
  'ALTER TABLE `tbl_roles` DROP INDEX `name`',
  'SELECT ''skipped_existing: tbl_roles.name''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3) 按门店唯一
SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_roles' AND INDEX_NAME = 'uk_shop_name'
);
SET @sql := IF(@has_idx = 0,
  'ALTER TABLE `tbl_roles` ADD UNIQUE KEY `uk_shop_name` (`shop_code`,`name`)',
  'SELECT ''skipped_existing: tbl_roles.uk_shop_name''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4) 门店角色查询索引（pos_visible + shop_code + sort_order）
SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_roles' AND INDEX_NAME = 'idx_shop_pos_sort'
);
SET @sql := IF(@has_idx = 0,
  'ALTER TABLE `tbl_roles` ADD INDEX `idx_shop_pos_sort` (`shop_code`,`pos_visible`,`sort_order`)',
  'SELECT ''skipped_existing: tbl_roles.idx_shop_pos_sort''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
