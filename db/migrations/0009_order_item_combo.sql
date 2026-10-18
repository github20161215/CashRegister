-- 0009 套餐下单落库口径：主行 + 子菜行
--
-- 一行套餐在 tbl_order_items 里落成：
--   主行   product_id=0，product_name='套餐·xx'，price=套餐价+换购加价，combo_id>0
--   子菜行 product_id=真实菜品，price=0，spec='套餐·xx'，combo_id>0
-- 子菜行必须带真实 product_id —— 后厨按档口出单、库存按菜品扣减、KDS 划菜都靠它；
-- 主行只承载套餐价，不参与后厨出单（product_id<=0 的行被 stallKitchenPrint 跳过）。
--
-- combo_id 用于把「套餐子项」与「赠品行」区分开：两者 price 都是 0，
-- 但赠品行 combo_id=0。买赠核算里按 combo_id=0 过滤，避免套餐子项被当成赠品。
ALTER TABLE `tbl_order_items`
  ADD COLUMN `combo_id` int unsigned NOT NULL DEFAULT 0 COMMENT '所属套餐 tbl_combos.id，0=单品' AFTER `spec`;
