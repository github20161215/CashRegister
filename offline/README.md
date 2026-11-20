# 收银机一体离线包 — 实施与打包手册 v1.0（2026-10-31）

> 本手册把 `docs/收银机一体离线包方案-v1.3-2026-10-31.md` 归纳为可执行流程。
> 方案已通过 Codex 条件验收；本手册用于 OFF-01～OFF-08 实施、门禁和后续重复打包。
> 当前不 commit、不 push、不生成正式交付包、不修改生产。

## 1. 目标与边界

一台 Windows 10/11 收银机同时运行：

- 本地 Yii2/PHP 服务端；
- MySQL 8；
- Nginx + PHP-CGI；
- PrintWorker；
- CashRegister 收银端；
- 老板端、点餐宝、KDS、顾客 H5 通过店内 WiFi 同源访问。

不依赖公网、Docker、WSL、云服务。MySQL 仍只监听 `127.0.0.1:3306`；业务端口 `8081` 自 2026-11-20 起安装后默认监听 `0.0.0.0`，主机与同一局域网设备可同时访问。Windows 防火墙只放行 TCP 8081，规则覆盖 Domain/Private/Public 配置文件但仅限 `LocalSubnet`，即使 Windows 将店内网络判为 Public 也能供局域网设备访问，仍不对公网开放。

## 2. 目录与端口

```text
C:\Lishoufu\                       只读程序
  server\backend\                  Yii2 + vendor
  server\php\  server\mysql\  server\nginx\  server\services\  server\tools\
  web\h5\  web\boss\  web\kds\  web\waiter\
  cashier\  webview2\

%ProgramData%\Lishoufu\            全部可写数据
  config\offline.env  config\server.json  config\installation.json
  mysql\data\  data\uploads\  data\runtime\  data\cache\  data\logs\
  license\  backups\  diagnostics\
```

| 端口 | 监听 | 用途 |
|---:|---|---|
| 8081 | 0.0.0.0（默认，局域网/本机）；可用 switch 脚本临时改回 127.0.0.1 | 四端 + 收银端 API/静态站点 |
| 8082 | 127.0.0.1 | `LishoufuSvc` 改址/配置 API |
| 9000 | 127.0.0.1 | Nginx → PHP-CGI |
| 3306 | 127.0.0.1 | MySQL |
| 9100 | 打印机网段 | 网口打印 |

## 3. 固定运行时（OFF-01）

清单：`offline/runtime-manifest.json`。

| 组件 | 版本 | 校验 |
|---|---|---|
| PHP | 8.3.36-1 NTS x64 | 官方 releases.json SHA-256 |
| MySQL | 8.0.44 portable | 官方 MD5 + 固定 SHA-256 |
| Nginx | 1.26.3 Windows | 固定 SHA-256 |
| WebView2 | 109 Fixed Runtime | SHA-256 + Authenticode |

命令：

```powershell
powershell -NoProfile -ExecutionPolicy Bypass -File offline/scripts/stage-runtime.ps1
powershell -NoProfile -ExecutionPolicy Bypass -File offline/scripts/stage-runtime.ps1 -SkipDownload
powershell -NoProfile -ExecutionPolicy Bypass -File offline/scripts/check-mysql-runtime.ps1
```

OFF-01 门禁：
- `php-extensions.json.ok=true`；
- MySQL 8.0.44 初始化、schema、两个迁移通过，`utf8mb4_0900_ai_ci`；
- Nginx 版本正确；
- WebView2 签名有效；
- 输出 `work/offline-off-01-2026-10-31/` 证据。

## 4. 实施顺序与门禁

严格按以下顺序，每个 WP 完成即出证据，不后补：

