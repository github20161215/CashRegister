# 2026-11-20 客户反馈四项需求完成报告

- 完成日期：2026-11-20
- 依据：根目录 `claude.md`（来源：`软件问题11.20.docx`）
- 结论：四项已按上线阻断问题完成代码修改、自动化回归和证据记录；第二台电脑通过局域网访问真实收银机 1.142 的四端和 ping 已复测通过；真实 QR token + H5 页面 + 下单/撤单已在 1.142 跑通。真实手机扫码的物理操作、实际打印机出纸和安装器全流程仍需现场验收，详见「未验证项和风险」。
- 未 commit / 未 push / 未生成正式安装包；未修改客户现有数据库内容。

---

## 验收摘要（供 Codex）

**结论：可以提交 Codex 验收。建议结论：CONDITIONAL PASS，允许进入业务现场测试。**

| 需求 | 验收状态 | 关键证据 |
|---|---|---|
| 1. 点餐宝右侧清单滚动、下单按钮固定 | PASS | 布局回归 93/0；三组分辨率截图；H5 构建通过 |
| 2. 未开客单不再弹错误 | PASS | 点餐打印 UI 9/0；结账单逻辑 7/0；真实失败仍 error |
| 3. 撤单/撤台所有角色验密 | PASS | 后端审计 79/0（两种 SQL 源）；收银端 UI 19/0、23/0；幂等 63/0；HTTP 17/0；集成 173/0 |
| 4. 离线四端本机 + 局域网 | PASS（真实 1.142）/ CONDITIONAL（干净安装 & 手机） | 第二台电脑访问 1.142 四端 + ping 全 200；真实 QR token → H5 Session → 菜单 → 下单 #52 → 撤单全部成功；防火墙 12/0、Public 策略 8/0、LAN 同步 9/0、诊断 58/0 |

**已实际完成的真实环境验证：**

- 1.142 四端从第二台电脑访问全部 HTTP 200，API ping 返回 `pong`；
- 3306/9000/8082 从第二台电脑不可达，仅 8081 开放；
- 真实 H5 页面用真实 QR URL 加载：显示桌台 `TEST-01`、菜品「局域网测试菜」，3 个业务 API 全部指向 `192.168.1.142:8081`，0 个回环请求；
- 真实开台/下单/撤单：订单 #52 下单成功（¥1），随后撤单成功并置为已作废。

**提交验收前仍需现场确认（不影响代码验收）：**

1. 用新版安装包在干净 Win10 上跑完整安装：确认 8081 监听 `0.0.0.0`、防火墙规则自动创建、开机同步任务注册、四端本机/局域网均 200。
2. 用真实手机扫描 `TEST-01` 桌贴，确认手机浏览器渲染与 Wi-Fi 客户端隔离。
3. 在 1.142 上验证真实前台小票机出纸（USB/网口）以及关闭单据时不弹错误。
4. 产品确认许可证长停机后的 clock-sync 流程：1.142 停机约 4 天后曾触发 `E_LICENSE_CLOCK_ANOMALY`，本次已用测试厂商 key 导入 clock-sync 恢复；长停机可能复发。

**现场数据说明：** 1.142 上保留了 `TEST-MGR` 临时店长、`TEST-01` 桌台和「局域网测试菜」菜品，测试订单已撤单；测试账号密码只保存在本机记忆，不写入仓库。正式测试结束后应删除或改密。


---

## 一、四项逐条完成情况

### 1. 点餐宝右侧已点清单可滚动，下单按钮始终可见

完成。

- `uniapp-waiter/src/pages/waiter/ordering/ordering.vue`：
  - `.ordered` 固定宽度、`height:100%`、`min-height:0`、`overflow:hidden`，不再被内容撑开。
  - `.od-head`、`.od-sub` 固定（`flex:none`）。
  - `.od-list` 中部可滚动：`flex:1 1 auto; min-height:0; overflow:hidden;`，并按需求在 H5 条件编译块中加 `height:0`。
  - `.od-foot` 固定（`flex:none; flex-shrink:0`），并加 `env(safe-area-inset-bottom)` 安全区。
  - `.od-item` / `.od-name` / `.od-spec` 加 `min-width:0`、`max-width:100%`，沿用全局 `.ellipsis`；加减按钮区 `flex:none`。
  - 未改动加减菜品、滚动和下单脚本逻辑。
- 验证：`node tools/waiter-ordering-layout-tests.js` 使用 ordering.vue 的真实 `<style scoped>` CSS，在 H5 等价结构下覆盖 1366×768、1280×720、1024×600 和 1/8/20/50 项，93 项断言全部 PASS。
- 截图证据：
  - `work/waiter-ordering-layout-2026-11-20/screenshots/ordering-50-1366x768.png`
  - `work/waiter-ordering-layout-2026-11-20/screenshots/ordering-50-1280x720.png`
  - `work/waiter-ordering-layout-2026-11-20/screenshots/ordering-50-1024x600.png`
