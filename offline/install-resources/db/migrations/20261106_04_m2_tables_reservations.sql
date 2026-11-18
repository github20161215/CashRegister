-- ==================================================================
-- 20261106_04_m2_tables_reservations.sql  ▸  M2 桌台与预约
-- 来源: 业务问题5 M2（B5-04 桌台新增/编辑/区域/三端同步/二维码；
--       B5-07 预约时间/状态/开台/散客/取消/自动过期/并发控制）
-- 内容:
--   1) tbl_table_areas 持久化区域（新增空区域、重命名、稳定排序）
--   2) tbl_tables 区域/桌号去重 + 同区域桌号唯一约束 + 人数 1~99
--   3) tbl_tables.ReservationId（当前占用该桌的预约）
--   4) tbl_reservations 增加 start_at / end_at / release_reason /
--      released_at / order_id，并回填历史预约
--   5) tbl_orders.ReservationId（订单关联原预约，订金只计一次）
-- 兼容:
--   - 保留 tbl_tables.Area 字符串；重命名由后端在同一事务同步
--   - 保留历史状态值：待核销 / 已核销 / 已退；新增 已过期
--   - 历史 0/NULL 人数归一化为 4；空区域归为“未分区”
--   - 重复桌号保留数据，仅对第 2 条起追加 #DUP{Id} 后建唯一键
-- 幂等: 建表/加列/加索引/加约束均先查 information_schema
-- ==================================================================

SET NAMES utf8mb4;

-- ------------------------------------------------------------------
-- 1) 区域表
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `tbl_table_areas` (
  `id` int NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL DEFAULT '' COMMENT '所属店铺',
  `name` varchar(100) NOT NULL COMMENT '区域名称',
  `sort` int NOT NULL DEFAULT '0' COMMENT '展示顺序（越小越前）',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_area_name` (`shop_code`,`name`),
  KEY `idx_shop_sort` (`shop_code`,`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='桌台区域（持久化）';

-- ------------------------------------------------------------------
-- 2) tbl_tables 数据归一化
-- ------------------------------------------------------------------
UPDATE `tbl_tables` SET `Area` = '未分区'
 WHERE `Area` IS NULL OR TRIM(`Area`) = '';

UPDATE `tbl_tables` SET `TableNo` = CONCAT('T#', `Id`)
 WHERE `TableNo` IS NULL OR TRIM(`TableNo`) = '';

UPDATE `tbl_tables` SET `Area` = TRIM(`Area`), `TableNo` = TRIM(`TableNo`);

UPDATE `tbl_tables`
   SET `People` = CASE
     WHEN `People` IS NULL OR `People` < 1 THEN 4
     WHEN `People` > 99 THEN 99
     ELSE `People`
   END;

-- 重复（同店+同区域+同桌号）保留全部行：保留 Id 最小的一条，其余追加 #DUP{Id}。
-- 这样既不删除业务数据，也能建立真正的数据库唯一约束。
UPDATE `tbl_tables` t
  JOIN (
    SELECT `Id` FROM (
      SELECT `Id`,
             ROW_NUMBER() OVER (PARTITION BY `shop_code`, `Area`, `TableNo` ORDER BY `Id` ASC) AS rn
        FROM `tbl_tables`
    ) ranked
    WHERE ranked.rn > 1
  ) dup ON dup.`Id` = t.`Id`
   SET t.`TableNo` = LEFT(CONCAT(t.`TableNo`, '#DUP', t.`Id`), 100);

-- 2.1 ReservationId 列
SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_tables' AND COLUMN_NAME = 'ReservationId'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_tables` ADD COLUMN `ReservationId` int NOT NULL DEFAULT 0 COMMENT ''当前占用该桌的预约 id（0=无）'' AFTER `Deposit`',
  'SELECT ''skipped_existing: tbl_tables.ReservationId''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2.2 列约束（人数/桌号/区域）
ALTER TABLE `tbl_tables`
  MODIFY COLUMN `TableNo` varchar(100) NOT NULL DEFAULT '' COMMENT '桌号如 A01、B05',
  MODIFY COLUMN `Area` varchar(100) NOT NULL DEFAULT '' COMMENT '区域大厅 / 包间 / 靠窗区',
  MODIFY COLUMN `People` tinyint NOT NULL DEFAULT '4' COMMENT '就餐人数 1~99';

