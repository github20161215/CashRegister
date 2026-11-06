-- 2026-10-31 退菜/撤单/结账后退款统一冲减
-- 来源：CLAUDE-WORKFLOW-退菜撤单打印与KDS一致性-2026-10-31.md
-- 内容：
--   1. tbl_order_items 新增 item_note（菜品备注，禁止拼进 spec）与 refunded_qty（已退款数量）
--   2. tbl_kds_tickets 新增本次退菜数量/原因/时间，供 KDS 退菜通知展示
--   3. tbl_order_refunds 新增退款类型与明细快照
--   4. 新建 tbl_order_refund_items（部分退款明细，按行记录退款金额与回库数量）
-- 依赖基线表：tbl_order_items、tbl_kds_tickets、tbl_order_refunds
-- 幂等：所有改列均先查 information_schema；新表使用 CREATE TABLE IF NOT EXISTS。
-- 执行方式：mysql < file（含 PREPARE/EXECUTE；PDO 逐条 exec 的限制见 db/README.md）。

SET @db = DATABASE();

-- 1. tbl_order_items.item_note
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tbl_order_items' AND COLUMN_NAME = 'item_note') = 0,
  'ALTER TABLE `tbl_order_items` ADD COLUMN `item_note` varchar(200) NOT NULL DEFAULT '''' COMMENT ''顾客菜品备注（独立字段，不拼 spec）'' AFTER `return_qty`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. tbl_order_items.refunded_qty
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tbl_order_items' AND COLUMN_NAME = 'refunded_qty') = 0,
  'ALTER TABLE `tbl_order_items` ADD COLUMN `refunded_qty` int NOT NULL DEFAULT ''0'' COMMENT ''已退款数量（结账后部分/整单退款累计）'' AFTER `return_qty`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. tbl_kds_tickets 退菜通知字段
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tbl_kds_tickets' AND COLUMN_NAME = 'return_reason') = 0,
  'ALTER TABLE `tbl_kds_tickets` ADD COLUMN `return_reason` varchar(200) NOT NULL DEFAULT '''' COMMENT ''最近一次退菜原因'' AFTER `return_qty`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tbl_kds_tickets' AND COLUMN_NAME = 'last_return_qty') = 0,
  'ALTER TABLE `tbl_kds_tickets` ADD COLUMN `last_return_qty` int NOT NULL DEFAULT ''0'' COMMENT ''最近一次退菜数量'' AFTER `return_qty`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tbl_kds_tickets' AND COLUMN_NAME = 'return_at') = 0,
  'ALTER TABLE `tbl_kds_tickets` ADD COLUMN `return_at` datetime DEFAULT NULL COMMENT ''最近一次退菜时间'' AFTER `return_reason`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4. tbl_order_refunds 退款类型与明细快照
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tbl_order_refunds' AND COLUMN_NAME = 'refund_type') = 0,
  'ALTER TABLE `tbl_order_refunds` ADD COLUMN `refund_type` varchar(10) NOT NULL DEFAULT ''full'' COMMENT ''full整单/partial部分'' AFTER `amount`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tbl_order_refunds' AND COLUMN_NAME = 'items_json') = 0,
  'ALTER TABLE `tbl_order_refunds` ADD COLUMN `items_json` text COMMENT ''退款明细快照 JSON'' AFTER `refund_type`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 5. 退款明细表
CREATE TABLE IF NOT EXISTS `tbl_order_refund_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL DEFAULT '',
  `refund_id` int unsigned NOT NULL COMMENT 'tbl_order_refunds.id',
  `order_id` int NOT NULL DEFAULT '0',
  `order_item_id` int unsigned NOT NULL DEFAULT '0',
  `product_id` int unsigned NOT NULL DEFAULT '0',
  `product_name` varchar(100) NOT NULL DEFAULT '',
  `qty` int NOT NULL DEFAULT '0' COMMENT '本次退款数量',
  `refund_amount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '本次退款金额',
  `stock_return_qty` int NOT NULL DEFAULT '0' COMMENT '本次实际回库数量',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_refund_item` (`refund_id`,`order_item_id`),
  KEY `idx_order` (`shop_code`,`order_id`),
  KEY `idx_item` (`order_item_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='订单退款明细（部分退款按订单行）';