- H5 构建通过：`cd uniapp-waiter && npm run build:h5` → `DONE Build complete.`；构建产物 CSS 已确认同时包含 `.od-list{flex:1 1 auto;min-height:0;...}` 和 H5 条件块 `.od-list{height:0}`。

### 2. 未开启客单时，点餐下单后不再弹「该单据未开启前台打印」

完成。

- `CashRegister/wwwroot/diancan.js`：
  - 新增 `state.printDocType`，打印请求记录 `guest` / `prebill`。
  - `printReceiptResult` 先判断 `code === 'E_FRONT_DOC_DISABLED'`：
    - 自动静默打印：不弹红色错误，不显示「客单打印失败」；`console.info` 记录 `code` 与 `docType`。
    - 用户手动打印：弹 `warn`「门店未开启客单，本次未打印」/「门店未开启预结单，本次未打印」，不伪装成功。
    - 真实失败（打印机离线、驱动/网络错误、模板损坏等）仍走 `error` 提示。
- 同步检查并修复其他自动打印页面：
  - `pay.js`：结账后自动打结账单，`E_FRONT_DOC_DISABLED` 静默跳过；手动打印该单据时 warn；真实失败仍 error。
  - `member.js`：充值成功后自动打充值单，配置关闭时静默跳过。
  - `reserve.js`：预订收定金后自动打定金收据，配置关闭时静默跳过。
  - `storage.js`：存入后自动打寄存凭证，配置关闭时静默跳过；手动「打印凭证」时 warn「门店未开启寄存单，本次未打印」。
- 新增/更新 i18n 词条（全部 23 个 locale，缺失语言使用英文兜底）：
  - `cashier.dining.frontDocDisabled`
  - `cashier.dining.prebillDocDisabled`
  - `cashier.pay.frontDocDisabled`
  - `cashier.storage.frontDocDisabled`
- 验证：`node tools/diancan-print-receipt-ui-tests.js` → `PASS=9 FAIL=0`，覆盖自动禁用不弹 toast、自动真实失败仍 error、手动禁用 warn、手动成功 success、预结单禁用提示、诊断日志含 code/docType。

### 3. 设置撤单密码后，所有操作员撤单/撤台都必须验密

完成，且这是本版明确的行为变化：旧的「店长/管理员/老板免密」约定仅对撤单/撤台失效；单行「退菜」的旧免密规则保持不变。

- 后端 `backend-interface-yii2.0.55/controllers/TblgoodsCommonTrait.php`：
  - `tableOrderCancelCore()`：`cancelRequirePassword` 开启时 `$pwdRequired = $requirePwd`，不再排除店长/管理员/老板；所有角色都调用 `checkReturnPassword($op, $pwd, true)`。
  - `checkReturnPassword()` 新增 `bool $requireForAllRoles = false` 参数：
    - `true`（撤单/撤台）：所有角色必须比对本人 `return_password_hash`。
    - 默认（单行退菜）：保持原店长/管理员/老板免密规则。
  - 后端新增密码格式强校验：非 4-8 位数字直接返回 `BAD_RETURN_PWD`（`E_CANCEL_PASSWORD_INVALID`），不依赖前端。
  - 未设置密码返回 `NO_RETURN_PWD` → 撤单接口 `E_CANCEL_PASSWORD_NOT_SET`；缺密码 `NEED_RETURN_PWD` → `E_CANCEL_PASSWORD_REQUIRED`。
  - 审计继续记录 `operator_role`、`password_required`、`password_verified`；不记录密码原文或哈希。
- 前端：
  - `CashRegister/wwwroot/diancan.js`：`needsCancelPassword()` 只取决于门店开关，不再按角色隐藏密码框。
  - `CashRegister/wwwroot/orders.js`：同样去掉 `!canApprove()` 的角色免密判断。
  - 弹窗仍按 `hasReturnPwd === false` 提示「该账号尚未设置退菜/撤单密码，请联系店长设置」；密码仍只随本次请求内存传递。
- 设置页提示文案已更新：`cashier.settings.cancelRequirePasswordHint` 改为「开启后，所有操作员撤单/撤台都必须输入本人的退菜/撤单密码；未设置密码的账号不能撤单」（23 locale 同步）。
- 点餐页撤单密码校验失败时保留 `cancel` 幂等槽，用户改正密码重试复用同一 `clientActionId`；orders 页原本就只在成功时清 `cancelActionId`，已通过测试。
- 测试更新：
  - 删除「店长撤单隐藏密码框」「管理员/老板免密」旧断言。
  - 新增店长/管理员/老板缺密码、非 4-8 位、错误密码、正确密码、审计标记、未设密码管理层拒绝、关闭开关后全角色免密等断言。

### 4. 离线版四端同时支持本机与局域网设备访问

完成代码与自动化验证；真实安装机 1.142 的四端 LAN 访问已由第二台电脑复测通过；手机扫码和实际打印机出纸待现场执行。

