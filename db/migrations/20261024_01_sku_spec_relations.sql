-- ==================================================================
-- 20261024_01_sku_spec_relations.sql  ▸  规格 / 加料关系表与 SKU 基础结构
-- 来源: 规格与 SKU 改造（tasks.md 第 6.3 节「推荐改造方向」）
-- 内容:
--   1) 新增关系表，菜品与规格组 / 加料组改为按 ID 关联（消除「组改名即断链」）
--        tbl_product_spec_group   菜品-规格组关系（含该组是否参与 SKU）
--        tbl_product_addon_group  菜品-加料组关系
--   2) 新增 tbl_product_sku：SKU 组合独立售价 / 会员价 / 库存 / 条码 / 上下架
--   3) tbl_goods_spec_group 补 in_sku / min_sel / max_sel
--   4) tbl_goods_spec_item  补 image / is_default
--   5) tbl_addon_group      补 min_sel / max_sel
--   6) tbl_products         补 price_mode（unit=统一价 / sku=按 SKU 定价，默认 unit 兼容现状）
--   7) tbl_order_items      补 sku_id / sku_name / spec_item_ids / addon_item_ids
-- 依赖: tbl_products、tbl_goods_spec_group、tbl_goods_spec_item、
--       tbl_addon_group、tbl_addon_item、tbl_order_items
-- 说明:
--   * 幂等：建表用 IF NOT EXISTS；加列用 information_schema 判断 + PREPARE（同 0005 样板）
--   * 本脚本「只改结构、不动业务数据」；数据回填见 20261024_02_sku_backfill.sql
--   * 排序规则：新增表 shop_code 使用 utf8mb4_unicode_ci（与 tbl_products 一致）。
--     tbl_goods_spec_group / tbl_addon_group 是 utf8mb4_0900_ai_ci，
--     因此 JOIN 时【不要直接比较两边的 shop_code 列】（会触发 Illegal mix of collations），
--     请按 product_id / group_id 关联，shop_code 一律用绑定参数过滤。
-- ==================================================================