| WP | 内容 | 门禁/产出 |
|---|---|---|
| OFF-01 | PHP/MySQL/Nginx/WebView2 staging + 扩展自检 | `stage-report.json`、`php-extensions.json`、MySQL schema 证据 |
| OFF-02 | WinSW 服务包装、启动顺序、`LishoufuSvc` 8082 回环 | 服务 XML、安装/卸载脚本、`netstat` 8082 仅 127.0.0.1 |
| OFF-03 | 安装器、ProgramData/ACL/junction、店铺/管理员/DB 初始化 | `setup.exe`（未授权打包前只出脚本/模板）、`install-report.json` |
| OFF-04 | 离线授权 LicenseGate=1、installation_id、clock、诊断 | 授权导入/到期/吊销/时钟异常矩阵、A5/A15 |
| OFF-09 | 匿名业务写关闭、LicenseGate 路由矩阵、Nginx 两阶段 | A14、401/403/500 矩阵。2026-11-20 起安装默认 `0.0.0.0:8081`，由防火墙限定 TCP 8081 + LocalSubnet（覆盖 Public，防公网） |
| OFF-05 | LAN URL、二维码、四端静态站点、Nginx 路由 | 四端可访问、二维码、localhost/LAN 切换证据 |
| OFF-06 | Codex 条件通过（代码级阻断项已关闭，代码冻结；备份 79 / 恢复 85 / 诊断包 54 / 定时保留 29 / 服务控制 33 / 手工入口 HTTP 19，全部 0 失败）。待 OFF-08 真实环境验收：真实 Windows 服务停启、提权计划任务注册、03:30 实际触发、A10.1 干净 VM/异地介质恢复 | `work/offline-off-06-2026-11-01/` |
| OFF-07 | manifest canonical 签名、更新器、回滚、路径/断电测试 | `updater` 脚本、恶意包拒绝报告 |
| OFF-08 | 干净 VM/真机/WiFi/打印机验收 A1–A20 + A10.1 | 验收报告、SHA256SUMS、截图/日志、性能 CSV |

> 2026-11-20 客户上线要求：安装后 8081 默认 `0.0.0.0`，由防火墙规则限制在 TCP 8081 + LocalSubnet（覆盖 Domain/Private/Public，不向公网开放）。MySQL/PHP/配置服务仍全部只监听回环。

## 5. 服务与启动顺序

`LishoufuMySQL → LishoufuPHP → LishoufuWeb → LishoufuSvc → LishoufuPrintWorker → CashRegister.exe`

- MySQL、PHP-CGI、Nginx、LishoufuSvc、PrintWorker 由 WinSW 管理。
- `LishoufuSvc` 只监听 `127.0.0.1:8082`，店长/管理员/老板 token 校验后原子更新 `%ProgramData%\Lishoufu\config\server.json`。
- `C:\Lishoufu` 只读；所有写入落 ProgramData。
- Nginx 配置：`listen-lan.conf`（默认）/ `listen-local.conf`（显式回环）/ `listen.active.conf`（当前生效）。切换失败必须恢复上一个可用配置。
- 工具：`configure-nginx.ps1` 默认生成 `0.0.0.0`；`configure-firewall.ps1` 幂等维护仅 TCP 8081、Domain/Private/Public、LocalSubnet 的入站规则（Public 仍只允许本地子网）；`switch-nginx-listen.ps1` 事务切换/回滚（不再需要 `-AllowLan`）；`update-lan-url.ps1/.php` 在 DHCP 改址后更新 `h5_order_url`、`server.json`、`installation.json` 并输出四端 URL。
- `sync-lan-url.ps1` 注册为开机任务 `LishoufuLanUrlSync`（SYSTEM，延迟 2 分钟，等待 MySQL）：IP 变化时自动更新配置与二维码地址。

## 6. 安全不变量

1. 安装第一秒起 `LICENSE_ENFORCEMENT=1`；未导证只允许 `exempt + recovery`。厂商公钥由授权打包步骤放入 `offline/license/public-keys.json`，安装时落到 `{app}\server\license\public-keys.json` 并写入 `offline.env`；缺失时初始器 fail-closed。`clock.key` 由安装器用 DPAPI `LocalMachine` 保护，运行时由离线 PHP 的 `ffi` 扩展调用 `CryptUnprotectData` 解密，明文密钥不落盘。
2. 默认无匿名业务写；H5 Session、设备绑定、orderKey、KDS token 均需校验。
3. `exportReadOnly` 仅老板/店长/管理员可读导出；普通员工 403；无证全 403。
4. 备份采用信封加密：DEK + 本机 `backup.key` + Argon2id 恢复口令/厂商恢复材料；原机损毁可按 A10.1 在新机恢复。`mysql-root.txt` 和 `admin-initial-password.txt` 永不进入备份/诊断包。
5. 升级 manifest 使用 RFC 8785 canonical 签名；`SHA256SUMS` 不是信任根；payload/migrations/deletions 只能落 `server/web/cashier`。
6. `server.json`、`offline.env`、`mysql-root.txt`、`admin-initial-password.txt`、`clock.key`、许可证、恢复口令/厂商私钥不得明文进入备份、日志或诊断包。

### 6.1 已知限制（2026-11-17）