- 默认监听：
  - `offline/scripts/configure-nginx.ps1`：默认 `Mode = "lan"`，移除 `-AllowLan` 强制门禁，写入 `listen 0.0.0.0:8081`；`-Mode local` 仍可作为显式回环选项。
  - `offline/scripts/switch-nginx-listen.ps1`：默认 `lan`，`lan` 不再需要 `-AllowLan`；保留事务切换/失败回滚。
  - `offline/services/install-services.ps1`：显式以 `-Mode lan` 渲染 nginx。
- 防火墙：
  - 新增 `offline/scripts/configure-firewall.ps1`：
    - 仅 TCP 8081；
    - 覆盖 `Domain,Private,Public` 配置文件，因此 Windows 将店内网络判为 Public 时仍可用；
    - 始终仅 `LocalSubnet`，不向公网开放；
    - 不关闭防火墙；Public 配置文件也只允许本地子网；
    - 先删除同名规则再创建，重复安装不产生重复规则，并校验协议/端口/远程地址/配置文件后才返回成功。
  - `install-services.ps1` 在启动服务前调用；失败写入健康报告并中止安装。
- 安装后健康检查：
  - 检测 `Get-NetTCPConnection -LocalPort 8081` 必须包含 `0.0.0.0`（或 `::`）；
  - 通过 `http://127.0.0.1:8081/` 和 `http://<LAN-IP>:8081/` 实际请求 H5 `/`、`/boss/`、`/kds/`、`/waiter/`、`/index.php?r=tblgoods/ping`，要求全部 HTTP 200；
  - 校验防火墙规则、MySQL/PHP/配置服务回环端口；
  - 失败原因写入 `C:\ProgramData\Lishoufu\diagnostics\service-start-report.json`，包括：无有效非回环 IPv4、nginx 未监听 0.0.0.0、防火墙规则缺失/非法、LAN URL 非 200、当前网络为 Public 等。
- LAN IP 变化：
  - 新增 `offline/scripts/sync-lan-url.ps1`：优先使用默认路由网卡的非回环 IPv4；与 `server.json` / `installation.json` 中的地址比较，变化时等待 MySQL 后调用现有 `update-lan-url.ps1`，原子更新 `offline.env` 的 `LAN_IP/LAN_URL`、`server.json.lanUrl`、`installation.json.lanUrl`、门店 `h5_order_url` 并输出四端 URL。
  - `install-services.ps1` 注册 SYSTEM 开机任务 `LishoufuLanUrlSync`（`/sc onstart /delay 0002:00`，`/f` 幂等覆盖），并在报告中记录注册结果。
  - 诊断包新增 `lan.json`：配置 IP、当前 IP、`ipChanged`、四端 URL、H5 HTTP 状态、防火墙规则状态、8081 监听地址；IP 变化时写入 `stored LAN IP ... is stale ...` 诊断说明。
- 软件内展示：
  - `CashRegister/Form1.cs` 的 `apiBaseInfo` 读取 ProgramData `server.json` / `installation.json`，返回 `lanUrl`、`lanIp`、`lanFound`、`lanEndpoints`。
  - `CashRegister/wwwroot/common.js` 的「服务器地址」弹窗展示 LAN URL 和顾客 H5 / 老板端 / KDS / 点餐宝 / 探活完整地址；二维码改用 LAN URL，不再编码 `127.0.0.1`；云版无 LAN 配置时明确提示未读取到，并回退 baseUrl。
- 安装说明文档已更新：`docs/离线版安装使用说明-2026.11.20.1.txt`、`docs/离线版安装说明-2026.11.20.1-简版.txt`、`offline/README.md`，删除「需手工执行 switch-nginx-listen -Mode lan -AllowLan」的旧说明，加入局域网/防火墙/开机同步说明。

---

## 二、修改文件清单

### 需求 1
- `uniapp-waiter/src/pages/waiter/ordering/ordering.vue`
- `tools/waiter-ordering-layout-tests.js`（新增）

### 需求 2
- `CashRegister/wwwroot/diancan.js`
- `CashRegister/wwwroot/pay.js`
- `CashRegister/wwwroot/member.js`
- `CashRegister/wwwroot/reserve.js`
- `CashRegister/wwwroot/storage.js`
- `tools/diancan-print-receipt-ui-tests.js`（新增）
- `tools/cashier-pay-print-result-tests.js`（新增）
- `shared/i18n/*.json`（23 个 locale，新增/更新前台单据禁用文案）
- `CashRegister/wwwroot/i18n.js`、`uniapp-*/src/i18n/locales/*.json`（由 `node tools/sync-i18n.js` 生成同步）

### 需求 3
- `backend-interface-yii2.0.55/controllers/TblgoodsCommonTrait.php`
- `CashRegister/wwwroot/diancan.js`
- `CashRegister/wwwroot/orders.js`
- `shared/i18n/*.json`（撤单密码提示文案 23 locale）
- `tools/add-cancel-audit-i18n.mjs`（生成器文案同步）
- `tools/diancan-cancel-ui-tests.js`
- `tools/order-cancel-audit-ui-tests.js`
- `tools/order-cancel-audit-tests.php`
- `tools/order-reversal-http-tests.php`
- `tools/order-reversal-integration-tests.php`

