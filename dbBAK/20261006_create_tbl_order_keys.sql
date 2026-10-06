-- 安全修复（2026-10-06）：顾客扫码点餐订单支付凭据
-- 顾客 H5 匿名支付（pos-order-pay / table-checkout）必须携带下单时签发的 orderKey，
-- 防止局域网内任意人对任意订单伪造收款/免密结账。收银端/点餐宝凭登录令牌或绑定设备放行。
CREATE TABLE IF NOT EXISTS tbl_order_keys (
  order_id INT NOT NULL PRIMARY KEY,
  order_key VARCHAR(32) NOT NULL,
  created_at DATETIME NOT NULL,
  UNIQUE KEY uk_key (order_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COMMENT='顾客点餐订单支付凭据（匿名支付须持此凭据）';
