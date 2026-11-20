-- ==================================================================
-- 立收富餐饮系统 全量结构快照（自动生成，勿手工编辑）
-- 用途: 新机器 / 灾难恢复时一键重建全部表结构
-- 生成: php backend-interface-yii2.0.55/db_export.php schema（源库 CashRegister，MySQL 8.0）
-- 执行: mysql -u<user> -p CashRegister < db/schema.sql
-- 注意: 本文件只含结构，不含任何业务数据；全部语句幂等，可重复执行
-- ==================================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- ---------------------------- BI_FoodDeliveryTime ----------------------------
CREATE TABLE IF NOT EXISTS `BI_FoodDeliveryTime` (
  `id` int NOT NULL AUTO_INCREMENT,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='上菜速度';

-- ---------------------------- BI_TableOccupancyRate ----------------------------
CREATE TABLE IF NOT EXISTS `BI_TableOccupancyRate` (
  `id` int NOT NULL AUTO_INCREMENT,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='上桌率';

-- ---------------------------- BI_TakeoutOrders ----------------------------
CREATE TABLE IF NOT EXISTS `BI_TakeoutOrders` (
  `id` int NOT NULL AUTO_INCREMENT,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='外卖订单';

-- ---------------------------- BI_employees ----------------------------
CREATE TABLE IF NOT EXISTS `BI_employees` (
  `id` int NOT NULL AUTO_INCREMENT,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='员工';

-- ---------------------------- BI_goods ----------------------------
CREATE TABLE IF NOT EXISTS `BI_goods` (
  `id` int NOT NULL AUTO_INCREMENT,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='商品';

-- ---------------------------- BI_marketing ----------------------------
CREATE TABLE IF NOT EXISTS `BI_marketing` (
  `id` int NOT NULL AUTO_INCREMENT,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='营销';

-- ---------------------------- stall_category_map ----------------------------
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

-- ---------------------------- tbl_Branch ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_Branch` (
  `id` int NOT NULL AUTO_INCREMENT,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='门店';

-- ---------------------------- tbl_CheckoutRequest ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_CheckoutRequest` (
  `id` int NOT NULL AUTO_INCREMENT,
  `Items` varchar(300) DEFAULT NULL,
  `TotalAmount` double DEFAULT '0',
  `shop_code` varchar(30) NOT NULL DEFAULT '' COMMENT '所属店铺',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='结算';

-- ---------------------------- tbl_CheckoutResponse ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_CheckoutResponse` (
  `id` int NOT NULL AUTO_INCREMENT,
  `Success` tinyint(1) DEFAULT '0',
  `SaleId` int DEFAULT NULL,
  `Message` varchar(100) DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ---------------------------- tbl_addon_group ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_addon_group` (
  `id` int NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL DEFAULT '',
  `name` varchar(100) NOT NULL COMMENT '加料组名称',
  `multi` tinyint DEFAULT '1' COMMENT '1多选 0单选(必选1项)',
  `required` tinyint DEFAULT '0' COMMENT '是否必选',
  `min_sel` int NOT NULL DEFAULT '0' COMMENT '最少选择数，0=不限制',
  `max_sel` int NOT NULL DEFAULT '0' COMMENT '最多选择数，0=不限制',
  `sort` int DEFAULT '0',
  `status` tinyint DEFAULT '1',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_shop` (`shop_code`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='加料组';

-- ---------------------------- tbl_addon_item ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_addon_item` (
  `id` int NOT NULL AUTO_INCREMENT,
  `group_id` int NOT NULL,
  `name` varchar(100) NOT NULL COMMENT '加料名',
  `price` decimal(10,2) DEFAULT '0.00' COMMENT '加价',
  `sort` int DEFAULT '0',
  `status` tinyint DEFAULT '1',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_group` (`group_id`)
) ENGINE=InnoDB AUTO_INCREMENT=23 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='加料项';

-- ---------------------------- tbl_bind_codes ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_bind_codes` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `bind_code` varchar(16) NOT NULL COMMENT '8位绑定码',
  `shop_code` varchar(30) NOT NULL,
  `terminal_no` varchar(10) NOT NULL DEFAULT '' COMMENT '预留收银台号,空=绑定时填',
  `valid_minutes` int NOT NULL DEFAULT '10',
  `created_at` datetime NOT NULL,
  `expires_at` datetime NOT NULL,
  `used_at` datetime DEFAULT NULL,
  `used_machine` varchar(64) DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT '待使用' COMMENT '待使用/已使用/已过期',
  PRIMARY KEY (`id`),
  KEY `idx_code` (`bind_code`),
  KEY `idx_shop` (`shop_code`)
) ENGINE=InnoDB AUTO_INCREMENT=14 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='老板端生成的门店绑定码';

-- ---------------------------- tbl_call_queue ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_call_queue` (
  `Id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `CallNo` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '取餐号，如 A-018',
  `OrderType` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '类型：堂食/外带/线上',
  `TableNo` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '桌号，如 8 号桌',
  `Status` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '制作中' COMMENT '制作中/待叫号/已叫号/已取餐',
  `CallCount` int NOT NULL DEFAULT '0' COMMENT '已叫号次数',
  `ReadyTime` datetime DEFAULT NULL COMMENT '出餐时间',
  `CalledTime` datetime DEFAULT NULL COMMENT '最近叫号时间',
  `PickedTime` datetime DEFAULT NULL COMMENT '取餐时间',
  `WaitText` int DEFAULT '0' COMMENT '等待时长（秒）',
  `CreatedTime` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`Id`),
  UNIQUE KEY `uk_call_no` (`CallNo`),
  KEY `idx_status` (`Status`),
  KEY `idx_created_at` (`CreatedTime`)
) ENGINE=InnoDB AUTO_INCREMENT=17 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='叫号队列表';

-- ---------------------------- tbl_cart ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_cart` (
  `id` int NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL DEFAULT '' COMMENT '所属店铺',
  `Name` varchar(100) DEFAULT NULL,
  `Price` double DEFAULT '0',
  `Qty` int DEFAULT '0',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='购物车';

-- ---------------------------- tbl_cashiers ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_cashiers` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `employee_no` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '工号',
  `name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '姓名',
  `phone` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '手机号',
  `password_hash` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '密码哈希',
  `return_password_hash` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '收银退菜密码哈希（NULL=未设置）',
  `role` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '收银员' COMMENT '角色：收银员/店长/管理员',
  `parttime` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否兼职收银',
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '所属门店编号',
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '正常' COMMENT '正常/停用',
  `last_login_at` datetime DEFAULT NULL COMMENT '最后登录时间',
  `fail_count` int NOT NULL DEFAULT '0' COMMENT '连续登录失败次数',
  `locked_until` datetime DEFAULT NULL COMMENT '锁定截止时间',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `last_login` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '最近登录',
  `permissions` text COLLATE utf8mb4_unicode_ci COMMENT '权限JSON',
  `token` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '登录令牌',
  `token_expires_at` datetime DEFAULT NULL COMMENT '令牌过期时间',
  `must_change_password` tinyint(1) NOT NULL DEFAULT '0' COMMENT '首次登录必须修改密码',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_employee_no` (`employee_no`),
  KEY `idx_shop_code` (`shop_code`),
  KEY `idx_role` (`role`)
) ENGINE=InnoDB AUTO_INCREMENT=16 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='收银员表';

-- ---------------------------- schema_migrations ----------------------------
CREATE TABLE IF NOT EXISTS `schema_migrations` (
  `filename` varchar(191) NOT NULL,
  `sha256` char(64) NOT NULL DEFAULT '',
  `size` bigint unsigned NOT NULL DEFAULT 0,
  `kind` varchar(16) NOT NULL DEFAULT 'migration',
  `applied_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`filename`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='离线包显式迁移/校验和';

-- ---------------------------- tbl_combo_groups ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_combo_groups` (
  `id` int NOT NULL AUTO_INCREMENT,
  `combo_id` int NOT NULL,
  `name` varchar(50) NOT NULL COMMENT '组名：锅底/荤菜/饮品…',
  `pick_count` int NOT NULL DEFAULT '1' COMMENT '选几份，0=可不选',
  `required` tinyint NOT NULL DEFAULT '1' COMMENT '1必选 0选做',
  `sort` int NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_combo` (`combo_id`)
) ENGINE=InnoDB AUTO_INCREMENT=20 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='套餐分组';

-- ---------------------------- tbl_combo_items ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_combo_items` (
  `id` int NOT NULL AUTO_INCREMENT,
  `group_id` int NOT NULL,
  `product_id` int NOT NULL,
  `product_name` varchar(100) NOT NULL DEFAULT '' COMMENT '冗余名称',
  `product_price` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '冗余单点价',
  `extra_price` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '该菜品在套餐内加价',
  `sort` int NOT NULL DEFAULT '0',
  PRIMARY KEY (`id`),
  KEY `idx_group` (`group_id`)
) ENGINE=InnoDB AUTO_INCREMENT=43 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='套餐分组菜品';

-- ---------------------------- tbl_combos ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_combos` (
  `id` int NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(20) NOT NULL DEFAULT '' COMMENT '店铺',
  `name` varchar(100) NOT NULL COMMENT '套餐名称',
  `price` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '套餐价',
  `time_type` varchar(10) NOT NULL DEFAULT '全天' COMMENT '全天/时段',
  `time_desc` varchar(100) DEFAULT '' COMMENT '时段描述，如 周一至周五 11:00-14:00',
  `status` varchar(10) NOT NULL DEFAULT '在用' COMMENT '在用/停用',
  `sort` int NOT NULL DEFAULT '0',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_shop` (`shop_code`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='套餐';

-- ---------------------------- tbl_credits ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_credits` (
  `Id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `OrderNo` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '挂账单号',
  `CustomerName` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '客户名称（个人/企业）',
  `event_desc` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '事由，如 生日宴 3 桌',
  `ContactName` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '联系人',
  `ContactPhone` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '联系电话',
  `Amount` decimal(10,2) NOT NULL COMMENT '挂账金额',
  `PaidAmount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '已结清金额',
  `CreditTime` datetime NOT NULL COMMENT '挂账时间',
  `DueDate` date NOT NULL COMMENT '约定结清日期',
  `Status` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '未结清' COMMENT '未结清/部分结清/已结清',
  `remark` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '备注',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `settled_at` datetime DEFAULT NULL COMMENT '结清时间',
  PRIMARY KEY (`Id`),
  UNIQUE KEY `uk_order_no` (`OrderNo`),
  KEY `idx_status` (`Status`),
  KEY `idx_due_date` (`DueDate`)
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='挂账表';

-- ---------------------------- tbl_deposits ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_deposits` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `order_no` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '订金单号',
  `customer_name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '客户姓名',
  `event_type` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '事由，如 婚宴/公司年会/生日宴',
  `phone` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '联系电话',
  `reserve_time` datetime NOT NULL COMMENT '预订时间',
  `table_count` int NOT NULL DEFAULT '0' COMMENT '桌数',
  `people_count` int NOT NULL DEFAULT '0' COMMENT '人数',
  `amount` decimal(10,2) NOT NULL COMMENT '订金金额',
  `pay_method` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '支付方式：微信/现金/银行卡',
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '待核销' COMMENT '待核销/已核销/已退',
  `remark` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '备注',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `verified_at` datetime DEFAULT NULL COMMENT '核销时间',
  `refunded_at` datetime DEFAULT NULL COMMENT '退款时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order_no` (`order_no`),
  KEY `idx_status` (`status`),
  KEY `idx_reserve_time` (`reserve_time`)
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='订金表';

-- ---------------------------- tbl_device_binds ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_device_binds` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `machine_code` varchar(64) NOT NULL COMMENT '设备机器码(安装指纹哈希)',
  `shop_code` varchar(30) NOT NULL COMMENT '绑定的店铺',
  `terminal_no` varchar(10) NOT NULL DEFAULT '01' COMMENT '收银台号',
  `bind_code` varchar(16) NOT NULL DEFAULT '' COMMENT '使用的绑定码',
  `device_name` varchar(50) NOT NULL DEFAULT '' COMMENT '设备备注名',
  `bound_at` datetime NOT NULL,
  `unbound_at` datetime DEFAULT NULL,
  `status` varchar(20) NOT NULL DEFAULT '正常' COMMENT '正常/已解绑',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_machine` (`machine_code`),
  KEY `idx_shop` (`shop_code`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='收银机与店铺绑定关系(保留换绑历史)';

-- ---------------------------- tbl_goods ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_goods` (
  `id` int NOT NULL AUTO_INCREMENT,
  `Name` varchar(100) DEFAULT NULL,
  `Price` double DEFAULT '0',
  `Category` varchar(100) DEFAULT NULL,
  `ImagePath` varchar(500) DEFAULT NULL,
  `shop_code` varchar(30) NOT NULL DEFAULT '' COMMENT '所属店铺',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='商品';

-- ---------------------------- tbl_goods_addon ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_goods_addon` (
  `id` int NOT NULL AUTO_INCREMENT,
  `store_id` int DEFAULT '1' COMMENT '门店ID',
  `group_name` varchar(100) DEFAULT NULL COMMENT '加料分组名称',
  `name` varchar(100) NOT NULL COMMENT '加料名称',
  `name_en` varchar(100) DEFAULT NULL COMMENT '英文名',
  `price` decimal(10,2) DEFAULT '0.00' COMMENT '加料价格',
  `sort` int DEFAULT '0' COMMENT '排序',
  `status` tinyint DEFAULT '1' COMMENT '状态',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_store_id` (`store_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='加料';

-- ---------------------------- tbl_goods_category ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_goods_category` (
  `id` int NOT NULL AUTO_INCREMENT,
  `store_id` int DEFAULT '1' COMMENT '门店ID',
  `name` varchar(100) NOT NULL COMMENT '分类名称',
  `name_en` varchar(100) DEFAULT NULL COMMENT '分类英文名',
  `sort` int DEFAULT '0' COMMENT '排序',
  `status` tinyint DEFAULT '1' COMMENT '状态 1上架 0下架',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_store_id` (`store_id`),
  KEY `idx_sort` (`sort`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='菜品分类';

-- ---------------------------- tbl_goods_combo ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_goods_combo` (
  `id` int NOT NULL AUTO_INCREMENT,
  `store_id` int DEFAULT '1' COMMENT '门店ID',
  `category_id` int DEFAULT NULL COMMENT '分类ID',
  `name` varchar(100) NOT NULL COMMENT '套餐名称',
  `name_en` varchar(100) DEFAULT NULL COMMENT '英文名',
  `price` decimal(10,2) DEFAULT '0.00' COMMENT '套餐价',
  `original_price` decimal(10,2) DEFAULT '0.00' COMMENT '原价（划线价）',
  `image` varchar(500) DEFAULT NULL COMMENT '图片',
  `description` varchar(500) DEFAULT NULL COMMENT '描述',
  `items` json DEFAULT NULL COMMENT '套餐菜品JSON: [{goods_id, name, qty, price}]',
  `sort` int DEFAULT '0' COMMENT '排序',
  `status` tinyint DEFAULT '1' COMMENT '状态 1上架 0下架',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_store_id` (`store_id`),
  KEY `idx_category_id` (`category_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='套餐';

-- ---------------------------- tbl_goods_spec_group ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_goods_spec_group` (
  `id` int NOT NULL AUTO_INCREMENT,
  `store_id` int DEFAULT '1' COMMENT '门店ID',
  `shop_code` varchar(30) NOT NULL DEFAULT '',
  `name` varchar(100) NOT NULL COMMENT '规格组名称（如：规格、温度、甜度）',
  `type` tinyint DEFAULT '1' COMMENT '选择类型 1单选 2多选',
  `required` tinyint DEFAULT '0' COMMENT '是否必选 1是 0否',
  `sort` int DEFAULT '0' COMMENT '排序',
  `status` tinyint DEFAULT '1' COMMENT '状态',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `relate_note` varchar(100) DEFAULT NULL,
  `in_sku` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1=参与SKU组合（仅单选组可参与）',
  `min_sel` int NOT NULL DEFAULT '0' COMMENT '最少选择数，0=不限制',
  `max_sel` int NOT NULL DEFAULT '0' COMMENT '最多选择数，0=不限制',
  PRIMARY KEY (`id`),
  KEY `idx_store_id` (`store_id`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='规格组';

-- ---------------------------- tbl_goods_spec_item ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_goods_spec_item` (
  `id` int NOT NULL AUTO_INCREMENT,
  `group_id` int NOT NULL COMMENT '规格组ID',
  `name` varchar(100) NOT NULL COMMENT '规格项名称（如：大、中、小）',
  `name_en` varchar(100) DEFAULT NULL COMMENT '英文名',
  `image` varchar(255) DEFAULT NULL COMMENT '规格项图片相对路径',
  `is_default` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1=默认选中项',
  `price_diff` decimal(10,2) DEFAULT '0.00' COMMENT '加价金额',
  `sort` int DEFAULT '0' COMMENT '排序',
  `status` tinyint DEFAULT '1' COMMENT '状态',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_group_id` (`group_id`)
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='规格项';

-- ---------------------------- tbl_group_coupons ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_group_coupons` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `platform` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '平台：美团/抖音/饿了么/快手',
  `coupon_name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '券名称，如 双人套餐 5 折券',
  `coupon_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '券码',
  `deduct_amount` decimal(10,2) NOT NULL COMMENT '可抵扣金额',
  `valid_from` date DEFAULT NULL COMMENT '有效期起',
  `valid_to` date DEFAULT NULL COMMENT '有效期止',
  `apply_store` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT '全部门店通用' COMMENT '适用门店',
  `platform_subsidy` decimal(10,2) DEFAULT '0.00' COMMENT '平台补贴金额',
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '未使用' COMMENT '未使用/已核销',
  `cashier` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '收银员',
  `verified_at` datetime DEFAULT NULL COMMENT '核销时间',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_coupon_code` (`coupon_code`),
  KEY `idx_status` (`status`),
  KEY `idx_platform` (`platform`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='团购券核销表';

-- ---------------------------- tbl_kds_devices ----------------------------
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

-- ---------------------------- tbl_kds_tickets ----------------------------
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
  `last_return_qty` int NOT NULL DEFAULT '0' COMMENT '最近一次退菜数量',
  `return_reason` varchar(200) NOT NULL DEFAULT '' COMMENT '最近一次退菜原因',
  `return_at` datetime DEFAULT NULL COMMENT '最近一次退菜时间',
  `return_notified` tinyint NOT NULL DEFAULT '0',
  `order_time` datetime DEFAULT NULL,
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_item` (`item_id`),
  KEY `idx_shop_state` (`shop_code`,`state`),
  KEY `idx_order` (`order_id`)
) ENGINE=InnoDB AUTO_INCREMENT=24 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='KDS 菜品票行';

-- ---------------------------- tbl_marketing_campaign ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_marketing_campaign` (
  `id` int NOT NULL AUTO_INCREMENT,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='营销活动';

-- ---------------------------- tbl_member_coupons ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_member_coupons` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `member_id` int unsigned NOT NULL COMMENT '会员ID',
  `promo_id` int unsigned NOT NULL DEFAULT '0',
  `title` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '券名（新人券/生日专属券/自定义）',
  `amount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '抵扣金额',
  `min_consume` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '满减门槛（0=无门槛）',
  `source` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '手动' COMMENT '来源：新人/生日/手动',
  `status` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '待用' COMMENT '待用/已用/已过期',
  `expire_at` date DEFAULT NULL COMMENT '有效期止',
  `used_at` datetime DEFAULT NULL,
  `used_order_no` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_member` (`member_id`,`status`),
  KEY `idx_shop` (`shop_code`),
  KEY `idx_promo` (`shop_code`,`promo_id`)
) ENGINE=InnoDB AUTO_INCREMENT=28 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='会员卡券';

-- ---------------------------- tbl_member_level ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_member_level` (
  `id` int NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL DEFAULT '',
  `store_id` int DEFAULT '1' COMMENT '门店ID',
  `name` varchar(50) NOT NULL COMMENT '等级名称（如：普通会员、银卡、金卡、铂金）',
  `badge_color` varchar(20) NOT NULL DEFAULT '#6b7280',
  `level` int DEFAULT '1' COMMENT '等级数值（越大等级越高）',
  `discount` decimal(5,2) DEFAULT '100.00' COMMENT '折扣百分比（100=不打折，90=9折）',
  `upgrade_type` varchar(20) NOT NULL DEFAULT '累计充值',
  `upgrade_threshold` decimal(10,2) DEFAULT '0.00' COMMENT '升级所需累计消费金额',
  `benefits` varchar(255) NOT NULL DEFAULT '',
  `recharge_gift` decimal(10,2) DEFAULT '0.00' COMMENT '充值赠送比例（如充100送10=10）',
  `points_rate` int DEFAULT '1' COMMENT '积分倍率（消费1元得N积分）',
  `auto_demote` tinyint NOT NULL DEFAULT '0',
  `description` varchar(255) DEFAULT NULL COMMENT '权益描述',
  `sort` int DEFAULT '0' COMMENT '排序',
  `status` tinyint DEFAULT '1' COMMENT '状态',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_store_id` (`store_id`),
  KEY `idx_level` (`level`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='会员等级';

-- ---------------------------- tbl_member_logs ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_member_logs` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `member_id` int unsigned NOT NULL COMMENT '会员ID',
  `type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '类型：消费/储值/积分兑换',
  `title` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '标题，如：堂食·8号桌',
  `amount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '金额（储值为正，消费为负）',
  `principal_amount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '充值本金',
  `gift_amount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '充值赠送金额',
  `promotion_id` int NOT NULL DEFAULT '0' COMMENT '储值赠送活动 id',
  `promotion_name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '活动名称快照',
  `client_action_id` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '充值幂等键（NULL=非充值流水）',
  `balance_before` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '充值前余额',
  `balance_after` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '充值后余额',
  `operator_no` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '操作人工号',
  `operator_name` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '操作人姓名',
  `pay_method` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '支付方式',
  `points_change` int DEFAULT '0' COMMENT '积分变动',
  `status` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT '已完成' COMMENT '状态',
  `remark` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '备注',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_member_client_action` (`member_id`,`client_action_id`),
  KEY `idx_member_id` (`member_id`)
) ENGINE=InnoDB AUTO_INCREMENT=31 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='会员消费记录表';

-- ---------------------------- tbl_members ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_members` (
  `id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `card_no` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '卡号',
  `name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '姓名',
  `gender` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '保密',
  `birthday` date DEFAULT NULL,
  `recommender` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `phone` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '手机号',
  `level` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '普通' COMMENT '等级：普通/白银/黄金/铂金',
  `balance` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '储值余额',
  `gift_balance` decimal(10,2) NOT NULL DEFAULT '0.00',
  `recharge_total` decimal(10,2) NOT NULL DEFAULT '0.00',
  `gift_total` decimal(10,2) NOT NULL DEFAULT '0.00',
  `points` int NOT NULL DEFAULT '0' COMMENT '可用积分',
  `total_consume` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '累计消费',
  `consume_count` int NOT NULL DEFAULT '0' COMMENT '消费次数',
  `card_count` int NOT NULL DEFAULT '0' COMMENT '持有卡券数量',
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '正常',
  `sync_dining` tinyint NOT NULL DEFAULT '1',
  `joined_at` date DEFAULT NULL COMMENT '入会日期',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_card_no` (`card_no`),
  KEY `idx_phone` (`phone`),
  KEY `idx_level` (`level`)
) ENGINE=InnoDB AUTO_INCREMENT=22 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='会员表';

-- ---------------------------- tbl_op_logs ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_op_logs` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `operator_no` varchar(30) NOT NULL DEFAULT '' COMMENT '操作人工号',
  `operator_name` varchar(40) NOT NULL DEFAULT '' COMMENT '操作人姓名',
  `action` varchar(40) NOT NULL DEFAULT '' COMMENT '操作',
  `target` varchar(80) NOT NULL DEFAULT '' COMMENT '对象',
  `detail` varchar(255) NOT NULL DEFAULT '' COMMENT '详情',
  `level` varchar(10) NOT NULL DEFAULT '' COMMENT 'danger/warn',
  `device` varchar(40) NOT NULL DEFAULT '' COMMENT '设备/收银台',
  `ip` varchar(45) NOT NULL DEFAULT '' COMMENT '来源IP',
  `created_at` datetime NOT NULL COMMENT '操作时间',
  PRIMARY KEY (`id`),
  KEY `idx_created` (`created_at`),
  KEY `idx_operator` (`operator_no`)
) ENGINE=InnoDB AUTO_INCREMENT=786 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='员工管理操作日志';

-- ---------------------------- tbl_oplog_daily ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_oplog_daily` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `stat_date` date NOT NULL COMMENT '统计日期',
  `shop_code` varchar(20) NOT NULL DEFAULT '' COMMENT '员工所属门店，系统日志为空',
  `role` varchar(30) NOT NULL DEFAULT '' COMMENT '角色（汇总时按员工表映射）',
  `log_count` int NOT NULL DEFAULT '0' COMMENT '日志条数',
  `important_count` int NOT NULL DEFAULT '0' COMMENT '重要/敏感条数(level<>'''')',
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_date_shop_role` (`stat_date`,`shop_code`,`role`),
  KEY `idx_date` (`stat_date`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='操作日志按日汇总(夜间任务生成)';

-- ---------------------------- tbl_oplogs_archive ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_oplogs_archive` (
  `id` bigint NOT NULL AUTO_INCREMENT,
  `operator_no` varchar(30) NOT NULL DEFAULT '' COMMENT '操作人工号',
  `operator_name` varchar(40) NOT NULL DEFAULT '' COMMENT '操作人姓名',
  `action` varchar(40) NOT NULL DEFAULT '' COMMENT '操作',
  `target` varchar(80) NOT NULL DEFAULT '' COMMENT '对象',
  `detail` varchar(255) NOT NULL DEFAULT '' COMMENT '详情',
  `level` varchar(10) NOT NULL DEFAULT '' COMMENT 'danger/warn',
  `device` varchar(40) NOT NULL DEFAULT '' COMMENT '设备/收银台',
  `ip` varchar(45) NOT NULL DEFAULT '' COMMENT '来源IP',
  `created_at` datetime NOT NULL COMMENT '操作时间',
  PRIMARY KEY (`id`),
  KEY `idx_created` (`created_at`),
  KEY `idx_operator` (`operator_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='员工管理操作日志';

-- ---------------------------- tbl_order_cancel_audits ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_order_cancel_audits` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL DEFAULT '' COMMENT '所属门店',
  `cancel_batch_id` varchar(40) NOT NULL DEFAULT '' COMMENT '一次撤单操作批次 ID（并台组共享）',
  `order_id` int NOT NULL DEFAULT '0' COMMENT '被撤订单 tbl_orders.Id',
  `order_no` varchar(100) NOT NULL DEFAULT '' COMMENT '订单号',
  `order_mode` varchar(10) NOT NULL DEFAULT 'quick' COMMENT 'quick=直接点餐 / table=桌台',
  `table_id` int unsigned NOT NULL DEFAULT '0' COMMENT '桌台 ID，可为 0',
  `table_no` varchar(100) NOT NULL DEFAULT '' COMMENT '桌号，可为空',
  `operator_no` varchar(50) NOT NULL DEFAULT '' COMMENT '实际操作员工工号',
  `operator_name` varchar(50) NOT NULL DEFAULT '' COMMENT '操作员工姓名',
  `operator_role` varchar(20) NOT NULL DEFAULT '' COMMENT '操作员工角色',
  `device` varchar(40) NOT NULL DEFAULT '' COMMENT '收银机/点餐宝等来源',
  `reason` varchar(100) NOT NULL DEFAULT '' COMMENT '用户填写的撤单原因',
  `items_snapshot` text COMMENT '撤单前有效菜品 JSON 快照',
  `item_count` int NOT NULL DEFAULT '0' COMMENT '有效菜品项数',
  `total_amount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '撤单前订单金额',
  `password_required` tinyint(1) NOT NULL DEFAULT '0' COMMENT '本次是否要求密码',
  `password_verified` tinyint(1) NOT NULL DEFAULT '0' COMMENT '本次是否通过密码校验',
  `client_action_id` varchar(64) NOT NULL DEFAULT '' COMMENT '幂等键',
  `canceled_at` datetime NOT NULL COMMENT '撤单时间',
  `request_ip` varchar(45) NOT NULL DEFAULT '' COMMENT '请求来源 IP（内网溯源）',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_batch_order` (`shop_code`,`cancel_batch_id`,`order_id`),
  KEY `idx_shop_time` (`shop_code`,`canceled_at`),
  KEY `idx_shop_order` (`shop_code`,`order_id`),
  KEY `idx_shop_operator` (`shop_code`,`operator_no`,`canceled_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='撤单/撤台结构化审计记录';

-- ---------------------------- tbl_order_items ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_order_items` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL DEFAULT '' COMMENT '所属店铺',
  `order_id` int unsigned NOT NULL COMMENT '订单ID',
  `product_id` int unsigned NOT NULL COMMENT '菜品ID',
  `product_name` varchar(100) NOT NULL COMMENT '菜品名称',
  `price` decimal(10,2) NOT NULL COMMENT '单价',
  `qty` int NOT NULL DEFAULT '1' COMMENT '数量',
  `spec` varchar(100) NOT NULL DEFAULT '' COMMENT '做法/口味备注',
  `combo_id` int unsigned NOT NULL DEFAULT '0' COMMENT '所属套餐 tbl_combos.id，0=单品',
  `sku_id` int unsigned NOT NULL DEFAULT '0' COMMENT 'SKU tbl_product_sku.id，0=非SKU计价',
  `sku_name` varchar(100) NOT NULL DEFAULT '' COMMENT 'SKU组合名快照',
  `spec_item_ids` varchar(200) NOT NULL DEFAULT '' COMMENT '规格项ID快照，逗号分隔',
  `addon_item_ids` varchar(200) NOT NULL DEFAULT '' COMMENT '加料项ID快照，逗号分隔',
  `served_qty` int NOT NULL DEFAULT '0' COMMENT '已上份数',
  `return_qty` int NOT NULL DEFAULT '0',
  `refunded_qty` int NOT NULL DEFAULT '0' COMMENT '已退款数量（结账后部分/整单退款累计）',
  `item_note` varchar(200) NOT NULL DEFAULT '' COMMENT '顾客菜品备注（独立字段，不拼 spec）',
  PRIMARY KEY (`id`),
  KEY `idx_order_id` (`order_id`),
  KEY `idx_product_id` (`product_id`)
) ENGINE=InnoDB AUTO_INCREMENT=111 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='订单明细表';

-- ---------------------------- tbl_order_keys ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_order_keys` (
  `order_id` int NOT NULL,
  `order_key` varchar(32) NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`order_id`),
  UNIQUE KEY `uk_key` (`order_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='顾客点餐订单支付凭据（匿名支付须持此凭据）';

-- ---------------------------- tbl_order_payment ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_order_payment` (
  `id` int NOT NULL AUTO_INCREMENT,
  `store_id` int DEFAULT '1' COMMENT '门店ID',
  `order_id` int NOT NULL COMMENT '订单ID',
  `order_no` varchar(50) DEFAULT NULL COMMENT '订单号',
  `method` varchar(30) NOT NULL COMMENT '支付方式: cash现金 scan扫码 member会员余额 card银行卡 coupon优惠券',
  `amount` decimal(10,2) NOT NULL COMMENT '支付金额',
  `transaction_no` varchar(100) DEFAULT NULL COMMENT '第三方交易号',
  `status` varchar(20) DEFAULT 'success' COMMENT '状态: pending待支付 success成功 failed失败 refunded已退款',
  `operator_id` int DEFAULT NULL COMMENT '操作员ID',
  `operator_name` varchar(50) DEFAULT NULL COMMENT '操作员姓名',
  `remark` varchar(255) DEFAULT NULL COMMENT '备注',
  `paid_at` datetime DEFAULT NULL COMMENT '支付时间',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `shop_code` varchar(30) NOT NULL DEFAULT '' COMMENT '店铺编码',
  `pay_seq` int NOT NULL DEFAULT '0' COMMENT '本单第几笔收款',
  `payer_seq` int NOT NULL DEFAULT '0' COMMENT '分摊条目序号',
  `payer_name` varchar(50) NOT NULL DEFAULT '' COMMENT '付款人',
  `share_amount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '该分摊条目应收份额',
  `aa_plan_total` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT 'AA 分摊计划合计（前端上报，用于识别「还有几位未收」）',
  `member_id` int NOT NULL DEFAULT '0' COMMENT '会员ID',
  `member_name` varchar(50) NOT NULL DEFAULT '' COMMENT '会员姓名',
  `balance_used` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '本笔会员余额抵扣',
  `change_amount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '本笔找零',
  `tendered_amount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '本笔顾客实付/交付金额（净收款+找零）',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order_payseq` (`order_id`,`pay_seq`),
  KEY `idx_order_id` (`order_id`),
  KEY `idx_order_no` (`order_no`),
  KEY `idx_method` (`method`),
  KEY `idx_paid_at` (`paid_at`),
  KEY `idx_shop_order` (`shop_code`,`order_id`)
) ENGINE=InnoDB AUTO_INCREMENT=51 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='订单支付记录';

-- ---------------------------- tbl_order_refunds ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_order_refunds` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL DEFAULT '',
  `order_id` int NOT NULL DEFAULT '0',
  `order_no` varchar(100) NOT NULL DEFAULT '',
  `amount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '退款金额=实收',
  `refund_type` varchar(10) NOT NULL DEFAULT 'full' COMMENT 'full整单/partial部分',
  `items_json` text COMMENT '退款明细快照 JSON',
  `reason` varchar(20) NOT NULL DEFAULT '' COMMENT '顾客取消/上错菜/菜品问题/其它',
  `reason_text` varchar(200) NOT NULL DEFAULT '' COMMENT '其它原因说明',
  `fund_mode` varchar(10) NOT NULL DEFAULT 'origin' COMMENT 'origin原路/cash退现金/balance转储值',
  `remark` varchar(200) NOT NULL DEFAULT '',
  `status` varchar(10) NOT NULL DEFAULT '待审批' COMMENT '待审批/已退款/已驳回',
  `requested_no` varchar(30) NOT NULL DEFAULT '',
  `requested_name` varchar(40) NOT NULL DEFAULT '',
  `requested_at` datetime DEFAULT NULL,
  `approved_no` varchar(30) NOT NULL DEFAULT '',
  `approved_name` varchar(40) NOT NULL DEFAULT '',
  `approved_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_shop` (`shop_code`),
  KEY `idx_order` (`order_id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='订单退单/审批记录';

-- ---------------------------- tbl_order_refund_items ----------------------------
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

-- ---------------------------- tbl_orders ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_orders` (
  `Id` int NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL DEFAULT '' COMMENT '所属店铺',
  `OrderNo` varchar(100) DEFAULT NULL,
  `TableNo` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci DEFAULT NULL COMMENT '桌号',
  `ReservationId` int NOT NULL DEFAULT '0' COMMENT '关联预订单 id（0=非预约开台）',
  `ReservationDeposit` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '预约订金（开台时继承，仅计一次）',
  `People` tinyint DEFAULT '0' COMMENT '就餐人数',
  `Status` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci DEFAULT NULL COMMENT '订单状态',
  `merged_into_id` int unsigned NOT NULL DEFAULT '0' COMMENT '并入的主订单 Id（0=独立单）',
  `Time` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci DEFAULT NULL COMMENT '下单时间',
  `Cashier` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci DEFAULT NULL COMMENT '收银员',
  `Waiter` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci DEFAULT NULL COMMENT '服务员',
  `Amount` double DEFAULT '0' COMMENT '实付金额',
  `Subtotal` double DEFAULT '0' COMMENT '小计（菜品合计）',
  `Discount` double DEFAULT '0' COMMENT '优惠 / 折扣金额',
  `ItemCount` tinyint DEFAULT '0' COMMENT '菜品种类数',
  `QtyCount` tinyint DEFAULT '0' COMMENT '菜品总份数',
  `Dishes` text CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci COMMENT '菜品明细',
  `Remark` varchar(200) NOT NULL DEFAULT '' COMMENT '整单备注',
  `PayMethod` varchar(20) NOT NULL DEFAULT '' COMMENT '支付方式',
  `MemberId` int NOT NULL DEFAULT '0' COMMENT '会员ID',
  `MemberName` varchar(50) NOT NULL DEFAULT '' COMMENT '会员姓名',
  `BalanceUsed` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '会员余额抵扣',
  `ReceivedAmount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '实收现金/扫码金额',
  `ChangeAmount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '找零',
  `TenderedAmount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '顾客实付/交付金额（净收款+找零）',
  `ServiceFee` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '服务费金额',
  `ServiceRate` decimal(6,2) NOT NULL DEFAULT '0.00' COMMENT '服务费率%或人头单价',
  `ServiceMode` varchar(10) NOT NULL DEFAULT '' COMMENT '服务费模式：比例/人头/固定',
  `TaxAmount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '其中税额（价内拆分）',
  `PromoId` int NOT NULL DEFAULT '0' COMMENT '本单生效的优惠活动 id',
  `PromoName` varchar(50) NOT NULL DEFAULT '' COMMENT '本单生效的优惠活动名称',
  `PromoAmount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '本单活动让利额（正数）',
  `MemberDiscount` decimal(10,2) NOT NULL DEFAULT '0.00',
  `MemberLevel` varchar(20) NOT NULL DEFAULT '',
  `CouponId` int NOT NULL DEFAULT '0',
  `CouponName` varchar(50) NOT NULL DEFAULT '',
  `CouponDiscount` decimal(10,2) NOT NULL DEFAULT '0.00',
  `HoldFlag` tinyint NOT NULL DEFAULT '0' COMMENT '1=挂单',
  `HoldNo` varchar(20) NOT NULL DEFAULT '' COMMENT '挂单号 G-xxx',
  `HoldReason` varchar(20) NOT NULL DEFAULT '',
  `HoldNote` varchar(200) NOT NULL DEFAULT '',
  `HoldReminderAt` datetime DEFAULT NULL COMMENT '稍后提醒时间',
  `RefundAmount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '退款金额',
  `RefundAt` datetime DEFAULT NULL,
  KEY `idx_merge_group` (`shop_code`,`merged_into_id`),
  KEY `idx_shop_reservation` (`shop_code`,`ReservationId`),
  PRIMARY KEY (`Id`)
) ENGINE=InnoDB AUTO_INCREMENT=52 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='订单';

-- ---------------------------- tbl_orders_tongji ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_orders_tongji` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL DEFAULT '' COMMENT '所属店铺',
  `order_no` varchar(50) NOT NULL COMMENT '订单号',
  `table_no` varchar(20) DEFAULT NULL COMMENT '桌台号',
  `status` varchar(20) NOT NULL DEFAULT '已完成' COMMENT '状态：已完成/已退款/挂单',
  `pay_method` varchar(30) DEFAULT NULL COMMENT 'scan/cash/card/member/group',
  `subtotal` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '菜品小计',
  `discount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '优惠金额',
  `total_amount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '实收金额',
  `people` int DEFAULT '0' COMMENT '人数',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order_no` (`order_no`),
  KEY `idx_created_at` (`created_at`),
  KEY `idx_status` (`status`),
  KEY `idx_pay_method` (`pay_method`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='订单统计表';

-- ---------------------------- tbl_payment_methods ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_payment_methods` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '支付方式名称',
  `display_name` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '自定义显示名（仅影响收银台文案）',
  `type` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '线上收单/现金/会员储值/第三方券/应收挂账/内部结算',
  `count_in_cash` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否计入交班现金',
  `open_to_customer` tinyint(1) NOT NULL DEFAULT '1' COMMENT '是否对顾客开放',
  `is_custom` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否自定义',
  `enabled` tinyint(1) NOT NULL DEFAULT '1' COMMENT '是否启用',
  `sort_order` int NOT NULL DEFAULT '0' COMMENT '排序',
  `remark` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '说明',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='支付方式表';

-- ---------------------------- tbl_perms ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_perms` (
  `id` int NOT NULL AUTO_INCREMENT,
  `perm_key` varchar(50) NOT NULL COMMENT '权限标识',
  `name` varchar(80) NOT NULL COMMENT '权限名称',
  `group_label` varchar(40) NOT NULL COMMENT '所属分组',
  `description` varchar(120) DEFAULT '' COMMENT '说明',
  `is_sensitive` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否敏感权限',
  `sort_order` int NOT NULL DEFAULT '0',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `perm_key` (`perm_key`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='权限清单';

-- ---------------------------- tbl_pickups ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_pickups` (
  `id` int NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL DEFAULT '' COMMENT '所属店铺',
  `pickup_no` varchar(10) NOT NULL DEFAULT '' COMMENT '取餐号 A-018',
  `prefix` char(1) NOT NULL DEFAULT 'A' COMMENT '号段 A堂食 B外带 C线上',
  `seq` int NOT NULL DEFAULT '0' COMMENT '当日号段序号',
  `order_id` int NOT NULL DEFAULT '0' COMMENT '关联订单ID 0=独立测试',
  `source` varchar(10) NOT NULL DEFAULT '堂食' COMMENT '来源 堂食/外带/线上',
  `table_no` varchar(20) NOT NULL DEFAULT '' COMMENT '收银点餐不关联桌台，字段为空',
  `status` varchar(10) NOT NULL DEFAULT '制作中' COMMENT '制作中/待叫号/已叫号/已取餐',
  `call_count` int NOT NULL DEFAULT '0' COMMENT '叫号次数',
  `cooked_at` datetime DEFAULT NULL COMMENT '出餐时间',
  `called_at` datetime DEFAULT NULL COMMENT '最近叫号时间',
  `served_at` datetime DEFAULT NULL COMMENT '取餐时间',
  `served_by` varchar(30) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by` varchar(30) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_shop_status` (`shop_code`,`status`),
  KEY `idx_shop_day` (`shop_code`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=66 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='叫号取餐队列';

-- ---------------------------- stall_printer_map ----------------------------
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

-- ---------------------------- stall_ticket_rules ----------------------------
CREATE TABLE IF NOT EXISTS `stall_ticket_rules` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL DEFAULT '',
  `stall_id` int unsigned NOT NULL,
  `doc_type` varchar(20) NOT NULL COMMENT 'make/refund_cancel/transfer_merge/rush',
  `copies` tinyint unsigned NOT NULL DEFAULT '1',
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_stall_doc` (`shop_code`,`stall_id`,`doc_type`),
  KEY `idx_shop_stall` (`shop_code`,`stall_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='档口按单据类型的独立打印开关与份数';

-- ---------------------------- kds_print_config ----------------------------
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

-- ---------------------------- kds_stage_route ----------------------------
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

-- ---------------------------- print_templates ----------------------------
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

-- ---------------------------- tbl_print_tasks ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_print_tasks` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(32) NOT NULL DEFAULT '' COMMENT '门店',
  `doc_type` varchar(20) NOT NULL DEFAULT 'kitchen' COMMENT 'kitchen/kds/test/qr/oplog/shift',
  `ref` varchar(64) NOT NULL DEFAULT '' COMMENT '订单号/票号/桌号，排查用',
  `event_id` varchar(40) NOT NULL DEFAULT '' COMMENT '事件ID（由 requestId 派生）',
  `target_key` varchar(40) NOT NULL DEFAULT '' COMMENT 'stall:<id> / printer:<id>',
  `ticket_type` varchar(20) NOT NULL DEFAULT '' COMMENT '单据类型 code',
  `stage` varchar(10) NOT NULL DEFAULT '' COMMENT 'KDS 阶段：order/prep/cook/serve/return',
  `stall_id` int unsigned NOT NULL DEFAULT '0' COMMENT '路由命中的档口 id',
  `template_id` int unsigned NOT NULL DEFAULT '0' COMMENT '打印模板 id',
  `template_name` varchar(50) NOT NULL DEFAULT '' COMMENT '模板名称快照',
  `config_source` varchar(30) NOT NULL DEFAULT '' COMMENT 'kds_stage/kds_fallback/stall_fallback',
  `task_key` varchar(160) DEFAULT NULL COMMENT '阶段任务幂等键（历史任务为 NULL）',
  `split_bucket` varchar(60) NOT NULL DEFAULT 'all' COMMENT '拆桶键',
  `route` varchar(10) NOT NULL DEFAULT 'net' COMMENT 'net=网口RAW直发; local=本机驱动',
  `printer_id` int unsigned NOT NULL DEFAULT '0' COMMENT '目标打印机ID',
  `target_ip` varchar(64) NOT NULL DEFAULT '' COMMENT '网口打印机IP',
  `target_port` smallint unsigned NOT NULL DEFAULT '9100',
  `local_name` varchar(120) NOT NULL DEFAULT '' COMMENT 'USB/本机打印机系统名',
  `target_agent_id` varchar(64) NOT NULL DEFAULT '' COMMENT 'local 任务的目标收银机机器码',
  `payload` mediumtext COMMENT 'escpos_raw=base64字节流(net) / receipt_json=结构化票面(local)',
  `payload_format` varchar(20) NOT NULL DEFAULT 'escpos_raw' COMMENT 'escpos_raw=RAW字节(net) / receipt_json=结构化票面(local, 类ReceiptDto)',
  `payload_version` smallint unsigned NOT NULL DEFAULT 1 COMMENT '载荷结构版本；agent 不支持的版本必须失败保留，禁止降级当文本打印（C27-06）',
  `exec_state` varchar(12) NOT NULL DEFAULT 'none' COMMENT 'none/intent/done/uncertain（agent 执行台账回报，C27-02；direct worker 写前意图见 C38-02）',
  `next_try_at` datetime DEFAULT NULL COMMENT '下次可重试时间（退避）',
  `resolution` varchar(12) NOT NULL DEFAULT '' COMMENT '人工处置结果：printed/not_printed（print-task-resolve，C29-02）',
  `resolved_by` varchar(64) NOT NULL DEFAULT '' COMMENT '处置人（操作员/机器码）',
  `resolved_at` datetime DEFAULT NULL COMMENT '处置时间',
  `copies` tinyint unsigned NOT NULL DEFAULT '1',
  `status` varchar(24) NOT NULL DEFAULT 'pending' COMMENT 'pending/claimed/done/failed/uncertain/expired/skipped_no_printer',
  `attempts` tinyint unsigned NOT NULL DEFAULT '0',
  `last_error` varchar(255) NOT NULL DEFAULT '' COMMENT '最近一次失败原因；失败分类写结构化前缀 error_code:<码>|<详情>（C38-05）',
  `claimed_by` varchar(64) NOT NULL DEFAULT '' COMMENT '领取任务的机器码',
  `claimed_at` datetime DEFAULT NULL,
  `lease_until` datetime DEFAULT NULL COMMENT '租约到期时间，过期可被重新认领',
  `created_at` datetime NOT NULL,
  `done_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_event_target` (`shop_code`,`event_id`,`target_key`,`ticket_type`,`split_bucket`),
  UNIQUE KEY `uk_shop_task_key` (`shop_code`,`task_key`),
  KEY `idx_shop_status` (`shop_code`,`status`,`id`),
  KEY `idx_shop_stage` (`shop_code`,`stage`,`id`),
  KEY `idx_lease` (`status`,`lease_until`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='打印任务队列';

-- ---------------------------- tbl_print_events（打印事件 Outbox，20261027_01） ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_print_events` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(32) NOT NULL DEFAULT '',
  `request_id` varchar(64) NOT NULL DEFAULT '' COMMENT '客户端幂等键',
  `event_id` varchar(40) NOT NULL DEFAULT '' COMMENT '服务端事件ID',
  `event_type` varchar(20) NOT NULL DEFAULT '',
  `source_code` varchar(10) NOT NULL DEFAULT 'unknown',
  `device` varchar(60) NOT NULL DEFAULT '' COMMENT '原始展示名',
  `biz_type` varchar(20) NOT NULL DEFAULT 'order' COMMENT 'order/recharge/storage/shift/reserve/none',
  `biz_no` varchar(64) NOT NULL DEFAULT '' COMMENT '非订单票的业务单据号',
  `order_id` int unsigned NOT NULL DEFAULT 0,
  `payload` text COMMENT '原始事件 JSON',
  `payload_hash` char(64) NOT NULL DEFAULT '' COMMENT '请求体 SHA-256，幂等冲突比对（I30-01/C33-05）',
  `plan_status` varchar(10) NOT NULL DEFAULT 'pending' COMMENT 'pending/claimed/planned/failed/skipped',
  `plan_attempts` tinyint unsigned NOT NULL DEFAULT 0 COMMENT '规划重试次数',
  `plan_lease_until` datetime DEFAULT NULL COMMENT '规划租约到期时间',
  `plan_error` varchar(255) NOT NULL DEFAULT '',
  `plan_summary` varchar(255) NOT NULL DEFAULT '' COMMENT '计数摘要：{"planned":3,"skipped":2}；明细见 tbl_print_plan_items（C27-01）',
  `created_at` datetime NOT NULL,
  `planned_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_request` (`shop_code`,`request_id`),
  KEY `idx_event` (`shop_code`,`event_id`) COMMENT 'print-plan 按 eventId 查询（I30-02；唯一性仍由 uk_request 保证）',
  KEY `idx_plan_status` (`plan_status`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='打印事件表（Outbox）';

-- ---------------------------- tbl_print_plan_items（规划逐目标台账，20261027_01，C27-01） ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_print_plan_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(32) NOT NULL DEFAULT '',
  `event_id` varchar(40) NOT NULL DEFAULT '',
  `target_key` varchar(40) NOT NULL DEFAULT '' COMMENT 'stall:<id> / printer:<id>',
  `ticket_type` varchar(20) NOT NULL DEFAULT '',
  `split_bucket` varchar(60) NOT NULL DEFAULT 'all',
  `decision` varchar(10) NOT NULL DEFAULT 'planned' COMMENT 'planned=已生成任务 / skipped=规则跳过',
  `skip_reason` varchar(40) NOT NULL DEFAULT '' COMMENT 'auto_print_off/stall_closed/no_printer/printer_disabled/source_filtered/no_target/zero_copies/set_menu_same',
  `printer_id` int unsigned NOT NULL DEFAULT 0,
  `route` varchar(10) NOT NULL DEFAULT '' COMMENT 'net/local',
  `copies` tinyint unsigned NOT NULL DEFAULT 1,
  `task_id` bigint unsigned NOT NULL DEFAULT 0 COMMENT 'decision=planned 时对应的任务ID',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_item` (`shop_code`,`event_id`,`target_key`,`ticket_type`,`split_bucket`),
  KEY `idx_event` (`shop_code`,`event_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='打印计划逐目标台账（含跳过原因）';

-- ---------------------------- tbl_print_worker_heartbeat（Outbox worker 心跳，20261027_01，C27-04/C28-02） ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_print_worker_heartbeat` (
  `shop_code` varchar(32) NOT NULL DEFAULT '' COMMENT '门店代码；全局行固定 _global_（C28-02）',
  `worker_id` varchar(64) NOT NULL DEFAULT '' COMMENT '主机名+pid',
  `last_beat_at` datetime NOT NULL,
  `last_batch_no` bigint unsigned NOT NULL DEFAULT 0,
  `processed_total` bigint unsigned NOT NULL DEFAULT 0,
  `version` varchar(20) NOT NULL DEFAULT '',
  PRIMARY KEY (`shop_code`,`worker_id`),
  KEY `idx_beat` (`last_beat_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='Outbox worker 心跳（全局一行 + 可选每店一行）';

-- ---------------------------- tbl_print_agent_heartbeat（收银端代理逐机心跳，20261027_04，C44-06） ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_print_agent_heartbeat` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(32) NOT NULL DEFAULT '',
  `machine_code` varchar(64) NOT NULL DEFAULT '' COMMENT '收银机机器码（= tbl_print_tasks.claimed_by）',
  `last_beat_at` datetime NOT NULL COMMENT '最近一次 poll 时间',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_machine` (`shop_code`,`machine_code`),
  KEY `idx_beat` (`last_beat_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='收银端打印代理逐机心跳（C44-06 离线回收依据）';

-- ---------------------------- tbl_client_actions（客户端动作业务幂等，20261027_03，C33-01/C37-04） ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_client_actions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(32) NOT NULL DEFAULT '',
  `client_action_id` varchar(64) NOT NULL DEFAULT '' COMMENT '端前缀_uuid：pos_/qr_/waiter_/kds_',
  `action_type` varchar(30) NOT NULL DEFAULT '' COMMENT 'table-order-submit/kds-flag',
  `payload_hash` char(64) NOT NULL DEFAULT '' COMMENT '请求体 SHA-256，冲突检测（三态判定：一致返快照/不一致 400 E_ACTION_CONFLICT）',
  `response_snapshot` text COMMENT '首次成功响应 JSON（最终 {success,message,data}，含 orderKey/pickupNo/orderId，C37-04），命中时原样返回',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_client_action` (`shop_code`,`client_action_id`),
  KEY `idx_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='客户端动作业务幂等表';

-- ---------------------------- tbl_printers ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_printers` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '打印机名称',
  `type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '类型：小票机/厨打机/标签机',
  `connection` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '连接方式：USB/网口/蓝牙',
  `address` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '地址（MAC/IP）',
  `local_name` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '对应的本机系统打印机名（USB 走系统驱动时用）',
  `bound_machine_code` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '绑定的收银机机器码（USB local 任务目标代理）',
  `paper_spec` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '纸张规格，如 80mm 热敏',
  `extra` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '附加信息，如刀切正常',
  `front_doc_types` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '前台小票机负责的单据：settle,guest,recharge,refund_cancel,storage,shift',
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '在线' COMMENT '在线/离线',
  `offline_minutes` int DEFAULT '0' COMMENT '离线分钟数',
  `status_detail` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '状态说明：脱机/缺纸/卡纸等',
  `is_default` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否默认打印机',
  `today_prints` int NOT NULL DEFAULT '0' COMMENT '今日打印张数',
  `prints_date` date DEFAULT NULL COMMENT 'today_prints 计数归属日（跨日自动归零）',
  `last_online_at` datetime DEFAULT NULL COMMENT '最近一次检测为在线的时刻',
  `last_check_at` datetime DEFAULT NULL COMMENT '最近一次检测时刻',
  `enabled` tinyint(1) NOT NULL DEFAULT '1' COMMENT '是否启用（1启用 0停用）',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_status` (`status`),
  KEY `idx_type` (`type`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='打印机表';

-- ---------------------------- tbl_product_categories ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_product_categories` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL,
  `name` varchar(50) NOT NULL,
  `sort` int NOT NULL DEFAULT '0',
  `created_at` datetime DEFAULT NULL,
  `status` tinyint(1) NOT NULL DEFAULT '1' COMMENT '1上架 0隐藏',
  `deleted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_name` (`shop_code`,`name`),
  KEY `idx_shop_status_deleted` (`shop_code`,`status`,`deleted_at`)
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='商品分类（收银端商品管理）';

-- ---------------------------- tbl_product_addon_group ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_product_addon_group` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `product_id` int unsigned NOT NULL COMMENT '菜品 tbl_products.id',
  `group_id` int unsigned NOT NULL COMMENT '加料组 tbl_addon_group.id',
  `sort` int NOT NULL DEFAULT '0' COMMENT '组内展示排序',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_product_group` (`shop_code`,`product_id`,`group_id`),
  KEY `idx_product` (`product_id`),
  KEY `idx_group` (`group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='菜品-加料组关系（按ID关联）';

-- ---------------------------- tbl_product_sku ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_product_sku` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `product_id` int unsigned NOT NULL COMMENT '菜品 tbl_products.id',
  `combo_key` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '参与SKU的规格项ID升序拼接，空=默认SKU',
  `spec_item_ids` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '组合含全部规格项ID，逗号分隔',
  `sku_name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '组合名快照（如 大份/大份+少糖）',
  `sku_code` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT 'SKU编码',
  `barcode` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '条码',
  `price` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '售价（按SKU定价时以此为准）',
  `member_price` decimal(10,2) DEFAULT NULL COMMENT '会员价（NULL=按等级折扣）',
  `stock_qty` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT 'SKU 库存',
  `use_stock` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1=启用SKU级库存管控',
  `status` tinyint(1) NOT NULL DEFAULT '1' COMMENT '1=上架 0=下架（售罄/停售不能下单）',
  `sort` int NOT NULL DEFAULT '0' COMMENT '排序',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_combo` (`shop_code`,`product_id`,`combo_key`),
  KEY `idx_product` (`product_id`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='菜品SKU组合（独立售价/库存/条码）';

-- ---------------------------- tbl_product_spec_group ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_product_spec_group` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `product_id` int unsigned NOT NULL COMMENT '菜品 tbl_products.id',
  `group_id` int unsigned NOT NULL COMMENT '规格组 tbl_goods_spec_group.id',
  `in_sku` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1=该组参与SKU组合（仅单选组可参与）',
  `sort` int NOT NULL DEFAULT '0' COMMENT '组内展示排序',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_product_group` (`shop_code`,`product_id`,`group_id`),
  KEY `idx_product` (`product_id`),
  KEY `idx_group` (`group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='菜品-规格组关系（按ID关联）';

-- ---------------------------- tbl_products ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_products` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `code` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '菜品编号(本店唯一,如D-0103)',
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '菜品名称',
  `image` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '菜品图片URL',
  `category` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '分类',
  `soldout` tinyint(1) NOT NULL DEFAULT '0' COMMENT '是否沽清（1沽清 0在售）',
  `tag` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '标签:招牌/新品',
  `spec` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '规格说明',
  `addons` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '关联加料组名，逗号分隔（兼容字段，新逻辑走 tbl_product_addon_group）',
  `price_mode` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'unit' COMMENT '定价模式 unit=统一价 sku=按SKU定价',
  `stall_id` int unsigned NOT NULL DEFAULT '0' COMMENT '后厨档口 tbl_stalls.id，0=未分配',
  `unit` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '份' COMMENT '计价单位:份/称重',
  `stock_qty` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '剩余份数',
  `soldout_at` datetime DEFAULT NULL COMMENT '沽清时间',
  `soldout_auto` tinyint(1) NOT NULL DEFAULT '0' COMMENT '1=库存耗尽自动估清，0=人工',
  `price` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '售价',
  `member_price` decimal(10,2) DEFAULT NULL COMMENT '会员价(NULL=按等级折扣)',
  `tax_rate` decimal(5,2) NOT NULL DEFAULT '6.00' COMMENT '商品税率%',
  `tax_name` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '餐饮服务费' COMMENT '税率方案名',
  `tax_type` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '价内含税' COMMENT '计税方式:价内含税/价外加税/固定金额',
  `member_discount` tinyint(1) NOT NULL DEFAULT '1' COMMENT '参与会员等级折扣',
  `promo_discount` tinyint(1) NOT NULL DEFAULT '1' COMMENT '参与优惠活动',
  `orig_price` decimal(10,2) DEFAULT NULL COMMENT '临时价原价',
  `sales` int NOT NULL DEFAULT '0' COMMENT '月售',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  `use_stock` tinyint(1) NOT NULL DEFAULT '0' COMMENT '启用库存',
  `alert_qty` decimal(10,2) NOT NULL DEFAULT '10.00' COMMENT '库存预警值',
  `avg_cost` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '平均加权进价',
  `description` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_code` (`shop_code`,`code`),
  KEY `idx_category` (`category`),
  KEY `idx_soldout` (`soldout`)
) ENGINE=InnoDB AUTO_INCREMENT=24 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='菜品表';

-- ---------------------------- tbl_promotions ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_promotions` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ptype` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `rule_json` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '{}',
  `date_start` date DEFAULT NULL,
  `date_end` date DEFAULT NULL,
  `time_start` varchar(5) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `time_end` varchar(5) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `week_days` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `scope` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '全店',
  `scope_type` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '全店' COMMENT '适用范围类型：全店/分类/菜品',
  `scope_values` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '适用范围值 JSON 数组',
  `member_only` tinyint NOT NULL DEFAULT '0',
  `no_member_stack` tinyint NOT NULL DEFAULT '0',
  `enabled` tinyint NOT NULL DEFAULT '1',
  `used_count` int NOT NULL DEFAULT '0',
  `used_month` int NOT NULL DEFAULT '0',
  `benefit_total` decimal(10,2) NOT NULL DEFAULT '0.00',
  `benefit_month` decimal(10,2) NOT NULL DEFAULT '0.00',
  `stat_month` varchar(7) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '月度统计所属月份 YYYY-MM',
  `sort_order` int NOT NULL DEFAULT '0',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_shop` (`shop_code`),
  KEY `idx_enabled` (`shop_code`,`enabled`)
) ENGINE=InnoDB AUTO_INCREMENT=16 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------- tbl_receipt_templates ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_receipt_templates` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `template_type` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '模板类型：前台小票/后厨分单/结账单/标签贴',
  `shop_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `phone_address` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `show_table_info` tinyint(1) DEFAULT '1',
  `show_items` tinyint(1) DEFAULT '1',
  `show_discount` tinyint(1) DEFAULT '1',
  `show_member` tinyint(1) DEFAULT '1',
  `show_payment` tinyint(1) DEFAULT '1',
  `show_cashier` tinyint(1) DEFAULT '1',
  `show_invoice_qr` tinyint(1) DEFAULT '1',
  `show_follow_qr` tinyint(1) DEFAULT '1',
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='票据模板表';

-- ---------------------------- tbl_reservations ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_reservations` (
  `id` int NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL DEFAULT '' COMMENT '所属店铺',
  `deposit_no` varchar(30) NOT NULL DEFAULT '' COMMENT '单号 D+Ymd-NNN 本店当日唯一',
  `customer_name` varchar(50) NOT NULL COMMENT '客户姓名',
  `phone` varchar(20) NOT NULL DEFAULT '' COMMENT '联系电话',
  `event_type` varchar(50) NOT NULL DEFAULT '' COMMENT '事由（婚宴/公司年会等）',
  `table_id` int NOT NULL DEFAULT '0' COMMENT '桌台ID',
  `table_no` varchar(20) NOT NULL DEFAULT '' COMMENT '桌号',
  `area` varchar(50) NOT NULL DEFAULT '' COMMENT '区域',
  `table_count` int NOT NULL DEFAULT '1' COMMENT '桌数',
  `guest_count` int NOT NULL DEFAULT '0' COMMENT '就餐人数',
  `book_date` date NOT NULL COMMENT '预订日期',
  `book_time` varchar(10) NOT NULL DEFAULT '' COMMENT '到店时间 HH:MM',
  `start_at` datetime DEFAULT NULL COMMENT '预约开始（Asia/Shanghai）',
  `end_at` datetime DEFAULT NULL COMMENT '预约结束（Asia/Shanghai）',
  `meal` varchar(10) NOT NULL DEFAULT '晚餐' COMMENT '餐段 午餐/晚餐',
  `keep_mode` varchar(20) NOT NULL DEFAULT '' COMMENT '超时保留 15分钟/30分钟/到店为止',
  `deposit_amount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '定金金额（0=仅登记）',
  `pay_method` varchar(20) NOT NULL DEFAULT '' COMMENT '收款方式 扫码支付/现金/会员余额',
  `remark` varchar(255) NOT NULL DEFAULT '' COMMENT '预订备注',
  `status` varchar(10) NOT NULL DEFAULT '待核销' COMMENT '待核销/已核销/已退',
  `cancel_reason` varchar(20) NOT NULL DEFAULT '' COMMENT '取消原因',
  `deposit_dest` varchar(20) NOT NULL DEFAULT '' COMMENT '定金去向 原路退回/转门店储值/违约金没收',
  `cancel_remark` varchar(255) NOT NULL DEFAULT '' COMMENT '取消备注',
  `release_reason` varchar(100) NOT NULL DEFAULT '' COMMENT '释放原因（取消/过期/散客占用）',
  `released_at` datetime DEFAULT NULL COMMENT '释放时间',
  `order_id` int NOT NULL DEFAULT '0' COMMENT '到店开台后关联的订单 id（0=未开台，订金未应用）',
  `verified_at` datetime DEFAULT NULL COMMENT '核销时间',
  `verified_by` varchar(30) NOT NULL DEFAULT '',
  `canceled_at` datetime DEFAULT NULL COMMENT '取消时间',
  `canceled_by` varchar(30) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `created_by` varchar(30) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `idx_shop_status` (`shop_code`,`status`),
  KEY `idx_shop_date` (`shop_code`,`book_date`),
  KEY `idx_shop_status_end` (`shop_code`,`status`,`end_at`),
  KEY `idx_shop_table_start` (`shop_code`,`table_id`,`start_at`,`end_at`)
) ENGINE=InnoDB AUTO_INCREMENT=20 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='桌台预订与订金';

-- ---------------------------- tbl_role ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_role` (
  `id` int NOT NULL AUTO_INCREMENT,
  `store_id` int DEFAULT '1' COMMENT '门店ID',
  `name` varchar(50) NOT NULL COMMENT '角色名称',
  `description` varchar(255) DEFAULT NULL COMMENT '角色描述',
  `permissions` json DEFAULT NULL COMMENT '权限JSON数组',
  `sort` int DEFAULT '0' COMMENT '排序',
  `status` tinyint DEFAULT '1' COMMENT '状态',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_store_id` (`store_id`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='角色';

-- ---------------------------- tbl_role_permission ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_role_permission` (
  `id` int NOT NULL AUTO_INCREMENT,
  `role_id` int NOT NULL COMMENT '角色ID',
  `permission_key` varchar(100) NOT NULL COMMENT '权限标识（如：order.create, member.edit）',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_role_permission` (`role_id`,`permission_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='角色权限关联';

-- ---------------------------- tbl_roles ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_roles` (
  `id` int NOT NULL AUTO_INCREMENT,
  `name` varchar(40) NOT NULL COMMENT '角色名称',
  `shop_code` varchar(30) NOT NULL DEFAULT '' COMMENT '门店编号：空=全局模板，非空=门店自定义角色',
  `is_system` tinyint(1) NOT NULL DEFAULT '0' COMMENT '系统内置角色不可删除',
  `permissions` text COMMENT '默认权限JSON',
  `data_scope` varchar(20) NOT NULL DEFAULT 'shop' COMMENT '数据范围：shop=仅本店 / all=全部门店',
  `pos_visible` tinyint(1) NOT NULL DEFAULT '1' COMMENT '收银端可见：1=显示 0=隐藏（隐藏后员工管理/角色管理/员工选择均不出现）',
  `remark` varchar(120) DEFAULT '' COMMENT '备注',
  `sort_order` int NOT NULL DEFAULT '0',
  `created_by` varchar(30) NOT NULL DEFAULT '' COMMENT '创建人工号',
  `updated_by` varchar(30) NOT NULL DEFAULT '' COMMENT '最后修改人工号',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_pos_sort` (`pos_visible`,`sort_order`),
  UNIQUE KEY `uk_shop_name` (`shop_code`,`name`),
  KEY `idx_shop_pos_sort` (`shop_code`,`pos_visible`,`sort_order`),
  CONSTRAINT `chk_role_all_scope_global` CHECK (((`data_scope` <> _utf8mb4'all') or (`shop_code` = _utf8mb4'')))
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='角色表';

-- ---------------------------- tbl_service_fee_config ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_service_fee_config` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(20) NOT NULL COMMENT '店铺编号',
  `mode` varchar(10) NOT NULL DEFAULT '不收' COMMENT '不收|比例|人头|固定',
  `rate_percent` decimal(6,2) NOT NULL DEFAULT '10.00' COMMENT '比例模式的费率%',
  `per_person` decimal(8,2) NOT NULL DEFAULT '0.00' COMMENT '人头模式每人金额（茶位费）',
  `fixed_amount` decimal(8,2) NOT NULL DEFAULT '0.00' COMMENT '固定模式整单金额',
  `min_consume` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '菜品小计门槛，0=不限',
  `auto_enabled` tinyint(1) NOT NULL DEFAULT '1' COMMENT '结账时自动加收 1=是 0=否（可手动加）',
  `updated_at` datetime DEFAULT NULL,
  `updated_by` varchar(50) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  UNIQUE KEY `shop_code` (`shop_code`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='店铺服务费配置';

-- ---------------------------- tbl_shift ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_shift` (
  `Id` int NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL DEFAULT '' COMMENT '所属店铺',
  `Payments` varchar(100) DEFAULT NULL COMMENT '收款方式汇总	字典类型，key 是支付方式（scan/cash/card/member/group/refund），value 是金额',
  `DoneCount` smallint DEFAULT '0' COMMENT '已完成订单数	本班次正常结账的订单数量',
  `RefundCount` smallint DEFAULT '0' COMMENT '已退款订单数	本班次发生退款的订单数量',
  `PendingCount` smallint DEFAULT '0' COMMENT '挂单未结数	已下单但还没结账的订单数量',
  `DiscountTotal` double DEFAULT '0' COMMENT '优惠总额	本班次所有订单的折扣 + 优惠券减免合计',
  `TotalAmount` double DEFAULT '0' COMMENT '本班次实收合计	所有已结订单的实收金额总和',
  `OpeningCash` double DEFAULT '0' COMMENT '备用金（开班）	开班时钱箱里预放的现金，用于找零',
  `CashIncome` double DEFAULT '0' COMMENT '现金收入	本班次用现金支付的总额',
  `CashExpense` double DEFAULT '0' COMMENT '现金支出	本班次退菜、备用等支出的现金',
  `ExpectedCash` double DEFAULT '0' COMMENT '应有现金	系统计算的应有钱箱金额 = 备用金 + 现金收入 - 现金支出',
  `ActualCash` double DEFAULT '0' COMMENT '实点现金	收银员实际清点钱箱得到的现金总额',
  PRIMARY KEY (`Id`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='交接班';

-- ---------------------------- tbl_shift_cashouts ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_shift_cashouts` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `shift_id` int unsigned NOT NULL DEFAULT '0',
  `amount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '支出金额（正数）',
  `reason` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '支出原因：退菜/备用/其他',
  `operator_no` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `operator_name` varchar(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_shift` (`shift_id`),
  KEY `idx_shop` (`shop_code`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='班次现金支出流水';

-- ---------------------------- tbl_shifts ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_shifts` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `shift_no` varchar(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '班次号',
  `cashier_no` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '开班收银员工号',
  `cashier_name` varchar(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '开班收银员姓名',
  `closed_by_no` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '交班人工号',
  `closed_by_name` varchar(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '交班人姓名',
  `machine_code` varchar(40) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '收银设备机器码',
  `terminal_no` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '收银台号',
  `opened_at` datetime NOT NULL COMMENT '开班时间',
  `closed_at` datetime DEFAULT NULL COMMENT '交班时间',
  `opening_cash` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '备用金（开班）',
  `cash_income` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '现金收入（扣找零）',
  `cash_expense` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '现金支出（退菜/备用）',
  `expected_cash` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '应有现金 = 备用金 + 现金收入 - 现金支出',
  `actual_cash` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '实点现金',
  `diff_cash` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '差额（长款+ / 短款-）',
  `done_count` smallint NOT NULL DEFAULT '0' COMMENT '已完成订单数',
  `refund_count` smallint NOT NULL DEFAULT '0',
  `pending_count` smallint NOT NULL DEFAULT '0' COMMENT '有收款未结清',
  `discount_total` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '优惠合计',
  `total_amount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '实收合计',
  `payments` varchar(500) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '收款方式汇总 JSON',
  `snapshot` mediumtext CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci COMMENT '交班时明细快照 JSON（details/sold）',
  `status` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '进行中' COMMENT '进行中/已交班',
  `remark` varchar(200) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_shop_status` (`shop_code`,`status`),
  KEY `idx_machine` (`machine_code`,`status`),
  KEY `idx_opened` (`shop_code`,`opened_at`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='交接班班次';

-- ---------------------------- tbl_shop_config ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_shop_config` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '店铺名称',
  `online_url` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '线上地址',
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '营业中' COMMENT '营业中/已打烊',
  `today_orders` int DEFAULT '0' COMMENT '今日线上订单',
  `today_visits` int DEFAULT '0' COMMENT '今日访问量',
  `on_sale_count` int DEFAULT '0' COMMENT '在售商品数',
  `pending_count` int DEFAULT '0' COMMENT '待处理数',
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='店铺配置表';

-- ---------------------------- tbl_shop_settings ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_shop_settings` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL COMMENT '门店编号',
  `skey` varchar(50) NOT NULL COMMENT '配置键',
  `svalue` text NOT NULL,
  `updated_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_key` (`shop_code`,`skey`)
) ENGINE=InnoDB AUTO_INCREMENT=39 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='门店级键值配置（库存开关等）';

-- ---------------------------- tbl_shopconfig_onlineorders ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_shopconfig_onlineorders` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `order_no` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '订单号',
  `source` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '来源：小程序自提/H5 商城/抖音团购',
  `customer_name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '客户姓名',
  `items_text` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '菜品明细',
  `total_amount` decimal(10,2) NOT NULL COMMENT '订单金额',
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '待接单' COMMENT '待接单/待发货/已完成',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_order_no` (`order_no`),
  KEY `idx_status` (`status`),
  KEY `idx_created_at` (`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='线上订单表';

-- ---------------------------- tbl_sms_codes ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_sms_codes` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `phone` varchar(20) NOT NULL COMMENT '手机号',
  `code` varchar(10) NOT NULL COMMENT '6位验证码',
  `scene` varchar(20) NOT NULL DEFAULT '登录' COMMENT '使用场景',
  `shop_code` varchar(30) NOT NULL DEFAULT '' COMMENT '所属店铺',
  `expires_at` datetime NOT NULL COMMENT '过期时间',
  `used_at` datetime DEFAULT NULL COMMENT '核销时间',
  `send_count` int NOT NULL DEFAULT '1' COMMENT '同码重发次数',
  `try_count` int NOT NULL DEFAULT '0' COMMENT '校验失败次数',
  `ip` varchar(64) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_phone` (`phone`),
  KEY `idx_phone_code` (`phone`,`code`)
) ENGINE=InnoDB AUTO_INCREMENT=39 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='老板端登录短信验证码';

-- ---------------------------- tbl_sms_outbox ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_sms_outbox` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `phone` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '收件手机号',
  `scene` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '场景：开卡/储值',
  `content` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '短信内容',
  `status` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '已发送' COMMENT '已发送/失败',
  `fail_reason` varchar(200) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_shop` (`shop_code`),
  KEY `idx_phone` (`phone`)
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='短信出站记录（模拟通道）';

-- ---------------------------- tbl_stalls ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_stalls` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '档口名称',
  `code` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '档口编号，如 A1、B2（可空，同店唯一）',
  `printer_no` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '厨打机编号',
  `printer_id` int unsigned NOT NULL DEFAULT '0' COMMENT '绑定打印机 tbl_printers.id',
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '营业中' COMMENT '营业中/已停业',
  `printer_status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '在线' COMMENT '在线/离线/未绑定/已拆除',
  `auto_print` tinyint(1) NOT NULL DEFAULT '1' COMMENT '档口出单打印开关',
  `ticket_types` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '制作单' COMMENT '该档口出的单据类型，逗号分隔：制作单,客单',
  `copies` tinyint NOT NULL DEFAULT '1' COMMENT '每单打印份数 1-5',
  `areas` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '生效桌台区域，逗号分隔；空=全部区域',
  `tpl_header` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '自定义票头文字',
  `tpl_footer` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '自定义票尾文字',
  `offline_minutes` int DEFAULT '0' COMMENT '离线分钟数',
  `today_revenue` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '今日营业额',
  `today_orders` int NOT NULL DEFAULT '0' COMMENT '今日订单数',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_code` (`shop_code`,`code`),
  KEY `idx_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='档口表';

-- ---------------------------- stall_item_map ----------------------------
CREATE TABLE IF NOT EXISTS `stall_item_map` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_0900_ai_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `product_id` int unsigned NOT NULL DEFAULT '0' COMMENT '菜品ID tbl_products.id',
  `stall_id` int unsigned NOT NULL DEFAULT '0' COMMENT '档口ID tbl_stalls.id',
  `action` varchar(10) COLLATE utf8mb4_0900_ai_ci NOT NULL DEFAULT 'add' COMMENT 'add=额外加打 exclude=本档口不打',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_prod_stall` (`shop_code`,`product_id`,`stall_id`),
  KEY `idx_stall` (`stall_id`),
  KEY `idx_shop` (`shop_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='档口单品例外表';

-- ---------------------------- tbl_ticket_templates ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_ticket_templates` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `stall_id` int unsigned NOT NULL DEFAULT '0' COMMENT '0=全局默认，>0=档口专属',
  `ticket_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'kitchen' COMMENT 'kitchen=制作单 guest=客单',
  `name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '模板名称（仅展示用）',
  `layout` text COLLATE utf8mb4_unicode_ci COMMENT 'JSON：区块顺序/开关/对齐/大字/自定义文字',
  `enabled` tinyint(1) NOT NULL DEFAULT '1',
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_shop_stall_type` (`shop_code`,`stall_id`,`ticket_type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='票据模板表（半自定义）';

-- ---------------------------- tbl_stock ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_stock` (
  `id` int unsigned NOT NULL AUTO_INCREMENT COMMENT '主键ID',
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `code` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '菜品编号',
  `name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '菜品名称',
  `sub_name` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '副标题/备注（如：招牌烤鱼原料）',
  `unit` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '份' COMMENT '单位（份/条/斤/瓶）',
  `category` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '菜品类型（热菜/配菜/饮品原料）',
  `stock_qty` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '库存数量',
  `warning_qty` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '预警值',
  `avg_price` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '平均加权进价',
  `enabled` tinyint(1) NOT NULL DEFAULT '1' COMMENT '是否启用库存（1启用 0不启用）',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP COMMENT '创建时间',
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP COMMENT '更新时间',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_code` (`code`),
  KEY `idx_enabled` (`enabled`),
  KEY `idx_category` (`category`)
) ENGINE=InnoDB AUTO_INCREMENT=7 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='库存表';

-- ---------------------------- tbl_stock_count_items ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_stock_count_items` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `count_id` int unsigned NOT NULL,
  `shop_code` varchar(30) NOT NULL,
  `product_id` int unsigned NOT NULL,
  `product_name` varchar(100) NOT NULL DEFAULT '',
  `unit` varchar(10) NOT NULL DEFAULT '',
  `book_qty` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '账面库存',
  `actual_qty` decimal(10,2) DEFAULT NULL COMMENT '实盘数量',
  `diff` decimal(10,2) NOT NULL DEFAULT '0.00',
  `diff_amount` decimal(10,2) NOT NULL DEFAULT '0.00',
  PRIMARY KEY (`id`),
  KEY `idx_cid` (`count_id`)
) ENGINE=InnoDB AUTO_INCREMENT=28 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ---------------------------- tbl_stock_counts ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_stock_counts` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL,
  `order_no` varchar(30) NOT NULL COMMENT 'PD-YYYYMMDD-NNN',
  `scope` varchar(10) NOT NULL DEFAULT '全部' COMMENT '全部/分类',
  `category` varchar(50) NOT NULL DEFAULT '' COMMENT '分类名(scope=分类时)',
  `status` varchar(10) NOT NULL DEFAULT '进行中' COMMENT '进行中/暂存/已提交',
  `total_plant` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '盘盈数量',
  `total_loss` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '盘亏数量',
  `loss_amount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '盈亏金额合计',
  `operator_no` varchar(30) NOT NULL DEFAULT '',
  `operator_name` varchar(50) NOT NULL DEFAULT '',
  `started_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `submitted_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_no` (`order_no`),
  KEY `idx_shop` (`shop_code`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ---------------------------- tbl_stock_flows ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_stock_flows` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL,
  `product_id` int unsigned NOT NULL,
  `product_name` varchar(100) NOT NULL DEFAULT '',
  `sku_id` int unsigned NOT NULL DEFAULT '0' COMMENT 'SKU tbl_product_sku.id，0=菜品级',
  `type` varchar(10) NOT NULL COMMENT '进货/退货/盘盈/盘亏',
  `change_qty` decimal(10,2) NOT NULL DEFAULT '0.00',
  `before_qty` decimal(10,2) NOT NULL DEFAULT '0.00',
  `after_qty` decimal(10,2) NOT NULL DEFAULT '0.00',
  `price` decimal(10,2) NOT NULL DEFAULT '0.00',
  `ref_no` varchar(30) NOT NULL DEFAULT '' COMMENT '关联单号',
  `operator_name` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_shop` (`shop_code`),
  KEY `idx_product` (`product_id`),
  KEY `idx_sku` (`sku_id`)
) ENGINE=InnoDB AUTO_INCREMENT=49 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ---------------------------- tbl_stock_log ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_stock_log` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `stock_id` int unsigned NOT NULL COMMENT '关联库存ID',
  `type` varchar(20) NOT NULL COMMENT '类型：进货/退货/盘点/销售扣减',
  `qty` decimal(10,2) NOT NULL COMMENT '变动数量（正数增加，负数减少）',
  `price` decimal(10,2) DEFAULT '0.00' COMMENT '单价',
  `remark` varchar(255) DEFAULT NULL COMMENT '备注',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_stock_id` (`stock_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='库存流水表';

-- ---------------------------- tbl_stock_purchase_items ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_stock_purchase_items` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `purchase_id` int unsigned NOT NULL,
  `shop_code` varchar(30) NOT NULL,
  `product_id` int unsigned NOT NULL,
  `product_name` varchar(100) NOT NULL DEFAULT '',
  `unit` varchar(10) NOT NULL DEFAULT '',
  `qty` decimal(10,2) NOT NULL DEFAULT '0.00',
  `price` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '进货单价',
  `subtotal` decimal(10,2) NOT NULL DEFAULT '0.00',
  PRIMARY KEY (`id`),
  KEY `idx_pid` (`purchase_id`)
) ENGINE=InnoDB AUTO_INCREMENT=13 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ---------------------------- tbl_stock_purchases ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_stock_purchases` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL,
  `order_no` varchar(30) NOT NULL COMMENT 'JH-YYYYMMDD-NNN',
  `supplier_id` int unsigned NOT NULL DEFAULT '0',
  `supplier_name` varchar(100) NOT NULL DEFAULT '',
  `purchase_date` date NOT NULL,
  `total_qty` decimal(10,2) NOT NULL DEFAULT '0.00',
  `total_amount` decimal(10,2) NOT NULL DEFAULT '0.00',
  `status` varchar(10) NOT NULL DEFAULT '草稿' COMMENT '草稿/已入库',
  `operator_no` varchar(30) NOT NULL DEFAULT '',
  `operator_name` varchar(50) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `stocked_at` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_no` (`order_no`),
  KEY `idx_shop` (`shop_code`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ---------------------------- tbl_stock_suppliers ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_stock_suppliers` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL,
  `name` varchar(100) NOT NULL COMMENT '供应商名称',
  `contact` varchar(50) NOT NULL DEFAULT '' COMMENT '联系人',
  `phone` varchar(30) NOT NULL DEFAULT '' COMMENT '联系电话(原样)',
  `settle_type` varchar(10) NOT NULL DEFAULT '现结' COMMENT '现结/周结/月结',
  `category` varchar(20) NOT NULL DEFAULT '' COMMENT '供货分类',
  `address` varchar(255) NOT NULL DEFAULT '' COMMENT '地址/备注',
  `pending_amount` decimal(10,2) NOT NULL DEFAULT '0.00' COMMENT '待结款金额',
  `is_default` tinyint(1) NOT NULL DEFAULT '0' COMMENT '默认供应商',
  `status` varchar(10) NOT NULL DEFAULT '启用' COMMENT '启用/停用',
  `created_at` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_shop` (`shop_code`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ---------------------------- tbl_storages ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_storages` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `voucher_no` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '凭证号',
  `member_name` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '会员姓名',
  `member_phone` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '会员手机号',
  `member_level` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '会员等级',
  `product_name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '商品名称',
  `spec` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '规格',
  `quantity` int NOT NULL DEFAULT '1' COMMENT '数量',
  `unit` varchar(10) COLLATE utf8mb4_unicode_ci DEFAULT '瓶' COMMENT '单位',
  `location` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '存放位置，如 A 区 3 号柜',
  `remark` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '备注',
  `expected_pickup` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `status` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '在存' COMMENT '在存/已取出',
  `stored_at` datetime NOT NULL COMMENT '存入时间',
  `picked_at` datetime DEFAULT NULL COMMENT '取出时间',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_voucher_no` (`voucher_no`),
  KEY `idx_status` (`status`),
  KEY `idx_member_phone` (`member_phone`)
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='商品存取表';

-- ---------------------------- tbl_store ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_store` (
  `id` int NOT NULL AUTO_INCREMENT,
  `store_name` varchar(100) NOT NULL COMMENT '门店名称',
  `store_code` varchar(50) DEFAULT NULL COMMENT '门店编码',
  `phone` varchar(20) DEFAULT NULL COMMENT '联系电话',
  `address` varchar(255) DEFAULT NULL COMMENT '地址',
  `business_hours` varchar(100) DEFAULT NULL COMMENT '营业时间',
  `status` tinyint DEFAULT '1' COMMENT '状态 1正常 0停用',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_store_code` (`store_code`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='门店';

-- ---------------------------- tbl_sys_shop_info ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_sys_shop_info` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_name` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '门店名称',
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '门店编码',
  `business_type` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT '中餐' COMMENT '经营业态',
  `phone` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '联系电话',
  `business_hours` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT '10:00-22:00' COMMENT '营业时间',
  `address` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '门店地址',
  `invoice_title` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '发票抬头/税号',
  `logo_path` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT 'LOGO路径',
  `license_path` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '营业执照路径',
  `food_license_path` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '食品经营许可证路径',
  `wifi_name` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '顾客WiFi名称',
  `wifi_password` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '顾客WiFi密码',
  `shop_intro` varchar(200) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '门店简介',
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=15 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='门店信息表';

-- ---------------------------- tbl_system_settings ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_system_settings` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `setting_key` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '配置键',
  `setting_value` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '配置值',
  `setting_type` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'string' COMMENT '类型：bool/int/string/select',
  `remark` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '说明',
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_setting_key` (`setting_key`)
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='系统配置表';

-- ---------------------------- tbl_table_areas ----------------------------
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

-- ---------------------------- tbl_tables ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_tables` (
  `Id` smallint NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) NOT NULL DEFAULT '' COMMENT '所属店铺',
  `TableNo` varchar(100) NOT NULL DEFAULT '' COMMENT '桌号如 A01、B05',
  `Area` varchar(100) NOT NULL DEFAULT '' COMMENT '区域大厅 / 包间 / 靠窗区',
  `People` tinyint NOT NULL DEFAULT '4' COMMENT '就餐人数 1~99',
  `TableType` varchar(10) NOT NULL DEFAULT '方桌' COMMENT '桌型:方桌/圆桌/卡座/包间',
  `Bookable` tinyint(1) NOT NULL DEFAULT '1' COMMENT '可被预订',
  `Enabled` tinyint(1) NOT NULL DEFAULT '1' COMMENT '启用状态',
  `Status` varchar(100) CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci DEFAULT NULL COMMENT '桌台状态注释：空闲 / 用餐中 / 已预订 / 待清台',
  `Waiter` varchar(100) DEFAULT NULL COMMENT '负责服务员对接该桌的服务员',
  `OrderedCount` tinyint DEFAULT '0' COMMENT '已点菜品种类数已经下单多少个菜品',
  `ServedCount` tinyint DEFAULT '0' COMMENT '已上菜品数量已经端上桌的菜数',
  `Amount` double DEFAULT '0' COMMENT '消费金额当前桌累计消费',
  `Duration` int DEFAULT '0' COMMENT '用餐时长单位：分钟',
  `OrderId` int DEFAULT '0' COMMENT '关联订单 ID绑定主订单编号',
  `MergeTo` int NOT NULL DEFAULT '0' COMMENT '已并入的主桌 Id（0=未并台）',
  `CustomerName` varchar(100) DEFAULT NULL COMMENT '客户姓名预订人姓名',
  `ReservedTime` varchar(100) DEFAULT NULL COMMENT '预订时间预定到店时间',
  `RemainingTime` varchar(100) DEFAULT NULL COMMENT '剩余等待时间预订倒计时',
  `Deposit` double DEFAULT '0' COMMENT '押金订台押金金额',
  `ReservationId` int NOT NULL DEFAULT '0' COMMENT '当前占用该桌的预约 id（0=无）',
  PRIMARY KEY (`Id`),
  UNIQUE KEY `uk_shop_area_table_no` (`shop_code`,`Area`,`TableNo`),
  KEY `idx_shop_reservation` (`shop_code`,`ReservationId`),
  CONSTRAINT `chk_tables_people_range` CHECK ((`People` between 0 and 99)),
  CONSTRAINT `chk_tables_identity` CHECK ((`TableNo` <> _utf8mb4'' and `Area` <> _utf8mb4''))
) ENGINE=InnoDB AUTO_INCREMENT=57 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='桌台';

-- ---------------------------- tbl_takeout_orders ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_takeout_orders` (
  `Id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `Platform` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '平台：美团/饿了么/京东/抖音',
  `OrderNo` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '平台订单号',
  `CustomerName` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '客户姓名',
  `CustomerGender` varchar(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '先生/女士',
  `ItemsText` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL COMMENT '菜品明细文本',
  `TotalAmount` decimal(10,2) NOT NULL COMMENT '订单金额',
  `Status` varchar(20) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '待接单' COMMENT '待接单/配送中/待骑手/已完成',
  `StatusDetail` varchar(50) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci DEFAULT NULL COMMENT '状态详情，如 骑手已取餐 / 已出餐3分钟',
  `CreatedAt` datetime DEFAULT CURRENT_TIMESTAMP,
  `AcceptedAt` datetime DEFAULT NULL COMMENT '接单时间',
  PRIMARY KEY (`Id`),
  UNIQUE KEY `uk_platform_order` (`Platform`,`OrderNo`),
  KEY `idx_status` (`Status`),
  KEY `idx_platform` (`Platform`),
  KEY `idx_created_at` (`CreatedAt`)
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='外卖订单表';

-- ---------------------------- tbl_warehouse ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_warehouse` (
  `id` int NOT NULL AUTO_INCREMENT,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ---------------------------- license and device licensing ----------------------------
CREATE TABLE IF NOT EXISTS `tbl_licenses` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `license_no` varchar(64) NOT NULL,
  `deployment_mode` varchar(16) NOT NULL,
  `tenant_type` varchar(16) NOT NULL DEFAULT 'shop',
  `shop_code` varchar(32) NOT NULL DEFAULT '',
  `installation_id` varchar(64) NOT NULL DEFAULT '',
  `customer_name` varchar(200) NOT NULL DEFAULT '',
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `perpetual` tinyint unsigned NOT NULL DEFAULT 0,
  `software_upgrade_mode` varchar(16) NOT NULL DEFAULT 'lifetime',
  `valid_from` datetime DEFAULT NULL,
  `valid_until` datetime DEFAULT NULL,
  `grace_days` smallint unsigned NOT NULL DEFAULT 0,
  `sequence` bigint unsigned NOT NULL DEFAULT 1,
  `key_id` varchar(40) NOT NULL DEFAULT '',
  `catalog_version` int unsigned NOT NULL DEFAULT 1,
  `payload_json` mediumtext NOT NULL,
  `payload_hash` char(64) NOT NULL DEFAULT '',
  `signature` varchar(512) NOT NULL DEFAULT '',
  `imported_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_license_no` (`license_no`),
  UNIQUE KEY `uk_license_scope_sequence`
    (`deployment_mode`,`shop_code`,`installation_id`,`sequence`),
  KEY `idx_license_shop_status` (`shop_code`,`status`),
  KEY `idx_license_installation` (`installation_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='商业许可证';

CREATE TABLE IF NOT EXISTS `tbl_license_entitlements` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `license_id` bigint unsigned NOT NULL,
  `entitlement_code` varchar(32) NOT NULL,
  `billing_mode` varchar(32) NOT NULL,
  `quantity` int unsigned NOT NULL DEFAULT 1,
  `valid_from` datetime DEFAULT NULL,
  `valid_until` datetime DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `source_sequence` bigint unsigned NOT NULL DEFAULT 1,
  `config_json` json DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_license_entitlement_source`
    (`license_id`,`entitlement_code`,`source_sequence`),
  KEY `idx_license_entitlement` (`license_id`,`status`),
  CONSTRAINT `fk_license_entitlement_license`
    FOREIGN KEY (`license_id`) REFERENCES `tbl_licenses` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='许可证权益';

CREATE TABLE IF NOT EXISTS `tbl_registered_devices` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(32) NOT NULL,
  `device_type` varchar(16) NOT NULL,
  `device_code` varchar(64) NOT NULL,
  `device_fingerprint_vector` json DEFAULT NULL,
  `device_fingerprint_hash` char(64) DEFAULT NULL,
  `device_name` varchar(80) NOT NULL DEFAULT '',
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `legacy_source_table` varchar(32) DEFAULT NULL,
  `legacy_source_id` bigint unsigned DEFAULT NULL,
  `first_seen_at` datetime NOT NULL,
  `last_seen_at` datetime NOT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_registered_device_code` (`shop_code`,`device_type`,`device_code`),
  UNIQUE KEY `uk_registered_device_fingerprint`
    (`shop_code`,`device_type`,`device_fingerprint_hash`),
  UNIQUE KEY `uk_registered_device_legacy`
    (`legacy_source_table`,`legacy_source_id`),
  KEY `idx_registered_device_status` (`shop_code`,`device_type`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='统一设备注册表';

CREATE TABLE IF NOT EXISTS `tbl_license_device_assignments` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `license_id` bigint unsigned NOT NULL,
  `entitlement_id` bigint unsigned NOT NULL,
  `registered_device_id` bigint unsigned NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `activated_at` datetime NOT NULL,
  `released_at` datetime DEFAULT NULL,
  `replaced_by_assignment_id` bigint unsigned DEFAULT NULL,
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_license_device_assignment`
    (`license_id`,`entitlement_id`,`registered_device_id`),
  KEY `idx_assignment_active` (`entitlement_id`,`status`),
  CONSTRAINT `fk_assignment_license`
    FOREIGN KEY (`license_id`) REFERENCES `tbl_licenses` (`id`),
  CONSTRAINT `fk_assignment_entitlement`
    FOREIGN KEY (`entitlement_id`) REFERENCES `tbl_license_entitlements` (`id`),
  CONSTRAINT `fk_assignment_device`
    FOREIGN KEY (`registered_device_id`) REFERENCES `tbl_registered_devices` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='许可证设备点位分配';

CREATE TABLE IF NOT EXISTS `tbl_license_audits` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `license_id` bigint unsigned DEFAULT NULL,
  `event_type` varchar(40) NOT NULL,
  `shop_code` varchar(32) NOT NULL DEFAULT '',
  `machine_code` varchar(64) NOT NULL DEFAULT '',
  `operator_no` varchar(64) NOT NULL DEFAULT '',
  `before_json` json DEFAULT NULL,
  `after_json` json DEFAULT NULL,
  `error_code` varchar(64) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_license_audit_license` (`license_id`,`event_type`,`created_at`),
  KEY `idx_license_audit_shop` (`shop_code`,`event_type`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='许可证审计';

CREATE TABLE IF NOT EXISTS `tbl_license_trial_observations` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `installation_id` varchar(64) NOT NULL,
  `fingerprint_hash` char(64) NOT NULL,
  `trial_license_no` varchar(64) NOT NULL,
  `first_seen_at` datetime NOT NULL,
  `last_seen_at` datetime NOT NULL,
  `observed_sequence` bigint unsigned NOT NULL DEFAULT 1,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_trial_fingerprint_license` (`fingerprint_hash`,`trial_license_no`),
  KEY `idx_trial_installation` (`installation_id`,`last_seen_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='客户侧试用观测，不用于防重置判定';

CREATE TABLE IF NOT EXISTS `tbl_license_clock` (
  `installation_id` varchar(64) NOT NULL,
  `last_trusted_utc` datetime NOT NULL,
  `max_seen_utc` datetime NOT NULL,
  `anomaly_count` int unsigned NOT NULL DEFAULT 0,
  `last_anomaly_at` datetime DEFAULT NULL,
  `last_source` varchar(32) NOT NULL DEFAULT 'system',
  `state_hash` char(64) NOT NULL DEFAULT '',
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`installation_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='离线授权单调时钟锚点';

CREATE TABLE IF NOT EXISTS `tbl_table_qr_tokens` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(32) NOT NULL,
  `table_id` bigint unsigned NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `active_table_id` bigint GENERATED ALWAYS AS
    (IF(`status`='active', `table_id`, NULL)) STORED,
  `token_hash` char(64) NOT NULL,
  `token_ciphertext` json NOT NULL,
  `rotated_at` datetime DEFAULT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_qr_token_hash` (`token_hash`),
  UNIQUE KEY `uk_active_table_token` (`shop_code`,`active_table_id`),
  KEY `idx_qr_table` (`shop_code`,`table_id`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='桌台二维码不可枚举凭据';

CREATE TABLE IF NOT EXISTS `tbl_h5_sessions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `session_hash` char(64) NOT NULL,
  `qr_token_id` bigint unsigned NOT NULL,
  `shop_code` varchar(32) NOT NULL,
  `table_id` bigint unsigned NOT NULL,
  `order_id` int unsigned NOT NULL DEFAULT 0,
  `order_key_hash` char(64) NOT NULL DEFAULT '',
  `nonce` varchar(64) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `issued_at` datetime NOT NULL,
  `expires_at` datetime NOT NULL,
  `last_seen_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_h5_session_hash` (`session_hash`),
  KEY `idx_h5_session_order` (`shop_code`,`order_id`),
  KEY `idx_h5_session_cleanup` (`status`,`expires_at`),
  CONSTRAINT `fk_h5_session_qr`
    FOREIGN KEY (`qr_token_id`) REFERENCES `tbl_table_qr_tokens` (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='顾客 H5 会话';

CREATE TABLE IF NOT EXISTS `tbl_h5_open_attempts` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `subject_hash` char(64) NOT NULL,
  `ip_hash` char(64) NOT NULL,
  `qr_hash` char(64) NOT NULL,
  `success` tinyint unsigned NOT NULL DEFAULT 0,
  `failure_code` varchar(64) NOT NULL DEFAULT '',
  `attempted_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_h5_open_subject_time` (`subject_hash`,`attempted_at`),
  KEY `idx_h5_open_time` (`attempted_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='H5 扫码开会话限频审计';

CREATE TABLE IF NOT EXISTS `tbl_i18n_translations` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(32) NOT NULL,
  `entity_type` varchar(32) NOT NULL,
  `entity_id` bigint unsigned NOT NULL,
  `field_name` varchar(32) NOT NULL,
  `locale` varchar(16) NOT NULL,
  `value` varchar(500) NOT NULL,
  `version` bigint unsigned NOT NULL DEFAULT 1,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `updated_by` varchar(64) NOT NULL DEFAULT '',
  `created_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_i18n_entity_locale`
    (`shop_code`,`entity_type`,`entity_id`,`field_name`,`locale`),
  KEY `idx_i18n_locale` (`shop_code`,`locale`,`entity_type`,`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='门店业务数据多语言翻译';

CREATE TABLE IF NOT EXISTS `tbl_license_rentals` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `scope_key` varchar(140) NOT NULL,
  `deployment_mode` varchar(16) NOT NULL,
  `shop_code` varchar(32) NOT NULL DEFAULT '',
  `installation_id` varchar(64) NOT NULL DEFAULT '',
  `license_no` varchar(64) NOT NULL DEFAULT '',
  `device_id` varchar(128) NOT NULL DEFAULT '',
  `channel` varchar(20) NOT NULL DEFAULT '',
  `nonce_hash` char(64) NOT NULL,
  `sequence` bigint unsigned NOT NULL,
  `key_id` varchar(40) NOT NULL,
  `catalog_version` int unsigned NOT NULL,
  `payload_json` mediumtext NOT NULL,
  `payload_hash` char(64) NOT NULL,
  `signature` varchar(512) NOT NULL,
  `rental_issued_at` datetime NOT NULL,
  `not_before` datetime NOT NULL,
  `rental_expires_at` datetime NOT NULL,
  `grace_days` smallint unsigned NOT NULL DEFAULT 0,
  `server_time` datetime NOT NULL,
  `received_at` datetime NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_rental_scope_nonce` (`scope_key`,`nonce_hash`),
  UNIQUE KEY `uk_rental_scope_sequence` (`scope_key`,`sequence`),
  KEY `idx_rental_expiry` (`scope_key`,`rental_expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='签名在线授权租约缓存';

CREATE TABLE IF NOT EXISTS `tbl_license_rental_state` (
  `scope_key` varchar(140) NOT NULL,
  `last_sequence` bigint unsigned NOT NULL DEFAULT 0,
  `last_nonce_hash` char(64) NOT NULL DEFAULT '',
  `trusted_utc` datetime NOT NULL,
  `max_seen_utc` datetime NOT NULL,
  `last_server_time` datetime NOT NULL,
  `last_expires_at` datetime NOT NULL,
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`scope_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='在线租约单调序号与时间锚点';

CREATE TABLE IF NOT EXISTS `tbl_license_revocations` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `scope_key` varchar(140) NOT NULL,
  `deployment_mode` varchar(16) NOT NULL,
  `shop_code` varchar(32) NOT NULL DEFAULT '',
  `installation_id` varchar(64) NOT NULL DEFAULT '',
  `license_no` varchar(64) NOT NULL,
  `sequence` bigint unsigned NOT NULL,
  `revoked_at` datetime NOT NULL,
  `nonce_hash` char(64) NOT NULL,
  `key_id` varchar(40) NOT NULL,
  `payload_json` mediumtext NOT NULL,
  `payload_hash` char(64) NOT NULL,
  `signature` varchar(512) NOT NULL,
  `imported_at` datetime NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_revocation_scope_license_sequence`
    (`scope_key`,`license_no`,`sequence`),
  KEY `idx_revocation_scope_nonce` (`scope_key`,`nonce_hash`),
  KEY `idx_revocation_license` (`scope_key`,`license_no`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='签名离线吊销清单';

CREATE TABLE IF NOT EXISTS `tbl_license_revocation_state` (
  `scope_key` varchar(140) NOT NULL,
  `last_sequence` bigint unsigned NOT NULL DEFAULT 0,
  `last_nonce_hash` char(64) NOT NULL DEFAULT '',
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`scope_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='吊销文件单调序号';

CREATE TABLE IF NOT EXISTS `tbl_license_clock_syncs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `scope_key` varchar(140) NOT NULL,
  `deployment_mode` varchar(16) NOT NULL,
  `shop_code` varchar(32) NOT NULL DEFAULT '',
  `installation_id` varchar(64) NOT NULL DEFAULT '',
  `sequence` bigint unsigned NOT NULL,
  `trusted_utc` datetime NOT NULL,
  `nonce_hash` char(64) NOT NULL,
  `key_id` varchar(40) NOT NULL,
  `payload_json` mediumtext NOT NULL,
  `payload_hash` char(64) NOT NULL,
  `signature` varchar(512) NOT NULL,
  `imported_at` datetime NOT NULL,
  `created_at` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_clock_sync_scope_sequence` (`scope_key`,`sequence`),
  KEY `idx_clock_sync_scope_nonce` (`scope_key`,`nonce_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='厂商签名时钟纠偏文件';

CREATE TABLE IF NOT EXISTS `tbl_license_clock_sync_state` (
  `scope_key` varchar(140) NOT NULL,
  `last_sequence` bigint unsigned NOT NULL DEFAULT 0,
  `last_nonce_hash` char(64) NOT NULL DEFAULT '',
  `updated_at` datetime NOT NULL,
  PRIMARY KEY (`scope_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='时钟纠偏文件单调序号';

SET FOREIGN_KEY_CHECKS = 1;