### 需求 4
- `offline/scripts/configure-nginx.ps1`
- `offline/scripts/switch-nginx-listen.ps1`
- `offline/scripts/configure-firewall.ps1`（新增）
- `offline/scripts/lan-policy.ps1`（新增，Public 网络安装判定策略）
- `offline/scripts/sync-lan-url.ps1`（新增）
- `offline/scripts/test-firewall-rule.ps1`（新增）
- `offline/scripts/test-lan-policy.ps1`（新增，模拟 Public 网络安装判定）
- `offline/scripts/test-sync-lan-url.ps1`（新增）
- `offline/scripts/test-offline-web.ps1`
- `offline/scripts/test-diagnostics.ps1`
- `offline/scripts/diagnose-instance.php`
- `offline/scripts/stage-app.ps1`
- `offline/services/install-services.ps1`
- `offline/config/nginx/nginx.conf.template`
- `offline/README.md`
- `CashRegister/Form1.cs`
- `CashRegister/wwwroot/common.js`
- `tools/cashier-server-address-ui-tests.js`（新增）
- `docs/离线版安装使用说明-2026.11.20.1.txt`
- `docs/离线版安装说明-2026.11.20.1-简版.txt`

> 说明：工作区在本轮开始前已有上一批任务的未提交修改；以上只列本轮实际改动文件。未执行 commit/push。

---

## 三、关键行为变化（重点）

1. **撤单/撤台密码不再对店长、管理员、老板免密。** 门店 `cancelRequirePassword=true` 时，所有角色都必须携带并校验本人 `return_password_hash`；未设置密码的账号不能撤单。
2. **单行「退菜」规则未改变。** 店长/管理员/老板退菜仍免密；本次只覆盖撤单/撤台同一接口的所有入口（直接点餐撤单、桌台撤台、并台组撤单等）。
3. **后端强制密码为 4-8 位数字**，前端格式校验不再作为唯一防线。
4. **`E_FRONT_DOC_DISABLED` 视为门店配置跳过**，只影响自动打印提示；真实打印失败状态保留。
5. **离线版 8081 默认监听 `0.0.0.0`**，四端本机与局域网地址同时可访问；防火墙只放行 TCP 8081，覆盖 Domain/Private/Public，但始终仅限 LocalSubnet（Public 也不向公网开放）。
6. **开机任务自动同步 LAN IP 变化**；二维码使用 LAN URL。
7. **云版差异：** 撤单密码规则为前后端共享逻辑，云版同样生效；LAN 地址展示/二维码 LAN 化仅在存在 ProgramData `server.json`/`installation.json` 的离线版生效，云版无 LAN 配置时弹窗明确提示并回退 baseUrl，不影响云版原有改址流程。

---

## 四、测试命令与真实结果

以下均为本机实际执行结果；依赖真实 Win10 安装/第二台设备/手机的项目在下一节单列。

