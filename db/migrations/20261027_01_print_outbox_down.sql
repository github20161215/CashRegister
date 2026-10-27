-- ============================================================================
-- 回滚 M-1: 删除打印 Outbox 三表（对应 20261027_01_print_outbox.sql）
-- 安全性：仅删除本迁移创建的三张表；如生产已产生事件/台账数据，需先确认再执行
-- ============================================================================

DROP TABLE IF EXISTS `tbl_print_plan_items`;
DROP TABLE IF EXISTS `tbl_print_events`;
DROP TABLE IF EXISTS `tbl_print_worker_heartbeat`;

SELECT 'rollback 20261027_01 done' AS note;
