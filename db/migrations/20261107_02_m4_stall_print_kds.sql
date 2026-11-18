-- ==================================================================
-- 20261107_02_m4_stall_print_kds.sql  ▸  M4 档口/打印机/KDS 阶段打印
-- 来源: 业务问题5 M4（B5-10 档口↔打印机双向关联；B5-11 KDS 五阶段打印；
--       B5-12 KDS 档口/模板/退菜路由）
-- 内容:
--   1) stall_printer_map：档口↔打印机持久化多对多关系（从 tbl_stalls.printer_id 回填）
--   2) kds_print_config：门店级五阶段开关（下单/配菜/制作/传菜/退菜）+ 配置版本
--   3) kds_stage_route：KDS 阶段 → 档口 → 打印机/模板 路由
--   4) print_templates：本店后厨打印模板（标题/副标题/页脚）
--   5) tbl_print_tasks：阶段/档口/模板/配置来源/幂等键，状态放宽以支持 skipped_no_printer
-- 兼容:
--   - 保留 tbl_stalls.printer_id（主打印机，由多对多映射同步维护）
--   - 保留 tbl_kds_devices.print_conf（旧版三开关），新五开关以 kds_print_config 为准
--   - 历史打印任务 task_key 为 NULL，不受唯一键影响
-- 幂等: 建表/加列/加索引均先查 information_schema；回填使用 INSERT IGNORE
-- ==================================================================

SET NAMES utf8mb4;

-- ------------------------------------------------------------------
-- 1) 档口 ↔ 打印机（多对多）
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `stall_printer_map` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL DEFAULT '',
  `stall_id` int unsigned NOT NULL,
  `printer_id` int unsigned NOT NULL,
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_stall_printer` (`shop_code`,`stall_id`,`printer_id`),
  KEY `idx_shop_printer` (`shop_code`,`printer_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='档口↔打印机多对多关系';

INSERT IGNORE INTO `stall_printer_map` (`shop_code`, `stall_id`, `printer_id`, `created_at`)
SELECT `shop_code`, `id`, `printer_id`, NOW()
  FROM `tbl_stalls`
 WHERE `printer_id` > 0;

-- ------------------------------------------------------------------
-- 1.1) 档口编号：允许连续新增多个「无编号」档口，并按门店唯一
--      旧库 uk_code 为全局唯一且 code NOT NULL DEFAULT ''，第二次新增空编号会被唯一键拒绝。
-- ------------------------------------------------------------------
-- 先放宽为可空，才能把历史空编号归一为 NULL（NULL 不参与唯一键比较）
ALTER TABLE `tbl_stalls`
  MODIFY COLUMN `code` varchar(20) NULL DEFAULT NULL COMMENT '档口编号，如 A1、B2（可空，同店唯一）';

UPDATE `tbl_stalls` SET `code` = NULL WHERE `code` = '';

