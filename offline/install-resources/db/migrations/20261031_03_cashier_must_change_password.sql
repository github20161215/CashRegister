-- 2026-10-31 首次登录强制改密
-- 新增 tbl_cashiers.must_change_password；安装器创建初始管理员时置 1，
-- 改密成功后置 0。幂等：先查 information_schema。

SET @db = DATABASE();
SET @sql = IF((SELECT COUNT(*) FROM information_schema.COLUMNS
                WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'tbl_cashiers'
                  AND COLUMN_NAME = 'must_change_password') = 0,
  'ALTER TABLE `tbl_cashiers` ADD COLUMN `must_change_password` tinyint(1) NOT NULL DEFAULT ''0'' COMMENT ''首次登录必须修改密码'' AFTER `token_expires_at`',
  'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
