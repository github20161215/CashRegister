-- 2026-11-19 撤单/撤台密码、原因与结构化审计
-- 来源：docs/tasks_claude.md（撤单/撤台密码、原因与审计记录需求）
-- 内容：
--   新建 tbl_order_cancel_audits：每次实际作废一个订单写一条；
--   并台组一次撤单涉及多个订单时，每个订单各一条并共享 cancel_batch_id。
-- 依赖基线表：tbl_orders
-- 幂等：CREATE TABLE IF NOT EXISTS；可重复执行。
-- 严禁：明文密码、密码哈希、令牌、密钥（本表不设任何密码字段）。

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
