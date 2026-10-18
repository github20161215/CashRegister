-- ==================================================================
-- 0008_stall_print_rule.sql  ▸  档口打印规则（票据类型 / 份数 / 桌台区域 / 自定义模板）
-- 来源: 客户反馈「五、打印机和档口管理和打印小票模板」第 2 条
--       （打印档口管理里应有：打印哪些菜品、桌台区域、票据类型、打印几份，
--         以及自定义 / 半自定义打印模板）
-- 用途: tbl_stalls 增加 5 列，承载"这个档口出什么单、出几份、哪些区域的单、票面怎么写"
-- 依赖: 基线表 tbl_stalls（db/schema.sql）
-- 说明: 「打印哪些菜品」无需新增列 —— 已有 stall_category_map（分类→档口）承担
-- 幂等: information_schema 判断列是否存在，重复执行安全（样板见 0005）
-- ==================================================================

SET NAMES utf8mb4;

-- 1. 票据类型（多选，逗号分隔）：制作单 / 客单
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_stalls' AND COLUMN_NAME = 'ticket_types');
SET @sql := IF(@col = 0,
  'ALTER TABLE `tbl_stalls` ADD COLUMN `ticket_types` varchar(100) NOT NULL DEFAULT ''制作单'' COMMENT ''该档口出的单据类型，逗号分隔：制作单,客单'' AFTER `auto_print`',
  'SELECT ''ticket_types 已存在，跳过'' AS msg');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 2. 打印份数（1-5）
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_stalls' AND COLUMN_NAME = 'copies');
SET @sql := IF(@col = 0,
  'ALTER TABLE `tbl_stalls` ADD COLUMN `copies` tinyint NOT NULL DEFAULT 1 COMMENT ''每单打印份数 1-5'' AFTER `ticket_types`',
  'SELECT ''copies 已存在，跳过'' AS msg');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 3. 生效桌台区域（多选，逗号分隔）；空字符串 = 全部区域
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_stalls' AND COLUMN_NAME = 'areas');
SET @sql := IF(@col = 0,
  'ALTER TABLE `tbl_stalls` ADD COLUMN `areas` varchar(200) NOT NULL DEFAULT '''' COMMENT ''生效桌台区域，逗号分隔；空=全部区域'' AFTER `copies`',
  'SELECT ''areas 已存在，跳过'' AS msg');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 4. 自定义票头文字（打印在档口名下方；空 = 不显示）
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_stalls' AND COLUMN_NAME = 'tpl_header');
SET @sql := IF(@col = 0,
  'ALTER TABLE `tbl_stalls` ADD COLUMN `tpl_header` varchar(200) NOT NULL DEFAULT '''' COMMENT ''自定义票头文字'' AFTER `areas`',
  'SELECT ''tpl_header 已存在，跳过'' AS msg');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 5. 自定义票尾文字（替换默认「立收富 · 厨房单」；空 = 用默认）
SET @col := (SELECT COUNT(*) FROM information_schema.COLUMNS
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_stalls' AND COLUMN_NAME = 'tpl_footer');
SET @sql := IF(@col = 0,
  'ALTER TABLE `tbl_stalls` ADD COLUMN `tpl_footer` varchar(200) NOT NULL DEFAULT '''' COMMENT ''自定义票尾文字'' AFTER `tpl_header`',
  'SELECT ''tpl_footer 已存在，跳过'' AS msg');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 存量档口补齐默认值（列默认值已覆盖新增行，这里兜住 DEFAULT 生效前的 NULL）
UPDATE `tbl_stalls` SET `ticket_types` = '制作单' WHERE `ticket_types` IS NULL OR `ticket_types` = '';
UPDATE `tbl_stalls` SET `copies` = 1 WHERE `copies` IS NULL OR `copies` < 1;
UPDATE `tbl_stalls` SET `areas` = '' WHERE `areas` IS NULL;

SELECT id, shop_code, name, auto_print, ticket_types, copies, areas, tpl_header, tpl_footer
  FROM `tbl_stalls` ORDER BY id;
