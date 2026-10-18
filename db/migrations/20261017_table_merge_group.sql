-- =====================================================================
-- 并台（合台）真合并：订单组关系 + 桌台归属标记
--   背景：原 tableMergeCore 只把金额/人数累加到目标桌、源单打「已并台」标记，
--         菜品明细没并、源桌被置空闲 → 结账少收钱、无法分别加菜。
--   现方案（主从单）：
--     · tbl_orders.merged_into_id  从单指向主单，两桌各自加菜，结账在主单统一收
--     · tbl_tables.MergeTo         从桌指向主桌，桌台图标记 + 换台时随单一起搬
-- 幂等：字段/索引已存在则跳过，可重复执行
-- =====================================================================

SET NAMES utf8mb4;
SET @db := DATABASE();

-- ---------- tbl_orders.merged_into_id ----------
SET @sql := (
  SELECT IF(COUNT(*) = 0,
    'ALTER TABLE `tbl_orders` ADD COLUMN `merged_into_id` INT UNSIGNED NOT NULL DEFAULT 0 COMMENT ''并入的主订单 Id（0=独立单）'' AFTER `Status`',
    'SELECT ''skip: tbl_orders.merged_into_id already exists''')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tbl_orders' AND COLUMN_NAME = 'merged_into_id');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ---------- 组查询索引 ----------
SET @sql := (
  SELECT IF(COUNT(*) = 0,
    'ALTER TABLE `tbl_orders` ADD KEY `idx_merge_group` (`shop_code`, `merged_into_id`)',
    'SELECT ''skip: idx_merge_group already exists''')
  FROM information_schema.STATISTICS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tbl_orders' AND INDEX_NAME = 'idx_merge_group');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ---------- tbl_tables.MergeTo ----------
SET @sql := (
  SELECT IF(COUNT(*) = 0,
    'ALTER TABLE `tbl_tables` ADD COLUMN `MergeTo` INT NOT NULL DEFAULT 0 COMMENT ''已并入的主桌 Id（0=未并台）'' AFTER `OrderId`',
    'SELECT ''skip: tbl_tables.MergeTo already exists''')
  FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tbl_tables' AND COLUMN_NAME = 'MergeTo');
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;
