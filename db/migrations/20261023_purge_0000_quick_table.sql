-- ==================================================================
-- 20261023_purge_0000_quick_table.sql
-- 收银点餐改为独立快餐订单：不再使用 0000 虚拟桌台。
-- 本脚本一次性清理历史 0000 订单及其全部关联数据。
--
-- 执行前必须完成整库备份。
-- ==================================================================

CREATE TEMPORARY TABLE `tmp_0000_orders` (
  `id` int NOT NULL PRIMARY KEY,
  `order_no` varchar(100) NOT NULL
) ENGINE=InnoDB;

INSERT INTO `tmp_0000_orders` (`id`, `order_no`)
SELECT `Id`, COALESCE(`OrderNo`, '')
  FROM `tbl_orders`
 WHERE TRIM(`TableNo`) = '0000';

START TRANSACTION;

DELETE FROM `tbl_kds_tickets`
 WHERE `order_id` IN (SELECT `id` FROM `tmp_0000_orders`)
    OR TRIM(`table_no`) = '0000';

DELETE FROM `tbl_order_items`
 WHERE `order_id` IN (SELECT `id` FROM `tmp_0000_orders`);

DELETE FROM `tbl_order_keys`
 WHERE `order_id` IN (SELECT `id` FROM `tmp_0000_orders`);

DELETE FROM `tbl_order_payment`
 WHERE `order_id` IN (SELECT `id` FROM `tmp_0000_orders`);

DELETE FROM `tbl_order_payment`
 WHERE `order_no` IN (SELECT `order_no` FROM `tmp_0000_orders`);

DELETE FROM `tbl_order_refunds`
 WHERE `order_id` IN (SELECT `id` FROM `tmp_0000_orders`);

DELETE FROM `tbl_order_refunds`
 WHERE `order_no` IN (SELECT `order_no` FROM `tmp_0000_orders`);

DELETE FROM `tbl_pickups`
 WHERE `order_id` IN (SELECT `id` FROM `tmp_0000_orders`)
    OR TRIM(`table_no`) = '0000';

DELETE FROM `tbl_print_tasks`
 WHERE `ref` IN (SELECT `order_no` FROM `tmp_0000_orders`);

DELETE FROM `tbl_stock_flows`
 WHERE `ref_no` IN (SELECT `order_no` FROM `tmp_0000_orders`);

DELETE FROM `tbl_orders_tongji`
 WHERE TRIM(`table_no`) = '0000'
    OR `order_no` IN (SELECT `order_no` FROM `tmp_0000_orders`);

DELETE FROM `tbl_deposits`
 WHERE `order_no` COLLATE utf8mb4_0900_ai_ci
       IN (SELECT `order_no` FROM `tmp_0000_orders`);

DELETE FROM `tbl_shopconfig_onlineorders`
 WHERE `order_no` COLLATE utf8mb4_0900_ai_ci
       IN (SELECT `order_no` FROM `tmp_0000_orders`);

DELETE FROM `tbl_reservations`
 WHERE TRIM(`table_no`) = '0000';

DELETE FROM `tbl_call_queue`
 WHERE TRIM(`TableNo`) = '0000';

DELETE FROM `tbl_op_logs`
 WHERE TRIM(`target`) = '0000'
    OR `target` LIKE '%-0000%'
    OR EXISTS (
         SELECT 1
           FROM `tmp_0000_orders` z
          WHERE `tbl_op_logs`.`target` COLLATE utf8mb4_0900_ai_ci LIKE CONCAT('%', z.`order_no`, '%')
             OR `tbl_op_logs`.`detail` COLLATE utf8mb4_0900_ai_ci LIKE CONCAT('%', z.`order_no`, '%')
       );

DELETE FROM `tbl_tables`
 WHERE TRIM(`TableNo`) = '0000';

DELETE FROM `tbl_orders`
 WHERE `Id` IN (SELECT `id` FROM `tmp_0000_orders`);

COMMIT;

DROP TEMPORARY TABLE `tmp_0000_orders`;