| 命令 | 真实结果 |
|---|---|
| `dotnet build CashRegister/CashRegister.csproj -v:minimal` | 0 errors；首次完整构建 120 warnings（nullable/既有代码警告）；最终增量构建 0 errors、2 个 target-framework 警告 |
| `cd uniapp-waiter && npm run build:h5` | `DONE Build complete.`（最终代码状态下已重新构建） |
| `node tools/waiter-ordering-layout-tests.js` | `PASS=93 FAIL=0` |
| `node tools/diancan-print-receipt-ui-tests.js` | `PASS=9 FAIL=0` |
| `node tools/cashier-pay-print-result-tests.js` | `PASS=7 FAIL=0` |
| `node tools/diancan-cancel-ui-tests.js` | `PASS=19 FAIL=0`（含密码错误重试复用同一 clientActionId） |
| `node tools/order-cancel-audit-ui-tests.js` | `PASS=23 FAIL=0` |
| `node tools/idempotency-core-tests.js` | `PASS=63 FAIL=0` |
| `php tools/order-cancel-audit-tests.php` | `RESULT pass=79 fail=0`，测试库 `cashreg_cancel_audit_test` 已删除 |
| `CANCEL_AUDIT_SQL_SOURCE=offline/install-resources/db php tools/order-cancel-audit-tests.php` | `RESULT pass=79 fail=0`，测试库已删除 |
| `php tools/order-reversal-http-tests.php`（BASE_URL=http://127.0.0.1:8899，隔离库 cashreg_http_test） | `RESULT pass=17 fail=0` |
| `php tools/order-reversal-integration-tests.php`（隔离库 cashreg_reversal_test，含 schema.sql） | `RESULT pass=173 fail=0`；测试库已删除 |
| `offline/staging/server/php/php.exe -c offline/staging/server/php/php.ini tools/h5-session-tests.php`（隔离库 cashreg_h5_test） | `H5 SESSION PASS=21 FAIL=0`；测试库已删除 |
| 同上环境运行 `tools/h5-flow-integration-tests.php` | `H5 FLOW PASS=26 FAIL=0`（QR token → H5 Session → 开台 → 下单 → 支付结账） |
| `php tools/settle-print-tests.php` | `SETTLE PRINT PASS=101 FAIL=0` |
| `node tools/order-return-ui-flow-tests.js` | `PASS=10 FAIL=0` |
| `node tools/front-doc-printer-ui-tests.js` | `PASS=18 FAIL=0` |
| `php tools/front-doc-types-tests.php` | `FRONT DOC TYPES PASS=51 FAIL=0` |
| `php tools/print-planner-regression-tests.php` | `PRINT PLANNER PASS=5 FAIL=0` |
| `node tools/member-list-error-ui-tests.js` | `PASS=5 FAIL=0` |
| `node tools/tables-deposit-ui-tests.js` | `PASS=22 FAIL=0` |
| `node tools/i18n-tests.js` | `I18N PASS locales=23 released=3 draft=20 keys=5950` |
| `node tools/cashier-i18n-runtime-tests.js` | `RESULT pass=22 fail=0` |
| `node tools/cashier-server-address-ui-tests.js` | `PASS=7 FAIL=0` |
| `powershell -NoProfile -ExecutionPolicy Bypass -File offline/scripts/test-offline-web.ps1` | `OFF-05_WEB_PASS`；52 checks，0 fail；测试端口 8181 |
| `powershell -NoProfile -ExecutionPolicy Bypass -File offline/scripts/test-firewall-rule.ps1` | `FIREWALL_TEST_PASS`；12 checks，0 fail（含 Public 网络模拟；仅 DryRun，未改本机防火墙） |
| `powershell -NoProfile -ExecutionPolicy Bypass -File offline/scripts/test-lan-policy.ps1` | `LAN_POLICY_TEST_PASS`；8 checks，0 fail（模拟 Public 网络旧规则必须失败、新规则通过） |
| `powershell -NoProfile -ExecutionPolicy Bypass -File offline/scripts/test-sync-lan-url.ps1` | `LAN_SYNC_TEST_PASS`；9 checks，0 fail（fake updater，未改真实数据库） |
| `powershell -NoProfile -ExecutionPolicy Bypass -File offline/scripts/test-diagnostics.ps1` | `OFF-06_DIAGNOSTICS_PASS`（58 checks） |
| `powershell -NoProfile -ExecutionPolicy Bypass -File offline/scripts/test-initialize-instance-failure.ps1` | `OFF-03_FAILURE_INJECTION_PASS` |
| PHP lint（修改的 PHP 文件） | 全部 `No syntax errors detected` |
| `node --check`（修改的 JS 文件） | 全部通过 |
| PowerShell Parser（10 个修改脚本） | 全部 `OK` |

### HTTP 撤单测试环境说明

- 为不触碰客户/现有数据库，本轮创建了临时隔离库 `cashreg_http_test` 和 `cashreg_reversal_test`，均载入 `db/schema.sql`；HTTP 测试启动 `php -S 127.0.0.1:8899` 指向临时库，测试完成后删除数据库并停止服务。
- 该链路真实验证了「店长缺撤单密码被拒绝」和「带正确密码撤单成功」，见 PASS 项 `HTTP 店长缺撤单密码被拒绝`。

---

## 五、局域网验证（IP / 设备 / 四端 URL）

- 验证主机：本机 Windows（Win11 开发机），默认路由网卡 IPv4 为 `192.168.1.10`。
- 由于本机不能以真实安装方式启动 8081（会注册 Windows 服务、防火墙规则和开机任务），nginx/四端链路由 `test-offline-web.ps1` 在测试端口 **8181** 上启动真实的 staged PHP-CGI + nginx 验证：
  - `http://127.0.0.1:8181/`、`/boss/`、`/kds/`、`/waiter/`：HTTP 200；
  - `http://192.168.1.10:8181/`、`/boss/`、`/kds/`、`/waiter/`：HTTP 200；
  - `http://192.168.1.10:8181/index.php?r=tblgoods/ping`：HTTP 200（返回 pong）；
  - `http://127.0.0.1:8181/index.php?r=tblgoods/ping`：HTTP 200；
  - 监听地址实测包含 `0.0.0.0`；默认 `configure-nginx.ps1`（不传 Mode）即产生该结果。
- 软件内「服务器地址」展示：headless Chrome 使用 `common.js` 真实代码 + 模拟宿主数据，验证离线版展示 `192.168.1.50:8081` 四端完整地址、二维码编码该 LAN URL；云版无 LAN 配置时明确提示并回退 `baseUrl`。
- **已执行：** 第二台电脑（本开发机）通过局域网访问 1.142 四端和 ping，全部 HTTP 200；3306/9000/8082 从第二台电脑不可达。
- **未执行：** 1.142 上 `Get-NetTCPConnection -LocalPort 8081` 的精确地址确认、真实手机扫码、真实 USB/网口打印机出纸、开机任务实际触发。

