-- ==================================================================
-- 20261107_01_m3_payment_recharge_coupon.sql  ▸  M3 实付找零 / 充值赠送 / 新人券清理
-- 来源: 业务问题5 M3（B5-06 实付与找零；B5-08 会员充值赠送；B5-09 移除系统新人券与充值短信）
-- 内容:
--   1) tbl_orders.TenderedAmount：顾客实付/交付金额（含找零）
--   2) tbl_order_payment.tendered_amount：本笔顾客实付/交付金额
--   3) tbl_member_logs 充值流水字段（本金/赠送/活动/幂等键/余额前后/操作人）
--   4) tbl_member_logs 唯一键 (member_id, client_action_id) 防止重复入账
--   5) 历史订单实付金额回填（优先分笔流水，其次订单实收+找零）
--   6) 删除可确认来源为系统种子的「新人券 ¥10（无门槛）」，并按仍有效券（status=待用）重算 card_count
-- 兼容:
--   - 历史订单无 TenderedAmount 时由「净支付 + 旧找零」推导
--   - 充值幂等键允许 NULL（非充值流水不受唯一键影响）
--   - 只删除 source=新人 + 精确标题/金额/门槛的系统种子券；自建券/生日券保留
-- 幂等: 加列/加索引均先查 information_schema；回填与删除均带条件，可重复执行
-- ==================================================================

SET NAMES utf8mb4;

-- ------------------------------------------------------------------
-- 1) 订单实付/交付金额
-- ------------------------------------------------------------------
SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_orders' AND COLUMN_NAME = 'TenderedAmount'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_orders` ADD COLUMN `TenderedAmount` decimal(10,2) NOT NULL DEFAULT ''0.00'' COMMENT ''顾客实付/交付金额（净收款+找零）'' AFTER `ChangeAmount`',
  'SELECT ''skipped_existing: tbl_orders.TenderedAmount''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------------
-- 2) 分笔收款实付/交付金额
-- ------------------------------------------------------------------
SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_order_payment' AND COLUMN_NAME = 'tendered_amount'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_order_payment` ADD COLUMN `tendered_amount` decimal(10,2) NOT NULL DEFAULT ''0.00'' COMMENT ''本笔顾客实付/交付金额（净收款+找零）'' AFTER `change_amount`',
  'SELECT ''skipped_existing: tbl_order_payment.tendered_amount''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------------
