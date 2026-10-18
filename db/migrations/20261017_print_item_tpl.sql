-- ============================================================
-- 2026-10-17 打印细化：菜品级档口例外 + 半自定义小票模板
--
-- 一、stall_item_map  —— 单品例外（分类为默认，单品只存「差异」）
--    action=add     ：该菜品额外打到这个档口（分类没分给它）
--    action=exclude ：该菜品不打这个档口（分类默认分给它，但本店不需要）
--    唯一键保证「菜品 × 档口」只有一条。
--
-- 二、tbl_ticket_templates —— 半自定义票面
--    stall_id=0 为全局默认；stall_id>0 为该档口专属（优先）。
--    layout 为 JSON，见 TblgoodsTicketTrait::defaultTicketLayout()。
--
-- 三、tbl_stalls 补齐打印规则五列（生产库缺失，本地库已有则跳过）
--    ticket_types / copies / areas / tpl_header / tpl_footer
-- ============================================================

CREATE TABLE IF NOT EXISTS `stall_item_map` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `shop_code` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '所属店铺',
  `product_id` int unsigned NOT NULL DEFAULT '0' COMMENT '菜品ID tbl_products.id',
  `stall_id` int unsigned NOT NULL DEFAULT '0' COMMENT '档口ID tbl_stalls.id',
  `action` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'add' COMMENT 'add=额外加打 exclude=本档口不打',
  `created_at` datetime DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uk_prod_stall` (`shop_code`,`product_id`,`stall_id`),
  KEY `idx_stall` (`stall_id`),
  KEY `idx_shop` (`shop_code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='档口单品例外表';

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

-- 生产库补齐档口打印规则列（本地库已存在时请勿重复执行）
ALTER TABLE `tbl_stalls`
  ADD COLUMN `ticket_types` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '制作单' COMMENT '该档口出的单据类型，逗号分隔：制作单,客单' AFTER `auto_print`,
  ADD COLUMN `copies` tinyint NOT NULL DEFAULT '1' COMMENT '每单打印份数 1-5' AFTER `ticket_types`,
  ADD COLUMN `areas` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '生效桌台区域，逗号分隔；空=全部区域' AFTER `copies`,
  ADD COLUMN `tpl_header` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '自定义票头文字' AFTER `areas`,
  ADD COLUMN `tpl_footer` varchar(200) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' COMMENT '自定义票尾文字' AFTER `tpl_header`;
