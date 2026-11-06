# 立收富业务管理后台

独立于官网和收银 API 的内部管理后台，提供：

- 管理员登录、密码修改和操作审计
- 离线安装实例登记
- Ed25519 离线许可证签发与下载
- 安装包列表、SHA-256 校验
- 有期限、次数限制的下载链接

## 运行环境

- PHP 8.3 + PDO SQLite + Sodium
- Nginx
- 独立 SQLite 数据文件

## 目录

```text
public/             admin.zs-sy.com 的 Web 根目录
download-public/    download.zs-sy.com 的受控下载入口
app/                应用代码
migrations/         数据库结构
scripts/            初始化和运维脚本
storage/            运行时数据，不得作为 Web 根目录
```

每日备份由 `scripts/backup.php` 执行，备份文件不得与 Web 根目录重合。

## 本地检查

```powershell
php -l app\bootstrap.php
php -l app\LicenseSigner.php
php -l public\index.php
php -l download-public\index.php
php -l scripts\init.php
```

## 部署说明

部署依赖两处服务器挂载：

```text
/CashregisterAdmin/storage -> /var/lib/lishoufu-admin
/srv/lishoufu-downloads/releases -> /downloads
```

许可证私钥通过容器只读密钥挂载提供，不能放进 Web 根目录。