1. **多端登录共享令牌**：同一员工在所有设备（收银机、点餐宝、老板助手）共用一个
   `tbl_cashiers.token`。可以避免“收银机再次登录把点餐宝顶下线”，但：
   - 任一设备执行退出登录会注销该员工的全部设备；
   - 多台设备并发首次登录仍存在极小的“最后写入者获胜”窗口；
   - 当前**不支持按设备独立注销**。在完成独立设备会话表设计前，不得对外宣称支持
     按设备管理登录。
2. **登录前必须完成数据库迁移**：`tbl_cashiers.must_change_password` 由
   `20261031_03_cashier_must_change_password.sql` 添加。缺少该列时，
   `login / boss-login / sms-login / change-password` 返回 HTTP 503
   `E_SCHEMA_MIGRATION_REQUIRED`，不会静默继续；安装器与升级器在迁移后也会做
   只读列校验，缺列直接判定失败。运维遇到该错误时按正式升级流程执行迁移，
   不要手工改表或跳过检查。

## 7. 备份与灾难恢复

- 每个备份容器随机 32 字节 DEK；AES-256-GCM 加密数据。
- DEK 封装给：
  - 本机 `backup.key`（DPAPI，不入备份）；
  - recovery recipient：Argon2id 口令（`v=19, m=65536, t=3, p=1`；libsodium 不暴露并行度）或厂商 X25519/Ed25519 恢复材料。
- 未配置 recovery recipient 的备份标记 `local-only`，禁止外拷。
- 每日 03:30 由 SYSTEM 计划任务运行 `backup-scheduled.ps1`：写入 `backups\daily`，保留 7 日；每周首个日备份复制到 `backups\weekly`，保留 4 周；`backups\manual` 只由“立即备份”写入，不自动清理。存在 `config\recovery-recipient.json` 时自动备份为 `portable`，否则为 `local-only`。
- 手工入口：`backup-now.ps1`（本机 CLI）、`LishoufuSvc` 回环 `POST /backup/now`、老板端“立即备份”经已认证的 `tblgoods/backup-now` 排队并由 `tblgoods/backup-status` 读取报告（请求不能指定脚本或路径）；每次写 `diagnostics\backup-report.json`、`backups\reports\*` 与脱敏历史。
- 诊断包：`diagnose-instance.ps1` 生成 `diagnostics\Lishoufu-diagnostics-<run>.zip`，含服务/端口/磁盘/扩展/许可证/备份清单与脱敏日志；生成后再扫描，发现 `offline.env`、`mysql-root.txt`、`admin-initial-password.txt`、`clock.key`、`backup.key` 或未脱敏凭据即失败并删除包。
- 恢复入口：已安装服务时使用 `restore-with-services.ps1`。它先写 `backups\maintenance.flag` 并停止/验证 `LishoufuWeb`、`LishoufuPHP`、`LishoufuPrintWorker`、`LishoufuSvc`，再调用核心；成功、失败或回滚后按原状态重启并清除标志。核心在服务在线时拒绝运行，服务已安装时还要求包装器 token。
- 恢复控制并发：包装器先独占 `backups\restore-control.lock`，再原子创建 `maintenance.flag`；核心只接受精确 `Stopped`/`Missing`（`Running`/`StartPending`/`StopPending`/`Paused`/`Unknown` 全部拒绝）；重启失败保留 flag 并写入 `restartFailed`/错误详情；flag 存在时 `backup-instance.php`、定时/手工备份与 retention 全部拒绝。
- 原机完全损毁：新机安装同版本包 → 恢复模式 → 异地备份 + 恢复口令/厂商材料 → 解封 DEK → 认证解密 → SHA 校验 → 按新机隔离授权/凭据 → 导入新许可证。

## 8. 升级包与签名

```text
Lishoufu-Offline-Update-<version>-from-<base>-win10-x64.zip
  manifest.json / manifest.sig
  payload/server/... web/... cashier/...
  SHA256SUMS / SHA256SUMS.sig
```

- manifest 逐文件 `path/size/sha256`；migrations 为 payload 子集。
- canonical 实现固定 `canonicalize@5.1.0`，RFC 8785 官方 Appendix B + golden vectors。
- payload/migrations/deletions 仅允许 `server/`、`web/`、`cashier/`。
- 更新器先验 `manifest.sig`、Authenticode、SHA-256、路径/大小写/symlink/junction，再备份、迁移、替换、健康检查；失败回滚。

## 9. 发布边界

