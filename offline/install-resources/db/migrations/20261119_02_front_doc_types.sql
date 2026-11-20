-- 2026-11-19 前台打印机按单据类型开关
-- 新增 tbl_printers.front_doc_types，并给已有小票机保留原前台出纸行为：
--   settle,guest,recharge,storage,shift
-- 退菜/撤台（refund_cancel）默认关闭，修复客户退菜、撤台自动出一张前台票的问题。
-- 新建设备由 printer-save 写入空字符串（默认不勾选任何单据）。
--
-- 幂等且不覆盖用户选择：
--   只有「本次真正新增列」时才给旧小票机填默认值；
--   列已存在（迁移重跑/修复脚本）时绝不再把空字符串改成默认值，
--   否则门店主动取消全部前台单据后会被静默重新打开。

SET @db = DATABASE();
SET @col_exists = (SELECT COUNT(*) FROM information_schema.COLUMNS
                    WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tbl_printers'
                      AND COLUMN_NAME = 'front_doc_types');

SET @sql = IF(@col_exists = 0,
  'ALTER TABLE `tbl_printers` ADD COLUMN `front_doc_types` varchar(100) NOT NULL DEFAULT '''' COMMENT ''前台小票机负责的单据：settle,guest,recharge,refund_cancel,storage,shift'' AFTER `extra`',
  'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 仅首次新增列时填充旧小票机默认值；重跑不得覆盖空选择。
SET @sql = IF(@col_exists = 0,
  'UPDATE `tbl_printers` SET `front_doc_types` = ''settle,guest,recharge,storage,shift'' WHERE `type` = ''小票机''',
  'SELECT 1');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- 厨打机/标签机：该字段无意义，清空，防止前端误读。该操作幂等且不影响用户选择。
UPDATE `tbl_printers`
   SET `front_doc_types` = ''
 WHERE `type` <> '小票机'
   AND `front_doc_types` <> '';
