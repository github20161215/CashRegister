-- ==================================================================
-- 0003_kds.sql  ▸  KDS 后厨屏（设备表 + 票行表）
-- 来源: 从生产库信息导出的真实结构（2026-10-06 新增）
-- ⚠️ tbl_kds_tickets 此前全仓库无建表脚本，属灾难恢复盲区，本文件补齐
-- 含: tbl_kds_devices（设备登录/配置）+ tbl_kds_tickets（票行，uk_item 唯一键）+ 档口映射表
-- ==================================================================

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS `tbl_kds_devices` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL DEFAULT '',
  `device_code` varchar(60) NOT NULL DEFAULT '',
  `name` varchar(100) NOT NULL DEFAULT '',
  `modes` varchar(100) NOT NULL DEFAULT '',
  `stalls` varchar(200) NOT NULL DEFAULT '',
  `sources` varchar(200) NOT NULL DEFAULT '',
  `range_hours` int NOT NULL DEFAULT '2',
  `voice` tinyint NOT NULL DEFAULT '1',
  `voice_conf` varchar(200) NOT NULL DEFAULT '',
  `return_notify` tinyint NOT NULL DEFAULT '1',
  `timeout1` int NOT NULL DEFAULT '10',
  `timeout2` int NOT NULL DEFAULT '20',
  `sort_by` varchar(20) NOT NULL DEFAULT 'time',
  `prep_conf` text,
  `cook_conf` text,
  `serve_conf` text,
  `print_conf` text COMMENT 'KDS 打印配置 JSON',
  `login_token` varchar(80) NOT NULL DEFAULT '',
  `logged_phone` varchar(20) NOT NULL DEFAULT '',
  `status` tinyint NOT NULL DEFAULT '1',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_device` (`shop_code`,`device_code`)
) ENGINE=InnoDB AUTO_INCREMENT=35 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='KDS 设备';

CREATE TABLE IF NOT EXISTS `tbl_kds_tickets` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL DEFAULT '',
  `order_id` int unsigned NOT NULL,
  `order_no` varchar(100) NOT NULL DEFAULT '',
  `item_id` int unsigned NOT NULL,
  `product_id` int unsigned NOT NULL DEFAULT '0',
  `product_name` varchar(100) NOT NULL,
  `total_qty` int NOT NULL DEFAULT '1',
  `done_qty` int NOT NULL DEFAULT '0',
  `spec` varchar(100) NOT NULL DEFAULT '',
  `taste` varchar(200) NOT NULL DEFAULT '',
  `addon` varchar(200) NOT NULL DEFAULT '',
  `item_note` varchar(200) NOT NULL DEFAULT '',
  `order_remark` varchar(200) NOT NULL DEFAULT '',
  `table_no` varchar(100) NOT NULL DEFAULT '',
  `order_type` varchar(20) NOT NULL DEFAULT '堂食',
  `source` varchar(20) NOT NULL DEFAULT '收银机',
  `packed` tinyint NOT NULL DEFAULT '0',
  `stall_id` int unsigned NOT NULL DEFAULT '0',
  `state` varchar(20) NOT NULL DEFAULT 'pending_prep',
  `last_stage` varchar(20) NOT NULL DEFAULT '',
  `call_flag` tinyint NOT NULL DEFAULT '0',
  `cook_flag` tinyint NOT NULL DEFAULT '0',
  `rush_flag` tinyint NOT NULL DEFAULT '0',
  `rush_at` datetime DEFAULT NULL,
  `returned` tinyint NOT NULL DEFAULT '0',
  `return_qty` int NOT NULL DEFAULT '0',
  `return_notified` tinyint NOT NULL DEFAULT '0',
  `order_time` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_item` (`item_id`),
  KEY `idx_shop_state` (`shop_code`,`state`),
  KEY `idx_order` (`order_id`)
) ENGINE=InnoDB AUTO_INCREMENT=24 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='KDS 菜品票行';

CREATE TABLE IF NOT EXISTS `stall_category_map` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `category_id` int unsigned NOT NULL DEFAULT '0',
  `category_name` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `stall_id` int unsigned NOT NULL COMMENT '档口ID',
  PRIMARY KEY (`id`),
  KEY `idx_category` (`category_name`),
  KEY `idx_stall` (`stall_id`),
  KEY `idx_scm_shop` (`shop_code`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='档口分类分配表';

