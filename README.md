# 立收富 · 餐饮收银系统（云版）

面向中小餐饮门店的一体化收银系统：门店数据集中在服务端，收银端、点餐宝、后厨屏、顾客端多端共享同一份数据，设备按机器码绑定门店。

## 组成

| 目录 | 说明 | 技术栈 |
|---|---|---|
| `CashRegister/` | 收银端（Windows 桌面，内嵌 WebView2 前端页面） | .NET 8 / .NET 6 + WPF + WebView2 |
| `backend-interface-yii2.0.55/` | 服务端 API（所有端共用） | PHP 8 + Yii2 |
| `uniapp-boss/` | 老板端（经营数据、员工、权限、配置） | uni-app |
| `uniapp-waiter/` | 点餐宝（服务员点餐 / 开台 / 转台并台） | uni-app |
| `uniapp-kds/` | 后厨 KDS 屏 | uni-app |
| `uniapp-h5/` | 顾客扫码点餐 H5 | uni-app |
| `db/` | 数据库结构与迁移脚本 | MySQL 8 |
| `tools/` | 打印代理等辅助工具 | PHP |

## 主要能力

- 桌台图：开台、转台、并台（合台统一结账）、预订、清台
- 点餐下单、加菜、退菜、沽清、套餐、规格
- 后厨分单：按菜品分类 / 单品例外路由到档口，支持票据类型、打印份数、半自定义小票模板
- 结账：现金 / 扫码 / 会员余额、挂单取单、并台组统一结账、退款
- 会员、优惠券、储值、促销
- 老板端：营业报表、员工与权限、门店与设备管理

## 快速开始

### 1. 服务端

```bash
cd backend-interface-yii2.0.55
cp config/db.example.php config/db.php   # 填数据库连接（db.php 不入库）
composer install
php -S 127.0.0.1:8081 -t web web/index.php
```

环境变量（可选，优先级高于 db.example.php 中的默认值）：

| 变量 | 用途 |
|---|---|
| `DB_DSN` / `DB_USER` / `DB_PASS` | 数据库连接 |
| `COOKIE_VALIDATION_KEY` | 框架 cookie 校验密钥（本项目无 session，仅框架内部使用） |
| `LICENSE_ENFORCEMENT` | 商业授权强制开关，默认 `0`；完成许可证部署后再开启 |
| `LICENSE_PUBLIC_KEYS_JSON` | 厂商 Ed25519 公钥 keyring |
| `LICENSE_QR_KEYS_JSON` / `LICENSE_QR_CURRENT_KEY` | H5 桌台 QR AES keyring |
| `LICENSE_SERVICE_*` | 厂商在线租约服务的 HTTPS/mTLS 配置 |
| `LICENSE_RENTAL_DEVICE_ID` | 在线租约绑定的稳定设备 ID |

### 2. 数据库

```bash
mysql -u <user> -p -e "CREATE DATABASE CashRegister CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci"
mysql -u <user> -p CashRegister < db/schema.sql
cd deploy/docker
docker compose --profile migrate run --rm migrate
```

禁止使用 `db/migrations/*.sql` 直接遍历：目录内含 `_down.sql` 回滚脚本和
`20261023_purge_0000_quick_table.sql` 数据清理脚本，误执行会删除表或历史数据。
每个发布批次必须使用显式 manifest，并保留 `schema_migrations` 的校验和。
非 Docker 开发环境也可直接运行 `db/scripts/apply_manifest.sh <manifest>`。
快照幂等演练在第二遍使用 `-e MIGRATION_REAPPLY=1`，让 runner 真正再次执行 SQL；
该开关不得用于生产库。

### 3. 收银端

```bash
cd CashRegister
dotnet build                       # .NET 8（Win10/11）
dotnet publish -c Release -f net6.0-windows -r win-x64 --self-contained true -o deploy/win7-publish
```

首次运行需在程序目录放置 `server.json` 指向服务端：

```json
{ "url": "http://127.0.0.1:8081/" }
```

### 4. uni-app 各端

```bash
cd uniapp-boss   # 或 uniapp-waiter / uniapp-kds / uniapp-h5
npm install
npm run dev:h5   # 或使用 HBuilderX 运行到对应平台
```

多语言源文件统一维护在 `shared/i18n/`。修改后执行：

```bash
node tools/sync-i18n.js
node tools/i18n-tests.js
```

## 说明

- 仓库只包含源码与结构脚本，**不含任何密钥、证书、生产地址、业务数据备份**。
- 数据库账号密码、cookie 校验密钥一律通过本地 `config/db.php` 或环境变量提供。
- 客户端与打印代理的运行产物（`deploy/`、`*.exe`、`*.dll`）不入库。
