-- ==================================================================
-- 0002_stock.sql  ▸  库存管理模块
-- 来源: 文档/stock-schema.sql（2026-10-03）
-- 内容: 商品表补库存四列 + 库存流水/仓库/供应商/盘点/采购等表
-- 依赖: tbl_products（基线表，需已存在）
-- 改动: 原 ALTER TABLE ... ADD COLUMN 非幂等（重放报 Duplicate column）→
--       改为 information_schema 判断后动态执行，可安全重放
-- ==================================================================

-- 1) 商品表补库存列（逐列幂等添加）
SET @db := DATABASE();

-- 前置守卫：本脚本依赖基线表 tbl_products（由 db/schema.sql 或历史库提供）。
-- 若不存在，说明基线未建，此处直接跳过列变更（表结构仍会由后续 CREATE TABLE 补齐）。
SET @has_products := (SELECT COUNT(*) FROM information_schema.TABLES
                      WHERE TABLE_SCHEMA=@db AND TABLE_NAME='tbl_products');

-- use_stock 启用库存
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA=@db AND TABLE_NAME='tbl_products' AND COLUMN_NAME='use_stock');
SET @s := IF(@has_products=1 AND @c=0,
  'ALTER TABLE `tbl_products` ADD COLUMN `use_stock` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''启用库存''',
  'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- alert_qty 库存预警值
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA=@db AND TABLE_NAME='tbl_products' AND COLUMN_NAME='alert_qty');
SET @s := IF(@has_products=1 AND @c=0,
  'ALTER TABLE `tbl_products` ADD COLUMN `alert_qty` DECIMAL(10,2) NOT NULL DEFAULT 10 COMMENT ''库存预警值''',
  'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- avg_cost 平均加权进价
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA=@db AND TABLE_NAME='tbl_products' AND COLUMN_NAME='avg_cost');
SET @s := IF(@has_products=1 AND @c=0,
  'ALTER TABLE `tbl_products` ADD COLUMN `avg_cost` DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT ''平均加权进价''',
  'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 2) 供应商
CREATE TABLE IF NOT EXISTS `tbl_stock_suppliers` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `shop_code` VARCHAR(30) NOT NULL,
    `name` VARCHAR(100) NOT NULL COMMENT '供应商名称',
    `contact` VARCHAR(50) NOT NULL DEFAULT '' COMMENT '联系人',
    `phone` VARCHAR(30) NOT NULL DEFAULT '' COMMENT '联系电话(原样)',
    `settle_type` VARCHAR(10) NOT NULL DEFAULT '现结' COMMENT '现结/周结/月结',
    `category` VARCHAR(20) NOT NULL DEFAULT '' COMMENT '供货分类',
    `address` VARCHAR(255) NOT NULL DEFAULT '' COMMENT '地址/备注',
    `pending_amount` DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT '待结款金额',
    `is_default` TINYINT(1) NOT NULL DEFAULT 0 COMMENT '默认供应商',
    `status` VARCHAR(10) NOT NULL DEFAULT '启用' COMMENT '启用/停用',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_shop` (`shop_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 3) 进货单
