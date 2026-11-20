-- 2026-11-19 后厨档口按单据类型独立开关/份数
-- 新增 stall_ticket_rules；旧 tbl_stalls.ticket_types / copies 只作为迁移来源。
--
-- 迁移口径：
--   make            旧值为空（旧默认制作单）或含「制作单」→ 开启，份数取旧 copies；
--   refund_cancel   当前事件链会自动打印退菜/撤台 → 保留开启，份数取旧 copies；
--   rush            当前事件链会自动打印催菜单 → 保留开启，份数取旧 copies；
--   transfer_merge  当前没有转台/并台打印事件 → 默认关闭，份数 1；
--   客单            丢弃，不再生成后厨规则（客单只走前台 front_doc_types.guest）。
--
-- 幂等：只为「完全没有规则行」的档口插入四类规则；重跑不覆盖门店后来修改的开关/份数。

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

INSERT INTO `stall_ticket_rules`
  (`shop_code`, `stall_id`, `doc_type`, `copies`, `enabled`, `created_at`, `updated_at`)
SELECT
  s.`shop_code`,
  s.`id`,
  d.`doc_type`,
  GREATEST(1, LEAST(5, COALESCE(s.`copies`, 1))),
  CASE d.`doc_type`
    WHEN 'make' THEN
      IF(TRIM(COALESCE(s.`ticket_types`, '')) = ''
         OR FIND_IN_SET('制作单', COALESCE(s.`ticket_types`, '')) > 0, 1, 0)
    WHEN 'transfer_merge' THEN 0
    ELSE 1
  END,
  NOW(),
  NOW()
FROM `tbl_stalls` s
CROSS JOIN (
  SELECT 'make' AS `doc_type`
  UNION ALL SELECT 'refund_cancel'
  UNION ALL SELECT 'transfer_merge'
  UNION ALL SELECT 'rush'
) d
LEFT JOIN (
  SELECT DISTINCT `shop_code`, `stall_id`
    FROM `stall_ticket_rules`
) r ON r.`shop_code` = s.`shop_code` AND r.`stall_id` = s.`id`
WHERE r.`stall_id` IS NULL;
