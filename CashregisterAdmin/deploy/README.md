# 部署文件

本目录保存线上实际使用的入口配置副本：

- `docker-compose.yml`：服务器 `/opt/cashregister/deploy/docker/docker-compose.yml`
- `admin-download-ssl.conf`：服务器 Nginx `conf.d/admin-download-ssl.conf`
- `admin.env.example`：后台运行配置示例，不放真实密钥

关键目录：

```text
/CashregisterAdmin/public
/CashregisterAdmin/download-public
/CashregisterAdmin/storage
/srv/lishoufu-downloads/releases
/srv/lishoufu-admin-backups
/etc/lishoufu-admin/admin.env
/etc/lishoufu/license-signing/private.key
```

`private.key` 必须放在 Web 根目录之外，容器内通过只读密钥挂载读取。