CREATE TABLE IF NOT EXISTS `tbl_stock_purchases` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `shop_code` VARCHAR(30) NOT NULL,
    `order_no` VARCHAR(30) NOT NULL COMMENT 'JH-YYYYMMDD-NNN',
    `supplier_id` INT UNSIGNED NOT NULL DEFAULT 0,
    `supplier_name` VARCHAR(100) NOT NULL DEFAULT '',
    `purchase_date` DATE NOT NULL,
    `total_qty` DECIMAL(10,2) NOT NULL DEFAULT 0,
    `total_amount` DECIMAL(10,2) NOT NULL DEFAULT 0,
    `status` VARCHAR(10) NOT NULL DEFAULT '草稿' COMMENT '草稿/已入库',
    `operator_no` VARCHAR(30) NOT NULL DEFAULT '',
    `operator_name` VARCHAR(50) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `stocked_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_no` (`order_no`),
    KEY `idx_shop` (`shop_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `tbl_stock_purchase_items` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `purchase_id` INT UNSIGNED NOT NULL,
    `shop_code` VARCHAR(30) NOT NULL,
    `product_id` INT UNSIGNED NOT NULL,
    `product_name` VARCHAR(100) NOT NULL DEFAULT '',
    `unit` VARCHAR(10) NOT NULL DEFAULT '',
    `qty` DECIMAL(10,2) NOT NULL DEFAULT 0,
    `price` DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT '进货单价',
    `subtotal` DECIMAL(10,2) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_pid` (`purchase_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 4) 盘点单
CREATE TABLE IF NOT EXISTS `tbl_stock_counts` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `shop_code` VARCHAR(30) NOT NULL,
    `order_no` VARCHAR(30) NOT NULL COMMENT 'PD-YYYYMMDD-NNN',
    `scope` VARCHAR(10) NOT NULL DEFAULT '全部' COMMENT '全部/分类',
    `category` VARCHAR(50) NOT NULL DEFAULT '' COMMENT '分类名(scope=分类时)',
    `status` VARCHAR(10) NOT NULL DEFAULT '进行中' COMMENT '进行中/暂存/已提交',
    `total_plant` DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT '盘盈数量',
    `total_loss` DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT '盘亏数量',
    `loss_amount` DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT '盈亏金额合计',
    `operator_no` VARCHAR(30) NOT NULL DEFAULT '',
    `operator_name` VARCHAR(50) NOT NULL DEFAULT '',
    `started_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    `submitted_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_no` (`order_no`),
    KEY `idx_shop` (`shop_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `tbl_stock_count_items` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `count_id` INT UNSIGNED NOT NULL,
    `shop_code` VARCHAR(30) NOT NULL,
    `product_id` INT UNSIGNED NOT NULL,
    `product_name` VARCHAR(100) NOT NULL DEFAULT '',
    `unit` VARCHAR(10) NOT NULL DEFAULT '',
    `book_qty` DECIMAL(10,2) NOT NULL DEFAULT 0 COMMENT '账面库存',
    `actual_qty` DECIMAL(10,2) NULL COMMENT '实盘数量',
    `diff` DECIMAL(10,2) NOT NULL DEFAULT 0,
    `diff_amount` DECIMAL(10,2) NOT NULL DEFAULT 0,
    PRIMARY KEY (`id`),
    KEY `idx_cid` (`count_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 5) 库存流水
CREATE TABLE IF NOT EXISTS `tbl_stock_flows` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `shop_code` VARCHAR(30) NOT NULL,
    `product_id` INT UNSIGNED NOT NULL,
    `product_name` VARCHAR(100) NOT NULL DEFAULT '',
    `type` VARCHAR(10) NOT NULL COMMENT '进货/退货/盘盈/盘亏',
    `change_qty` DECIMAL(10,2) NOT NULL DEFAULT 0,
    `before_qty` DECIMAL(10,2) NOT NULL DEFAULT 0,
    `after_qty` DECIMAL(10,2) NOT NULL DEFAULT 0,
    `price` DECIMAL(10,2) NOT NULL DEFAULT 0,
    `ref_no` VARCHAR(30) NOT NULL DEFAULT '' COMMENT '关联单号',
    `operator_name` VARCHAR(50) NOT NULL DEFAULT '',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (`id`),
    KEY `idx_shop` (`shop_code`),
    KEY `idx_product` (`product_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- 6) 售卖自动扣减库存（10-03 追加）
-- 自动估清标记：1=库存耗尽自动估清（补货可自动复售），0=人工沽清（补货不自动复售）
SET @c := (SELECT COUNT(*) FROM information_schema.COLUMNS
           WHERE TABLE_SCHEMA=@db AND TABLE_NAME='tbl_products' AND COLUMN_NAME='soldout_auto');
SET @s := IF(@has_products=1 AND @c=0,
  'ALTER TABLE `tbl_products` ADD COLUMN `soldout_auto` TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1=库存耗尽自动估清，0=人工'' AFTER `soldout_at`',
  'DO 0');
PREPARE st FROM @s; EXECUTE st; DEALLOCATE PREPARE st;

-- 7) 门店级键值配置（10-03 追加，库存开关等）
CREATE TABLE IF NOT EXISTS `tbl_shop_settings` (
    `id` INT UNSIGNED NOT NULL AUTO_INCREMENT,
    `shop_code` VARCHAR(30) NOT NULL COMMENT '门店编号',
    `skey` VARCHAR(50) NOT NULL COMMENT '配置键',
    `svalue` VARCHAR(200) NOT NULL DEFAULT '' COMMENT '配置值',
    `updated_at` DATETIME NULL,
    PRIMARY KEY (`id`),
    UNIQUE KEY `uk_shop_key` (`shop_code`, `skey`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='门店级键值配置（库存开关等）';

-- 内置配置键：stock_hard_block = '1' 表示「库存不足禁止下单」（0/缺省=只提示不拦截）
