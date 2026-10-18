-- ==================================================================
-- 0004_order_keys.sql  ▸  订单支付凭据（安全修复）
-- 来源: dbBAK/20261006_create_tbl_order_keys.sql（2026-10-06）
-- 用途: 顾客 H5 匿名支付（pos-order-pay / table-checkout）须携带下单签发的 orderKey，
--       防止局域网内对任意订单伪造收款/免密结账
-- ==================================================================

CREATE TABLE IF NOT EXISTS tbl_order_keys (
  order_id INT NOT NULL PRIMARY KEY,
  order_key VARCHAR(32) NOT NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uk_key (order_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='顾客点餐订单支付凭据（匿名支付须持此凭据）';