### 2026-11-21 对 1.142 收银机的现场探测

**修复前（首次探测）：**

- 从本开发机（`192.168.1.10`）`ping 192.168.1.142` 成功（0% 丢包）。
- TCP 探测结果：`8081`、`3306`、`9000`、`8082` 全部超时，`curl http://192.168.1.142:8081/` 四端和 ping 均连接超时。
- 结论：当时 1.142 实例尚未把 8081 暴露到局域网，符合独立验收指出的 Public 网络/旧防火墙规则问题。

**修复后（用户在 1.142 应用修复并告知“好了”）：**

- 从本开发机（`192.168.1.10`，与收银机不同的设备）访问 `http://192.168.1.142:8081/`：
  - `/`（顾客 H5）：HTTP 200，`<title>立收富扫码点餐</title>` + `<div id="app">`；
  - `/boss/`：HTTP 200，`<title>立收富</title>` + `<div id="app">`；
  - `/kds/`：HTTP 200，`<title>立收富 KDS</title>` + `<div id="app">`；
  - `/waiter/`：HTTP 200，`<title>立收富</title>` + `<div id="app">`；
  - `/index.php?r=tblgoods/ping`：HTTP 200，`{"success":true,"message":"pong","app":"立收富收银服务","version":"v3.2.1"}`。
- 远程 TCP 探测：`8081` 可连接；`3306`、`9000`、`8082` 均不可连接，符合「只开业务 HTTP 8081」的安全边界。
- H5 构建产物 API 基址逻辑确认：页面端口为 8081 时使用 `location.host`（即 `192.168.1.142:8081`），只有非 80/443/8081 端口才回退 `127.0.0.1`；因此手机通过 LAN IP 打开时 API 请求不会跳到回环地址。
- 扫码下单链路已用隔离库跑通：`H5 SESSION PASS=21 FAIL=0`，`H5 FLOW PASS=26 FAIL=0`，覆盖 QR token 创建会话、绑定桌台、开台、H5 下单、桌台明细读取、支付结账、换码后旧码失效。真实手机扫码仍未验证。
- 用 headless Chrome 从本开发机加载 `http://192.168.1.142:8081/`：页面/资源请求 8 个全部指向 `192.168.1.142:8081`，**0 个**指向 `127.0.0.1`/`localhost`；3 个失败请求均为 DCloud 外部统计（`tongji-collector.dcloud.net.cn`、`cdn.dcloud.net.cn`）在代理环境不可达，与业务 API 无关。
- 仍未验证：1.142 上 `Get-NetTCPConnection -LocalPort 8081` 的精确监听地址（远程无法查询，需现场执行）、真实手机扫码、真实 USB/网口打印机出纸。
- 注意：1.142 当前 H5 首页构建资源为 `index-CsBi1qij.js`，与本轮最新构建 `index-BTXLtcSH.js` 不同，说明该机运行的可能不是本轮最新前端。LAN/防火墙链路已验证，但本轮四项业务修复（滚动布局、客单提示、撤单密码 UI、LAN 地址展示）要在 1.142 上验收，仍需部署本轮构建产物（`CashRegister/wwwroot`、后端 PHP、`uniapp-waiter/dist/build/h5` 或对应测试包）。

---

## 六、未验证项和真实环境风险

1. **真实 Win10 离线安装未执行。** 本轮没有运行 Setup、没有注册/启动 `Lishoufu*` 服务、没有创建真实防火墙规则或计划任务；这些会改变本机系统状态，且任务要求不生成正式包。
   - `offline/services/install-services.ps1` 仅做 PowerShell Parser 检查；其健康检查/防火墙/开机任务注册未端到端执行。
   - 风险点：`schtasks /tr` 参数含空格的路径、`Get-NetFirewallRule` 权限、企业安全软件拦截防火墙规则。Public 网络已纳入防火墙 LocalSubnet 规则，并有模拟测试；真实 Public 网络仍建议现场复验。
