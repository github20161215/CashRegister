-- ==================================================================
-- 20261024_02_sku_backfill.sql  ▸  规格 / 加料关系与默认 SKU 的旧数据回填
-- 来源: 规格与 SKU 改造（tasks.md 第 6.3 节）
-- 依赖: 必须先执行 20261024_01_sku_spec_relations.sql（表与列已建好）
-- 内容:
--   1) 按 tbl_products.spec（组名，逗号分隔）回填 tbl_product_spec_group
--   2) 按 tbl_products.addons（组名，逗号分隔）回填 tbl_product_addon_group
--   3) 为「已关联规格组」的旧菜品生成一条默认 SKU（combo_key=''），价格取菜品现价
--   4) 输出回填结果供人工核对
-- 说明:
--   * 幂等：靠唯一键 uk_product_group / uk_combo + INSERT IGNORE，可重复执行
--   * 只写新表，【不改旧订单、不重写旧价格快照】，旧菜品的 price_mode 保持默认 unit
--   * 回填的 in_sku 一律为 0 —— 哪些组参与 SKU 属于业务决策，由老板端显式标记后
--     再点「生成组合」产生真正的 SKU 组合；这里只为旧菜品留一条兜底默认 SKU
--   * 排序规则：tbl_products 是 utf8mb4_unicode_ci，tbl_goods_spec_group /
--     tbl_addon_group 是 utf8mb4_0900_ai_ci，故组名匹配处显式 COLLATE，避免
--     Illegal mix of collations
--   * 请勿与 20261023_purge_0000_quick_table.sql 在同一窗口混跑
-- ==================================================================

-- ------------------------------------------------------------------
-- 1. 回填菜品-规格组关系
--    组名匹配：把 spec 里的中文顿号/全角逗号统一成半角逗号，并去掉空格后比对
-- ------------------------------------------------------------------
INSERT IGNORE INTO `tbl_product_spec_group`
  (`shop_code`, `product_id`, `group_id`, `in_sku`, `sort`)
SELECT p.`shop_code`,
       p.`id`,
       g.`id`,
       0,
       0
  FROM `tbl_products` p
  JOIN `tbl_goods_spec_group` g
    ON g.`status` = 1
   AND g.`shop_code` = p.`shop_code` COLLATE utf8mb4_0900_ai_ci
   AND FIND_IN_SET(
         REPLACE(g.`name`, ' ', '') COLLATE utf8mb4_0900_ai_ci,
         REPLACE(REPLACE(REPLACE(IFNULL(p.`spec`, ''), '、', ','), '，', ','), ' ', '')
           COLLATE utf8mb4_0900_ai_ci
       ) > 0
 WHERE IFNULL(p.`spec`, '') <> '';

-- ------------------------------------------------------------------
-- 2. 回填菜品-加料组关系
-- ------------------------------------------------------------------
INSERT IGNORE INTO `tbl_product_addon_group`
  (`shop_code`, `product_id`, `group_id`, `sort`)
SELECT p.`shop_code`,
       p.`id`,
       g.`id`,
       0
  FROM `tbl_products` p
  JOIN `tbl_addon_group` g
    ON g.`status` = 1
   AND g.`shop_code` = p.`shop_code` COLLATE utf8mb4_0900_ai_ci
   AND FIND_IN_SET(
         REPLACE(g.`name`, ' ', '') COLLATE utf8mb4_0900_ai_ci,
         REPLACE(REPLACE(REPLACE(IFNULL(p.`addons`, ''), '、', ','), '，', ','), ' ', '')
           COLLATE utf8mb4_0900_ai_ci
       ) > 0
 WHERE IFNULL(p.`addons`, '') <> '';

-- ------------------------------------------------------------------
-- 3. 旧菜品默认 SKU（仅给已关联规格组的菜品，combo_key='' 表示无维度组合）
--    use_stock=0 / stock_qty=0：旧菜品沿用菜品级库存，不启用 SKU 级库存
-- ------------------------------------------------------------------
INSERT IGNORE INTO `tbl_product_sku`
  (`shop_code`, `product_id`, `combo_key`, `spec_item_ids`, `sku_name`,
   `sku_code`, `price`, `member_price`, `stock_qty`, `use_stock`, `status`, `sort`)
SELECT p.`shop_code`,
       p.`id`,
       '',
       '',
       '',
       IFNULL(p.`code`, ''),
       p.`price`,
       p.`member_price`,
       0,
       0,
       1,
       0
  FROM `tbl_products` p
 WHERE EXISTS (SELECT 1 FROM `tbl_product_spec_group` r WHERE r.`product_id` = p.`id`);

-- ------------------------------------------------------------------
-- 4. 回填结果核对
-- ------------------------------------------------------------------
SELECT 'tbl_product_spec_group' AS 表, COUNT(*) AS 行数 FROM `tbl_product_spec_group`
UNION ALL SELECT 'tbl_product_addon_group', COUNT(*) FROM `tbl_product_addon_group`
UNION ALL SELECT 'tbl_product_sku',        COUNT(*) FROM `tbl_product_sku`
UNION ALL SELECT '待认领的菜品(有spec但未匹配到组)', COUNT(*)
  FROM `tbl_products` p
 WHERE IFNULL(p.`spec`, '') <> ''
   AND NOT EXISTS (SELECT 1 FROM `tbl_product_spec_group` r WHERE r.`product_id` = p.`id`)
UNION ALL SELECT '待认领的菜品(有addons但未匹配到组)', COUNT(*)
  FROM `tbl_products` p
 WHERE IFNULL(p.`addons`, '') <> ''
   AND NOT EXISTS (SELECT 1 FROM `tbl_product_addon_group` r WHERE r.`product_id` = p.`id`);
