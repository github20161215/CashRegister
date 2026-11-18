-- ==================================================================
-- 20261106_03_m1_role_shops_guard.sql  ▸  M1-R2 角色门店不变量
-- 来源: Codex M1-R1 复验 P0-3-A（data_scope=all 角色可被店长分配给员工）
-- 内容:
--   1) 归一化历史非法行：shop_code<>'' 且 data_scope='all' → 降级为 shop
--      （保留 shop_code/角色名/员工引用，不破坏登录）
--   2) 增加 CHECK 约束：data_scope='all' 必须 shop_code=''
-- 依赖: tbl_roles（20261106_01/02）
-- 幂等: 归一化可重复执行；CHECK 先查 information_schema
-- ==================================================================

SET NAMES utf8mb4;

-- 1) 历史非法行安全降级：不改变 shop_code，避免与同名全局角色冲突/员工掉角色
UPDATE `tbl_roles`
   SET `data_scope` = 'shop'
 WHERE `data_scope` = 'all' AND `shop_code` <> '';

-- 2) CHECK 约束
SET @has_check := (
  SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
   WHERE CONSTRAINT_SCHEMA = DATABASE()
     AND TABLE_NAME = 'tbl_roles'
     AND CONSTRAINT_NAME = 'chk_role_all_scope_global'
     AND CONSTRAINT_TYPE = 'CHECK'
);
SET @sql := IF(@has_check = 0,
  'ALTER TABLE `tbl_roles` ADD CONSTRAINT `chk_role_all_scope_global` CHECK (`data_scope` <> ''all'' OR `shop_code` = '''')',
  'SELECT ''skipped_existing: tbl_roles.chk_role_all_scope_global''');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