-- 同店重复非空编号：保留最早一条，其余生成稳定新编号（strictly <= 20 字符）。
-- 候选 = LEFT(原编号, 20 - suffix长度) + suffix，suffix 含行 id：
--   j=1: #DUP{id}；j>1: #DUP{id}X{j}
-- 行 id 使不同重复行的 suffix 不同，候选不会互相撞车；若与现有编号撞车，
-- 则按 j=1..1000 取第一个可用候选。辅助表避免 MySQL 1093（边更新边查同表）；
-- 安装器 DB 用户未授予 CREATE TEMPORARY TABLES，故使用普通表并在末尾删除。
DROP TABLE IF EXISTS `_m4_stall_code_pick`;
CREATE TABLE `_m4_stall_code_pick` (
  `id` int unsigned NOT NULL,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `old_code` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `candidate` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_candidate` (`shop_code`, `candidate`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO `_m4_stall_code_pick` (`id`, `shop_code`, `old_code`, `candidate`)
WITH RECURSIVE `attempts` (`j`) AS (
  SELECT 1
  UNION ALL
  SELECT `j` + 1 FROM `attempts` WHERE `j` < 1000
),
`dups` AS (
  SELECT `id`, `shop_code`, `code` AS `old_code`
    FROM (
      SELECT `id`, `shop_code`, `code`,
             ROW_NUMBER() OVER (PARTITION BY `shop_code`, `code` ORDER BY `id` ASC) AS `rn`
        FROM `tbl_stalls`
       WHERE `code` IS NOT NULL AND `code` <> ''
    ) `ranked`
   WHERE `ranked`.`rn` > 1
),
`candidates` AS (
  SELECT `d`.`id`, `d`.`shop_code`, `d`.`old_code`, `a`.`j`,
         CONCAT(
           LEFT(`d`.`old_code`, GREATEST(0, 20 - CHAR_LENGTH(
             IF(`a`.`j` = 1, CONCAT('#DUP', `d`.`id`), CONCAT('#DUP', `d`.`id`, 'X', `a`.`j`))
           ))),
           IF(`a`.`j` = 1, CONCAT('#DUP', `d`.`id`), CONCAT('#DUP', `d`.`id`, 'X', `a`.`j`))
         ) AS `candidate`
    FROM `dups` `d`
    JOIN `attempts` `a`
),
`picked` AS (
  SELECT `c`.`id`, `c`.`shop_code`, `c`.`old_code`, `c`.`candidate`,
         ROW_NUMBER() OVER (PARTITION BY `c`.`id` ORDER BY `c`.`j` ASC) AS `pick_rn`
    FROM `candidates` `c`
   WHERE `c`.`candidate` <> `c`.`old_code`
     AND NOT EXISTS (
       SELECT 1 FROM `tbl_stalls` `x`
        WHERE `x`.`shop_code` = `c`.`shop_code` AND `x`.`code` = `c`.`candidate`
     )
)
SELECT `id`, `shop_code`, `old_code`, `candidate`
  FROM `picked` WHERE `pick_rn` = 1;

UPDATE `tbl_stalls` `s`
  JOIN `_m4_stall_code_pick` `p` ON `p`.`id` = `s`.`id`
   SET `s`.`code` = `p`.`candidate`
 WHERE `s`.`code` = `p`.`old_code`;

DROP TABLE IF EXISTS `_m4_stall_code_pick`;

SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_stalls' AND INDEX_NAME = 'uk_code'
);
SET @sql := IF(@has_idx > 0,
  'ALTER TABLE `tbl_stalls` DROP INDEX `uk_code`',
  'SELECT ''skipped_missing: tbl_stalls.uk_code''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_stalls' AND INDEX_NAME = 'uk_shop_code'
);
SET @sql := IF(@has_idx = 0,
  'ALTER TABLE `tbl_stalls` ADD UNIQUE KEY `uk_shop_code` (`shop_code`,`code`)',
  'SELECT ''skipped_existing: tbl_stalls.uk_shop_code''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------------
-- 2) KDS 五阶段打印开关（门店级）
--    order=下单 / prep=配菜 / cook=制作 / serve=传菜 / return=退菜
--    默认与既有行为一致：配菜、退菜开启；下单/制作/传菜关闭。
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `kds_print_config` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL,
  `stage_order` tinyint NOT NULL DEFAULT '0' COMMENT '下单打印开关（默认关闭）',
  `stage_prep` tinyint NOT NULL DEFAULT '1' COMMENT '配菜打印开关（默认开）',
  `stage_cook` tinyint NOT NULL DEFAULT '0' COMMENT '制作打印开关',
  `stage_serve` tinyint NOT NULL DEFAULT '0' COMMENT '传菜打印开关',
  `stage_return` tinyint NOT NULL DEFAULT '1' COMMENT '退菜打印开关（默认开）',
  `config_version` int unsigned NOT NULL DEFAULT '1' COMMENT '配置版本（任务幂等键组成部分）',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop` (`shop_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='KDS 五阶段打印开关';

-- ------------------------------------------------------------------
-- 3) KDS 阶段路由：阶段 → 档口 → 打印机/模板
--    无本阶段路由时回退到 stall_category_map + tbl_stalls 的档口打印规则。
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `kds_stage_route` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL,
  `stage` varchar(10) NOT NULL COMMENT 'order/prep/cook/serve/return',
  `stall_id` int unsigned NOT NULL DEFAULT '0' COMMENT '档口 id（0=阶段通配）',
  `printer_id` int unsigned NOT NULL DEFAULT '0' COMMENT '目标打印机 id（0=无可用打印机）',
  `template_id` int unsigned NOT NULL DEFAULT '0' COMMENT '打印模板 id（0=默认票面）',
  `enabled` tinyint NOT NULL DEFAULT '1',
  `sort` int NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_stage_stall` (`shop_code`,`stage`,`stall_id`),
  KEY `idx_shop_stage_sort` (`shop_code`,`stage`,`sort`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='KDS 阶段档口打印路由';

-- ------------------------------------------------------------------
-- 4) 本店打印模板
-- ------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `print_templates` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL,
  `name` varchar(50) NOT NULL,
  `stage` varchar(10) NOT NULL DEFAULT '' COMMENT '适用阶段；空=通用',
  `title` varchar(50) NOT NULL DEFAULT '' COMMENT '票面标题覆盖（空=默认）',
  `subtitle` varchar(100) NOT NULL DEFAULT '' COMMENT '副标题覆盖（空=档口名）',
  `footer` varchar(200) NOT NULL DEFAULT '' COMMENT '页脚覆盖',
  `enabled` tinyint NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_name` (`shop_code`,`name`),
  KEY `idx_shop_stage` (`shop_code`,`stage`,`enabled`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='后厨/KDS 打印模板';

-- 4.1) 统一 M4 新表字符集排序规则：与 tbl_stalls/tbl_printers.shop_code
--      （utf8mb4_unicode_ci）一致，避免联表比较报 Illegal mix of collations。
--      对早期开发库同样生效；已是目标排序规则时跳过。
SET @m4_need := (SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'stall_printer_map'
    AND TABLE_COLLATION <> 'utf8mb4_unicode_ci');
SET @sql := IF(@m4_need > 0,
  'ALTER TABLE `stall_printer_map` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
  'SELECT ''skipped_collation: stall_printer_map''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @m4_need := (SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kds_print_config'
    AND TABLE_COLLATION <> 'utf8mb4_unicode_ci');
SET @sql := IF(@m4_need > 0,
  'ALTER TABLE `kds_print_config` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
  'SELECT ''skipped_collation: kds_print_config''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @m4_need := (SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'kds_stage_route'
    AND TABLE_COLLATION <> 'utf8mb4_unicode_ci');
SET @sql := IF(@m4_need > 0,
  'ALTER TABLE `kds_stage_route` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
  'SELECT ''skipped_collation: kds_stage_route''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @m4_need := (SELECT COUNT(*) FROM information_schema.TABLES
  WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'print_templates'
    AND TABLE_COLLATION <> 'utf8mb4_unicode_ci');
SET @sql := IF(@m4_need > 0,
  'ALTER TABLE `print_templates` CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci',
  'SELECT ''skipped_collation: print_templates''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------------
-- 5) tbl_print_tasks 扩展字段
-- ------------------------------------------------------------------
SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_print_tasks' AND COLUMN_NAME = 'stage'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_print_tasks` ADD COLUMN `stage` varchar(10) NOT NULL DEFAULT '''' COMMENT ''KDS 阶段：order/prep/cook/serve/return'' AFTER `ticket_type`',
  'SELECT ''skipped_existing: tbl_print_tasks.stage''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_print_tasks' AND COLUMN_NAME = 'stall_id'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_print_tasks` ADD COLUMN `stall_id` int unsigned NOT NULL DEFAULT ''0'' COMMENT ''路由命中的档口 id'' AFTER `stage`',
  'SELECT ''skipped_existing: tbl_print_tasks.stall_id''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_print_tasks' AND COLUMN_NAME = 'template_id'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_print_tasks` ADD COLUMN `template_id` int unsigned NOT NULL DEFAULT ''0'' COMMENT ''打印模板 id'' AFTER `stall_id`',
  'SELECT ''skipped_existing: tbl_print_tasks.template_id''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_print_tasks' AND COLUMN_NAME = 'template_name'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_print_tasks` ADD COLUMN `template_name` varchar(50) NOT NULL DEFAULT '''' COMMENT ''模板名称快照'' AFTER `template_id`',
  'SELECT ''skipped_existing: tbl_print_tasks.template_name''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_print_tasks' AND COLUMN_NAME = 'config_source'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_print_tasks` ADD COLUMN `config_source` varchar(30) NOT NULL DEFAULT '''' COMMENT ''kds_stage/kds_fallback/stall_fallback'' AFTER `template_name`',
  'SELECT ''skipped_existing: tbl_print_tasks.config_source''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_col := (
  SELECT COUNT(*) FROM information_schema.COLUMNS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_print_tasks' AND COLUMN_NAME = 'task_key'
);
SET @sql := IF(@has_col = 0,
  'ALTER TABLE `tbl_print_tasks` ADD COLUMN `task_key` varchar(160) DEFAULT NULL COMMENT ''阶段任务幂等键（历史任务为 NULL）'' AFTER `config_source`',
  'SELECT ''skipped_existing: tbl_print_tasks.task_key''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 状态列放宽：支持 skipped_no_printer（18 字符）
ALTER TABLE `tbl_print_tasks`
  MODIFY COLUMN `status` varchar(24) NOT NULL DEFAULT 'pending'
  COMMENT 'pending/claimed/done/failed/uncertain/expired/skipped_no_printer';

SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_print_tasks'
     AND INDEX_NAME = 'uk_shop_task_key'
);
SET @sql := IF(@has_idx = 0,
  'ALTER TABLE `tbl_print_tasks` ADD UNIQUE KEY `uk_shop_task_key` (`shop_code`,`task_key`)',
  'SELECT ''skipped_existing: tbl_print_tasks.uk_shop_task_key''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @has_idx := (
  SELECT COUNT(*) FROM information_schema.STATISTICS
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_print_tasks'
     AND INDEX_NAME = 'idx_shop_stage'
);
SET @sql := IF(@has_idx = 0,
  'ALTER TABLE `tbl_print_tasks` ADD KEY `idx_shop_stage` (`shop_code`,`stage`,`id`)',
  'SELECT ''skipped_existing: tbl_print_tasks.idx_shop_stage''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- ------------------------------------------------------------------
-- 6) 兼容 M2 桌台人数约束
--    M2 的 chk_tables_people_range 为 1..99，但撤单/退单释放桌台会写
--    People=0（空桌语义），在旧库上会触发 CHECK 失败导致撤单/退款整体回滚。
--    这里把约束放宽为 0..99；API 层仍拒绝新增/编辑人数 0，不影响 M2 校验语义。
--    不修改已发布的 M2 迁移文件，避免 schema_migrations 校验和冲突。
-- ------------------------------------------------------------------
SET @people_has := (
  SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
   WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_tables'
     AND CONSTRAINT_NAME = 'chk_tables_people_range' AND CONSTRAINT_TYPE = 'CHECK'
);
SET @people_clause := (
  SELECT cc.CHECK_CLAUSE
    FROM information_schema.CHECK_CONSTRAINTS cc
    JOIN information_schema.TABLE_CONSTRAINTS tc
      ON tc.CONSTRAINT_SCHEMA = cc.CONSTRAINT_SCHEMA
     AND tc.CONSTRAINT_NAME = cc.CONSTRAINT_NAME
   WHERE cc.CONSTRAINT_SCHEMA = DATABASE() AND tc.TABLE_NAME = 'tbl_tables'
     AND cc.CONSTRAINT_NAME = 'chk_tables_people_range' LIMIT 1
);
SET @people_need := IF(@people_has = 0 OR @people_clause IS NULL OR @people_clause NOT LIKE '%0%', 1, 0);
SET @sql := IF(@people_has > 0 AND @people_need = 1,
  'ALTER TABLE `tbl_tables` DROP CHECK `chk_tables_people_range`',
  'SELECT ''skipped_people_check_drop''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
SET @sql := IF(@people_need = 1,
  'ALTER TABLE `tbl_tables` ADD CONSTRAINT `chk_tables_people_range` CHECK (`People` BETWEEN 0 AND 99)',
  'SELECT ''skipped_people_check_add''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