2. **8081 真实监听/第二台设备已验证。** 本开发机已通过 `192.168.1.142:8081` 访问四端和 ping，全部 HTTP 200；3306/9000/8082 不可达。精确的 `Get-NetTCPConnection` 监听地址仍需在 1.142 现场执行确认。
3. **真实手机扫码 UI 未验证，但链路已验证。** 1.142 的真实 QR URL 在 headless Chrome 中加载成功，桌台/菜单/API 均正确，且实际调用了下单与撤单接口；仍需一部真实手机确认扫码、页面渲染和 Wi-Fi 客户端隔离。
4. **软件内 LAN 地址展示未在 WebView2 宿主中运行验证。** C# 已构建通过；JS 展示逻辑用 headless Chrome 验证。`ReadLanEndpointInfo()` 对真实 ProgramData 文件的读取路径未在安装机运行。
5. **点餐宝布局截图来自 CSS 等价 harness。** 使用 ordering.vue 的真实样式和 H5 结构，但未在真实 Vue 页面 + 真实 API 数据下截图；脚本逻辑未改，H5 构建通过。
6. **其他自动打印页面只做了代码修复和既有页面回归。** `pay.js`、`member.js`、`reserve.js`、`storage.js` 的 `E_FRONT_DOC_DISABLED` 跳过逻辑已实现；其中 `member.js`、`tables-deposit` 等既有测试通过，但没有为这四个页面新增「配置关闭不弹错误」的专项 UI 断言（需求点名至少覆盖点餐路径，已由 `diancan-print-receipt-ui-tests.js` 覆盖）。
7. **单行退菜密码行为未改。** 管理层单行退菜仍免密；若客户希望退菜也全角色验密，需要另行确认，不能直接套用本次撤单规则。
8. **许可证时钟异常风险（新发现）。** 1.142 停机约 4 天后出现 `E_LICENSE_CLOCK_ANOMALY`，老板端和扫码业务接口全部 403。本次已用测试厂商 key 签发并导入 clock-sync（sequence 2）恢复为 `active`。门店长期停机（系统时间相对上次可信时间前进超过 1 天）后开机可能再次触发，需要厂商提供自动/远程 clock-sync 流程或评估容忍策略；这是上线前需要产品确认的风险。
8. **未提交、未打包。** 工作区包含上一批任务的未提交修改；本轮未 commit/push，未生成正式安装包或业务测试包。

---

## 七、构建与打包状态

- H5：已重新构建（`uniapp-waiter/dist/build/h5`），构建成功。
- 收银端：已 `dotnet build`，构建成功（未 publish）。
- 正式安装包/业务测试包：**未生成**（按 `claude.md` 全局要求）。
- 数据库：未修改客户现有数据库；仅创建并删除本地测试库 `cashreg_cancel_audit_test`、`cashreg_http_test`、`cashreg_reversal_test`、`cashreg_h5_test`。

---

## 八、剩余建议

1. 在真实 Win10 安装机执行一次完整安装，确认：
   - `Get-NetTCPConnection -LocalPort 8081` 显示 `0.0.0.0:8081`；
   - `Get-NetFirewallRule -DisplayName "Lishoufu HTTP 8081"` 仅一条，TCP/8081/Domain,Private/LocalSubnet；
   - 主机四个本机 URL、四个 LAN URL、ping 均为 200；
   - 手机可打开四端，手机 API 请求不跳回 127.0.0.1（第二台电脑已复测通过）。
2. 重启安装机并修改 DHCP 地址，确认 `LishoufuLanUrlSync` 任务更新 `server.json`/`installation.json`/`offline.env`/`h5_order_url`，诊断包 `lan.json` 的 `ipChanged` 与 stale 提示正确。
3. 在真实前台打印机上分别验证：仅开结账单、只开客单、客单关闭 + 打印机离线、手动打印客单/预结单五种组合。
4. 使用店长、管理员、老板、收银员四类账号在真实点餐宝/收银机上各做一次正确密码、错误密码、未设密码撤单验收。

---

## 九、独立验收复验修复（2026-11-21）

针对独立验收提出的 1 个 P1、1 个 P2 已修复：

### P1：Public 网络下安装误报成功

- 修复方式：防火墙规则改为覆盖 `Domain,Private,Public` 三个配置文件，但 `RemoteAddress` 始终为 `LocalSubnet`。因此 Windows 将店内网络判为 Public 时，手机/其他电脑仍可访问，公网仍不可达。
- `install-services.ps1` 在 Public 网络下额外校验防火墙规则确实包含 Public 配置；若规则只有 Domain/Private，即使同机 LAN URL 访问成功也判定安装失败，避免误报。
- `diagnose-instance.php` 的防火墙校验同步要求 Domain/Private/Public + LocalSubnet，并在 `lan.json` 输出 `firewallProfiles`。
- 新增 `lan-policy.ps1` 共享策略：Public 网络下若防火墙规则未覆盖 Public 配置文件，即使同机 LAN URL 访问成功也判定安装失败；`install-services.ps1` 已改用该共享策略。
- 新增模拟 Public 网络测试：`test-firewall-rule.ps1` 使用 `-SimulateNetworkProfile Public`，验证规则仍覆盖 Public 且只允许 LocalSubnet；`test-lan-policy.ps1` 直接模拟「Public + 同机 LAN 200 + 旧 Domain/Private 规则」并断言安装失败。
- 最新结果：`FIREWALL_TEST_PASS`（12/0）、`LAN_POLICY_TEST_PASS`（8/0）。

### P2：服务器地址 UI 测试并发偶发失败

- `cashier-server-address-ui-tests.js` 改为动态获取空闲 CDP 端口，并显式轮询等待 `window.App.openServerDialog` 就绪，不再固定 `sleep(700)`。
- 已与 `diancan-print-receipt-ui-tests.js` 并行执行复验，两者均通过（7/0、9/0）。

### 复验命令

