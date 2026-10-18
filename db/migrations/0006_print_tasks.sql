-- ==================================================================
-- 0006_print_tasks.sql  ▸  打印任务队列
-- 来源: print-agent-design.html 方案 A 配套
-- 用途: 后端上云后，网络打印机由收银端代理投递；
--       后端只排版 + 入队，收银端 poll 拉取 → 本地打印 → ack 回传结果
-- 备注: 幂等，可重复执行
-- ==================================================================

-- tbl_print_tasks 打印任务队列（幂等建表）
SET @tbl := (
  SELECT COUNT(*) FROM information_schema.TABLES
   WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'tbl_print_tasks'
);
SET @sql := IF(@tbl = 0,
  'CREATE TABLE `tbl_print_tasks` (
    `id`          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    `shop_code`   VARCHAR(32)     NOT NULL DEFAULT '''' COMMENT ''门店'',
    `doc_type`    VARCHAR(20)     NOT NULL DEFAULT ''kitchen'' COMMENT ''kitchen/kds/test/qr/oplog/shift'',
    `ref`         VARCHAR(64)     NOT NULL DEFAULT '''' COMMENT ''订单号/票号/桌号，排查用'',
    `route`       VARCHAR(10)     NOT NULL DEFAULT ''net'' COMMENT ''net=网口RAW直发; local=本机驱动'',
    `printer_id`  INT UNSIGNED    NOT NULL DEFAULT 0 COMMENT ''目标打印机ID'',
    `target_ip`   VARCHAR(64)     NOT NULL DEFAULT '''' COMMENT ''网口打印机IP'',
    `target_port` SMALLINT UNSIGNED NOT NULL DEFAULT 9100,
    `local_name`  VARCHAR(120)    NOT NULL DEFAULT '''' COMMENT ''USB/本机打印机系统名'',
    `payload`     MEDIUMTEXT      NULL COMMENT ''base64编码的ESC/POS字节流'',
    `copies`      TINYINT UNSIGNED NOT NULL DEFAULT 1,
    `status`      VARCHAR(10)     NOT NULL DEFAULT ''pending'' COMMENT ''pending/claimed/done/failed/expired'',
    `attempts`    TINYINT UNSIGNED NOT NULL DEFAULT 0,
    `last_error`  VARCHAR(255)    NOT NULL DEFAULT '''' COMMENT ''最近一次失败原因'',
    `claimed_by`  VARCHAR(64)     NOT NULL DEFAULT '''' COMMENT ''领取任务的机器码'',
    `claimed_at`  DATETIME        NULL,
    `lease_until` DATETIME        NULL COMMENT ''租约到期时间，过期可被重新认领'',
    `created_at`  DATETIME        NOT NULL,
    `done_at`     DATETIME        NULL,
    PRIMARY KEY (`id`),
    KEY `idx_shop_status` (`shop_code`,`status`,`id`),
    KEY `idx_lease` (`status`,`lease_until`)
  ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT=''打印任务队列''',
  'SELECT ''tbl_print_tasks 已存在，跳过'' AS msg'
);
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SELECT '0006_print_tasks.sql OK' AS msg;
