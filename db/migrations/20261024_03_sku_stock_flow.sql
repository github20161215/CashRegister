-- ==================================================================
-- 20261024_03_sku_stock_flow.sql  ▸  库存流水支持 SKU 维度追溯
-- 来源: 规格与 SKU 改造（服务端计价 + SKU 级扣库存）
-- 依赖: 20261024_01_sku_spec_relations.sql（tbl_product_sku 已建好）
-- 内容:
--   1) tbl_stock_flows 增加 sku_id（0=菜品级库存变动，>0=SKU 级库存变动）
--   2) 增加 idx_sku 便于按 SKU 查流水
-- 说明:
--   * 幂等：加列用 information_schema 判断 + PREPARE（同 0005 样板）
--   * 只加列、不改已有数据；历史流水 sku_id 一律为 0，语义与改造前一致
--   * 请勿与 20261023_purge_0000_quick_table.sql 在同一窗口混跑
-- ==================================================================

SET @col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_stock_flows' AND COLUMN_NAME = 'sku_id'
);
SET @sql := IF(@col = 0,
  'ALTER TABLE `tbl_stock_flows`
     ADD COLUMN `sku_id` int unsigned NOT NULL DEFAULT ''0'' COMMENT ''SKU tbl_product_sku.id，0=菜品级'' AFTER `product_name`,
     ADD KEY `idx_sku` (`sku_id`)',
  'SELECT ''tbl_stock_flows.sku_id 已存在，跳过'' AS msg'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 结构确认
SELECT COLUMN_NAME, COLUMN_TYPE, COLUMN_DEFAULT
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE()
   AND TABLE_NAME = 'tbl_stock_flows' AND COLUMN_NAME = 'sku_id';
