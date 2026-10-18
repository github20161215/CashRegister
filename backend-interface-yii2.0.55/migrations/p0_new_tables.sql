-- ============================================================
-- 立收富餐饮系统 P0 新增表结构
-- 数据库: CashRegister  字符集: utf8mb4
-- 执行方式: mysql -u wsluser -p CashRegister < p0_new_tables.sql
-- ============================================================

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

-- 1. 门店表（多店预留）
DROP TABLE IF EXISTS `tbl_store`;
CREATE TABLE `tbl_store` (
  `id` int NOT NULL AUTO_INCREMENT,
  `store_name` varchar(100) NOT NULL COMMENT '门店名称',
  `store_code` varchar(50) DEFAULT NULL COMMENT '门店编码',
  `phone` varchar(20) DEFAULT NULL COMMENT '联系电话',
  `address` varchar(255) DEFAULT NULL COMMENT '地址',
  `business_hours` varchar(100) DEFAULT NULL COMMENT '营业时间',
  `status` tinyint DEFAULT 1 COMMENT '状态 1正常 0停用',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_store_code` (`store_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='门店';

-- 2. 菜品分类表
DROP TABLE IF EXISTS `tbl_goods_category`;
CREATE TABLE `tbl_goods_category` (
  `id` int NOT NULL AUTO_INCREMENT,
  `store_id` int DEFAULT 1 COMMENT '门店ID',
  `name` varchar(100) NOT NULL COMMENT '分类名称',
  `name_en` varchar(100) DEFAULT NULL COMMENT '分类英文名',
  `sort` int DEFAULT 0 COMMENT '排序',
  `status` tinyint DEFAULT 1 COMMENT '状态 1上架 0下架',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_store_id` (`store_id`),
  KEY `idx_sort` (`sort`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='菜品分类';

-- 3. 规格组表
DROP TABLE IF EXISTS `tbl_goods_spec_group`;
CREATE TABLE `tbl_goods_spec_group` (
  `id` int NOT NULL AUTO_INCREMENT,
  `store_id` int DEFAULT 1 COMMENT '门店ID',
  `name` varchar(100) NOT NULL COMMENT '规格组名称（如：规格、温度、甜度）',
  `type` tinyint DEFAULT 1 COMMENT '选择类型 1单选 2多选',
  `required` tinyint DEFAULT 0 COMMENT '是否必选 1是 0否',
  `sort` int DEFAULT 0 COMMENT '排序',
  `status` tinyint DEFAULT 1 COMMENT '状态',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_store_id` (`store_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='规格组';

-- 4. 规格项表
DROP TABLE IF EXISTS `tbl_goods_spec_item`;
CREATE TABLE `tbl_goods_spec_item` (
  `id` int NOT NULL AUTO_INCREMENT,
  `group_id` int NOT NULL COMMENT '规格组ID',
  `name` varchar(100) NOT NULL COMMENT '规格项名称（如：大、中、小）',
  `name_en` varchar(100) DEFAULT NULL COMMENT '英文名',
  `price_diff` decimal(10,2) DEFAULT 0.00 COMMENT '加价金额',
  `sort` int DEFAULT 0 COMMENT '排序',
  `status` tinyint DEFAULT 1 COMMENT '状态',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_group_id` (`group_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='规格项';

-- 5. 加料表
DROP TABLE IF EXISTS `tbl_goods_addon`;
CREATE TABLE `tbl_goods_addon` (
  `id` int NOT NULL AUTO_INCREMENT,
  `store_id` int DEFAULT 1 COMMENT '门店ID',
  `group_name` varchar(100) DEFAULT NULL COMMENT '加料分组名称',
  `name` varchar(100) NOT NULL COMMENT '加料名称',
  `name_en` varchar(100) DEFAULT NULL COMMENT '英文名',
  `price` decimal(10,2) DEFAULT 0.00 COMMENT '加料价格',
  `sort` int DEFAULT 0 COMMENT '排序',
  `status` tinyint DEFAULT 1 COMMENT '状态',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_store_id` (`store_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='加料';

-- 6. 套餐表
DROP TABLE IF EXISTS `tbl_goods_combo`;
CREATE TABLE `tbl_goods_combo` (
  `id` int NOT NULL AUTO_INCREMENT,
  `store_id` int DEFAULT 1 COMMENT '门店ID',
  `category_id` int DEFAULT NULL COMMENT '分类ID',
  `name` varchar(100) NOT NULL COMMENT '套餐名称',
  `name_en` varchar(100) DEFAULT NULL COMMENT '英文名',
  `price` decimal(10,2) DEFAULT 0.00 COMMENT '套餐价',
  `original_price` decimal(10,2) DEFAULT 0.00 COMMENT '原价（划线价）',
  `image` varchar(500) DEFAULT NULL COMMENT '图片',
  `description` varchar(500) DEFAULT NULL COMMENT '描述',
  `items` json DEFAULT NULL COMMENT '套餐菜品JSON: [{goods_id, name, qty, price}]',
  `sort` int DEFAULT 0 COMMENT '排序',
  `status` tinyint DEFAULT 1 COMMENT '状态 1上架 0下架',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_store_id` (`store_id`),
  KEY `idx_category_id` (`category_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='套餐';

-- 7. 角色表
DROP TABLE IF EXISTS `tbl_role`;
CREATE TABLE `tbl_role` (
  `id` int NOT NULL AUTO_INCREMENT,
  `store_id` int DEFAULT 1 COMMENT '门店ID',
  `name` varchar(50) NOT NULL COMMENT '角色名称',
  `description` varchar(255) DEFAULT NULL COMMENT '角色描述',
  `permissions` json DEFAULT NULL COMMENT '权限JSON数组',
  `sort` int DEFAULT 0 COMMENT '排序',
  `status` tinyint DEFAULT 1 COMMENT '状态',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_store_id` (`store_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='角色';

-- 8. 角色权限关联表（冗余表，方便查询）
DROP TABLE IF EXISTS `tbl_role_permission`;
CREATE TABLE `tbl_role_permission` (
  `id` int NOT NULL AUTO_INCREMENT,
  `role_id` int NOT NULL COMMENT '角色ID',
  `permission_key` varchar(100) NOT NULL COMMENT '权限标识（如：order.create, member.edit）',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `idx_role_permission` (`role_id`,`permission_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='角色权限关联';

-- 9. 订单支付记录表
DROP TABLE IF EXISTS `tbl_order_payment`;
CREATE TABLE `tbl_order_payment` (
  `id` int NOT NULL AUTO_INCREMENT,
  `store_id` int DEFAULT 1 COMMENT '门店ID',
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
  PRIMARY KEY (`id`),
  KEY `idx_order_id` (`order_id`),
  KEY `idx_order_no` (`order_no`),
  KEY `idx_method` (`method`),
  KEY `idx_paid_at` (`paid_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='订单支付记录';

-- 10. 会员等级表
DROP TABLE IF EXISTS `tbl_member_level`;
CREATE TABLE `tbl_member_level` (
  `id` int NOT NULL AUTO_INCREMENT,
  `store_id` int DEFAULT 1 COMMENT '门店ID',
  `name` varchar(50) NOT NULL COMMENT '等级名称（如：普通会员、银卡、金卡、铂金）',
  `level` int DEFAULT 1 COMMENT '等级数值（越大等级越高）',
  `discount` decimal(5,2) DEFAULT 100.00 COMMENT '折扣百分比（100=不打折，90=9折）',
  `upgrade_threshold` decimal(10,2) DEFAULT 0.00 COMMENT '升级所需累计消费金额',
  `recharge_gift` decimal(10,2) DEFAULT 0.00 COMMENT '充值赠送比例（如充100送10=10）',
  `points_rate` int DEFAULT 1 COMMENT '积分倍率（消费1元得N积分）',
  `description` varchar(255) DEFAULT NULL COMMENT '权益描述',
  `sort` int DEFAULT 0 COMMENT '排序',
  `status` tinyint DEFAULT 1 COMMENT '状态',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  `updated_at` datetime DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_store_id` (`store_id`),
  KEY `idx_level` (`level`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci COMMENT='会员等级';

-- ============================================================
-- 初始化数据
-- ============================================================

-- 默认门店
INSERT INTO `tbl_store` (`id`, `store_name`, `store_code`, `phone`, `address`, `business_hours`, `status`) VALUES
(1, '默认门店', 'S001', '', '', '08:00-22:00', 1);

-- 默认角色
INSERT INTO `tbl_role` (`id`, `store_id`, `name`, `description`, `permissions`, `sort`, `status`) VALUES
(1, 1, '店长', '拥有全部权限', '["*"]', 1, 1),
(2, 1, '收银员', '点餐、结账、交接班', '["order.create","order.pay","shift.view","shift.confirm","goods.view","table.view"]', 2, 1),
(3, 1, '服务员', '点餐、桌台操作', '["order.create","order.edit","table.view","table.open","table.close"]', 3, 1);

-- 默认会员等级
INSERT INTO `tbl_member_level` (`id`, `store_id`, `name`, `level`, `discount`, `upgrade_threshold`, `recharge_gift`, `points_rate`, `sort`, `status`) VALUES
(1, 1, '普通会员', 1, 100.00, 0.00, 0.00, 1, 1, 1),
(2, 1, '银卡会员', 2, 98.00, 500.00, 5.00, 1, 2, 1),
(3, 1, '金卡会员', 3, 95.00, 2000.00, 10.00, 2, 3, 1),
(4, 1, '铂金会员', 4, 90.00, 5000.00, 15.00, 3, 4, 1);

-- 默认菜品分类
INSERT INTO `tbl_goods_category` (`id`, `store_id`, `name`, `name_en`, `sort`, `status`) VALUES
(1, 1, '热销推荐', 'Hot', 1, 1),
(2, 1, '主食', 'Main Course', 2, 1),
(3, 1, '炒菜', 'Stir Fry', 3, 1),
(4, 1, '汤品', 'Soup', 4, 1),
(5, 1, '饮品', 'Drinks', 5, 1),
(6, 1, '甜点', 'Dessert', 6, 1);

SET FOREIGN_KEY_CHECKS = 1;

-- ============================================================
-- 执行完成
-- ============================================================
