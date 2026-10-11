-- ==================================================================
-- 0007_enable_cloud_print.sql  ▸  开启「云端打印」模式
-- ------------------------------------------------------------------
-- 前置: 必须先执行 db/migrations/0006_print_tasks.sql（建 tbl_print_tasks 队列表）
-- 用途: 后端上云后，出票不再由后端直连局域网打印机，改为
--       后端排版 → 入队 tbl_print_tasks → 收银端 PrintAgent 拉取 → 本机投递
-- 取值: print_mode = 'direct'（缺省，后端直连网口打印机）
--                 = 'cloud' （入队，由收银端代理投递）
-- 幂等: 可重复执行
-- ------------------------------------------------------------------
-- 注意: 不要用 mysql 客户端的 SOURCE 指令 —— 该指令只有 mysql CLI 认，
--       PHP/PDO/迁移工具执行时会报语法错。此处改为自包含写法。
-- ==================================================================

-- 0) 前置校验：队列表必须已存在，否则后续入队会整片失败
SET @has_tbl := (
  SELECT COUNT(*) FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_print_tasks'
);
SET @sql := IF(@has_tbl = 1, 'DO 0',
  'SELECT ''ERROR: tbl_print_tasks 不存在，请先执行 db/migrations/0006_print_tasks.sql'' AS msg');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

-- 1) 目标门店：默认取库里桌台最多的门店（单门店部署即唯一门店）
--    多门店需要逐店开启时，改成显式指定：SET @shop := 'SH-1027';
SET @shop := (SELECT shop_code FROM tbl_stalls GROUP BY shop_code ORDER BY COUNT(*) DESC LIMIT 1);
SET @shop := COALESCE(@shop, 'SH-1027');

-- 2) 开启云端打印（uk_shop_key 唯一键，用 ON DUPLICATE KEY UPDATE 覆盖）
INSERT INTO tbl_shop_settings (shop_code, skey, svalue, updated_at)
VALUES (@shop, 'print_mode', 'cloud', NOW())
ON DUPLICATE KEY UPDATE svalue = 'cloud', updated_at = NOW();

-- 3) 验证
SELECT '--- print_mode ---' AS info;
SELECT shop_code, skey, svalue FROM tbl_shop_settings WHERE skey = 'print_mode';

SELECT '--- tbl_print_tasks 就绪情况 ---' AS info;
SELECT COUNT(*) AS rows_now FROM tbl_print_tasks;

SELECT '0007_enable_cloud_print.sql OK' AS msg;
