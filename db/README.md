# 数据库结构与迁移管理

餐饮收银系统（CashRegisterSys）数据库：MySQL 8.0，库名 `CashRegister`，字符集 `utf8mb4`。

## 为什么有这套东西

此前数据库结构变更是「手工在数据库里改」，SQL 脚本散落在 5 个不同目录，
**`migrations/` 只有一个 9 月的建表文件**。最严重的是 **`tbl_kds_tickets`（KDS 票行表，
后厨屏核心表）全仓库没有任何建表脚本** —— 换机器或重建库时，KDS 会直接崩且无法恢复。

现在统一到 `db/` 目录，做到：**任何机器都能从零重建出结构完全一致的库。**

## 目录说明

```
db/
  schema.sql          ← 全量结构快照（82 张表，一键重建）
  migrations/         ← 增量变更脚本（按编号顺序执行）
    0001_init.sql             初始表结构 + 初始化数据（10 张表）
    0002_stock.sql            库存管理模块（商品表补列 + 库存/仓库/供应商/盘点/采购）
    0003_kds.sql              KDS 后厨屏（设备表 + 票行表 + 档口映射）★ 补齐的历史盲区
    0004_order_keys.sql       订单支付凭据（匿名支付防伪造）
    0005_kds_print_conf.sql   KDS 打印配置列
  README.md           ← 本文件
```

## 怎么用

### 场景 1：新机器 / 灾难恢复 —— 一键重建（推荐）

```bash
mysql -u wsluser -pCashRegister -e "CREATE DATABASE CashRegister CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci"
mysql -u wsluser -p CashRegister < db/schema.sql
```

`schema.sql` 只含**结构**，不含业务数据。执行完即为一个空库，可直接跑系统。
所有语句都是 `CREATE TABLE IF NOT EXISTS`，**可重复执行**。

### 场景 2：已有库、只想补增量变更

```bash
mysql -u wsluser -p CashRegister < db/migrations/0003_kds.sql
```

增量脚本按发布 manifest 执行，runner 会记录文件名和 SHA-256，并拒绝重复执行时
checksum 发生变化：

```bash
cd deploy/docker
docker compose --profile migrate run --rm migrate
```

禁止使用 `db/migrations/*.sql`：该 glob 会依次执行 `_down.sql` 和
`20261023_purge_0000_quick_table.sql`。回滚文件只允许在明确回滚窗口内单独执行。
非 Docker 开发环境直接运行 `db/scripts/apply_manifest.sh <manifest>`。
隔离快照做第二遍幂等验证时设置 `MIGRATION_REAPPLY=1`；生产执行禁止设置该变量。

### 场景 3：改了表结构，要留痕

新增一个编号脚本，编号 = 当前最大编号 + 1：

```bash
db/migrations/0006_xxx.sql
```

**要求**：
1. 幂等（`CREATE TABLE IF NOT EXISTS`；改列用 `information_schema` 判断，参考 `0005` 的样板）
2. 文件头写清「来源 / 内容 / 依赖哪张基线表」
3. **改完必须同步更新 `db/schema.sql`**（重新导出，见下）

## 重新生成 schema.sql

结构变更并验证无误后，重新导出快照，保持与库一致：

```bash
cd backend-interface-yii2.0.55
php db_export.php schema     # 输出到 db/schema.sql
```

## 两条路径的关系（重要）

| | schema.sql | migrations/ |
|---|---|---|
| 定位 | **权威快照**，新库/恢复用 | **变更历史**，追溯用 |
| 内容 | 当前全部 82 张表的最终结构 | 每个时间点的增量动作 |
| 幂等 | ✅ | ✅ |
| 何时用 | 建新库、救急恢复 | 给老库补变更、查"这列什么时候加的" |

**新库只用 `schema.sql` 即可**（不必逐个跑 migrations —— 那样反而慢且依赖顺序）。
`migrations/` 的价值是**可追溯**：想知道某个表/列是哪次变更加的，翻这里。

## 已知注意事项

- **`0002_stock.sql` 依赖基线表 `tbl_products`**：若在空库上单独跑，会跳过商品表补列
  （脚本内 `@has_products` 守卫），只建库存相关表。正常用法（基线 + 增量）不受影响。
- **`0005_kds_print_conf.sql` 用了 `PREPARE/EXECUTE` 动态 SQL**：用 `mysql < file` 或
  `mysqli::multi_query` 执行正常；用 **PDO 逐条 `exec()` 会因未缓冲结果集报 2014 错误**。
  （这是 PDO 的限制，不是脚本问题。）
- schema.sql 由 `db_export.php` 自动生成，**请勿手工编辑**；要改结构请改库 + 写增量脚本，
  然后重新导出。
- 数据库连接：`wsluser / wsluser @ 127.0.0.1:3306`。