-- 3) 会员充值流水字段
-- ------------------------------------------------------------------
SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_member_logs' AND COLUMN_NAME = 'principal_amount'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_member_logs` ADD COLUMN `principal_amount` decimal(10,2) NOT NULL DEFAULT ''0.00'' COMMENT ''充值本金'' AFTER `amount`',
  'SELECT ''skipped_existing: tbl_member_logs.principal_amount''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_member_logs' AND COLUMN_NAME = 'gift_amount'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_member_logs` ADD COLUMN `gift_amount` decimal(10,2) NOT NULL DEFAULT ''0.00'' COMMENT ''充值赠送金额'' AFTER `principal_amount`',
  'SELECT ''skipped_existing: tbl_member_logs.gift_amount''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_member_logs' AND COLUMN_NAME = 'promotion_id'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_member_logs` ADD COLUMN `promotion_id` int NOT NULL DEFAULT ''0'' COMMENT ''储值赠送活动 id'' AFTER `gift_amount`',
  'SELECT ''skipped_existing: tbl_member_logs.promotion_id''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_member_logs' AND COLUMN_NAME = 'promotion_name'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_member_logs` ADD COLUMN `promotion_name` varchar(50) NOT NULL DEFAULT '''' COMMENT ''活动名称快照'' AFTER `promotion_id`',
  'SELECT ''skipped_existing: tbl_member_logs.promotion_name''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_member_logs' AND COLUMN_NAME = 'client_action_id'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_member_logs` ADD COLUMN `client_action_id` varchar(64) DEFAULT NULL COMMENT ''充值幂等键（NULL=非充值流水）'' AFTER `promotion_name`',
  'SELECT ''skipped_existing: tbl_member_logs.client_action_id''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_member_logs' AND COLUMN_NAME = 'balance_before'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_member_logs` ADD COLUMN `balance_before` decimal(10,2) NOT NULL DEFAULT ''0.00'' COMMENT ''充值前余额'' AFTER `client_action_id`',
  'SELECT ''skipped_existing: tbl_member_logs.balance_before''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_member_logs' AND COLUMN_NAME = 'balance_after'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_member_logs` ADD COLUMN `balance_after` decimal(10,2) NOT NULL DEFAULT ''0.00'' COMMENT ''充值后余额'' AFTER `balance_before`',
  'SELECT ''skipped_existing: tbl_member_logs.balance_after''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_member_logs' AND COLUMN_NAME = 'operator_no'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_member_logs` ADD COLUMN `operator_no` varchar(30) NOT NULL DEFAULT '''' COMMENT ''操作人工号'' AFTER `balance_after`',
  'SELECT ''skipped_existing: tbl_member_logs.operator_no''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_member_logs' AND COLUMN_NAME = 'operator_name'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_member_logs` ADD COLUMN `operator_name` varchar(40) NOT NULL DEFAULT '''' COMMENT ''操作人姓名'' AFTER `operator_no`',
  'SELECT ''skipped_existing: tbl_member_logs.operator_name''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------------
-- 4) 充值幂等唯一键：同一会员 + 同一 clientActionId 只能有一条流水
--    client_action_id 允许 NULL，MySQL 唯一键允许多个 NULL（非充值流水不受影响）
-- ------------------------------------------------------------------
SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_member_logs'
     AND INDEX_NAME = 'uk_member_client_action'
);
SET @sql := IF(@has_idx = 0,
  'ALTER TABLE `tbl_member_logs` ADD UNIQUE KEY `uk_member_client_action` (`member_id`,`client_action_id`)',
  'SELECT ''skipped_existing: tbl_member_logs.uk_member_client_action''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------------
-- 5) 历史实付金额回填（只在 0 时写，重复执行无副作用）
-- ------------------------------------------------------------------
UPDATE `tbl_order_payment`
   SET `tendered_amount` = ROUND(`amount` + `change_amount`, 2)
 WHERE `tendered_amount` = 0 AND (`amount` + `change_amount`) > 0;

UPDATE `tbl_orders` o
  JOIN (
    SELECT `order_id`, ROUND(SUM(`amount` + `change_amount`), 2) AS `tendered`
      FROM `tbl_order_payment`
     WHERE `status` = 'success'
     GROUP BY `order_id`
  ) p ON p.`order_id` = o.`Id`
   SET o.`TenderedAmount` = p.`tendered`
 WHERE o.`TenderedAmount` = 0 AND p.`tendered` > 0;

UPDATE `tbl_orders`
   SET `TenderedAmount` = ROUND(`ReceivedAmount` + `ChangeAmount`, 2)
 WHERE `TenderedAmount` = 0 AND (`ReceivedAmount` + `ChangeAmount`) > 0;

-- ------------------------------------------------------------------
-- 6) B5-09：删除系统种子「新人券 ¥10（无门槛）」
--    严格识别：来源=新人 + 标题=新人券 + 金额=10.00 + 门槛=0.00
--    自建券（source=手动）、生日券、其他活动一律保留。
--
--    card_count 不能按「匹配行数」盲目减法：已使用/已过期的系统券在发券时
--    加过 1、用券时已经减过 1，迁移再减一次会重复扣减。
--    正确做法：记录受影响会员 → 删除种子券 → 按仍有效的券（status='待用'）重算。
-- ------------------------------------------------------------------
DROP TEMPORARY TABLE IF EXISTS `tmp_m3_seed_members`;
CREATE TEMPORARY TABLE `tmp_m3_seed_members` (
  `member_id` int unsigned NOT NULL,
  PRIMARY KEY (`member_id`)
) ENGINE=InnoDB;

INSERT IGNORE INTO `tmp_m3_seed_members` (`member_id`)
SELECT DISTINCT `member_id` FROM `tbl_member_coupons`
 WHERE `source` = '新人' AND `title` = '新人券'
   AND `amount` = 10.00 AND `min_consume` = 0.00;

DELETE FROM `tbl_member_coupons`
 WHERE `source` = '新人' AND `title` = '新人券'
   AND `amount` = 10.00 AND `min_consume` = 0.00;

UPDATE `tbl_members` m
  JOIN `tmp_m3_seed_members` t ON t.`member_id` = m.`id`
  LEFT JOIN (
    SELECT `member_id`, COUNT(*) AS `n`
      FROM `tbl_member_coupons`
     WHERE `status` = '待用'
     GROUP BY `member_id`
  ) c ON c.`member_id` = m.`id`
   SET m.`card_count` = COALESCE(c.`n`, 0);

DROP TEMPORARY TABLE IF EXISTS `tmp_m3_seed_members`;