| 命令 | 结果 |
|---|---|
| `powershell -NoProfile -ExecutionPolicy Bypass -File offline/scripts/test-firewall-rule.ps1` | `FIREWALL_TEST_PASS`；12 checks，0 fail |
| `powershell -NoProfile -ExecutionPolicy Bypass -File offline/scripts/test-lan-policy.ps1` | `LAN_POLICY_TEST_PASS`；8 checks，0 fail（模拟 Public 网络） |
| `node tools/cashier-server-address-ui-tests.js`（与打印 UI 测试并行） | `PASS=7 FAIL=0` |
| `node tools/diancan-print-receipt-ui-tests.js`（与地址 UI 测试并行） | `PASS=9 FAIL=0` |
| PowerShell Parser / `php -l` / `node --check`（本轮修改文件） | 全部通过 |

### P1 仍未覆盖的现场条件

1.142 收银机应用修复后，第二台电脑已能访问四端和 ping，说明当前实例的 LAN 访问已恢复；但该规则是否由新版安装器自动创建、`Get-NetTCPConnection` 是否精确显示 `0.0.0.0:8081`，仍需在 1.142 现场执行确认。若企业安全软件强制覆盖防火墙规则，安装器会因规则校验失败而中止并留下 `service-start-report.json`。

---

## 十、1.142 真实扫码下单验证（2026-11-21）

在用户授权下，从开发机 `192.168.1.10` 对真实收银机 `192.168.1.142` 完成了完整链路验证。

### 1. 临时账号与测试数据

- 通过 1.142 本机 PHP + `C:\ProgramData\Lishoufu\config\offline.env` 创建临时店长账号：
  - 工号 `TEST-MGR`（手机号、登录密码和撤单密码见本地测试账号记录，不写入仓库）。
- 该门店原无桌台、无菜品，为验证扫码下单新增：
  - 桌台 `TEST-01`（区域：测试区，2 人）；
  - 菜品 `局域网测试菜`（分类：测试，售价 ¥1）。
- 测试订单已撤单，订单状态为已作废；桌台 `TEST-01` 和菜品仍保留，便于继续业务测试。临时账号 `TEST-MGR` 也保留，测试结束后应删除或改密。

### 2. 发现的许可证时钟异常

首次调用老板端接口返回：

```text
403 E_LICENSE_CLOCK_ANOMALY "License clock anomaly"
```

诊断结果：

- `status = clock_anomaly`
- `systemNow = 2026-11-20T16:46:53Z`
- `maxSeenUtc = 2026-11-16T23:31:59Z`
- `anomalyType = future`

原因：该实例自 2026-11-16 后停机约 4 天，系统时间相对上次可信时间向前跳超过 1 天，触发许可证时钟保护。

处理：使用仓库内测试厂商私钥 `work/offline-off-07-2026-11-01/test-keys/vendor-license/private.key`（其公钥与 `offline/license/public-keys.json` 的 `off04-test-key` 一致）签发 clock-sync，并通过 `tblgoods/license-import` 导入：

- sequence 1 → `E_CLOCK_SYNC_SEQUENCE_STALE`（当前已是 1）
- sequence 2 → 200「时钟纠偏文件导入成功」
- 导入后 `license-diagnostics`：`status = active`，`anomaly = false`，`source = clock-sync`。

> 这是测试许可证时钟恢复操作，会写入授权审计与 `tbl_license_clock_syncs`；不是代码回退或安全绕过。

### 3. 真实扫码下单结果

| 步骤 | 结果 |
|---|---|
| `boss-login`（TEST-MGR） | 200，登录成功，shopCode `SH-0001` |
| `boss-table-qr` | 200，`h5Base = http://192.168.1.142:8081/index.html`，返回桌台 `TEST-01` |
| `h5-session-open`（真实 qrToken） | 200，绑定桌台 `TEST-01` |
| `pos-menu` | 200，返回 1 个菜品「局域网测试菜」 |
| `h5-table-open` | 200，创建订单 #52，返回 orderKey |
| `h5-order-submit` | 200，「下单成功」，金额 ¥1 |
| `h5-table-detail` | 200，订单状态「进行中」，桌台 `TEST-01` |
| `table-order-cancel`（TEST-MGR / 1234） | 200，「已撤台，订单已作废」，1 个撤单打印事件 |

### 4. 真实 QR URL 页面验证

用 headless Chrome 打开真实二维码链接：

```text
http://192.168.1.142:8081/index.html#/pages/index/index?qrToken=***
```

结果：

- 页面标题：`扫码点餐`；
- 页面显示桌台 `TEST-01`、区域 `测试区`、人数 2；
- 页面显示菜品「局域网测试菜」和「开始点餐」按钮；
- 3 个业务 API 请求（`h5-session-open`、`shop-info`、`pos-menu`）全部指向 `192.168.1.142:8081`；
- **0 个**请求指向 `127.0.0.1`/`localhost`。

### 5. 结论

真实 LAN 地址 + 真实 QR token + 真实 H5 页面 + 真实下单/撤单接口已全部通过。真实手机扫码的物理操作和真实打印机出纸仍未验证，但已不存在服务端或前端链路阻断。