- 本手册和 `offline/` 脚本可以版本化；运行时二进制放 `offline/cache/`/`offline/staging/`，不进入 Git。
- 正式安装包、升级包、`SHA256SUMS`/签名、生产 `update.json` 只在 OFF-08 验收通过且获得明确授权后生成。
- 正式打包前必须运行 `offline/scripts/check-release-keys.ps1` 且退出码为 0；
  `off04-test-key` 只允许在本地/测试构建中用 `-AllowTestKey` 放行，交付包内不得出现。
- 每次交付附：版本、manifest、SHA256SUMS、签名公钥 ID、运行时版本、验收证据目录。

## 10. 当前进度

| WP | 状态 | 证据 |
|---|---|---|
| OFF-01 | 通过（runtime staging） | `work/offline-off-01-2026-10-31/` |
| OFF-02 | 通过（File.Replace 单步原子替换 + 崩溃注入；HTTP 测试断言 200/401/403/400/500、监听 PID=启动 PID、源码 SHA-256；`File.Replace` 后 `server.json` 保留 `Users:R` 的正式 ACL 断言；服务注册待提权 VM） | `work/offline-off-02-2026-10-31/` |
| OFF-03 | 通过（物理 allowlist staging、无 junction/密钥/明文密码；随机初始密码 + 一次性文件；ProgramData ACL 全通过且 fail-closed（OFF-04 后 13/13，含 clock.key/clock.state/license 目录）；模拟安装报告 `success=true`；失败注入：篡改 migration SHA 退出码 2、无成功报告、无残留 mysqld、端口释放、同数据目录修复后重装成功；`fail()` 改为异常并统一最外层 `OFF-03_FAIL`/退出码 2）；setup.iss 未编译、服务未注册 | `work/offline-off-03-2026-10-31/` |
| OFF-04 | 通过（LicenseClock + `tbl_license_clock` + `clock.state` HMAC/DPAPI；installation_id/指纹/request-code；trial/base/entitlement/renewal/revocation/clock-sync 导入；离线 fail-closed：WinSW 硬注入 offline/1，offline.env/db/config-service 缺失或冲突即失败；exportReadOnly 精确状态白名单；`clock.state` 原子替换 + kill 测试；license-import 无效 envelope 真实 HTTP 400；首登改密后 license-import；A5 + A15 注入时钟部分。旧 DB/clock 恢复、同机重装、清空 ProgramData 归 OFF-06/OFF-08，未宣称完成） | `work/offline-off-04-2026-10-31/` |
| OFF-05 | 条件通过后修正，待简短复验（LAN IPv4 自动识别/`--lan-ip`；安装器写 `h5_order_url`、`server.json.lanUrl`、`installation.json`；QR keyring；桌台二维码只写 LAN IP 且空/回环 `h5_order_url` fail-closed、旋转前先校验地址；四端静态站点与 `/uploads`、`/index.php` 路由；127.0.0.1/0.0.0.0 事务切换、失败回滚（2026-11-20 起默认 0.0.0.0，不再需要 `-AllowLan`）；IP 变更改为 journal + DB 事务 + 文件原子替换/失败回滚/`--recover-only` 崩溃恢复，`installation.json` 缺失或非法 JSON 在事务前失败。真实手机扫码、8081 对外开放、防火墙属于 OFF-08/OFF-09） | `work/offline-off-05-2026-10-31/` |
| OFF-06 | Codex 条件通过（代码级阻断项已关闭，代码冻结；备份 79 / 恢复 85 / 诊断包 54 / 定时保留 29 / 服务控制 33 / 手工入口 HTTP 19，全部 0 失败）。待 OFF-08 真实环境验收：真实 Windows 服务停启、提权计划任务注册、03:30 实际触发、A10.1 干净 VM/异地介质恢复 | `work/offline-off-06-2026-11-01/` |
| OFF-07 | 正式实施中：Foundation Hardening + Phase 2 已完成（标准 dotnet test 76/0；MySQL dump/restore、migrations、完整 orchestrator；无正式包/服务/提交；等待验收） | `offline/updater/`、`work/offline-off-07-2026-11-01/` |
| OFF-08 | 待实施；包含 OFF-06 真实环境验收强制门禁：真实 Windows 服务停启、提权计划任务注册、03:30 实际触发、A10.1 干净 VM/异地介质恢复 | 待建 |

> OFF-06 代码已冻结，不再增加功能；OFF-07 已获用户授权完成 Foundation Hardening 和 Phase 2 实现，当前停在 Phase 2 验收；尚未生成正式包、注册服务或进行 OFF-08 真机验收。

发现方案与实现冲突时，先记录证据并回到 v1.3 方案澄清，不自行扩大范围。
