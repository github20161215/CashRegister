此目录的 SQL 脚本已统一迁移到项目根的 db/ 目录管理。

  新位置：db/migrations/0001_init.sql（原 p0_new_tables.sql）
  索引说明：db/README.md

为什么搬走：
  原先 SQL 散落在 migrations/、dbBAK/、文档/、CashRegister/ 四处，
  且 tbl_kds_tickets 等表完全没有建表脚本，灾难恢复时无法重建数据库。

本目录保留 p0_new_tables.sql 仅为历史引用，请勿再往此目录新增脚本。
新增变更请写 db/migrations/000N_xxx.sql，并遵守 db/README.md 中的幂等要求。
