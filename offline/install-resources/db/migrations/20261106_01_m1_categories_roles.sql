-- ==================================================================
-- 20261106_01_m1_categories_roles.sql  ▸  M1 商品与角色入口
-- 来源: 业务问题5 M1（B5-01 分类 / B5-05 角色权限）
-- 内容:
--   1) tbl_roles 增加 created_by / updated_by 审计列（角色增删改记录操作人工号）
--   2) tbl_product_categories 增加 (shop_code,status,deleted_at) 索引
--        —— 收银端/顾客端 pos-menu 每次刷新按启用+未删除过滤
--   3) tbl_cashiers 增加 role 索引 —— 删除角色前统计员工引用
--   4) tbl_roles 增加 (pos_visible,sort_order) 索引 —— 员工/角色列表
-- 依赖: 基线表 tbl_roles / tbl_product_categories / tbl_cashiers
-- 幂等: 所有列/索引均先查 information_schema，已存在则输出 skipped_existing
-- ==================================================================

SET NAMES utf8mb4;

-- 1) tbl_roles.created_by
SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_roles' AND COLUMN_NAME = 'created_by'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_roles` ADD COLUMN `created_by` varchar(30) NOT NULL DEFAULT '''' COMMENT ''创建人工号'' AFTER `sort_order`',
  'SELECT ''skipped_existing: tbl_roles.created_by''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2) tbl_roles.updated_by
SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_roles' AND COLUMN_NAME = 'updated_by'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_roles` ADD COLUMN `updated_by` varchar(30) NOT NULL DEFAULT '''' COMMENT ''最后修改人工号'' AFTER `created_by`',
  'SELECT ''skipped_existing: tbl_roles.updated_by''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3) tbl_product_categories (shop_code,status,deleted_at)
SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_product_categories' AND INDEX_NAME = 'idx_shop_status_deleted'
);
SET @sql := IF(@has_idx = 0,
  'ALTER TABLE `tbl_product_categories` ADD INDEX `idx_shop_status_deleted` (`shop_code`,`status`,`deleted_at`)',
  'SELECT ''skipped_existing: tbl_product_categories.idx_shop_status_deleted''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4) tbl_cashiers (role)
SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_cashiers' AND INDEX_NAME = 'idx_role'
);
SET @sql := IF(@has_idx = 0,
  'ALTER TABLE `tbl_cashiers` ADD INDEX `idx_role` (`role`)',
  'SELECT ''skipped_existing: tbl_cashiers.idx_role''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 5) tbl_roles (pos_visible,sort_order)
SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_roles' AND INDEX_NAME = 'idx_pos_sort'
);
SET @sql := IF(@has_idx = 0,
  'ALTER TABLE `tbl_roles` ADD INDEX `idx_pos_sort` (`pos_visible`,`sort_order`)',
  'SELECT ''skipped_existing: tbl_roles.idx_pos_sort''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