-- ------------------------------------------------------------------
-- 1. 菜品-规格组关系（按 ID 关联，替代 tbl_products.spec 的组名字符串）
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tbl_product_spec_group` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `product_id` int unsigned NOT NULL COMMENT '菜品 tbl_products.id',
  `group_id` int unsigned NOT NULL COMMENT '规格组 tbl_goods_spec_group.id',
  `in_sku` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1=该组参与 SKU 组合（仅单选组可参与）',
  `sort` int NOT NULL DEFAULT '0' COMMENT '组内展示排序',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_product_group` (`shop_code`,`product_id`,`group_id`),
  KEY `idx_product` (`product_id`),
  KEY `idx_group` (`group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='菜品-规格组关系（按ID关联）';

-- ------------------------------------------------------------------
-- 2. 菜品-加料组关系（按 ID 关联，替代 tbl_products.addons 的组名字符串）
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tbl_product_addon_group` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `product_id` int unsigned NOT NULL COMMENT '菜品 tbl_products.id',
  `group_id` int unsigned NOT NULL COMMENT '加料组 tbl_addon_group.id',
  `sort` int NOT NULL DEFAULT '0' COMMENT '组内展示排序',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_product_group` (`shop_code`,`product_id`,`group_id`),
  KEY `idx_product` (`product_id`),
  KEY `idx_group` (`group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='菜品-加料组关系（按ID关联）';

-- ------------------------------------------------------------------
-- 3. SKU 组合表
--    combo_key  = 参与 SKU 的规格项 ID 升序拼接（如 '3-7'），同一菜品内唯一
--    spec_item_ids = 组合涉及的全部规格项 ID（含做法组），用于回显与校验
--    stock_qty 仅在 use_stock=1 时参与扣减（SKU 级库存）
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tbl_product_sku` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `product_id` int unsigned NOT NULL COMMENT '菜品 tbl_products.id',
  `combo_key` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '参与SKU的规格项ID升序拼接，空=默认SKU',
  `spec_item_ids` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '组合含全部规格项ID，逗号分隔',
  `sku_name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '组合名快照（如 大份/大份+少糖）',
  `sku_code` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT 'SKU编码',
  `barcode` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '条码',
  `price` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '售价（按SKU定价时以此为准）',
  `member_price` decimal(10,2) DEFAULT NULL COMMENT '会员价（NULL=按等级折扣）',
  `stock_qty` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT 'SKU 库存',
  `use_stock` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1=启用SKU级库存管控',
  `status` tinyint(1) NOT NULL DEFAULT '1' COMMENT '1=上架 0=下架（售罄/停售不能下单）',
  `sort` int NOT NULL DEFAULT '0' COMMENT '排序',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_combo` (`shop_code`,`product_id`,`combo_key`),
  KEY `idx_product` (`product_id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='菜品SKU组合（独立售价/库存/条码）';

-- ------------------------------------------------------------------
-- 4. tbl_products：定价模式
-- ------------------------------------------------------------------
SET @col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_products' AND COLUMN_NAME = 'price_mode'
);
SET @sql := IF(@col = 0,
  'ALTER TABLE `tbl_products` ADD COLUMN `price_mode` varchar(10) NOT NULL DEFAULT ''unit'' COMMENT ''定价模式 unit=统一价 sku=按SKU定价'' AFTER `addons`',
  'SELECT ''tbl_products.price_mode 已存在，跳过'' AS msg'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------------
-- 5. tbl_goods_spec_group：参与 SKU 标记 + 最少/最多选择数
--    min_sel/max_sel = 0 表示不限制（单选组固定 1，多选组按配置）
-- ------------------------------------------------------------------
SET @col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_goods_spec_group' AND COLUMN_NAME = 'in_sku'
);
SET @sql := IF(@col = 0,
  'ALTER TABLE `tbl_goods_spec_group`
     ADD COLUMN `in_sku` tinyint(1) NOT NULL DEFAULT ''0'' COMMENT ''1=参与SKU组合（仅单选组可参与）'' AFTER `relate_note`,
     ADD COLUMN `min_sel` int NOT NULL DEFAULT ''0'' COMMENT ''最少选择数，0=不限制'' AFTER `in_sku`,
     ADD COLUMN `max_sel` int NOT NULL DEFAULT ''0'' COMMENT ''最多选择数，0=不限制'' AFTER `min_sel`',
  'SELECT ''tbl_goods_spec_group 规格SKU列已存在，跳过'' AS msg'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------------
-- 6. tbl_goods_spec_item：规格项图片与默认项
-- ------------------------------------------------------------------
SET @col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_goods_spec_item' AND COLUMN_NAME = 'image'
);
SET @sql := IF(@col = 0,
  'ALTER TABLE `tbl_goods_spec_item`
     ADD COLUMN `image` varchar(255) DEFAULT NULL COMMENT ''规格项图片相对路径'' AFTER `name_en`,
     ADD COLUMN `is_default` tinyint(1) NOT NULL DEFAULT ''0'' COMMENT ''1=默认选中项'' AFTER `image`',
  'SELECT ''tbl_goods_spec_item 图片列已存在，跳过'' AS msg'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------------
-- 7. tbl_addon_group：加料最少/最多选择数（多选加料的上限校验用）
-- ------------------------------------------------------------------
SET @col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_addon_group' AND COLUMN_NAME = 'min_sel'
);
SET @sql := IF(@col = 0,
  'ALTER TABLE `tbl_addon_group`
     ADD COLUMN `min_sel` int NOT NULL DEFAULT ''0'' COMMENT ''最少选择数，0=不限制'' AFTER `required`,
     ADD COLUMN `max_sel` int NOT NULL DEFAULT ''0'' COMMENT ''最多选择数，0=不限制'' AFTER `min_sel`',
  'SELECT ''tbl_addon_group 选择数列已存在，跳过'' AS msg'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------------
-- 8. tbl_order_items：SKU 与规格项/加料项落库（历史行全部为空，不影响旧单）
-- ------------------------------------------------------------------
SET @col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_order_items' AND COLUMN_NAME = 'sku_id'
);
SET @sql := IF(@col = 0,
  'ALTER TABLE `tbl_order_items`
     ADD COLUMN `sku_id` int unsigned NOT NULL DEFAULT ''0'' COMMENT ''SKU tbl_product_sku.id，0=非SKU计价'' AFTER `combo_id`,
     ADD COLUMN `sku_name` varchar(100) NOT NULL DEFAULT '''' COMMENT ''SKU组合名快照'' AFTER `sku_id`,
     ADD COLUMN `spec_item_ids` varchar(200) NOT NULL DEFAULT '''' COMMENT ''规格项ID快照，逗号分隔'' AFTER `sku_name`,
     ADD COLUMN `addon_item_ids` varchar(200) NOT NULL DEFAULT '''' COMMENT ''加料项ID快照，逗号分隔'' AFTER `spec_item_ids`',
  'SELECT ''tbl_order_items SKU列已存在，跳过'' AS msg'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 结构确认（执行后人工核对）
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, COLUMN_DEFAULT
  FROM information_schema.COLUMNS
 WHERE TABLE_SCHEMA = DATABASE()
   AND ((TABLE_NAME = 'tbl_products' AND COLUMN_NAME = 'price_mode')
     OR (TABLE_NAME = 'tbl_goods_spec_group' AND COLUMN_NAME IN ('in_sku','min_sel','max_sel'))
     OR (TABLE_NAME = 'tbl_goods_spec_item' AND COLUMN_NAME IN ('image','is_default'))
     OR (TABLE_NAME = 'tbl_addon_group' AND COLUMN_NAME IN ('min_sel','max_sel'))
     OR (TABLE_NAME = 'tbl_order_items' AND COLUMN_NAME IN ('sku_id','sku_name','spec_item_ids','addon_item_ids')))
 ORDER BY TABLE_NAME, COLUMN_NAME;