SET @has_chk := (
  SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
   WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_tables'
     AND CONSTRAINT_NAME = 'chk_tables_people_range' AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql := IF(@has_chk = 0,
  'ALTER TABLE `tbl_tables` ADD CONSTRAINT `chk_tables_people_range` CHECK (`People` BETWEEN 1 AND 99)',
  'SELECT ''skipped_existing: tbl_tables.chk_tables_people_range''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_chk := (
  SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
   WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_tables'
     AND CONSTRAINT_NAME = 'chk_tables_identity' AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql := IF(@has_chk = 0,
  'ALTER TABLE `tbl_tables` ADD CONSTRAINT `chk_tables_identity` CHECK (`TableNo` <> '''' AND `Area` <> '''')',
  'SELECT ''skipped_existing: tbl_tables.chk_tables_identity''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2.3 同店同区域桌号唯一（并发创建由数据库兜底）
SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_tables'
     AND INDEX_NAME = 'uk_shop_area_table_no'
);
SET @sql := IF(@has_idx = 0,
  'ALTER TABLE `tbl_tables` ADD UNIQUE KEY `uk_shop_area_table_no` (`shop_code`,`Area`,`TableNo`)',
  'SELECT ''skipped_existing: tbl_tables.uk_shop_area_table_no''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_tables'
     AND INDEX_NAME = 'idx_shop_reservation'
);
SET @sql := IF(@has_idx = 0,
  'ALTER TABLE `tbl_tables` ADD KEY `idx_shop_reservation` (`shop_code`,`ReservationId`)',
  'SELECT ''skipped_existing: tbl_tables.idx_shop_reservation''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------------
-- 3) 从现有桌台回填区域（幂等，sort=最小桌台 Id 保证稳定顺序）
-- ------------------------------------------------------------------
INSERT IGNORE INTO `tbl_table_areas` (`shop_code`,`name`,`sort`,`created_at`,`updated_at`)
SELECT s.`shop_code`, s.`Area`, s.`sort`, NOW(), NOW()
  FROM (
    SELECT `shop_code`, `Area`, MIN(`Id`) AS `sort`
      FROM `tbl_tables`
     WHERE `Area` <> ''
     GROUP BY `shop_code`, `Area`
  ) s;

-- ------------------------------------------------------------------
-- 4) 预约时间/状态/释放原因/订单关联
-- ------------------------------------------------------------------
SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_reservations' AND COLUMN_NAME = 'start_at'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_reservations` ADD COLUMN `start_at` datetime DEFAULT NULL COMMENT ''预约开始（Asia/Shanghai）'' AFTER `book_time`',
  'SELECT ''skipped_existing: tbl_reservations.start_at''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_reservations' AND COLUMN_NAME = 'end_at'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_reservations` ADD COLUMN `end_at` datetime DEFAULT NULL COMMENT ''预约结束（Asia/Shanghai）'' AFTER `start_at`',
  'SELECT ''skipped_existing: tbl_reservations.end_at''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_reservations' AND COLUMN_NAME = 'release_reason'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_reservations` ADD COLUMN `release_reason` varchar(100) NOT NULL DEFAULT '''' COMMENT ''释放原因（取消/过期/散客占用）'' AFTER `cancel_remark`',
  'SELECT ''skipped_existing: tbl_reservations.release_reason''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_reservations' AND COLUMN_NAME = 'released_at'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_reservations` ADD COLUMN `released_at` datetime DEFAULT NULL COMMENT ''释放时间'' AFTER `release_reason`',
  'SELECT ''skipped_existing: tbl_reservations.released_at''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_reservations' AND COLUMN_NAME = 'order_id'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_reservations` ADD COLUMN `order_id` int NOT NULL DEFAULT 0 COMMENT ''到店开台后关联的订单 id（0=未开台，订金未应用）'' AFTER `released_at`',
  'SELECT ''skipped_existing: tbl_reservations.order_id''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 历史预约回填：book_date + book_time；无有效时间时按餐段默认值
UPDATE `tbl_reservations`
   SET `start_at` = TIMESTAMP(
         `book_date`,
         IF(`book_time` REGEXP '^[0-9]{1,2}:[0-9]{2}(:[0-9]{2})?$',
            `book_time`,
            IF(`meal` = '午餐', '11:00:00', '17:00:00')))
 WHERE `start_at` IS NULL AND `book_date` IS NOT NULL;

UPDATE `tbl_reservations`
   SET `end_at` = DATE_ADD(`start_at`, INTERVAL 2 HOUR)
 WHERE `end_at` IS NULL AND `start_at` IS NOT NULL;

UPDATE `tbl_reservations`
   SET `release_reason` = '预约取消'
 WHERE `status` = '已退' AND `release_reason` = '';

UPDATE `tbl_reservations`
   SET `released_at` = `canceled_at`
 WHERE `released_at` IS NULL AND `canceled_at` IS NOT NULL;

SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_reservations'
     AND INDEX_NAME = 'idx_shop_status_end'
);
SET @sql := IF(@has_idx = 0,
  'ALTER TABLE `tbl_reservations` ADD KEY `idx_shop_status_end` (`shop_code`,`status`,`end_at`)',
  'SELECT ''skipped_existing: tbl_reservations.idx_shop_status_end''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_reservations'
     AND INDEX_NAME = 'idx_shop_table_start'
);
SET @sql := IF(@has_idx = 0,
  'ALTER TABLE `tbl_reservations` ADD KEY `idx_shop_table_start` (`shop_code`,`table_id`,`start_at`,`end_at`)',
  'SELECT ''skipped_existing: tbl_reservations.idx_shop_table_start''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------------
-- 5) 订单关联原预约
-- ------------------------------------------------------------------
SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_orders' AND COLUMN_NAME = 'ReservationId'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_orders` ADD COLUMN `ReservationId` int NOT NULL DEFAULT 0 COMMENT ''关联预订单 id（0=非预约开台）'' AFTER `TableNo`',
  'SELECT ''skipped_existing: tbl_orders.ReservationId''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_orders' AND COLUMN_NAME = 'ReservationDeposit'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_orders` ADD COLUMN `ReservationDeposit` decimal(10,2) NOT NULL DEFAULT ''0.00'' COMMENT ''预约订金（开台时继承，仅计一次）'' AFTER `ReservationId`',
  'SELECT ''skipped_existing: tbl_orders.ReservationDeposit''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_orders'
     AND INDEX_NAME = 'idx_shop_reservation'
);
SET @sql := IF(@has_idx = 0,
  'ALTER TABLE `tbl_orders` ADD KEY `idx_shop_reservation` (`shop_code`,`ReservationId`)',
  'SELECT ''skipped_existing: tbl_orders.idx_shop_reservation''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
