# 立收富餐饮收银系统：AI 协作与开发任务说明

- 更新时间：2026-10-26
- 当前客户端发布版本：`2026.10.26.2`
- 当前 Git 分支：`main`
- Git 远端：`github`
- 最新验收状态：**规格组与加料组同号导致“辣度”误报无效选项的问题已修复；68 项共享算法、生产真实菜单数据、收银端/顾客 H5/点餐宝构建及 26 个升级包模拟升级全部通过**，详见第 22 节
- 最新发布状态：**2026-10-26 已发布生产更新清单 `2026.10.26.2`；13 个兼容基线、26 个 Win10/Win7 升级包及 H5/点餐宝更新已上线**
- P0 打印改造状态：**契约 v1.5 + §16.8/§16.9 补录；P0 编码清单 v1.3 已修订（C33-01~10 关闭 + 第二轮五项补充），待复审授权 M1**，详见 §35、§36
- 当前验收范围不含 Win10/Win7 真机联调和 GitHub 推送

本文档面向接手本项目的其他 AI 或开发者。开始修改前先阅读本文件、根目录
`README.md` 和 `docs/问题跟踪清单.md`。文档中的历史状态可能早于当前代码，
必须以当前分支源码、数据库结构和实际测试结果为准。

## 1. 协作原则

- 先复现、再修改；修改后至少执行本文第 8 节的对应测试。
- 不重置、不覆盖当前工作区中不属于本次任务的修改。
- 不把密钥、私钥、服务器密码、生产数据库密码、真实顾客数据写入仓库。
- 不提交 `CashRegister/deploy/`、`bin/`、`obj/`、`node_modules/`、`work/` 等构建或临时产物。
- 生产数据库迁移和删除脚本必须先备份。特别是
  `db/migrations/20261023_purge_0000_quick_table.sql` 会删除历史 `0000` 订单及关联数据，
  禁止在未确认备份和环境的情况下试跑。
- 金额、库存、退款、结账、取餐号等以服务端计算结果为准，不能只依赖前端。
- 发现需求与现有实现冲突时，先记录事实和影响，不要自行扩大需求范围。

## 2. 项目定位

面向中小餐饮门店的一体化云收银系统。门店数据集中在服务端，所有端共享同一份
订单、菜品、会员和库存数据，设备通过机器码绑定门店。

主要业务：

- 桌台点餐：开台、加菜、退菜、催菜、转台、并台、清台。
- 收银点餐：快餐模式，不关联实体桌台；下单后生成取餐号，结账后叫号取餐。
- 结账收款：现金、扫码、会员余额、AA 分账、退款。
- 后厨 KDS、打印机和分档口出票。
- 商品、规格、加料、套餐、库存、沽清。
- 会员、储值、优惠券、促销。
- 订单查询、营业报表、交班和老板经营管理。

## 3. 目录结构与入口

| 路径 | 作用 | 技术栈 |
|---|---|---|
| `CashRegister/` | Windows 收银端宿主和内置 Web 前端 | .NET 6/8、WPF、WebView2、HTML/CSS/JS |
| `CashRegister/Form1.cs` | WebView2 宿主、前后端消息桥接、打印和升级入口 | C# |
| `CashRegister/wwwroot/` | 收银端页面 | 静态 HTML/CSS/JS |
| `backend-interface-yii2.0.55/` | 所有端共用的后端 API | PHP 8、Yii2、MySQL |
| `backend-interface-yii2.0.55/controllers/TblgoodsCommonTrait.php` | 核心业务：点餐、支付、订单、报表、规格等 | PHP |
| `backend-interface-yii2.0.55/controllers/TblgoodsBossTrait.php` | 老板端接口：商品、订单、员工、配置等 | PHP |
| `uniapp-boss/` | 老板端 H5 | uni-app |
| `uniapp-waiter/` | 点餐宝 | uni-app |
| `uniapp-kds/` | 后厨 KDS | uni-app |
| `uniapp-h5/` | 顾客扫码点餐 | uni-app |
| `db/schema.sql` | 新环境数据库结构 | MySQL 8 |
| `db/migrations/` | 增量迁移 | SQL |
| `docs/` | 问题清单和专项方案 | Markdown/HTML |
| `tools/` | 打印代理等辅助工具 | PHP |

## 4. 当前业务约定

### 4.1 桌台点餐

- 桌台点餐用于堂食，必须关联桌台。
- 点餐页顶部提供返回桌面按钮，避免从多层页面连续返回。
- 已下单菜品允许退菜、催菜；已上桌份数不能退，只能退未上桌剩余份数。
- 已上菜仍应返回明确的限制提示，不能静默失败。

### 4.2 收银点餐

- 收银点餐和桌台点餐是两种独立模式。
- 收银点餐不再创建或关联 `0000` 虚拟桌台。
- 第一次提交菜品时才创建订单，未点菜退出不应留下空订单。
- 收银点餐进入取餐号队列并打印取餐号；桌台点餐不进入叫号队列。
- 流程是：点菜 → 结账 → 收款 → 打印带取餐号的小票。
- 订单列表应显示取餐号、下单时间、订单总额和状态。

### 4.3 订单查询与报表

- 收银端订单查询默认按“下单日期”筛选，不能使用收款日期冒充下单日期。
- 顶部汇总必须和左侧列表使用完全相同的日期、状态、搜索、收银员和支付方式筛选。
- 汇总是全部筛选结果，不是当前分页；分页不得改变顶部总单数和总金额。
- 金额口径优先使用成功收款合计；没有成功收款时回退到应收金额。
- AA 分账同一订单有多笔收款时只计一单。
- “今日订单”中不得混入昨日下单、今日收款的跨日订单。
- 营业报表按桌台点餐和收银点餐分别统计，再合计订单数和营业额。

## 5. 本轮已完成的代码状态

本次提交包含截至 2026-10-23 的累计修改：

- 桌台点餐：加菜入口、退菜/催菜、已上份数退菜限制、返回首页按钮。
- 收银点餐：与桌台模式拆分，移除 `0000` 业务依赖，增加取餐号。
- 订单页面：增加取餐号、订单模式、结账状态、服务费和实收金额展示。
- 订单查询：日期口径、状态筛选、分页、搜索、支付/收银员筛选。
- 订单顶部汇总：与列表复用相同 WHERE 和金额口径，覆盖全部分页。
- 营业报表：区分桌台与收银点餐，修正订单数、总营业额及来源分组。
- 商品图片：老板端上传后同步到收银端点餐页。
- 点单显示设置：菜品卡片布局、每行列数、字号、图片、销量和库存显示。
- 打印与取餐小票：收银点餐小票携带取餐号和订单明细。
- KDS 与退款链路的若干历史修复。
- 新增 `db/migrations/20261023_purge_0000_quick_table.sql`，一次性清理历史
  `0000` 订单及关联数据。

最近一次发布：客户端和兼容更新包版本均为 `2026.10.23.13`，共 10 个兼容基线、
20 个 Win10/Win7 增量包。发布目录不入 Git，源码可从本提交重新构建。

## 6. 菜品规格：当前实现与下一步

### 6.1 当前已有

- `tbl_goods_spec_group`：规格组、单选/多选、必选。
- `tbl_goods_spec_item`：规格项名称和加价。
- `tbl_products.spec`：用逗号拼接规格组名称。
- 收银端 `diancan.js`：根据 `specGroups` 显示规格选择弹窗，前端计算加价。
- 后端下单：根据 `specItemIds` 重新计算规格加价，不采信前端价格。
- 独立加料组：`tbl_addon_group`、`tbl_addon_item`，菜品通过
  `tbl_products.addons` 保存组名。

相关文件：

- `uniapp-boss/src/pages/boss/spec-manage/spec-manage.vue`
- `uniapp-boss/src/pages/boss/goods-edit/goods-edit.vue`
- `backend-interface-yii2.0.55/controllers/TblgoodsBossTrait.php`
- `backend-interface-yii2.0.55/controllers/TblgoodsCommonTrait.php`
- `CashRegister/wwwroot/diancan.js`
- `CashRegister/wwwroot/diancan.html`

### 6.2 当前限制

- 菜品与规格组、加料组通过名称字符串关联，组改名后容易断链。
- 没有“菜品-规格组”关系表。
- 规格项没有图片、默认项、启用状态的前端维护能力。
- 没有 SKU 组合表，不能为“大杯/中杯/小杯”等组合分别设置价格、库存、
  条码和上下架状态。
- 库存和沽清目前是菜品级，不是 SKU 级。
- 后端没有完整校验请求中的规格是否属于该菜品、必选组是否已选、多选数量上限。
- 菜品编辑虽然保存了 `addons`，但 `pos-menu` 没有返回加料组，收银端目前看不到
  已关联加料。
- 订单明细只保存规格文字和最终价格，没有保存 `sku_id`、规格项 ID、加料项 ID。

### 6.3 推荐改造方向

不要把所有规格组无条件展开笛卡尔积。先区分角色：

1. **SKU 维度**：会改变独立售价或库存的组，例如杯型“大杯/中杯/小杯”。
2. **做法组**：甜度、温度、冰量等，可加价但通常共用库存。
3. **加料组**：椰果、珍珠等，通常可多选并累加价格，不应直接成为 SKU 维度。

如果业务明确要求每个温度、小料组合都有独立价格和库存，再将其标记为 SKU 维度；
多选组不能参与 SKU 组合。

建议数据层：

- 新增 `tbl_product_spec_group`，按 ID 保存菜品与规格组关系。
- 规格组增加“参与 SKU、最少选择数、最多选择数、排序”等配置。
- 规格项增加图片、默认标记、启用状态和排序。
- 新增 `tbl_product_sku`，保存组合键、SKU 编码、条码、售价、会员价、
  库存、状态和组合选项。
- 新增 `tbl_product_addon_group`，按 ID 保存菜品与加料组关系。
- 订单明细增加 `sku_id`、`spec_item_ids`、`addon_item_ids`，保留规格文字快照。
- 菜品增加“统一价/按 SKU 定价”模式，旧菜品迁移时生成默认 SKU。

建议交互：

- 老板端商品编辑选择规格组，并标记哪些组参与 SKU。
- SKU 模式点击“生成组合”，支持批量设置价格、库存、上下架和清零库存。
- 收银端合并为一个“规格做法”弹窗，同时完成规格、温度、甜度、小料和备注。
- 购物车行按“SKU + 加料项组合”区分，不能只按菜品名或规格文字合并。
- 服务端再次校验必选、多选上限、选项归属、SKU 状态和库存后再计价、扣库存。

## 7. 数据库与迁移

新环境：

```bash
mysql -u <user> -p -e "CREATE DATABASE CashRegister CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci"
mysql -u <user> -p CashRegister < db/schema.sql
```

已有环境按文件名顺序执行未应用的迁移。执行前确认：

- 已备份目标数据库。
- 当前 SQL 只连接测试库。
- `0000` 清理迁移已得到明确授权，且确认要删除历史快捷单。
- 执行后核对 `tbl_orders`、支付、退款、明细、KDS、库存流水和操作日志的关联记录。

数据库连接只放在本地 `backend-interface-yii2.0.55/config/db.php` 或环境变量中。

## 8. 本地启动与测试

### 8.1 后端

```bash
cd backend-interface-yii2.0.55
composer install
php -l controllers/TblgoodsCommonTrait.php
php -l controllers/TblgoodsBossTrait.php
php scripts/smoke.php
```

`scripts/smoke.php` 会连接本地配置的数据库，自动创建并清理测试订单、支付、退款、
库存和 KDS 数据。不要把它指向生产库。

最近一次完整结果：`PASS=62 FAIL=0`。

### 8.2 收银端静态页面

```bash
node --check CashRegister/wwwroot/diancan.js
node --check CashRegister/wwwroot/orders.js
node --check CashRegister/wwwroot/pay.js
node --check CashRegister/wwwroot/report.js
```

同时检查 HTML 中所有 `onclick`/DOM ID 是否仍存在，尤其是规格弹窗、退款、结账和打印。

### 8.3 .NET 客户端

```bash
cd CashRegister
dotnet build
dotnet publish -c Release -f net8.0-windows -r win-x64 --self-contained true -o deploy/publish-win10
dotnet publish -c Release -f net6.0-windows -r win-x64 --self-contained true -o deploy/win7-publish
```

已知警告：

- net6 已结束支持，构建会产生 `NETSDK1138`。
- 项目存在若干 nullable 警告，不是本次功能失败的判据，但不能新增编译错误。

### 8.4 uni-app

```bash
cd uniapp-boss   # waiter/kds/h5 同理
npm install
npm run dev:h5
```

至少验证老板端商品编辑、规格管理、订单筛选和报表页面。

## 9. 必测业务场景

### 9.1 桌台点餐

- 开台、点菜、加菜、催菜、退菜。
- 部分已上菜时只能退剩余份数；纯已上菜给出正确限制提示。
- 结账后通过顶部按钮一次返回主界面。
- 结账、打印、清台后桌台状态正确。

### 9.2 收银点餐

- 不出现、不创建 `0000` 桌台。
- 首次下单生成订单和取餐号，小票显示同一取餐号。
- 结账页面可完成收款，订单状态变为“已结账”。
- 未点菜退出不产生空订单。
- 两个收银点餐订单不能打印成同一取餐号。

### 9.3 订单查询

- 当前页列表、筛选总数和顶部汇总的订单数、金额一致。
- 跨分页时汇总仍覆盖全部匹配结果。
- AA 多笔收款只计一单。
- 昨日下单、今日收款的订单不出现在“今日订单”汇总。
- 状态、日期、收银员、支付方式和搜索条件同步影响列表与汇总。
- 退款、待结账、待审批状态显示正确。

### 9.4 营业报表

- 桌台点餐和收银点餐分别统计。
- 总订单数等于两个来源之和。
- 总营业额与服务费口径一致。
- 清理 `0000` 后报表中不再出现虚拟桌台数据。

### 9.5 商品与显示设置

- 老板端上传商品图片后，收银端和桌台点餐页均显示。
- 调整菜品卡片布局、每行列数、字号、图片、销量和库存开关后立即预览并生效。
- 刷新和重新登录后设置仍保留。

### 9.6 菜品规格改造验收

- 规格组改名后菜品关联不丢失。
- 必选项不能为空，多选数量上限有效。
- 同一组下同名规格项按 ID 正常区分。
- 收银点餐弹窗一次完成规格、加料和备注选择。
- 禁用或售罄的 SKU 不能下单，库存按 SKU 原子扣减。
- 订单、小票和 KDS 均显示完整且可追溯的规格信息。

## 10. 发布流程

客户端发布目录和包被 `.gitignore` 排除，不应提交到 Git。常规流程：

1. 构建 net8 的 `publish-win10` 和 net6 的 `win7-publish`。
2. 检查两个发布目录中的 `version.txt`。
3. 用上一版快照和当前发布目录生成当前版本增量包。
4. 为所有支持基线生成兼容增量包。
5. 运行 `make_update_json.py` 生成 `_packages/update.json`。
6. 在隔离目录执行升级脚本，核对版本、文件哈希和 `server.json` 保留。
7. 上传包和清单到部署服务器，验证公网 HTTP、大小和 MD5。
8. 收银端通过“设置 → 检查更新”发现新版本。

脚本位于：

- `CashRegister/deploy/make_patch.py`
- `CashRegister/deploy/make_update_json.py`

禁止在仓库、`tasks.md` 或提交信息中记录部署服务器凭据。

## 11. 当前待办优先级

### P0

- 对 `2026.10.23.13` 做一轮真机复验，重点检查桌台/收银点餐分流、
  取餐号、订单汇总、结账和打印。
- 在测试库安全验证 `20261023_purge_0000_quick_table.sql`，确认没有误删非快捷单。
- 修复菜品规格关系按名称存储导致的断链风险。
- 把加料组真正送入收银端，并纳入服务端计价。

### P1

- 完成 SKU 关系表、组合矩阵、独立价格/库存/状态。
- 统一“规格做法”弹窗并持久化 SKU、规格项和加料项 ID。
- 补齐规格必选、多选上限、选项归属和 SKU 库存的服务端校验。
- 对历史菜品做兼容迁移，旧单和旧价格快照不重写。

### P2

- 规格项图片、默认项、SKU 条码、批量设置和草稿/发布流程。
- 对超大规格组合增加数量上限、虚拟滚动和清晰警告。

## 12. 开始接手时的第一批命令

```bash
git status
git branch --show-current
git log -5 --oneline --decorate
git remote -v
php -v
node -v
dotnet --info
```

读取以下文件后再改代码：

- `README.md`
- `tasks.md`
- `docs/问题跟踪清单.md`
- `db/schema.sql`
- 目标功能对应的后端 Trait 和前端页面

完成任务时，在提交说明中写清楚：

- 修改了哪些业务行为。
- 是否包含数据库迁移。
- 执行了哪些测试及结果。
- 是否影响客户端发布或必须更新收银机。

## 13. 2026-10-25 规格与 SKU 改造验收报告

### 13.1 验收结论

**结论：不通过，不能打升级包，不能发布。**

本轮规格/SKU 改造的总体设计方向正确，规格组、加料组、SKU 表、老板端组合管理、
收银端/点餐宝/H5/KDS 票面主链路都已基本落地。服务端在临时修正迁移和测试准备数据后，
规格加价、SKU 计价、SKU 售罄与 SKU 库存扣减能够跑通。

但当前版本仍有三个发布阻断问题和若干需要补测的风险，见下文。

### 13.2 P0：必须修复后才能继续验收

#### P0-1 回填迁移在真实混合排序规则下直接失败

文件：

- `db/migrations/20261024_02_sku_backfill.sql`

问题：

- 第 36、55 行附近的 `FIND_IN_SET` 混用了不同排序规则。
- `tbl_goods_spec_group.name` / `tbl_addon_group.name` 是
  `utf8mb4_0900_ai_ci`。
- `tbl_products.spec` / `tbl_products.addons` 是 `utf8mb4_unicode_ci`。
- MySQL 8 执行时实际报错：

```text
SQLSTATE[HY000]: General error: 1267
Illegal mix of collations
(utf8mb4_0900_ai_ci,IMPLICIT) and (utf8mb4_unicode_ci,IMPLICIT)
for operation 'find_in_set'
```

影响：

- `20261024_01` 可以执行。
- `20261024_02` 中途失败，后续 `20261024_03` 无法继续。
- 当前迁移顺序不能用于生产库。

修复要求：

- 在 `FIND_IN_SET` 两侧显式统一排序规则，例如给
  `FIND_IN_SET` 的第二参数增加 `COLLATE utf8mb4_0900_ai_ci`。
- 规格关系和加料关系的两处查询都要修。
- 迁移必须使用真实旧库副本验证，不能只在当前已包含新列的 `schema.sql` 上验证。
- 修复后应在“未执行 20261024 迁移”的旧库副本中按
  `01 → 02 → 03` 顺序执行，再重复执行一次验证幂等性。

#### P0-2 商品批量上下架仍会更新整店商品

文件：

- `backend-interface-yii2.0.55/controllers/TblgoodsBossTrait.php`
- 位置：`actionBossGoodsSave()` 的 `action === 'batch'` 分支，约第 3349 行

错误代码：

```php
$conds = ['shop_code' => $shop];
```

问题：

- 前端提交了 `$ids`，但后端条件完全忽略 `$ids`。
- 老板端选择任意商品执行“批量上架/批量下架”，都会更新本店全部菜品。
- API 的 `batch/delete` 也具有全店删除风险。

修复要求：

- 将条件改为同时限制店铺和目标 ID，例如：

```php
$conds = [
    'and',
    ['shop_code' => $shop],
    ['in', 'id', $ids],
];
```

- 明确校验 `$op` 只能是 `on`、`off`、`delete`，未知操作必须返回错误。
- 批量删除必须在事务内同步清理：
  - `tbl_product_spec_group`
  - `tbl_product_addon_group`
  - `tbl_product_sku`
- 批量操作完成后应返回实际影响行数，便于前端核对。
- 增加自动化测试：库内至少准备两个菜品，只传一个 ID，验证另一个菜品不受影响。

#### P0-3 必选加料可以被绕过

文件：

- `backend-interface-yii2.0.55/controllers/TblgoodsCommonTrait.php`
- 位置：`specPricingCore()` 的加料校验，约第 2036 行

问题：

- 所有加料组校验被放在 `if ($addonIds) { ... }` 内部。
- 请求完全不传 `addonItemIds` 时，必选加料组、`minSel` 都不会被校验。
- 实际附加测试请求未选择必选加料，服务端仍返回“下单成功”。

修复要求：

- 先加载该菜品关联的全部加料组。
- 无论 `$addonIds` 是否为空，都要校验：
  - 必选组是否已选
  - 最少选择数
  - 最多选择数
  - 请求中的加料项是否属于该菜品
- 只有“加料项归属与价格读取”可以放在 `if ($addonIds)` 内。
- 增加“必选加料完全不传”的服务端回归断言。

### 13.3 P1：测试本身有错误，当前 G9 不能直接通过

文件：

- `backend-interface-yii2.0.55/scripts/smoke.php`
- 位置：G9 切换 SKU 测试，约第 963 行

问题：

- 测试只把 `tbl_products.price_mode` 更新为 `sku`。
- 没有同步把 `tbl_product_spec_group.in_sku` 更新为 `1`。
- 随后手工插入 SKU，但服务端按正确业务口径只把 `inSku=1` 的组纳入 `combo_key`。
- 因此原测试出现 4 个误报失败：
  - SKU 未定价组合未命中
  - SKU 组合价未生效
  - SKU 售罄未拦截
  - SKU 库存未扣减

临时在测试准备阶段增加以下状态后，SKU 相关断言可以通过：

```sql
UPDATE tbl_product_spec_group
   SET in_sku = 1
 WHERE shop_code = ?
   AND product_id = ?
   AND group_id = ?;
```

修复要求：

- 在切换 SKU 模式之前同步设置 `in_sku=1`。
- 保留“未定价组合被拦截”等真实断言。
- 增加“必选加料未选被拦截”断言。

### 13.4 其他需要复核的风险

#### SKU 库存并发竞争

当前 `specPricingCore()` 在事务开始前读取 SKU 库存，
随后事务内 `skuStockCore()` 直接按数量扣减，没有执行带余量条件的原子更新。

可能出现：

- 两个并发订单同时读到库存 1。
- 两单都通过前置校验。
- 最终库存被扣成 -1。

修复建议：

- 在事务内对 SKU 行执行 `SELECT ... FOR UPDATE` 后再次校验库存。
- 或使用带条件的更新：

```sql
UPDATE tbl_product_sku
   SET stock_qty = stock_qty - :qty
 WHERE id = :id
   AND use_stock = 1
   AND stock_qty >= :qty
```

- 再根据影响行数决定是否回滚整单。

#### 菜品库存与 SKU 库存同时启用

- 老板端允许商品级 `use_stock` 与 SKU 级 `use_stock` 同时开启。
- 下单前可能先被菜品级库存拦截，即使所选 SKU 仍有库存。
- 需要明确唯一库存口径，优先 SKU 库存时不能再让菜品库存阻断 SKU 可售组合。

#### 输入金额校验

- `actionBossSkuSave()` 接受任意 `price`、`memberPrice`、`stockQty` 数值。
- 建议限制售价和会员价不能为负数，库存清零操作与负库存需要明确业务语义。

### 13.5 已完成的验收结果

以下验证已经执行：

- PHP 语法检查：
  - `TblgoodsCommonTrait.php` 通过
  - `TblgoodsBossTrait.php` 通过
  - `TblgoodsKdsTrait.php` 通过
  - `TblgoodsController.php` 通过
  - `scripts/smoke.php` 通过
- JavaScript `node --check`：
  - `diancan.js` 通过
  - `pay.js` 通过
  - `uniapp-boss/src/api/boss.js` 通过
  - H5 store/API、点餐宝 API 通过
- `.NET 8` 收银端构建：`0 errors`
- `.NET 6` 收银端构建：`0 errors`
- `git diff --check`：通过

在隔离数据库执行迁移时：

- `20261024_01`：通过
- `20261024_02`：**失败**，原因见 P0-1
- `20261024_03`：依赖 02，未能按原样执行

仅在测试副本中临时修正 collation、并修正 G9 的 `in_sku` 测试准备后：

- 原有后端测试：`75/75` 通过
- 附加“必选加料不选”测试：**失败**，服务端允许下单

该“75/75”只说明临时修正后的主链路可运行，不能作为当前源码通过验收的依据。

### 13.6 本轮未完成的验证

- 未在真实 Win10/Win7 收银机执行 UI 操作。
- 未完成顾客 H5、点餐宝、老板端、KDS 四端真机联调。
- uni-app 工程当前未安装 `node_modules`，只能做源码和 JS 静态检查。
- 未生成 2026-10-25 版本的升级包，未修改生产更新清单。

### 13.7 修复后的复验顺序

1. 修复 P0-1、P0-2、P0-3。
2. 修复 G9 测试准备数据，并加入必选加料和下架数量断言。
3. 从旧库副本按顺序执行三个迁移，再重复执行一次验证幂等性。
4. 运行完整 `php scripts/smoke.php`，要求 `FAIL=0`。
5. 运行 PHP、Node、`.NET 8`、`.NET 6` 检查，要求 0 语法/编译错误。
6. 真机验证：
   - 老板端建规格与加料
   - 商品勾选规格组与加料组
   - 标记 SKU 维度并生成组合
   - 批量改价、库存和上下架
   - 收银端点餐、点餐宝点餐、顾客 H5 点餐
   - 服务端价格重算、SKU 库存扣减
   - KDS 规格/加料/做法分列
   - 结账小票显示规格与加料
7. 全部通过后，才允许更新 `tasks.md` 验收状态并制作升级包。

### 13.8 给接手 AI 的明确要求

- 不要直接把工作文档中的“7/7 完成”当作验收通过。
- 不要删除已完成的规格/SKU 主链路实现。
- 不要用当前已经包含新表的 `db/schema.sql` 冒充旧库迁移测试。
- 不要连接生产库执行 `20261024_02` 或清理脚本。
- 修改后必须保留测试产生的隔离库或提供可重复的自动化测试。
- 完成提交说明时写明上述 P0/P1 是否已全部关闭。

## 14. 2026-10-25 代码冗余验收报告

### 14.1 验收结论

**结论：不通过。**

本次检查以当前规格/SKU 改造的重复业务逻辑、新旧 API 并行、兼容字段和死代码为重点，
属于针对性人工冗余审查，不是全仓库完整重复率扫描。

主要问题不是“代码行数重复”，而是同一业务规则存在多个实现来源，后续修改容易只改一端，
造成前端表现、服务端校验和历史数据口径不一致。

### 14.2 P1：存在两套规格/加料管理 API

相关文件：

- `backend-interface-yii2.0.55/controllers/SpecController.php`
- `backend-interface-yii2.0.55/controllers/TblgoodsBossTrait.php`
- `uniapp-boss/src/api/goods.js`
- `uniapp-boss/src/api/boss.js`

当前情况：

- `SpecController` 是较早的规格/加料 API：
  - 使用 `store_id`
  - 没有产品-规格组/加料组 ID 关系
  - 没有 SKU 组合、库存、条码和上下限能力
  - 保存规格项时会物理删除不在请求中的旧项
- 新的 `actionBossSpecList/actionBossSpecSave` 和
  `actionBossAddonList/actionBossAddonSave` 使用 `shop_code` 与 ID 关系表，
  并对未保留的规格项、加料项做软删除。
- `uniapp-boss/src/api/goods.js` 仍导出旧 `/spec/*` 接口，但当前搜索不到页面导入该模块。
- `SpecController` 是否仍被旧客户端或外部集成调用尚未确认，因此不能直接无提示删除。

风险：

- 旧接口修改规格可能破坏新 SKU 组合引用。
- 两套接口的租户隔离规则不同。
- 两个客户端以后分别调用新旧接口时，会出现配置不一致。
- 旧接口的物理删除策略与历史订单、SKU 稳定性要求冲突。

处理要求：

1. 搜索线上网关、旧客户端和文档中的 `/spec/*` 调用。
2. 确认无调用后，将 `SpecController` 标记 deprecated，并返回明确停用提示。
3. 至少保留一个版本周期的兼容期后删除。
4. 删除 `uniapp-boss/src/api/goods.js` 中未被引用的规格/加料 API；
   如果整个文件没有引用，则删除整个文件。
5. 所有新页面统一只调用 `api/boss.js` 的 `specList/specSave/addonList/addonSave`。
6. 不允许旧接口写入 `tbl_goods_spec_group`、`tbl_goods_spec_item` 或旧加料表。

### 14.3 P1：老板端首页仍统计旧加料表

相关文件：

- `backend-interface-yii2.0.55/controllers/TblgoodsBossTrait.php`
- 位置：老板端工作台配置摘要，约第 240 行

当前代码：

```php
$addonCount = (int)$db->createCommand(
    'SELECT COUNT(*) FROM tbl_goods_addon'
)->queryScalar();
```

问题：

- 当前加料设置实际写入并读取的是：
  - `tbl_addon_group`
  - `tbl_addon_item`
- `tbl_goods_addon` 是旧表。
- 新加料组已经配置后，首页仍可能显示“未配置”。

修复要求：

- 首页统计改为查询当前店铺启用的 `tbl_addon_group`。
- 如果首页展示“项数”，应明确统计的是分组数还是加料项数，不能继续混用旧表。
- 检查其他 `tbl_goods_addon`、`TblGoodsAddon` 引用：
  - 只应由已停用的旧接口读取。
  - 新功能不得再写入或依赖旧表。
- 增加断言：创建新加料组后，首页配置状态立即变为“已配置”。

### 14.4 P1：三个客户端重复实现规格/SKU 核心逻辑

相关文件：

- 收银端：`CashRegister/wwwroot/diancan.js`
- 顾客 H5：`uniapp-h5/src/pages/h5/dish/dish.vue`
- 点餐宝：`uniapp-waiter/src/pages/waiter/goods-detail/goods-detail.vue`

重复逻辑包括：

- 参与 SKU 的规格项 → `comboKey` 拼接
- 已选规格 → SKU 查找
- SKU 售罄 → 规格项置灰
- 必选、单选、多选上下限校验
- SKU 价 + 非 SKU 规格加价 + 加料价计算
- 规格名、加料名、规格项 ID、加料项 ID 收集
- 购物车组合键生成

问题：

- 三端分别维护同一规则，容易出现“H5 能选但点餐宝不能选”、
  “前端显示价与服务端计价不一致”等问题。
- 上述重复逻辑已经造成服务端必选加料可绕过等测试盲区。
- 当前只有静态检查，没有三端统一的价格/校验测试向量。

处理要求：

- 不要求把三个框架页面组件合并。
- 必须把与 UI 无关的核心算法抽成同构 JavaScript 模块，供 H5 和点餐宝复用。
- 收银端是传统静态 JS，可以复用同模块的浏览器兼容版本，或至少复用相同测试向量。
- 模块建议包含：
  - `buildSkuComboKey(selection)`
  - `findSelectedSku(product, selection)`
  - `validateSelections(groups, selection)`
  - `calculateDisplayPrice(product, selection, member)`
  - `buildCartKey(item)`
  - `collectSelectionIds(groups, selection)`
- 无论是否抽取模块，都必须为三端准备同一组输入/期望输出测试：
  - 单 SKU 维度
  - 多 SKU 维度
  - 非 SKU 做法组加价
  - 多选加料
  - 必选加料缺失
  - SKU 售罄
  - 同名规格项
  - 规格项改名
- 最终价格仍必须由服务端重算，前端模块只负责交互展示和前置校验。

### 14.5 合理冗余：不要误删

以下重复数据或逻辑有明确用途，不应在没有迁移方案时直接删除。

#### 旧文本字段与 ID 关系同时存在

- `tbl_products.spec`
- `tbl_products.addons`
- `tbl_product_spec_group`
- `tbl_product_addon_group`

用途：

- 旧数据和旧客户端兼容。
- 新老客户端切换期间用于回填与回退。

清理条件：

- 全部菜品完成 ID 关系回填。
- 所有支持中的客户端已升级。
- 回填任务核对“有 spec/addons 文本但无 ID 关系”的数量为 0。
- 经一个完整发布周期观察后再停止双写，最后再评估删除旧文本字段。

#### SKU 组合键与规格项 ID 快照

- `tbl_product_sku.combo_key`
- `tbl_product_sku.spec_item_ids`

`combo_key` 用于快速匹配 SKU，`spec_item_ids` 用于回显和审计；
两者需要一致性校验，但不能简单合并掉。

#### 名称与价格快照

- `tbl_order_items.product_name`
- `tbl_order_items.price`
- `tbl_order_items.spec`
- `tbl_order_items.sku_name`
- `tbl_order_items.spec_item_ids`
- `tbl_order_items.addon_item_ids`

这些是历史订单快照，必须允许与当前商品配置不同，不能改成实时 JOIN 后重算。

#### 前端预览价与服务端权威价

- 前端需要即时显示选择后的价格。
- 服务端必须独立重算并拒绝篡改。

这不属于冗余删除项，必须保留两套计算，但应通过统一测试向量保证结果一致。

### 14.6 推荐清理顺序

1. 先修第 13 节三个 P0 问题，避免在功能仍不通过时大范围重构。
2. 修复老板端首页旧加料表统计。
3. 确认 `/spec/*` 调用范围，停用旧写接口并删除无引用的 `goods.js` API。
4. 抽取三端共用的规格/SKU 选择和校验算法。
5. 加入统一测试向量，覆盖三端结果与服务端计价一致性。
6. 完成 ID 关系回填后，再制定旧文本字段的停写和删除迁移。
7. 最后运行全仓库相似代码扫描，处理剩余低风险重复。

### 14.7 冗余验收后的复验要求

- 全仓库搜索确认旧 `/spec/*` 写接口没有调用，或旧接口仅返回 deprecated。
- 老板端工作台加料状态与 `tbl_addon_group` 实际配置一致。
- H5、点餐宝、收银端对同一规格组合得到相同 `comboKey`、SKU ID、显示价和购物车键。
- 必选加料、上下限、SKU 售罄在三端与服务端结果一致。
- 允许保留的兼容字段和快照字段必须有注释和明确清理条件。
- 完成后在本文档新增“冗余验收通过”记录，再进入发布流程。

## 15. 2026-10-25 问题修复记录（待复验，验收结论不变）

本节只记录已提交的修改。**第 13、14 节的验收结论仍然是不通过**：
本地无 MySQL，`20261024_02` 迁移与 `smoke.php` 都无法执行，第 13.7 节的复验尚未做。

### 15.1 P0-1 回填迁移排序规则 — 已修

`db/migrations/20261024_02_sku_backfill.sql`：规格关系与加料关系两处 `FIND_IN_SET`
的**两个参数**都显式加 `COLLATE utf8mb4_0900_ai_ci`。原来只处理了 `shop_code` 等值比较，
`FIND_IN_SET` 第二参数仍是 `utf8mb4_unicode_ci`，所以仍然报 Illegal mix of collations。

待复验：在「未执行过 20261024 迁移」的旧库副本中按 01 → 02 → 03 执行，再重复一次验幂等。

### 15.2 P0-2 批量操作全店生效 — 已修

`TblgoodsBossTrait.php` / `actionBossGoodsSave()` 的 batch 分支：

- 条件改为 `and(shop_code, in(id, $ids))`；删除时按 `in(product_id, $ids)` 同步清理
  `tbl_product_spec_group`、`tbl_product_addon_group`、`tbl_product_sku`；
- 新增 `$op` 白名单（on / off / delete），未知 op 直接报错；
- 整个批量操作包进事务，失败回滚；
- 返回 `data.affected`（实际影响行数）供前端核对。

待复验：新增冒烟断言「批量下架只作用于提交的 ID」（G9，两个菜品对照）。

### 15.3 P0-3 必选加料可绕过 — 已修

`TblgoodsCommonTrait.php` / `specPricingCore()`：加料组的**加载与必选/上下限校验整体移出**
`if ($addonIds)`。现在无论请求是否带 `addonItemIds`，都会校验归属、必选、最少/最多选择数；
只有金额读取保留在旧菜品兜底分支，并补了空数组时不再拼 `IN ()` 的防护。

待复验：新增冒烟断言「必选加料完全不传被拦截」+「选了必选加料后放行」（防假阳性）。

### 15.4 P1 冒烟测试准备数据 — 已修

`scripts/smoke.php` G9：切 SKU 模式前先 `UPDATE tbl_product_spec_group SET in_sku = 1`
（服务端只把 in_sku=1 的组纳入 combo_key），消除上一轮 4 个误报失败；
新增必选加料与批量下架两组断言。

### 15.5 其他风险 — 已处理

- **SKU 库存并发竞争**：`skuStockCore()` 扣减改为带余量条件的原子更新
  `UPDATE ... SET stock_qty = stock_qty - :q WHERE ... AND use_stock = 1 AND stock_qty >= :q`，
  影响 0 行即抛异常，由 `tableOrderSubmitCore` 的 catch 转成「下单失败」并回滚整单（不再扣成负数）。
  菜品级扣减未做同样改造，仍是先读后写，见 15.7。
- **菜品库存与 SKU 库存同时启用**：确立 SKU 优先的唯一口径。菜品级「库存为 0 直接拒绝」
  与库存硬拦截，对由自管库存 SKU 承接的行一律跳过（`specPricingCore` 新增返回 `skuUseStock`）。
- **`actionBossSkuSave()` 输入校验**：售价、会员价、库存禁止为负，逐行报错。

### 15.6 代码冗余（第 14 节）— 部分处理

- **14.2 两套规格/加料 API**：`SpecController` 标记 Deprecated，四个写操作
  （group-save / group-delete / addon-save / addon-delete）改为返回
  `code=410 + deprecated=true + 新接口名`，不再写入任何表；两个只读接口保留一个版本周期，
  响应带 `deprecated=true`。`uniapp-boss/src/api/goods.js` 中 6 个 `/spec/*` 封装已删除
  （全仓库确认无调用方；该文件被 `api/index.js` 引用，故保留文件本身）。
- **14.3 首页统计旧加料表**：改为统计 `tbl_addon_group`（分组数）与 `tbl_addon_item`（项数），
  区分本店 / 跨店口径，展示文案改为「N 组 · M 项」。
- **14.4 三端重复逻辑**：**未处理**。抽取共用模块
  （buildSkuComboKey / findSelectedSku / validateSelections / calculateDisplayPrice /
  buildCartKey / collectSelectionIds）需同时改 H5、点餐宝、收银端三处交互，
  当前无 node_modules、跑不了任何前端测试，风险高于收益；建议先完成第 13 节复验再单独排期。

### 15.7 本次修复未完成的事项

- 未在数据库执行 01 → 02 → 03 迁移，未验幂等（无 MySQL）。
- 未运行 `php scripts/smoke.php`（无 MySQL，脚本会挂住）。
- 未执行第 13.7 节的 .NET 8 / .NET 6 构建与真机验证。
- 菜品级库存仍可能被并发扣成负数（未做条件更新改造）。
- 三端共用规格模块与统一测试向量（14.4）未开始。

## 16. 2026-10-25 修复复验结果

### 16.1 总体结论

**第 13 节的功能性问题已通过代码级和隔离数据库复验。**

**整体仍不能发布。**

原因：

- 第 14.4 节要求的三端共用规格/SKU 核心算法和统一测试向量仍未完成。
- 菜品级库存扣减仍是先读后写，并发下仍可能超卖。

本轮验收范围明确忽略：

- Win10/Win7、收银端、H5、点餐宝、老板端和 KDS 真机联调。
- 当前代码是否已推送 GitHub。

### 16.2 P0 复验结果

| 项目 | 结果 | 证据 |
|---|---|---|
| P0-1 回填迁移 collation | 通过 | 旧库副本执行原版 `20261024_01 → 02 → 03` 成功 |
| P0-2 批量操作只作用提交 ID | 通过 | G9 双菜品对照断言通过，返回 `affected=1` |
| P0-3 必选加料不能绕过 | 通过 | 空 `addonItemIds` 被拦截，选择必选加料后正常放行 |
| G9 测试准备数据 | 通过 | 切换 SKU 前先设置 `tbl_product_spec_group.in_sku=1` |

### 16.3 数据库迁移复验

测试方式：

- 从未执行 20261024 迁移的旧库完整复制到隔离库。
- 使用当前源码中的原版迁移，不使用任何临时修正 SQL。
- 连续执行两次迁移，验证首次执行与幂等性。

测试库：

```text
CashRegister_accept_20261025_113105
```

结果：

```text
MIGRATED 20261024_01_sku_spec_relations.sql (29 statements)
MIGRATED 20261024_02_sku_backfill.sql (4 statements)
MIGRATED 20261024_03_sku_stock_flow.sql (6 statements)
SCHEMA_READY=CashRegister_accept_20261025_113105
```

第二轮重复执行同样成功，说明当前原版迁移可以执行且具备幂等性。

### 16.4 后端冒烟复验

使用隔离数据库运行当前源码：

```text
PASS=78 FAIL=0
```

新增并通过的关键断言：

- 必选加料完全不传 `addonItemIds` 被拦截。
- 选择必选加料后正常放行，排除“一律拒绝”的假阳性。
- 批量下架只影响提交的菜品，第二个对照菜品状态不变。
- SKU 未定价、SKU 组合价、SKU 售罄和 SKU 库存扣减均通过。
- 规格组和规格项改名后，按 ID 仍可下单且价格不变。
- 订单详情和 KDS 票正确拆分规格、加料、做法。

### 16.5 冗余问题复验

| 项目 | 结果 | 说明 |
|---|---|---|
| 14.2 旧规格/加料写接口 | 通过停用要求 | 四个旧写接口实际返回 `code=410, deprecated=true`，不再写表 |
| 14.2 旧客户端 API | 通过 | 全仓库确认无页面导入 `/spec/*` 旧封装 |
| 14.3 首页加料统计 | 通过 | 已改为统计 `tbl_addon_group` 分组数和 `tbl_addon_item` 项数 |
| 14.4 三端共用算法 | **未通过** | 全仓库未找到 `buildSkuComboKey` 等共用模块，三端仍各自维护逻辑 |

旧写接口运行时已验证返回：

```text
Code       : 410
Deprecated : True
Message    : 该接口已停用，请改用老板端新接口 tblgoods/boss-spec-save
```

说明：

- `SpecController` 为兼容一个版本周期保留只读接口，该处理符合第 14.2 节要求。
- 旧写方法中保留的不可达代码属于后续清理项，不影响当前停用行为，但不能长期保留。

### 16.6 构建与静态检查

全部通过：

- PHP：
  - `SpecController.php`
  - `TblgoodsBossTrait.php`
  - `TblgoodsCommonTrait.php`
  - `TblgoodsController.php`
  - `TblgoodsKdsTrait.php`
  - `scripts/smoke.php`
- JavaScript：
  - `diancan.js`
  - `pay.js`
  - 老板端 `api/boss.js`、`api/goods.js`
  - H5 store/API
  - 点餐宝 API
- `.NET 8`：构建成功，`0 errors`
- `.NET 6`：构建成功，`0 errors`
- `git diff --check`：通过
- uni-app H5 编译：
  - `uniapp-boss`：`DONE Build complete`
  - `uniapp-h5`：`DONE Build complete`
  - `uniapp-waiter`：`DONE Build complete`
  - `uniapp-kds`：`DONE Build complete`

构建环境说明：

- 当前系统 `npm` 入口损坏，使用各项目 `node_modules/.bin/uni.cmd build` 直接构建。
- Sass legacy API 和 net6 EOL 警告不影响本轮构建结果。

### 16.7 当前仅需修复的两项

#### 修复项 1：完成第 14.4 节三端共用算法与统一测试向量

实现要求：

- 抽取一个与 UI 框架无关的规格/SKU 核心模块，供以下三端共同使用：
  - `CashRegister/wwwroot/diancan.js`
  - `uniapp-h5/src/pages/h5/dish/dish.vue`
  - `uniapp-waiter/src/pages/waiter/goods-detail/goods-detail.vue`
- 收银端是传统浏览器脚本，H5/点餐宝是构建型前端；模块必须同时兼容浏览器和构建工具，
  不得依赖 Vue、uni-app 或 DOM。
- 核心模块至少包含：
  - `buildSkuComboKey(selection)`
  - `findSelectedSku(product, selection)`
  - `validateSelections(groups, selection)`
  - `calculateDisplayPrice(product, selection, member)`
  - `buildCartKey(item)`
  - `collectSelectionIds(groups, selection)`
- 三端页面不再各自维护上述算法，只负责绑定 UI 状态和渲染结果。
- 服务端仍必须独立重算价格并做最终校验，不能信任前端模块的结果。
- 新增无第三方依赖的统一测试向量，至少覆盖：
  - 单 SKU 维度
  - 多 SKU 维度
  - 非 SKU 做法组加价
  - 多选加料
  - 必选加料缺失
  - 必选规格缺失
  - 最大/最小选择数
  - SKU 售罄
  - 同名规格项
  - 规格项改名后按 ID 匹配
  - 会员价与普通价
  - 购物车组合键同值合并、异值分离
- 三端调用同一模块后，对同一输入必须得到相同的 `comboKey`、SKU ID、显示价和购物车键。
- 完成后运行：
  - 模块测试全部通过
  - `diancan.js`、H5、点餐宝编译通过
  - `scripts/smoke.php` 继续 `FAIL=0`

#### 修复项 2：菜品级库存并发扣减改为原子更新

文件：

- `backend-interface-yii2.0.55/controllers/TblgoodsCommonTrait.php`
- `stockSaleOutCore()` 的菜品库存扣减逻辑

当前问题：

- 菜品级库存仍是先 `SELECT stock_qty`，再计算后 `UPDATE`。
- 两个并发订单可能同时读到同一库存并都通过，最终把库存扣成负数。

实现要求：

- 在事务内使用数据库条件更新，不能只依赖事务外的前置校验。
- 开启库存硬拦截时，使用类似：

```sql
UPDATE tbl_products
   SET stock_qty = stock_qty - :qty
 WHERE id = :id
   AND shop_code = :shop
   AND use_stock = 1
   AND stock_qty >= :qty2
```

- 影响行数为 0 时必须抛异常，由订单事务回滚并返回库存不足。
- 关闭库存硬拦截、允许超卖时，也必须用原子减法更新，避免丢失并发更新；
  但可以允许库存变为负数。
- 更新后重新读取库存，用于库存流水 `before_qty/after_qty`、售罄告警和自动估清。
- 不允许再用两个独立事务外读取结果覆盖并发扣减后的库存。
- 增加并发测试或可重复的双连接测试：
  - 库存 1，两笔并发各买 1，只能成功一笔。
  - 库存 5，两笔并发各买 2，最终库存必须为 1。
  - 允许超卖模式下，并发扣减不能丢失更新。
  - 库存流水前后值必须连续且与最终库存一致。

### 16.8 当前是否允许发布

**不允许。**

功能性 P0 已关闭。当前只等待 16.7 的两项修复完成。

只有在以下条件全部满足后才能制作发布包：

- 第 14.4 节三端共用模块完成并有统一测试向量。
- 菜品级库存扣减改为并发安全的原子更新，并补充并发测试。
- 全量冒烟继续为 `FAIL=0`。
- 收银端、H5、点餐宝相关构建通过。
- 本文档新增“发布验收通过”记录。

本轮不把真机联调和 GitHub 推送作为发布前阻断条件。

## 17. 第 16.7 节两项待修复的完成记录（2026-10-25 晚）

按建议顺序执行：先做范围小的库存并发修复，再清理 `SpecController` 死代码，最后抽三端共用模块。

### 17.1 修复项 2：菜品级库存改为并发安全的原子更新 — 已完成

文件：`backend-interface-yii2.0.55/controllers/TblgoodsCommonTrait.php` / `stockSaleOutCore()`

原实现是「`SELECT ... FOR UPDATE` 读出库存 → PHP 算出新值 → `UPDATE` 写回」。
虽然 `FOR UPDATE` 有行锁，但只要隔离级别或调用方式稍有变化（例如被包进独立事务、
或后续有人删掉 `FOR UPDATE`），两笔并发订单就会读到同一余量互相覆盖。
现在改成一次数据库原子运算：

- 开启库存硬拦截时带余量条件
  `UPDATE tbl_products SET stock_qty = stock_qty - :q WHERE id=? AND shop_code=? AND use_stock=1 AND stock_qty >= :q2`，
  影响 0 行即抛 `yii\db\Exception`，由 `tableOrderSubmitCore` 的 `catch (\Exception)` 转成「下单失败」并回滚整单；
- 关闭硬拦截（允许超卖）时同样用原子减法 `stock_qty = stock_qty - :q`，允许结果为负，但不丢并发更新；
- 扣减后在同一事务内**重读**该行（此时行被本次 UPDATE 的排他锁占住，其它事务改不动），
  用于库存流水、售罄告警与自动估清；
- 流水 `before_qty` 由实际 `after + qty` 反推，保证 before/after 首尾相接、与最终库存一致；
- 元数据（名称、预警值、是否估清）单独一次普通 SELECT，不参与库存计算。

### 17.2 `SpecController` 旧写方法的不可达代码 — 已清理

第 16.5 节点名「旧写方法中保留的不可达代码不能长期保留」。已删除四个写方法体内部的旧实现
（`group-save` / `group-delete` / `addon-save` / `addon-delete`），每个方法只剩一行
`return $this->deprecated('tblgoods/boss-...')`；随之失效的 `use app\models\TblGoodsSpecItem;`
一并移除。两个只读接口（`groups` / `addons`）保留一个版本周期。

### 17.3 修复项 1：三端共用规格 / SKU 核心算法 — 已完成

**文件清单**

| 作用 | 路径 |
|---|---|
| 唯一数据源 | `shared/spec-sku-core.js` |
| 收银端副本（`<script>` 挂 `window.SpecSkuCore`） | `CashRegister/wwwroot/js/spec-sku-core.js` |
| 顾客 H5 副本（ESM 打包） | `uniapp-h5/src/common/spec-sku-core.js` |
| 点餐宝副本（ESM 打包） | `uniapp-waiter/src/common/spec-sku-core.js` |
| 副本同步（禁止手改副本） | `tools/sync-spec-core.js`（`--check` 只校验） |
| 统一测试向量 | `tools/spec-core-tests.js` |

**模块性质**：不依赖 Vue / uni-app / DOM / 任何第三方库，纯 ES5 语法；
同一份文件同时支持 Node `require`、浏览器全局、uni-app 打包
（uni-app 目标由同步脚本在末尾追加一行 `export default SpecSkuCore`，
源文件刻意不带 `export`，否则 Node 的 `require` 会失败）。

**六个核心函数**：`buildSkuComboKey` / `findSelectedSku` / `validateSelections` /
`calculateDisplayPrice` / `buildCartKey` / `collectSelectionIds`，
另有 `normalizeGroups` / `buildContext` / `skuSoldoutMap` / `stockLimitOf` 四个支撑函数。
服务端仍独立重算价格与校验，不信任前端模块的任何输出。

**三端接入**

- `CashRegister/wwwroot/diancan.js`：`cartKey` / `skuOfSelection` / `soldoutSpecItems` /
  `specPickResult` 全部改为调用模块；`diancan.html` 在 `diancan.js` 之前加载 `js/spec-sku-core.js`。
- `uniapp-h5/src/pages/h5/dish/dish.vue`：组合命中、售罄置灰、单价、必选/上下限校验、
  ID 收集、数量库存口径全部改为调用模块，页面只负责 UI 状态与渲染。
- `uniapp-waiter/src/pages/waiter/goods-detail/goods-detail.vue`：同上，
  通过 `coreProduct` 把「分别取的规格组 / 加料组」拼成模块认识的菜品形状。

### 17.4 复验证据

| 项目 | 结果 |
|---|---|
| 核心算法统一测试向量 | `PASS=51 FAIL=0`（15 组场景，含三端副本字节一致校验） |
| 后端全量冒烟（隔离库 `cashregister_accept_20261025_113105`） | `PASS=88 FAIL=0`，耗时 16.7s |
| G10 菜品级库存并发新增用例 | 9 条全部通过 |
| 顾客 H5 构建 | `DONE Build complete.` |
| 点餐宝构建 | `DONE Build complete.` |
| `php -l`（3 个改动文件）、`node --check`（`diancan.js`、模块） | 全部通过 |

G10 用例覆盖：允许超卖时成交且库存 5 → -3、流水 before/after 首尾相接、
硬拦截下库存不足被拒且库存不动、**双连接下第二单被行锁挡住**、
条件更新余量足够影响 1 行 / 不足影响 0 行、提交后库存精确为 1。

统一测试向量覆盖（第 16.7 节要求的 12 项全部包含）：
单 SKU 维度、多 SKU 维度、非 SKU 做法组加价、多选加料、必选加料缺失、必选规格缺失、
最大选择数、最小选择数、SKU 售罄、同名规格项、规格项/规格组改名后按 ID 匹配、
会员价与普通价、购物车键同值合并与异值分离，另加越权/脏数据与负 ID 老数据两组。

### 17.5 本次统一后的行为变更（接手的人必须知道）

- **会员价口径统一**：以前点餐宝要求「菜品会员价与 SKU 会员价同时存在」才生效，
  H5 只看 SKU 会员价，收银端干脆不参与。现在统一为「命中 SKU 时看 SKU 会员价，
  否则看菜品会员价，都没有则回落普通价」。展示口径变了，**实收金额始终由服务端重算**。
- **`SpecController` 的四个写方法体已删除**：如果将来要恢复旧写接口，需要从 Git 历史找回。
- **组合键排序**：`inSku` 组的选择一律升序拼接，三端与服务端口径一致（此前端 old H5 与
  收银端都已经是升序，点餐宝同样，本次主要是把它固定成唯一实现）。

### 17.6 第 17 节提交当时仍未完成（历史记录，复验结果见第 18 节）

- 未在**发布前的干净测试库**重跑一遍 `scripts/smoke.php`（本轮跑的是既有的隔离库）。
- 收银端 `.NET` 全量构建未跑（本次没有改 C#；`ReceiptPrinter` / `Dtos` 不受影响）。
- Win10/Win7、收银端、H5、点餐宝、老板端、KDS 真机联调未做（第 16.1 节范围外）。
- 源码仍未推送 GitHub。
- 上述完成后，需在本文件补“发布验收通过”记录才可制作发布包。

## 18. 2026-10-25 第 17 节复验结果

### 18.1 总体结论

第 17 节声称完成的两项工作均已实际落地，且大部分验证通过：

- 菜品级库存已改为原子更新，G10 并发测试通过。
- 三端共用模块、同步脚本和统一测试向量已存在并被三端引用。

但共享模块仍有一个新的未覆盖缺陷：

**规格项归属校验使用了“整个菜品的全部选项 ID 集合”，而不是“当前规格组自己的选项 ID 集合”。**

因此把 B 组的选项 ID 放进 A 组的 selection 时，`validateSelections()` 会错误返回 `ok=true`。
在 SKU 模式下，这还可能被组合键逻辑误命中其他组的 SKU。该问题未关闭，当前不能发布。

### 18.2 已通过的复验项

#### 数据库迁移

从原始旧库重新复制到新隔离库：

```text
CashRegister_accept_20261025_144618
```

使用当前源码的原版迁移连续执行两次：

```text
MIGRATED 20261024_01_sku_spec_relations.sql (29 statements)
MIGRATED 20261024_02_sku_backfill.sql (4 statements)
MIGRATED 20261024_03_sku_stock_flow.sql (6 statements)
SCHEMA_READY=CashRegister_accept_20261025_144618
```

首次执行和重复执行均成功，迁移幂等性通过。

#### 后端完整冒烟

隔离后端使用新测试库运行当前源码：

```text
PASS=88 FAIL=0
```

其中 G10 菜品级库存并发 9 条断言全部通过：

- 允许超卖时成交，库存 5 → -3。
- 超卖流水 before/after 连续。
- 硬拦截下库存不足被拒绝且库存不动。
- 双连接并发时第二单被行锁挡住。
- 条件更新余量足够影响 1 行、不足影响 0 行。
- 第一单提交后库存精确为 1。

#### 共享核心算法

```text
node tools/spec-core-tests.js
PASS=51 FAIL=0
```

```text
node tools/sync-spec-core.js --check
CHECK OK: 三端副本均与源文件一致
```

已实际被以下三端引用：

- `CashRegister/wwwroot/diancan.js`
- `uniapp-h5/src/pages/h5/dish/dish.vue`
- `uniapp-waiter/src/pages/waiter/goods-detail/goods-detail.vue`

#### 构建

- 顾客 H5：`DONE Build complete`
- 点餐宝：`DONE Build complete`
- `.NET 8`：`0 errors`
- `.NET 6`：`0 errors`
- `node --check` 与 `git diff --check`：通过

### 18.3 未关闭缺陷：跨规格组选项仍能通过前端校验

文件：

- `shared/spec-sku-core.js`
- 函数：`validateSelections()`

错误实现：

```js
var map = {};
(groups || []).forEach(function (g) {
    (g.items || []).forEach(function (it) {
        if (it.id) map[it.id] = true;
    });
});
```

这里 `map` 包含整个菜品所有组的选项。后续校验只检查“ID 是否在 map 中”，
没有检查“ID 是否属于当前正在遍历的组”。

最小复现：

- 规格组 1「份量」：选项 `101=小份`。
- 规格组 2「温度」：选项 `201=热`。
- 构造 selection：`{ 1: 201 }`，也就是把温度项塞进份量组。
- 实际返回：`{ ok: true, message: '' }`
- 正确结果应为：拒绝并提示份量组选项无效。

SKU 模式风险：

- 若组 1 必选且参与 SKU，组 2 可选且参与 SKU。
- 构造 `{1:201}` 时，组合键会错误生成 `201`。
- 如果存在 `combo_key=201` 的 SKU，可能错误命中其他组的组合。
- 服务端 `specPricingCore()` 仍会按 `itemToGroup` 校验，最终不会按该伪造请求成单；
  但前端会错误显示可选/价格，用户提交后才被服务端拒绝，属于前端校验与体验缺陷。

修复要求：

1. 每个组建立独立的 `itemId → item` 集合。
2. 校验某组的选择时，只能在该组自己的集合内查 ID。
3. `buildSkuComboKey()` 构造组合键前也必须过滤或拒绝不属于当前组的选项 ID，
   不能仅依赖全局归属表。
4. 增加以下统一测试：
   - 统一价模式：组 1 传组 2 的 ID，必须失败。
   - SKU 模式：组 1 传组 2 的 ID，必须失败且不得命中 SKU。
   - 加料组之间传错 ID，必须失败。
   - 同组合法 ID 必须继续通过，防止修复造成假阳性。
5. 修改唯一源文件后运行：

```bash
node tools/sync-spec-core.js
node tools/sync-spec-core.js --check
node tools/spec-core-tests.js
```

6. 重新构建 H5、点餐宝，并重新运行完整 `scripts/smoke.php`。

### 18.4 发布状态

**仍不允许发布。**

当前只剩一个代码级阻断项：跨规格组选项归属校验。

菜品级库存并发修复已经通过，不再作为未解决项。

真机联调与 GitHub 推送仍按第 16.1 节约定不在本轮验收范围。

## 19. 2026-10-25 第 18.3 节缺陷修复记录（跨规格组归属校验）

### 19.1 改动清单

| 文件 | 改动 |
|---|---|
| `shared/spec-sku-core.js` | 新增内部函数 `itemIdSet(g)`；`validateSelections()` 改为按组独立归属表；`buildSkuComboKey()` 只收属于本组的选项 ID（唯一数据源，只改这一份） |
| `tools/spec-core-tests.js` | 新增「场景 15 跨规格组归属」12 条断言（含防假阳性）；原场景 15 顺延为场景 16 |
| `CashRegister/wwwroot/diancan.js` | `specPickMiss()` 收敛为调用共用模块（见 19.3） |
| 三端副本 | 由 `tools/sync-spec-core.js` 重新生成，内容与源文件一致（`--check` 通过） |

### 19.2 核心修复

原来的实现把所有组的选项 ID 抖进同一张 `map`，只要 ID 在全菜品范围内就算合法；
现在每个组各自建表，某组的选择只能在本组集合里核对：

```js
function itemIdSet(g) {
    var set = {};
    (g.items || []).forEach(function (it) { if (it.id) set[it.id] = true; });
    return set;
}
```

`buildSkuComboKey()` 同步加固——先按本组集合过滤，再取第一项：

```js
groups.forEach(function (g) {
    var set = itemIdSet(g);
    var arr = idsOf(selection ? selection[g.id] : null).filter(function (id) { return !!set[id]; });
    if (arr.length) ids.push(arr[0]);
});
```

设计取舍：组合键对跨组 ID 采用「过滤丢弃」而不是抛错。
`buildSkuComboKey()` 是纯函数、被 SKU 命中和计价路径频繁调用，抛错会打断 UI 渲染；
**真正的拒绝由 `validateSelections()` 负责**，保留原文案「「X」包含无效的选项，请重新选择」。

保留的既有行为（防回归）：负 ID（点餐宝老文本规格 `-(i+1)`）仍算本组合法选项；
六条提示文案一字未改；`legacy` 组仍然只出名字、不上送 ID。

### 19.3 顺带收敛：收银端遗留的手写校验

排查三端调用方时发现 `CashRegister/wwwroot/diancan.js` 的 `specPickMiss()` 仍自己手写了一份校验，
漏了三件事：**选项归属、单选组被塞多个值、SKU 模式未命中组合**。
也就是说 18.3 描述的缺陷在收银端即使修好模块也依然存在，因此一并收敛为调用

`SpecSkuCore.validateSelections()` + `skuMode/sku` 参数，与 H5、点餐宝一致。

其余调用方已确认无第二份实现（`dish.vue`、`goods-detail.vue` 的 `validate()`
均已完整委托；`diancan.js` 的 `skuOf(p, skuId)` 只是按 ID 取 SKU 的简单查表，允许保留）。

### 19.4 统一测试向量新增（场景 15，共 12 条）

按第 18.3 节第 4 条要求逐项覆盖：

- 统一价模式：规格组 1 拿到规格组 2 的选项 → 拦截，提示指向「份量」
- SKU 模式：规格组 1 拿到参与定价的规格组 3 的选项 → 拦截；组合键为空；`findSelectedSku()` 返回 `null`
- 加料组之间传错 ID → 拦截，提示指向「必选加料」
- 混合选择（一半合法一半跨组）：组合键只保留属于本组的那一半，同时仍被校验拦截
- 防假阳性：本组合法选择（含多选组、负 ID 老数据）继续通过，组合键仍为 `101-301`

### 19.5 复验证据

| 项目 | 结果 |
|---|---|
| 核心算法统一测试向量 | `PASS=63 FAIL=0`（原 51 条 + 新增 12 条） |
| 三端副本一致性 | `node tools/sync-spec-core.js --check` → `CHECK OK: 三端副本均与源文件一致` |
| 顾客 H5 构建 | `DONE Build complete.` |
| 点餐宝构建 | `DONE Build complete.` |
| 后端完整冒烟（隔离库 `cashregister_accept_20261025_144618`） | `PASS=88 FAIL=0`，耗时 15.6s |
| 静态检查 | `node --check diancan.js`、`node --check` 模块、`git diff --check` 全部通过 |

冒烟期间临时把 `backend-interface-yii2.0.55/config/db.php` 的 dbname 切到隔离库，
**已改回 `CashRegister`**（主库 29 条真实订单未被触碰），无临时备份文件残留。

根目录残留 `smoke-out.txt` / `smoke-err.txt` / `smoke-out2.txt` / `smoke-err2.txt`
四个冒烟输出文件，被系统占用无法删除，请手动清理（均为 untracked 临时文件，不影响代码）。

### 19.6 第 19 节之后的状态

- 第 18.3 节的跨组归属缺陷**已关闭**，代码级阻断项清零。
- 未改动服务端 `specPricingCore()`：服务端一直按自己的 `itemToGroup` 校验，
  本次修复只是让三端前端口径与服务端一致（前端先拦，避免用户提交后才被服务器拒绝）。
- Win10/Win7 真机联调与 GitHub 推送不在本轮验收范围，不作为代码级验收阻断项。

## 20. 2026-10-25 最终代码级验收结果

### 20.1 结论

**通过。**

第 16.7 节保留的两项任务均已修复并通过复验：

1. 三端共用规格/SKU 核心算法和统一测试向量。
2. 菜品级库存并发扣减改为原子更新。

第 18.3 节追加发现的跨规格组选项归属缺陷也已关闭。

当前没有剩余代码级阻断项。Win10/Win7 真机联调和 GitHub 推送按用户要求不在本轮范围内。

### 20.2 共享模块复验

唯一数据源：

```text
shared/spec-sku-core.js
```

三端接入：

- `CashRegister/wwwroot/diancan.js`
- `uniapp-h5/src/pages/h5/dish/dish.vue`
- `uniapp-waiter/src/pages/waiter/goods-detail/goods-detail.vue`

实测：

```text
node tools/spec-core-tests.js
PASS=63 FAIL=0
```

```text
node tools/sync-spec-core.js --check
CHECK OK: 三端副本均与源文件一致
```

跨组手工反例复验：

```text
统一价：{1:201} → {ok:false, message:"「份量」包含无效的选项，请重新选择"}
SKU：组合键为空，findSelectedSku=null，validateSelections 返回失败
```

覆盖内容：

- 单/多 SKU 维度
- 非 SKU 做法组加价
- 多选加料
- 必选加料/必选规格缺失
- 多选上下限
- SKU 售罄
- 同名规格项
- 规格组/规格项改名
- 会员价与普通价
- 购物车组合键合并/分离
- 跨规格组、跨加料组归属
- 负 ID 老数据和空数据

### 20.3 菜品级库存并发复验

当前实现：

- 库存硬拦截开启时使用 `stock_qty >= :qty` 条件原子扣减。
- 影响 0 行即抛异常并回滚订单。
- 允许超卖时使用原子减法，不丢失并发更新。
- 更新后在同一事务内重读，库存流水和最终余量一致。

完整冒烟输出：

```text
G10 菜品级库存并发（自造自清）
PASS：10 条
PASS=88 FAIL=0
```

G10 覆盖：

- 允许超卖及负库存
- 库存流水 before/after 连续
- 硬拦截拒绝且不扣库存
- 双连接并发第二单被行锁挡住
- 条件更新足够/不足的影响行数
- 提交后库存最终值

### 20.4 数据库迁移复验

从原始旧库复制到新隔离库：

```text
CashRegister_accept_20261025_144618
```

当前源码原版迁移连续执行两次成功：

```text
20261024_01_sku_spec_relations.sql
20261024_02_sku_backfill.sql
20261024_03_sku_stock_flow.sql
```

结论：

- 迁移可执行。
- 迁移幂等。
- 未发现 collation 错误。

### 20.5 后端与构建复验

后端：

```text
PASS=88 FAIL=0
```

构建：

- 顾客 H5：`DONE Build complete`
- 点餐宝：`DONE Build complete`
- `.NET 8`：`0 errors`
- `.NET 6`：`0 errors`
- `node --check`：通过
- `git diff --check`：通过

### 20.6 验收范围说明

按要求，本轮不验收：

- Win10/Win7、收银端、顾客 H5、点餐宝、老板端和 KDS 真机联调。
- 当前代码是否已推送 GitHub。

这两项不作为本轮代码级验收失败项。

### 20.7 后续动作

代码级工作可以结束。后续由发布负责人按实际环境安排真机联调和代码推送。

### 20.8 生产发布记录

2026-10-25 已发布 `2026.10.25.14`：

- Win10/Win7 客户端均重新构建并发布。
- 生成 11 个兼容基线、22 个 Win10/Win7 增量包。
- 22 个升级包通过隔离目录升级、版本戳、文件哈希和 `server.json` 保留验证。
- 生产数据库已备份，并按顺序执行：
  - `20261024_01_sku_spec_relations.sql`
  - `20261024_02_sku_backfill.sql`
  - `20261024_03_sku_stock_flow.sql`
- 数据库迁移连续执行两次成功，确认可执行且幂等。
- 生产后端五个相关控制器已更新并通过 PHP 语法检查，PHP 容器健康。
- 老板端、顾客 H5、点餐宝、KDS 四个 H5 目录均已更新。
- 公网验证通过：
  - 后端 ping 正常
  - `pos-menu` 已返回 `specGroups/addonGroups/skuMode/skus`
  - 更新清单最新版为 `2026.10.25.14`
  - 全部 22 个升级包 HTTP 200，大小和 MD5 匹配
  - `/`、`/boss/`、`/waiter/`、`/kds/` 均返回 HTTP 200
- 生产数据库和后端/前端旧版本均已创建回滚备份。

本次未执行真机联调和 GitHub 推送，按当前验收范围为非阻断项。

## 21. 2026-10-26 收银端加料组不显示修复与发布记录

### 21.1 问题现象

- 老板端把「柠檬水」关联到加料组「加料」并保存成功。
- 生产 `tblgoods/pos-menu` 已正确返回该菜品的 `specGroups` 和 `addonGroups`。
- 收银端 `2026.10.25.14` 重启后，规格弹窗能显示「份量」和做法标签，但整组「加料」不显示。
- 弹窗标题「规格与做法」正常，说明新版 HTML/JS 已加载；问题不在 WebView2 缓存，也不在老板端保存或后端接口。

### 21.2 根因

收银端 C# 的 `PosMenuItemDto` 只声明了 `SpecGroups`，缺少后端已下发的
`AddonGroups`、`SkuMode` 和 `Skus`；规格组和规格项也缺少 `InSku`、
`MinSel`、`MaxSel`、`IsDefault` 等字段。

`System.Text.Json` 反序列化未知 JSON 属性时会静默忽略，因此：

1. 后端 `pos-menu` 返回的 `addonGroups` 在 C# 宿主内被丢弃。
2. C# 再通过 `renderPosMenu` 转发给 WebView 时，数据中只剩 `specGroups`。
3. 前端 `diancan.js` 虽然有 `addonGroups` 渲染逻辑，但拿到的对象已经没有该字段。

### 21.3 修复内容

`CashRegister/Dtos.cs` 已补齐：

- `PosAddonGroupDto` / `PosAddonItemDto`
- `PosProductSkuDto`
- `PosMenuItemDto.AddonGroups`
- `PosMenuItemDto.SkuMode`
- `PosMenuItemDto.Skus`
- 规格组选择上下限、菜品关系中的 `InSku`
- 规格项默认项与图片字段

这样收银端不再截断点餐菜单契约中的加料和 SKU 数据。

### 21.4 验证结果

| 项目 | 结果 |
|---|---|
| `.NET 8` Release 构建 | `0 errors` |
| `.NET 6` Release 构建 | `0 errors` |
| 发布 DLL DTO 契约回归 | Win10/Win7 均 `PASS`；`addonGroups`、加料项、`skuMode`、`skus` 全部保留 |
| 共享规格/SKU 算法测试 | `PASS=63 FAIL=0` |
| 包完整性检查 | 12 个基线 × 2 平台 = `24/24 PASS`；基线、大小、MD5、文件 SHA-256、受保护文件均通过 |
| 隔离升级测试 | `24/24 PASS`；版本戳更新、`server.json` 保留、落盘文件哈希一致 |
| 生产公网包校验 | `24/24 PASS`；HTTP 200、大小和 MD5 与清单一致 |

说明：本次未修改后端代码。执行本地冒烟脚本时，自动启动的旧测试库缺少生产已执行的
`price_mode`、`min_sel` 等迁移列，因此该轮本地冒烟不作为本次客户端 DTO 修复的回归
依据；生产 `pos-menu` 已独立验证会返回 `addonGroups`，Windows 两套构建和发布 DLL
契约均已直接验证。

### 21.5 生产发布

2026-10-26 已发布客户端 `2026.10.26.1`：

- 生产更新清单：`https://cashregister.zs-sy.com/uploads/download/update.json`
- 最新版本：`2026.10.26.1`
- 支持基线：`2026.10.21.3` 至 `2026.10.25.14` 共 12 个
- Win10/Win7 升级包：24 个
- `.14 → .26.1` 增量包仅替换程序 DLL/PDB，下载包约 0.27 MB（解压后约 0.65 MB）
- 旧清单已备份为 `update.json.bak-20261026-pre-2026.10.26.1`
- 收银端可从「设置 → 检查更新」升级；升级后重启客户端，再打开「柠檬水」的
  「规格与做法」弹窗即可看到「加料」组

## 22. 2026-10-26 规格组/加料组同号冲突修复

### 22.1 问题现象

- 「柠檬水」选择「辣度」后提示「辣度」包含无效的选项。
- 即使不选择辣度，也同样提示无效。
- 同一菜品同时存在「辣度」规格组和「加料」组，且两组选项都能正常显示。

### 22.2 根因

规格组和加料组来自不同数据表，数据库主键并不共享命名空间：

- `tbl_goods_spec_group.id = 2`：辣度
- `tbl_addon_group.id = 2`：加料

旧版 `SpecSkuCore.buildContext()` 用裸组 ID 合并两张选择表：

```js
Object.assign({}, specSel, addonSel)
```

加料组 `2` 因此覆盖辣度组 `2`。校验器随后把加料项 ID 当成辣度的选项，
即使辣度本身未选，也会因为覆盖进来的加料值而误报无效。

### 22.3 修复内容

- 共用选择映射改为带类型前缀：`spec:2` 与 `addon:2` 独立保存。
- 核心函数优先读取类型化键，同时保留裸组 ID 回退，兼容旧调用方。
- 收银端、顾客 H5、点餐宝统一通过 `buildContext()` 生成选择映射，不再各自
  用 `Object.assign` 合并两张表。
- 新增“规格组与加料组同号”生产形状回归向量。
- 收银端底部快捷项增加「快捷做法 · 可选 · 仅写入备注」说明。

### 22.4 底部快捷标签说明

截图底部红框中的「微辣、免葱、少辣、不要香菜、加急」是快捷做法标签：

- 不参与 SKU、规格或加料计价；
- 只作为文字备注写入订单和票面；
- 与「辣度」规格组没有关联，也不会向服务端发送规格项 ID；
- 本次已增加标题说明，避免与正式规格组混淆。

### 22.5 验证结果

| 项目 | 结果 |
|---|---|
| 共享规格/SKU 算法测试 | `PASS=68 FAIL=0` |
| 生产真实菜单数据 | `辣度`与`加料`同为组 ID 2 时校验通过，规格项/加料项分别收集，金额正确 |
| 收银端 `.NET 8` | `0 errors` |
| 收银端 `.NET 6` | `0 errors` |
| 顾客 H5 | `DONE Build complete` |
| 点餐宝 H5 | `DONE Build complete` |
| 升级包完整性 | 13 个基线 × 2 平台 = `26/26 PASS` |
| 隔离升级 | `26/26 PASS`，版本戳与 `server.json` 保留 |
| 生产公网校验 | 清单、26 个包、H5 和点餐宝入口全部通过 |

### 22.6 生产发布

- 最新版本：`2026.10.26.2`
- `.1 → .2` 增量包仅约 9.4 KB，只更新收银端 HTML 与共享规格算法
- 顾客 H5、点餐宝 H5 已同步更新
- 发布前备份：`/opt/cashregister/backups/release-2026.10.26.2-20261026-1405`
- 旧更新清单：`update.json.bak-20261026-pre-2026.10.26.2`

### 22.7 Win7 / Win11 完整基线包

已生成两个带自动更新能力的完整基线，版本均为 `2026.10.26.2`。

Win7（`.NET 6 + 固定版 WebView2`）：

- 下载：`https://cashregister.zs-sy.com/uploads/download/CashRegister-win7-full-2026.10.26.2-baseline.zip`
- 本地解压目录：`CashRegister/deploy/baseline-ready-win7-2026.10.26.2`
- 体积：`277,155,528` 字节
- 文件数：792
- MD5：`1A2826451758F8A861EDA6F293085F3E`
- SHA-256：`61CB9EAE466395BB99D2D90C027D9A62299EBA5C7A7122A0195D3942AA7B32AE`

Win11（`.NET 8 + 固定版 WebView2`）：

- 下载：`https://cashregister.zs-sy.com/uploads/download/CashRegister-win11-full-2026.10.26.2-baseline.zip`
- 本地解压目录：`CashRegister/deploy/baseline-ready-win11-2026.10.26.2`
- 体积：`277,927,338` 字节
- 文件数：752
- MD5：`393AE39CBDC00062B03E82299E5A6CA7`
- SHA-256：`F2903F2EE4BA2D5544D89925879E38EE3CCE504E8391011A5978027C6BBC31F3`

两个包均包含 `CashRegister.exe`、完整 .NET 运行时、固定版 WebView2、`server.json`、
`version.txt`、`upgrade.ps1` 和 `upgrade.bat`。反射检查确认两套 `CashRegister.dll`
都包含 `UpdateService.CheckAsync / DownloadAsync / StartInstaller`，设置页包含
`checkUpdate / doUpdate` 调用。包内 `server.json` 已指向正式更新服务器，解压后可
直接运行；进入“设置 → 检查更新”即可检查并安装后续版本。

Win10/11 基线快照：`CashRegister/deploy/_snapshot/win10-2026.10.26.2.json`；
Win7 基线快照：`CashRegister/deploy/_snapshot/win7-2026.10.26.2.json`。

## 23. 2026-10-26《软件问题10.23》WorkBuddy 方案验收

### 23.1 验收结论

**部分可行，当前版本不能直接进入开发。**

- Word 的问题分类和“先验证、再开发”的总方向可以保留。
- 阶段 0 的催菜链路验证、报表口径核对和竞品字段剔除确认可以立即执行。
- 阶段 1～3 的字段、顺序、路由和验收仍有关键缺口，直接开发会造成返工、重复出票，
  以及 KDS 与打印机分单结果不一致。

以下问题关闭后，方案才能作为正式实施基线。

### 23.2 必须修正的 P0 问题

| 编号 | 问题 | 代码事实 | 对方案的影响 / 修正要求 |
|---|---|---|---|
| W23-01 | 无 KDS 时无法从收银端催菜 | `diancan.js` 的 `rushSelected()` 只提交 `ticketId > 0` 的明细；`tbl_kds_tickets` 由 KDS 轮询时惰性创建。从未登录 KDS/未轮询时没有票，按钮只提示“未生成票” | 方案验收写了“未开通 KDS 仍能出票”，但阶段 1 没有解决入口。必须支持按订单明细 `itemId` 直接生成催菜事件，不能只依赖 KDS 票 |
| W23-02 | `kdsFlag` 只改标记，不出催菜单 | `TblgoodsKdsTrait::actionKdsFlag()` 只更新 `rush_flag/rush_at`，没有 `dispatchNetPrint()` | “新增 rush 票面 + Windows/后厨调用点”不足以完成闭环。需在服务端事件层生成催菜票，并走直连/云打印队列 |
| W23-03 | KDS 档口与打印档口取值不一致 | KDS 建票取 `tbl_products.stall_id`；厨房打印取 `stall_category_map + stall_item_map`。同一菜品可能显示在一个 KDS 档口、打到另一个档口 | 必须先抽出统一 `resolveStallIds(product, area)`，KDS 票与打印任务共用同一结果；否则新来源/分单规则上线后差异会扩大 |
| W23-04 | “只留一个默认可编辑档口”不是现有事实 | 后端只有通用 `stall-save` 新增/编辑；没有新门店自动创建唯一默认档口的事务，也没有“默认档口”标识 | 方案不能把 Q-04 判为无差距。需明确新店初始化、旧店多档口迁移，以及“默认”是唯一档口、首选档口还是不可删除档口 |
| W23-05 | `tbl_stalls.code` 全局唯一会造成跨店冲突 | `UNIQUE KEY uk_code (code)` 没有包含 `shop_code`，不同门店不能同时使用 A1 | 扩展档口模型前必须迁移为 `(shop_code, code)` 唯一，并验证存量重复值 |
| W23-06 | `print_source` 用单值不足以表达多选 | Word 要求收银 POS、服务员端、扫码点餐可同时勾选；方案字段名是单数，且只在档口表增加，未给前台打印机定义来源规则 | 必须定义多值存储格式与匹配规则，并同时覆盖后厨档口和前台打印机；不能只加一个文本列 |
| W23-07 | 三种分单方式不是加字段即可实现 | 当前 `stallKitchenPrint()` 先按菜品分类解析档口，再把同一档口的所有菜合并成一张票；没有通用“打印计划” | 必须先定义整单打印的目标机、多档口归属、一菜一切、一类一切、单品多档口时的去重规则，再由统一 print planner 生成任务 |
| W23-08 | “整单打印”缺少目标打印机定义 | 若一单跨多个档口，整单应打到前台机、默认厨打机还是每个档口机，Word 未说明 | 开发前必须由客户确认，否则会产生漏打或重复打印 |
| W23-09 | 套餐切单缺少父子菜识别方案 | 当前套餐主行 `product_id=0` 被跳过，子菜各自走档口；方案只增加 `set_menu_split` 字段 | 必须定义套餐实例、父子菜、同票/异票分组与多档口拆分键，不能只存一个开关 |
| W23-10 | 份数配置存在双重事实来源 | `tbl_stalls.copies` 当前是档口统一份数且最小 1；方案又加 `ticket_copies` JSON。要求允许“每种单据 0～3 份” | 需明确迁移后只保留一个事实来源；`0=不打印`，`1～3=份数`，旧的 `copies` 如何回填、如何回滚 |
| W23-11 | 只增加品牌/走纸/行距字段不会生效 | USB 本机由 `ReceiptPrinter` 使用 Windows 驱动绘制；网口使用固定 ESC/POS 行宽。方案没有说明两条渲染链路如何消费这些字段 | 品牌、走纸行数、行间距、切刀、蜂鸣必须分别落到本机驱动和 ESC/POS 两套输出；至少要有 58/80mm 票面快照测试 |
| W23-12 | 58mm 选择目前不会被遵守 | `ReceiptPrinter.PickReceiptPaper()` 固定挑选最接近 80mm 的纸张 | 新打印机规则必须按所选 58/80mm 决定纸张、字体、列宽和折行；不能只在表单显示纸宽 |
| W23-13 | 云打印 local 路由尚未实现 | `PrintAgent.cs` 对 `route == "local"` 明确返回“本机打印尚未实现 local 路由” | H5/点餐宝触发本机 USB 前台单时无法闭环。方案必须决定实现 local 队列，或明确只允许本机直接打印且云端不接管 USB 单据 |
| W23-14 | 打印任务没有业务幂等键 | `tbl_print_tasks` 只有自增 ID，没有“业务事件唯一键”；`dispatchNetPrint()` 失败会直接发送或重新入队 | 重复点击催菜、网络超时、ack 丢失可能重复出纸。需增加 eventKey/routeKey 和幂等规则，同时允许顾客确实多次催菜 |

### 23.3 方案中不完整或事实不准的内容

| 编号 | WorkBuddy 当前判断 | 验收发现 | 修正要求 |
|---|---|---|---|
| W23-15 | Q-11“已有 USB / 网口 / 串口” | 代码白名单只有 `USB / 网口 / 蓝牙`，没有串口打印 | 改为“已有 USB/网口/蓝牙”；串口、并口、云打印机是否纳入需客户确认 |
| W23-16 | Q-12“未连接提示”仍需开发 | 本机打印机列表为空时已有“未检测到本机打印机”的空态；网口不可达有离线状态 | 先按现状验收，再决定是否只补交互文案，不能直接按新功能估工 |
| W23-17 | Q-17 只有部分前台票面存在 | 当前已存在结账单、预结单、客单、储值凭证、商品寄存凭证、订金收据、交班单、补打结账/预结单 | 应重新盘点“已有票面、配置入口缺失、自动化触发缺失”，不能统一判为票面缺失 |
| W23-18 | Q-14 前台单据只有 8 类 | 图片还出现外卖顾客联、外卖商家联、礼品兑换单；Word 正文只列 8 类 | 需明确正文 8 类为必做、图片额外 3 类为选做或剔除，避免范围反复 |
| W23-19 | 打印规则字段清单 | 图片还包含自动切刀、禁止漏单自动补打、蜂鸣次数、合并相同菜四种方式、本机 IP 展示和打印机 IP 查询说明 | 把正文和图片拆成“必做/参考/不做”三栏，逐项确认后再排期 |
| W23-20 | 前台打印机只增加 `front_docs` | 前台同样要求打印来源和“与购物车一致/合并/拆分”等合并方式；方案未给打印机表定义 | 打印机规则至少补齐来源、单据份数、合并方式；来源匹配优先级需与档口规则统一 |
| W23-21 | Q-06、Q-17 是彼此独立需求 | 后厨 7 类、前台 8 类与来源/份数/模板共用同一个事件模型 | 应先定义统一单据事件和路由契约，再分别实现 UI 和票面，不能靠多列拼补 |
| W23-22 | 阶段 1 先做催菜，阶段 2 再改模型 | 催菜本身是后厨 7 类单据之一，先用临时方案会在阶段 2/3 重写 | 调整顺序：先定义事件类型、统一档口解析和打印计划接口，再并行实现催菜闭环与规则配置 |
| W23-23 | “L 级约单模块”估工 | 实际跨数据库、PHP、Windows 打印代理、收银端、KDS、H5、点餐宝及实体打印机 | 需重新拆分里程碑和给出真实工作量；在 58/80mm 与 USB/网口真机通过前不能估算为单模块 |

### 23.4 缺失的验收门禁

以下场景必须补进方案和测试清单：

1. 无 KDS、无网络打印机、仅 USB 前台机时，各入口不报错且行为明确。
2. 同一菜品映射多个档口时，KDS 显示档口、厨房打印档口和单品例外结果完全一致。
3. 整单打印跨 3 个档口时，明确落入哪台打印机且不重复。
4. 一菜一切、一类一切、套餐同票/异票在同一订单中的组合矩阵。
5. 各单据 0/1/2/3 份分别在直连模式和云打印代理模式下验证。
6. 重复点击催菜、断网重试、打印代理 ack 丢失时不重复出票；顾客连续两次真实催菜时可按规则出两张。
7. 58mm 与 80mm 两种纸宽的中文、长菜名、规格、加料、做法、金额折行快照。
8. USB 本机机、网口 RAW 9100、云打印代理三种通道分别验证明细和票面。
9. 旧门店升级后，默认档口、分类映射、单品例外、份数和现有出单行为不变化。
10. 报表必须覆盖服务费、折扣、退款、整单作废、跨日订单、AA 多笔收款和舍入口径。

### 23.5 建议的修订后实施顺序

1. **范围确认**：把 Word 正文条款与竞品截图拆开，客户书面确认外部平台、云打印、串口/并口、
   切刀、蜂鸣、漏单补打是否属于本期。
2. **统一打印领域模型**：先定义单据事件类型、来源枚举、打印计划、目标解析、份数和幂等键；
   同时修复档口代码租户唯一、默认档口初始化和 KDS/打印档口一致性。
3. **基础路由与任务队列**：实现统一档口解析、直连/云代理两条通道、local 路由补齐、失败重试与去重。
4. **催菜闭环**：接入收银端 itemId、KDS 标记、催菜单和物理打印机，作为统一事件模型的第一个验收样张。
5. **余下后厨 6 类单据**：退菜、转菜、起菜、并台、转台、制作单按同一事件接口接入。
6. **前台打印机规则**：来源、单据类型、份数、纸宽、品牌、走纸、行距、切刀、蜂鸣及合并方式。
7. **前台 8 类票面**：在规则生效后补齐票面、触发点和补打入口。
8. **报表与全链路验收**：隔离库迁移、自动测试、双平台构建、真机打印、拍照归档后发布。

### 23.6 当前可执行的部分

- Q-01：收银端已能从已下单区勾选菜品并调用催菜。
- Q-02：KDS 已有“催菜”筛选与标记，但需真机核对标记位置是否与客户要求一致。
- 分类→档口矩阵、单品例外、档口绑定打印机、档口区域限制、档口份数基础能力已经存在。
- USB/网口状态检测、测试打印、前台结账/预结/客单/储值/寄存/订金类基础票面已有部分实现。
- Q-18 营业报表应作为阶段 0 的只读比对任务，确认订单数、金额、服务费、退款和跨日口径；
  在该测试完成前，不应把报表改口径与打印改造混在同一批开发中。

## 24. 2026-10-26 WorkBuddy 修正版复审

### 24.1 复审结论

WorkBuddy 21:26 修正版**仍不能直接作为开发方案通过**。

已接受并关闭的原问题：

- 已确认存在半自定义票面框架，阶段 3 不再从零新建模板引擎。
- 已确认 `tbl_stalls.copies` 有统一份数，应改为按单据类型份数。
- 已确认档口生效区域、打印机绑定档口、出单开关、未检测提示和测试打印已有基础。
- 已确认下单 `$device` 已透传，只是没有参与打印过滤。

### 24.2 修正版仍未解决的阻塞

| 编号 | 复审问题 | 结论 |
|---|---|---|
| W24-01 | 修正版仍写“未开通 KDS 的催菜仍能出票”，但没有处理 `rushSelected()` 依赖 `ticketId`、KDS 票惰性创建的路径 | 仍阻塞。无 KDS 时按钮不会提交催菜，阶段 0 不能据此关闭 Q-01 |
| W24-02 | 修正版仍只写“新增 rush 票面 + 出票调用点”，没有定义事件幂等、重复催菜和直连/云代理双通道 | 仍阻塞。`kdsFlag` 当前只改 KDS 状态，不出票 |
| W24-03 | 修正版没有修复 KDS 档口取 `tbl_products.stall_id`、打印取分类矩阵/单品例外的双口径 | 仍阻塞。新增来源和分单规则前必须先统一档口解析 |
| W24-04 | 修正版仍写“已有 USB/网口/串口”，代码实际白名单是 `USB/网口/蓝牙` | 事实错误。串口能力未被代码支持，不能作为已完成项 |
| W24-05 | 修正版仍只在档口表增加单值 `print_source`，未给前台打印机定义来源规则 | 仍不完整。无法表达三个来源可同时勾选，也无法过滤前台单据 |
| W24-06 | 修正版仍把“整单打印”作为档口字段，但没有定义跨多档口时目标打印机 | 仍阻塞。会产生漏打或重复出票 |
| W24-07 | 修正版仍没有说明套餐父子菜识别、同票/异票分组键 | 仍不完整，不能只加 `set_menu_split` |
| W24-08 | 修正版未处理现有 `copies` 与新增 `type_copies` 的双事实来源和 0 份语义 | 仍需明确迁移、默认值、回滚 |
| W24-09 | 修正版未处理 58mm 被 `ReceiptPrinter.PickReceiptPaper()` 固定偏向 80mm 的实现 | 仍阻塞纸宽验收 |
| W24-10 | 修正版未处理云打印 `local` 路由 TODO | USB 前台单的云端链路仍不能闭环 |
| W24-11 | 修正版未增加打印任务业务幂等键 | 重试/ack 丢失仍可能重复出纸 |
| W24-12 | 修正版先称“13 类单据都缺”，后又称储值/寄存凭证找不到 | 已找到完整调用链。储值凭证和商品寄存凭证都通过通用 `ReceiptDto.Title` 动态渲染，不依赖 `docType` 枚举。应改为“票面已存在，缺统一配置入口和份数控制” |
| W24-13 | 修正版将阶段 3 直接降为 M，但未列出 13 类单据对应的触发点、事件数据、前台/后厨通道和真机样张 | 工作量可下调一部分，但在触发链路未梳理前不能锁定 M |
| W24-14 | 修正版称阶段 0 可一次关闭 Q-01、Q-02、Q-12、Q-15、Q-16 | 仅 KDS 开启且已验证的现场可关闭 Q-01/Q-02；无 KDS 场景仍失败。Q-12/Q-15/Q-16 可通过真机验收关闭 |
| W24-15 | “只留一个默认可编辑档口”与 `tbl_stalls.code` 租户唯一问题仍未处理 | 新店初始化与多租户兼容仍阻塞 |
| W24-16 | 实施顺序仍是先催菜、后统一领域模型 | 会重复修改，建议先定义事件/路由契约，再做催菜首个样张 |

### 24.3 修正版可执行范围

- 阶段 0 可以做，但结论必须拆开：有 KDS 和无 KDS 两种场景分别验收，不能用一个“已完成”覆盖。
- Q-12、Q-15、Q-16 可以列入阶段 0 真机验证清单；通过后再关闭。
- Q-19 及截图中的外卖平台、云打印机、串口/并口、自动切刀、蜂鸣、漏单补打必须先书面划范围。
- 阶段 1～3 仍需按第 23.5 节修订顺序重新设计；W24-01～W24-11、W24-13 关闭前
  不得开始表结构迁移和正式开发。

### 24.4 W24-12 最终核验证据

WorkBuddy 按 `ReceiptDto.docType` 枚举检索，因此漏掉了通过通用 `Title` 动态打印的票面。
当前代码实际调用链如下：

1. 储值凭证
   - `member.js::onRechargeResult()` 在充值成功后自动调用 `printDepositReceipt()`。
   - `member.js:345` 发起 `action='printReceipt'`。
   - `member.js:348` 设置 `title: '储值凭证'`，并组装金额、赠送金额、余额和支付方式。
2. 商品寄存凭证
   - `storage.js::printVoucher()` 调用 `printVoucherReceipt()`。
   - `storage.js:391` 设置 `title: '商品寄存凭证'`。
   - `storage.js:401` 发起 `action='printReceipt'`。
3. 订金收据
   - `reserve.js::printDepositReceipt()` 设置 `title: '订金收据'`。
   - `reserve.js:346` 发起 `action='printReceipt'`。
4. 宿主渲染
   - `Form1.cs:1384-1400` 把页面数据反序列化为 `ReceiptDto`，再调用
     `ReceiptPrinter.Print(receipt)`。
   - `ReceiptPrinter.cs:187` 使用 `r.Title` 打印任意标题；只有客单通过
     `docType='guest'` 控制是否隐藏收款区域。

因此 W24-12 最终结论为：

- **储值凭证、商品寄存凭证、订金收据均已有实际打印入口和票面实现。**
- 前台 8 类单据真正缺的是统一的后台配置入口、来源过滤、单据份数控制和自动触发策略；
  不是票面全部缺失。
- WorkBuddy 第 12 节“唯一待复审证据”已补齐，该项可以关闭。

### 24.5 WorkBuddy 21:39 版本最终复审

WorkBuddy 已复核并采纳 W24-01～W24-16，W24-12 的证据争议正式闭环。至此：

- 双方对“当前代码现状、主要缺口、不可直接按旧阶段顺序开发”已达成一致。
- 可以进入统一打印契约设计，但仍不代表 W24-01～W24-16 的代码问题已经修复。
- “W24 全部关闭”只表示方案评审意见已采纳，不能写成开发完成或生产验证通过。

该版本仍有正文与复审结论不一致的地方，递交开发前必须清理：

1. 第 1 节仍写打印机“USB/网口/串口”，应改为 `USB/网口/蓝牙`。
2. Q-17 仍保留“储值凭证/寄存凭证票面未在代码中找到”，应改为
   “票面已存在，缺少统一配置入口、份数控制和触发策略”。
3. 第 5 节四阶段正文和依赖图仍按旧顺序展示，应明确标注“已作废，
   以 `tasks.md` §23.5 / §24.3 为准”，避免开发者误读。
4. 阶段 0 仍写“一次关 Q-01/Q-02”，应拆成有 KDS / 无 KDS 两种验收。
5. 阶段 1 仍只写“新增 rush + 出票调用点”，应补事件幂等、重复催菜、
   直连/云代理双通道和 itemId 入口。
6. 阶段 2 仍缺前台打印来源、合并相同菜、套餐父子分组、默认档口初始化、
   `uk_code` 租户唯一迁移和 local 路由。
7. 第 11.4 节仍称“不影响四阶段路线”并把阶段 3 降为 M；第 12 节
   已改为 M～L，应删除或标注旧结论作废。

清理上述文案后，下一步应直接产出统一打印契约：

- 单据事件类型与状态机
- 来源枚举与多选匹配
- 统一档口解析
- 打印计划与目标打印机
- 各单据 0～3 份
- 业务幂等键
- 直连/云代理/local 三种通道
- 58/80mm 票面约束

### 24.6 WorkBuddy 21:47 版本终验

主体分析现在可以接受：W24-01～W24-16 均已采纳，票面调用链、双 KDS 场景、
租户档口、幂等键、58mm、local 路由、统一契约顺序均已写入文档。

作为“无歧义开发交接稿”仍有以下最后 5 处需要清理：

1. **Q-04 正文与 W24-15 冲突**：Q-04 仍标“已有档口列表/新增/编辑/启停，差距无”；
   但 W24-15 已采纳“新店默认档口初始化和 `tbl_stalls.code` 租户唯一尚未实现”。
   Q-04 应改为“列表/新增/编辑已具备；唯一默认档口初始化缺失，B/A”。
2. **Q-12 仍提串口**：本条是打印机检测，不应再用客人显示屏 COM 口举例。
3. **分单方式措辞错误**：R1 仍写“分单方式二选一”，需求实际是
   “整单打印 / 一菜一切 / 一类一切”三选一。
4. **阶段 3 仍有旧票面判断**：正文仍写“补前台缺的预结单/寄存单等”，但
   预结单和商品寄存凭证均已有调用链。阶段 3 应聚焦 13 类单据的模板类型、
   配置入口、事件触发和份数，不再把这两类当缺失票面。
5. **阶段 1 的 local 路由依赖过宽**：网络厨打通过 `route=net` 已完成队列通道；
   `route=local` 是 USB/本机驱动目标。只有验收指定 USB 本机打印时才阻塞催菜，
   不应笼统写成所有云打印催菜的必需前置。

以上 5 项属于文档一致性问题，不推翻双方已达成的技术结论。

**终验状态**：

- 方案技术与问题盘点：通过。
- W24 双方争议：已全部闭环。
- 开发授权状态：仍未通过；需先清理上述 5 处并产出统一打印契约、再评审迁移和实现。

### 24.7 WorkBuddy 21:52 版本复核

上一轮的 5 处正文矛盾已经全部修正：

- Q-04 已改为默认档口初始化和租户编码缺失。
- Q-12 已移除客人显示屏串口作为打印机证据。
- 分单方式已统一为“整单 / 一菜 / 一类”三选一。
- 阶段 3 已明确预结单、寄存单票面存在，只补类型与触发配置。
- local 路由已限定为“催菜单目标为 USB/本机驱动”时才阻塞。

文档现在可以作为双方技术共识记录，但仍有 3 个实施级歧义，需在统一打印契约中明确：

1. **前台打印机规则表仍不完整**
   - 当前阶段 2 只给打印机增加 `front_docs`，没有给打印机增加前台来源多选和
     “与购物车一致 / 合并 / 拆分”等合并方式字段。
   - W24-05 已确认来源规则必须同时覆盖档口和前台打印机，正文尚未落实。
2. **打印幂等键缺少目标维度**
   - 同一张催菜单可能因多档口或多台打印机产生多个合法任务。
   - 唯一约束不能只用 `order_id + line_id + rush_seq`，应至少包含
     `eventKey + targetPrinterId/route`，否则会阻止合法的多目标分单。
   - 同时需区分“网络重试幂等”和“顾客真实再次催菜”的序号规则。
3. **默认档口迁移条件未收紧**
   - “老店迁移时补建”可能给已经有多个档口的门店额外插入默认档口。
   - 建议规则：仅当门店档口数为 0 时创建默认档口；已有档口时只选择或标记
     其中一个为默认，不自动增加业务档口。

另有纯文档命名问题：代码表名是 `tbl_stalls` / `tbl_printers`，正文中的
`tbl_stall` / `tbl_printer` 应统一，避免迁移脚本引用错误表。

**最终状态**：双方技术结论已一致；上述 3 项完成契约化后，可进入开发设计，
但代码仍未修复，当前不能标记为开发完成或具备发布条件。

### 24.8 WorkBuddy 21:57 版本通过记录

WorkBuddy 最新版已经补齐本轮剩余问题：

- `tbl_printers` 已增加前台来源多选 `print_source` 和 `merge_mode`。
- 打印幂等键已改为“业务事件 + 目标路由/打印机”粒度。
- 默认档口规则已收紧为仅门店档口数为 0 时创建；已有门店只标记默认档口。
- 表名已统一为 `tbl_stalls` / `tbl_printers`。
- 有 KDS/无 KDS、直连/云打印/local 路由的适用范围已分开。
- 预结单、寄存单、储值凭证等已有票面不再被误判为缺失。

**文档验收结论：通过。**

该文档现在可以作为双方确认的问题分析、边界说明和开发前基线。下一阶段不是直接改业务代码，
而是据此编写统一打印契约并完成方案评审。代码仍未修复，不能标记为开发完成或生产可发布。

## 25. 2026-10-26《统一打印契约 v1.0》评审

### 25.1 评审结论

**方向正确，但草案不能直接批准开发。**

以下基础设计可以保留：

- PrintEvent → PrintPlanner → PrintPlan → PrintJob 的分层。
- 服务端唯一裁决、来源过滤、目标解析、份数矩阵、失败可观测。
- `event × target` 的多目标打印思路。
- 统一英文单据 code，并兼容现有关键词。
- 直连、云代理、USB/local 三类通道分开。
- 33/48 列纸宽、模板骨架、补打标识和真机样张验收。

但以下问题会直接导致漏打、重打、串机或迁移事故，必须在 v1.1 修正后重新评审。

### 25.2 P0 阻塞

| 编号 | 问题 | 影响 | 修正要求 |
|---|---|---|---|
| C25-01 | `eventId` 规定由服务端生成，同时要求失败重试“沿用原 eventId” | 客户端在请求已提交、响应丢失时拿不到 eventId，重试会被当成新事件重复出票 | 客户端必须提交稳定的 `requestId/idempotencyKey`；服务端用唯一键创建或返回同一 eventId。不能只依赖服务端随机生成 |
| C25-02 | 唯一键只有 `(shop_code,event_id,target_key)` | `split_mode=item/category` 时，同一事件同一目标可能合法产生多张票，被唯一键误拦 | 增加 `plan_key` 或 `split_bucket` 到唯一键；`event_id + target_key + ticket_type + split_bucket` 才能表达合法多票 |
| C25-03 | 没有持久化 PrintEvent/Outbox | 订单事务提交后进程中断、事件落库失败时，没有任何补偿依据；无目标事件也无法审计 | 增加持久化事件表或事务 Outbox；订单/退菜/催菜等业务事务与事件写入必须原子化，由异步规划消费 |
| C25-04 | local 打印任务没有指定执行收银机 | `print-task-poll` 按门店拉取，任一收银机都可能认领 USB 任务；多台收银机同名驱动或异名驱动会串机/失败 | 增加 `target_agent_id/machine_code`；local 任务仅允许目标收银机认领；未在线时保持 pending 并提示指定设备 |
| C25-05 | 离线打印机同时被描述为“skipped”和“入队等待” | 设计语义冲突，可能直接丢单 | 明确：未绑定/停用/规则关闭才 skipped；已绑定但离线必须生成 pending 任务，等待恢复，不得跳过 |
| C25-06 | 58mm 规则写“超宽截断并加 …”，票面要求又写“不得丢字段” | 金额、规格、菜名可能被截断 | 58/80mm 都必须折行或换行重排，禁止截断业务字段；只允许对非关键装饰文本截断 |
| C25-07 | P0 写“不含表结构变更”，实际包含新增列和唯一索引 | 破坏迁移门禁，可能被误解为可直接改生产库 | 改为 P0 含幂等迁移，必须备份、隔离库连续执行两次、验证回滚后才能上线 |
| C25-08 | 所有打印接口称 HTTP 200，但错误表给出 `E_BAD_TYPE=400` | 客户端错误处理口径冲突 | 要么全部 200 + code，要么明确参数错误 400、业务打印结果 200，并在接口层统一处理 |

### 25.3 P1 必须澄清

| 编号 | 问题 | 修正要求 |
|---|---|---|
| C25-09 | 来源仍由 `$device` 中文自由文本猜测 | 客户端应额外提交服务端定义的 `sourceCode`，或由已认证端类型/API 通道直接决定；`device` 只作展示名。事件表同时保留原始 device 和执行端标识 |
| C25-10 | `source` 枚举缺 `unknown` | 将 `unknown` 正式纳入枚举；明确 `kds/auto` 是否受 `print_source` 过滤，以及未知来源放行后的审计字段 |
| C25-11 | 前台八类票面仍走现有本地 `printReceipt` | 这些调用会绕过新 PrintPlanner。必须定义兼容迁移：先由本地 planner 执行同一规则，或统一切到 `print-event`；不能只改下单链路 |
| C25-12 | `reprint` 被定义为独立单据类型 | 补打需要保留原票类型和模板，建议在事件/计划中增加 `baseTicketType`、`reprintOfTaskId`；不能用 `reprint` 替代原模板类型 |
| C25-13 | `deposit=存单` 与现有订金收据语义不清楚 | 明确“存单”对应订金收据、储物凭证还是其他业务，并补齐现有 `reserve.js` 订金收据映射 |
| C25-14 | `paper_width` 新字段没有从现有 `paper_spec` 回填 | 迁移必须识别 58/80mm 并回填；无法识别时保持原行为并标记待配置，不能一律写 80 |
| C25-15 | `feed_lines` 默认 4，但当前 ESC/POS 固定 `\n\n\n`（3 行） | 若声称默认行为不变，应默认 3 或明确当前 3 行与 4 行的单位换算；回滚测试必须覆盖 |
| C25-16 | 通用 RAW 9100 无法保证返回缺纸/开盖状态 | `paper_out/cover_open` 只能是支持状态查询的品牌/协议能力；不支持时不得伪造状态，应标记 `unknown` |
| C25-17 | `next_try_at` 增加后没有同步轮询 SQL | `print-task-poll` 必须过滤到期任务并把过期 claimed 重新放回可认领；补并发和 ack 丢失测试 |
| C25-18 | `PRINT_TASK_TTL=86400` 注释写“12h”，契约写“24h” | 统一为 12h 或 24h，并同步常量、注释、文档和过期验收 |
| C25-19 | 迁移去重策略写“归档后再删” | 档口记录关联订单、映射和 KDS 票，不能自动删除。应优先报告冲突由业务合并或改名，自动删除须单独审批 |
| C25-20 | 契约声称 `db/schema.sql` 落后迁移并需要新库可用 | 必须同步 squash schema 或固定迁移清单，并增加“空库建库→全部迁移→旧库升级”两条测试 |

### 25.4 未决项是否成立

| 编号 | 评审结论 |
|---|---|
| O-01 整单打印目标机 | 确实未决；建议默认厨打机，但必须定义跨多档口时的组合与去重 |
| O-02 套餐子菜单/分票 | 确实未决；当前是子菜按档口分别出票，不能直接写“same 贴近现状” |
| O-03 前台 `merge_mode` 默认值 | **已由 Word 明确为“与购物车一致”**，应固定 `cart`，不再作为客户未决项 |
| O-04 58mm 是否本期必做 | **Word 已明确支持 58/80mm**，必须本期验收，不是可选项 |
| O-05 蓝牙走 local/net | 需要技术验证；建议 local，但当前代码没有蓝牙 RAW 实现 |
| O-06 一次催菜跨多单 | 可确认单笔；一次催菜不应跨多个 orderId |
| O-07 外卖来源字段位 | 保留枚举位、不建通道可行；需客户确认截图字段仅参考 |

### 25.5 契约通过前的最低动作

1. 修订为 v1.1，关闭 C25-01～C25-08。
2. 明确 O-01、O-02、O-05、O-07 的客户/技术决策；O-03、O-04 按 Word 固定。
3. 给出 `tbl_print_events`/Outbox、`tbl_print_tasks.plan_key`、`target_agent_id`
   和客户端 `requestId` 的完整字段与唯一约束。
4. 更新所有现有票面触发点清单，明确哪些先兼容、哪些迁移到 `print-event`。
5. 新增验收：HTTP 响应丢失重试、进程在订单提交后崩溃、同一事件拆分多票、
   多台收银机 USB 目标、离线恢复、58mm 不丢字段、迁移前有业务数据。

**契约状态：核心分层可采纳，v1.0 不能直接进入 P0 编码。**

## 26. 2026-10-26《统一打印契约 v1.1》复审

### 26.1 复审结论

v1.1 已关闭上一轮 `C25-01～C25-20`：

- 客户端 `requestId` 幂等。
- Outbox 事件持久化。
- `plan_key/split_bucket` 多目标多票。
- local 任目标收银机。
- 离线任务等待恢复。
- 58mm 折行不截断。
- P0 纳入迁移门禁。
- HTTP 状态码、来源枚举、reprint、纸宽回填、走纸默认值、RAW 状态、
  next_try_at、TTL、档口冲突和 schema 双路径均已补足。

**但 v1.1 仍不能直接批准 P0 编码**，还有 5 个 P0 执行语义和 4 个后续通道/迁移问题。

### 26.2 P0 执行语义阻塞

| 编号 | 问题 | 修正要求 |
|---|---|---|
| C26-01 | `print-event` 使用异步 Outbox，却承诺返回 `{eventId, plans[], skipped[]}` | 异步规划完成前没有 plans。接口应返回 `eventId + planStatus='pending'`；plans 由 `print-plan` 轮询，或明确规划在事务内同步完成。两种模式不能混用 |
| C26-02 | `tbl_print_events` 只有 pending/planned/failed/skipped，没有 claimed/processing、lease 和 attempts | 多个规划进程会重复消费同一事件。需增加规划认领字段/租约，或用 `FOR UPDATE SKIP LOCKED` 事务消费并定义失败重试 |
| C26-03 | `print-event` 没有定义鉴权、shopCode 和 lines 的可信边界 | `shopCode/sourceCode` 必须从认证上下文得到，不能信任请求体；eventType 必须属于当前端权限；orderId、lineId 必须属于本店，商品名、规格、价格、分类和档口应服务端从数据库回填，不信任客户端打印内容 |
| C26-04 | Outbox 消费进程未定义 | 需要明确常驻 worker、定时任务或收银端触发方式，并监控 pending 堆积；否则事件会一直 pending |
| C26-05 | 事件事务边界只写了一条原则，未定义失败策略 | 业务事务与事件写同库时，事件插入失败应回滚业务还是仅阻断打印？订单提交、退菜、催菜必须分别定义；不允许静默消失 |

### 26.3 P1/P2 后续阻塞

| 编号 | 问题 | 修正要求 |
|---|---|---|
| C26-06 | local 任务只有 base64 ESC/POS payload | Windows 驱动不能直接消费 ESC/POS 字节。local 任务必须携带结构化票面 JSON（类似 `ReceiptDto`）和 `payloadFormat=receipt_json`；net 才能使用 `escpos_raw` |
| C26-07 | 未绑定收银机的 USB 打印机任务保持 pending，但没有恢复机制 | 定义绑定/改绑时如何给 pending 任务补写或迁移 `target_agent_id`；目标机长期离线时的超时、人工改派和清理策略 |
| C26-08 | PrintEvent 的 `bizRef.orderId` 被标为必填，但充值、寄存、交班、测试类没有订单 | 字段改为条件必填；非订单票使用业务主键（如 shiftNo/voucherNo/rechargeNo），并定义归属校验 |
| C26-09 | `direct` + 网口失败时的持久化语义未定义 | direct 发送失败是否需要回退 cloud、是否先落任务、失败后如何重试必须明确；不能出现“事件已落库但无任何待处理任务” |

### 26.4 验收用例补充

在 v1.1 的 T-01～T-22 外新增：

- 同一 requestId 在两个并发请求同时提交，只生成一个事件。
- 两个 worker 同时消费 Outbox，事件只规划一次。
- 伪造 orderId、lineId、sourceCode、shopCode 全部被拒绝。
- 异步规划尚未完成时 `print-event` 返回值与 `print-plan` 状态一致。
- USB 打印任务携带结构化票面，Windows 驱动可直接打印，不把 ESC/POS 当文本。
- USB 打印机绑定、解绑、换绑收银机后，pending 任务走向明确。
- 充值/寄存/交班等无销售订单单据可以生成事件并通过归属校验。
- direct 网口发送失败后任务状态和补偿路径正确。

### 26.5 未决项确认

- O-03 `merge_mode=cart`、O-04 58mm、O-06 催菜单笔已关闭，符合 Word。
- O-01 整单目标机、O-02 套餐同票/分票、O-05 蓝牙通道、O-07 外卖字段位
  仍不阻塞 P0；但必须在对应 P1/P2 开发前完成决策。

**契约状态：C25 已闭环；C26-01～C26-05 关闭后可批准 P0，C26-06～C26-09
必须在对应阶段开发前关闭。**

## 27. 2026-10-26《统一打印契约 v1.2》复审

### 27.1 复审结论

v1.2 已关闭 `C26-01～C26-09`：

- `print-event` 已改为纯异步返回。
- Outbox 已增加 claimed、租约和重试。
- 服务端可信边界和商品字段回填已明确。
- worker 和 poll 兜底消费已定义。
- local 使用 `receipt_json`，绑定/解绑/改绑路径已定义。
- 非订单票据使用 `bizType/bizNo`。
- direct 失败会转 cloud 入队。

但 v1.2 仍有两个 P0 设计阻塞和三个 P1/P2 待补项，暂不能批准 P0 编码。

### 27.2 P0 阻塞

| 编号 | 问题 | 修正要求 |
|---|---|---|
| C27-01 | `print-plan` 承诺返回 `{plans[], skipped[]}`，但 `tbl_print_events` 只存一条 `plan_error`，没有保存完整 plans/skipped 结果；被跳过目标没有 PrintJob 行 | 在事件表存 `plan_result` JSON，或增加 `tbl_print_plan_targets`。每次规划的 target、bucket、decision、skipReason 必须持久化，`print-plan` 才能查到 |
| C27-02 | “ack 丢失重复出票不超过 1 张”无法保证 | RAW 9100 没有应用层 ACK；发送成功但 TCP 超时、或代理已出纸但 ack 丢失时，租约重领会再次打印。T-18 当前不可实现 |
| C27-03 | direct 失败自动转 cloud 可能造成双打 | TCP 写入完成后连接超时/响应丢失时，服务端可能判定失败并立即入队，而打印机已出纸。必须定义“确定失败 / 结果不确定”状态 |

交付语义需明确选择：

- 如果要求**最多一次**：结果不确定时不得自动重试，进入 `uncertain`，由人工确认后补打。
- 如果接受**至少一次**：允许重试，但必须接受重复出纸，并在收银端标记“可能重复”。
- 若要求近似**恰好一次**：代理必须持久化已执行 taskId/executionId，打印成功后本地先去重，再允许 ack 丢失重试；仍无法覆盖打印机已收数据但代理崩溃的极小窗口。

### 27.3 P0/P1 补齐项

| 编号 | 问题 | 修正要求 |
|---|---|---|
| C27-04 | Outbox worker 只有逻辑定义，没有部署和健康检查契约 | 明确 `print-worker` 由哪个容器/进程启动、重启策略、并发数、日志、pending 积压告警和停机行为 |
| C27-05 | `print-task-poll` 心跳兜底执行 Outbox，可能让普通打印轮询产生额外规划负载 | 明确限频、单次条数、失败隔离和超时；worker 正常时不重复规划 |
| C27-06 | local 任务结构化 payload 的版本和兼容未定义 | 增加 `payload_version`；Windows 遇到未知版本必须失败并保留任务，不能按文本误打 |

### 27.4 验收用例补充

- 同一事件命中 3 个档口、2 个被跳过：`print-plan` 能返回完整 plans 和逐 target skipped 原因。
- TCP 已写完但连接超时：进入 `uncertain`，不自动重复投递；人工确认后可补打。
- agent 出纸成功、ack 丢失：同机重启后按持久化 execution ledger 去重。
- worker 停机超过 5 分钟：监控告警且 poll 兜底仍能有限推进。
- worker 与 poll 同时消费：Outbox 只规划一次。
- 未知 `payload_version` 的 local 任务：任务保持失败可恢复，不产生乱码票。

### 27.5 契约状态

- C25/C26：全部关闭。
- C27-01～C27-03：P0 前必须关闭。
- C27-04～C27-06：分别在 P0/P1 发布前关闭。
- O-01/O-02/O-05/O-07：仍可在对应阶段前拍板，不阻塞 P0。

**v1.2 仍不能直接开始 P0 编码。**

## 28. 2026-10-26《统一打印契约 v1.3》复审

### 28.1 已关闭项

v1.3 已正确关闭 `C27-01～C27-06`：

- 新增 `tbl_print_plan_items` 保存逐目标 planned/skipped。
- worker 部署、心跳、积压告警和 poll 兜底限频已定义。
- direct 失败按“确定失败/结果不确定”区分。
- agent 本地执行台账和 `uncertain` 人工闭环已定义。
- local 载荷版本门禁和升级顺序已定义。

**C27 全部关闭。**

### 28.2 P0 剩余阻塞

| 编号 | 问题 | 修正要求 |
|---|---|---|
| C28-01 | cloud+net 任务可被任意收银机认领；ack 丢失或代理崩溃后，另一台机器没有第一台机器的本地台账，可能重复打印 | 云端任务首次认领后必须绑定 `claimed_by`：租约到期只允许原机器恢复；原机器不可用时由服务端标记 `uncertain`，不得转给其他机器静默重打。Agent 应在真正调用打印前回报 `intent`，不能只在本地记 intent |
| C28-02 | Worker 写“每个门店环境 1 实例”，但生产是单后端多门店数据库 | 明确是“每个部署环境一个全局 worker”还是“每租户独立 worker”；心跳和积压按 shop_code 统计，不能错误按门店启动多容器 |

### 28.3 P1 现有行为兼容阻塞

| 编号 | 问题 | 事实与影响 | 修正要求 |
|---|---|---|---|
| C28-03 | `split_mode='category'` 声称等于当前行为 | 当前 `stallKitchenPrint()` 是按档口分组：同一档口收到多个分类时合并为一张票；新 `category` 会按分类拆成多张，改变旧门店出单张数 | 增加 `stall`（按档口合并）兼容模式并设为迁移默认；确认后再逐店切换 whole/item/category |
| C28-04 | `set_menu_split='same'` 声称等于当前行为 | 当前套餐主行被跳过，子菜按各自档口分别出票；新 `same` 会把子菜并入父行，行为不同 | 默认必须保持现有“子菜按档口分别出票”，或提供 `inherit/legacy` 模式；O-02 客户确认后再改 |
| C28-05 | 统一档口解析未纳入 `tbl_products.stall_id` | KDS 建票当前读取 `tbl_products.stall_id`；新 planner 只写 `stallId > item_map > category_map > default`，未说明旧字段如何迁移/回退 | 明确旧 `stall_id` 的优先级和迁移规则，迁移前 KDS 与打印仍可能分到不同档口 |

### 28.4 验收与批准条件

新增验收：

- 两台收银机同时轮询云端网口任务：首次认领后只能由原机器恢复；换机必须人工 `uncertain` 处理。
- 同一档口同时收到热菜、凉菜：默认 `stall` 模式仍合并为一张制作单。
- 套餐子菜跨两个档口：默认模式与升级前出票张数和落点完全一致。
- 使用旧 `tbl_products.stall_id` 的菜品：KDS 与厨房打印解析到同一档口。
- 单后端多门店环境只启动一个全局 worker，并正确维护各门店心跳。

**契约状态：C27 通过；C28-01、C28-02 关闭后可批准 P0；
C28-03～C28-05 必须在 P1 迁移前关闭。**

## 29. 2026-10-26《统一打印契约 v1.4》复审

### 29.1 已关闭项

v1.4 已正确关闭 `C28-01～C28-05`：

- cloud/net 首认领绑定 `claimed_by`，租约恢复限原机，换机进入人工 `uncertain`。
- 新增 `print-task-intent`，本地台账与服务端意图双写。
- worker 改为每个部署环境一个全局实例，按 `shop_code` 分组和统计。
- `split_mode=stall` 兼容当前“同档口合并”。
- `set_menu_split=legacy` 兼容当前“套餐子菜按档口分别出票”。
- 旧 `tbl_products.stall_id` 纳入统一档口解析，KDS 与打印共用。

**C28 设计问题全部关闭。**

### 29.2 最终迁移与 P0 阻塞

| 编号 | 问题 | 修正要求 |
|---|---|---|
| C29-01 | v1.4 DDL 又新增 `claimed_by`，但 `tbl_print_tasks` 现有表已经有该字段（`db/schema.sql:855`） | 删除新增列；迁移只复用现有 `claimed_by`。迁移脚本需兼容“列已存在” |
| C29-02 | `print-task-resolve` 要求记录 `resolved_by`/`resolved_at`，但 DDL 没有这两个字段 | 在 `tbl_print_tasks` 或独立处置审计表增加 `resolved_by`、`resolved_at`、`resolution`，并纳入回滚 |
| C29-03 | P0 已包含事件→队列打印，但 P0 完成用例没有 T-30（direct 确定失败转队列）和 T-32（direct 写超时→uncertain） | 若 P0 支持 direct 门店，T-30/T-32 必须纳入 P0；否则明确 P0 仅启用 cloud 模式，direct 门店暂时保持旧路径 |
| C29-04 | 任务状态注释仍只列 `pending/claimed/done/failed/expired`，没有 `uncertain` | 更新字段注释、状态枚举文档、报表统计和所有查询条件，防止 uncertain 被漏算或误认成 pending |

### 29.3 批准条件

- C29-01/C29-02 修正后，P0 才可开始数据库迁移。
- C29-03 必须先明确 P0 是否覆盖 direct 门店。
- C29-04 随 P0 任务表迁移一起完成。

新增验收：

- 在已有 `tbl_print_tasks.claimed_by` 的生产快照上连续执行两次迁移，均成功。
- `uncertain` 人工处置后审计人、时间、选择结果均可查询。
- 若 P0 支持 direct：T-30/T-32 纳入 P0；若不支持，`print_mode=direct` 门店必须明确保护或关闭 P0 功能开关。
- 状态统计必须包含 `uncertain`，不得出现总数不等于各状态之和。

**契约状态：C28 通过；C29-01～C29-04 关闭后批准 P0 编码与迁移。**

## 32. 2026-10-26《P0编码清单 v1.1》复审

### 32.1 已关闭项

P0 v1.1 已关闭 C31 的主要问题：

- `print-event` 不再用毫秒随机键作为唯一请求键。
- `target_agent_id` 明确为 P0 预留列，普通 net 流程不依赖。
- T-06/T-07/T-13 前移到 P0 必测。
- USB 目标明确生成 local pending，不静默丢单。

### 32.2 仍需修正

| 编号 | 问题 | 修正要求 |
|---|---|---|
| C32-01 | 下单兜底键 `evt_make_<shopCode>_<orderId>` 会把同一订单的首次下单和后续加菜当成同一事件 | 加菜也必须产生独立 PrintEvent。使用客户端 requestId，或把本次新增的 lineId 集合/提交动作 ID 纳入确定性键；不能只用 orderId |
| C32-02 | P0 范围写“不产生 local 任务”，但 WP-03 又规定 USB/蓝牙目标生成 route=local 的 pending 任务 | 统一为“P0 不实现 local 真出纸，但会生成 local pending 任务并在待处置列表提示”；WP-05 的 poll 过滤不得与 Planner 生成策略冲突 |
| C32-03 | WP-09 要展示 uncertain/待处置列表和积压告警，但接口清单没有任务列表/告警查询接口 | 增加 `print-task-list`（按状态、时间、打印机过滤）或等价控制台接口，并明确门店鉴权、分页和 pending/uncertain 计数 |
| C32-04 | WP-08 指定 SQLite 本地台账，但 `CashRegister.csproj` 没有 SQLite 依赖；Win7 .NET6 自包含包也未定义原生库 | 明确增加兼容 net6/net8 的 SQLite 包并验证 Win7 打包，或改用已有的“JSON + 原子重命名”方案；不得把新增依赖留到运行时 |

### 32.3 补充验收

- 同一订单先下单 1 道菜，再加菜 1 道，产生两个不同 PrintEvent、两张对应制作单。
- 同一订单重复提交同一加菜请求，只产生一个事件。
- USB 目标生成 pending 并且在 P0 待处置列表可见；net poll 不误领。
- 待处置列表能按 `shop_code` 拉取 `uncertain/pending` 任务和积压计数，不依赖已知 eventId。
- Win7 自包含包启动时 SQLite/JSON 台账文件可创建、可恢复，升级不丢失。

### 32.4 状态

- C31-01～C31-03：在设计层面基本关闭，但 C32-01 细化了下单/加菜幂等键。
- C31-04：边界仍未统一，关闭 C32-02 后才算完成。
- P0 v1.1：**仍为有条件通过，不能直接授权开工**。

## 31. 2026-10-26《P0编码清单 v1.0》复审

### 31.1 复审结论

P0 清单的工作包拆分、依赖顺序、迁移门禁、用例映射总体可执行，但仍有 4 个边界问题，暂不能直接授权整包开工。

### 31.2 必须修正

| 编号 | 问题 | 修正要求 |
|---|---|---|
| C31-01 | `WP-02` 对下单事件仍写“服务端代生成 `srv_<orderId>_<type>_<seq>_<ms>` requestId” | 这与 v1.5 的幂等原则冲突：网络重试每次都会得到新毫秒值，仍可能重复出票。订单接口必须使用客户端稳定 requestId，或由服务端基于业务事务 ID/orderKey 做确定性幂等；不得使用毫秒随机值作为重试键 |
| C31-02 | 范围表写 P0 不做 `target_agent_id`，但 `WP-01 M-3` 加该列、`WP-05` poll 又要求按它过滤 | 必须明确：P0 是否创建/使用该列。若 P0 不实现 local 出纸，只能在迁移中预留列，不能让 P0 的普通 net 流程依赖该列；若依赖，则列入 P0 完成定义 |
| C31-03 | P0 改写了 make/rush 主出单链，但 P0 必测未包含 T-06（auto_print=0）、T-07（离线 pending）和 T-13（旧行为逐单对照） | 这三条直接验证旧门店不会被新链路改出单张数/落点或静默丢单，必须纳入 P0，不应留到 P1/P3 |
| C31-04 | P0 的 local 任务策略未明确 | P0 不实现 Windows 真出纸时，必须明确：遇到 USB 目标是生成 pending 并明确告警，还是按现有行为跳过；不能让它进入普通 poll 被误当作可打印任务 |

### 31.3 补充验收

- 下单/催菜请求在客户端超时后重试，仍只产生一个 PrintEvent。
- `auto_print=0` 的档口不生成实票，`print-plan` 有 skipped 记录。
- 已绑定但离线的网络打印机生成 pending，不丢事件；恢复后只出一次。
- 同一旧门店升级前后各跑一单，制作单张数、档口落点、份数和票面字段一致。
- USB 目标在 P0 的路径有明确状态，不出现“事件已生成、任务无法执行且无人提示”。

### 31.4 授权状态

- 契约设计：通过。
- P0 清单：**有条件通过**，先清理 C31-01～C31-04。
- 代码、迁移、schema squash：仍未授权，未执行。

## 30. 2026-10-26《统一打印契约 v1.5》终验

### 30.1 终验结论

`C29-01～C29-04` 已全部关闭：

- 复用现有 `claimed_by/claimed_at/lease_until`，不再重复新增列。
- 补齐 `resolution/resolved_by/resolved_at` 人工处置审计。
- P0 明确覆盖 direct 门店，T-30/T-32 纳入 P0。
- `uncertain` 已纳入状态枚举、轮询排除和状态守恒校验。

**统一打印契约 v1.5 在 P0 设计层面通过。**

这是契约评审通过，不代表代码已实现或生产可发布。

### 30.2 P0 实现必须补入的非阻塞细节

| 编号 | 实现要求 |
|---|---|
| I30-01 | `requestId` 命中已有事件时必须比较请求 payload 哈希；同一 requestId 对应不同 payload 应返回 `E_IDEMPOTENCY_CONFLICT`，不能静默返回旧事件 |
| I30-02 | `tbl_print_events` 增加 `(shop_code,event_id)` 索引，支持 `print-plan` 查询；事件 ID 仍以 requestId 唯一约束为准 |
| I30-03 | `print-task-intent` 必须校验调用机器等于该任务 `claimed_by/target_agent_id`，其他机器不得把任务改成 intent |
| I30-04 | 所有迁移 SQL 必须用 information_schema 预检；在已含 `claimed_by` 的生产快照与缺少相关列的旧库上各执行两次 |

这些要求进入 P0 实施清单和代码评审，不阻碍现在起草 P0 拆单清单。

### 30.3 当前授权边界

- 契约设计：通过。
- P0 编码清单：可以开始起草。
- 仓库代码修改：仍需用户明确授权。
- 生产迁移：未授权，未执行。
- O-01/O-02/O-05/O-07：在对应 P1/P2 阶段前确认。

## 33. 2026-10-26《P0编码清单 v1.2》复审

### 33.1 复审结论

`C32-01～C32-04` 的修订方向均已落实：

- 加菜兜底键已纳入本次新增 `lineId` 集合，不再只按 `orderId` 判重。
- P0 对 USB/蓝牙打印目标已统一为“生成 local pending，不真出纸，界面可见”。
- 已新增 `print-task-list` 待处置任务查询接口。
- 本地执行台账已改为 JSON 原子写入，不再引入 SQLite 和 Win7 原生库风险。

但逐项核对代码与契约后，P0 v1.2 **仍为有条件通过，不能直接授权整包开工**。
当前缺少的是端到端幂等、业务事务接线、local 载荷生成和 direct 执行归属等实现语义；
这些问题会直接造成重复下单、重复出票、移动端客单丢失或任务无法恢复。

本轮仅复审文档和现有代码，没有修改业务代码、迁移脚本、schema 或生产环境。

### 33.2 P0 阻塞项

| 编号 | 问题 | 代码/文档证据 | 修正要求 |
|---|---|---|---|
| C33-01 | `requestId` 只落实到后端接口和收银端催菜，没有覆盖真正的下单调用方；P0 的“超时重试只产生一个事件”当前不可实现 | 收银端 `diancan.js::submitToServer()`、H5 `settlement.vue::submitOrder()`、点餐宝 `order-confirm.vue::submit()` 均未提交 `requestId`；后端 `table-order-submit` 在下单事务中直接插入明细，也没有业务幂等表/键。若只改 `print-event`，请求超时重试会先重复插单，之后因新行 ID 不同再生成新打印事件 | 新增“客户端幂等”工作包或扩充 WP-02/WP-09/WP-10：1）所有下单、加菜、催菜入口在用户动作开始时生成一次全局唯一 `clientActionId`（UUID/ULID，带端类型/客户端实例前缀），在拿到明确成功/失败响应前持久保留；2）同一动作重试原样发送；3）后端 `table-order-submit`/`kds-flag` 在插入业务数据前完成幂等判定，重复请求返回首次业务响应；4）不能只做 PrintEvent 幂等而放任订单明细重复 |
| C33-02 | WP-02 要求业务事务内写 Outbox，但风险表又写“`stallKitchenPrint()` 内部改为调用 Planner”；现有代码在事务提交后才调用该函数 | `tableOrderSubmitCore()` 在 `tx->commit()` 后才调用 `stallKitchenPrint()`；若该函数同步调 Planner，既不在订单事务内，也可能绕过 worker，与 WP-02 的 Outbox 路径冲突 | 明确唯一接线：在订单事务内插入明细并取得新行 ID 后调用 `appendPrintEvent()`，提交后不再为 `make` 调旧直发/同步 Planner；`stallKitchenPrint()` 只保留兼容壳或改名为纯客单辅助，禁止双路径。将“事务回滚时事件同步消失”和“提交后 worker 只规划一次”列为 WP-02/WP-03 联调门禁 |
| C33-03 | 现有 `stallKitchenPrint()` 同时承担后厨制作单和移动端自动客单；P0 只接管 make/rush，直接替换函数会丢失点餐宝/H5 自动客单 | `stallKitchenPrint()` 在 `mobileSrc` 时生成整单 guest 客单，档口勾选客单时也会出 guest；P0 范围又把前台客单留在 P2 | 拆分旧函数职责：P0 接管 make/rush 事件链，同时原样保留移动端自动客单路径；新增回归用例覆盖“点餐宝下单”“H5 扫码下单”各出 1 张整单客单，且不因 make 迁移而重复或漏出 |
| C33-04 | C32-01 指定的兜底键可能超过 `request_id varchar(64)` | 格式 `evt_make_<shopCode>_<orderId>_<sha1>` 中 `shopCode` 最长 32、`orderId` 最长 10、SHA-1 固定 40，最坏长度约 93 字符；严格模式下会写入失败，非严格模式下可能截断后误判 | 改为固定长度：`evt_make_<sha1(shopCode|orderId|sortedLineIds)>`（49 字符），或使用等价的定长哈希；该键仍仅作兜底，客户端 `clientActionId` 才是主幂等键。补充最长门店码边界测试 |
| C33-05 | 契约 §4.1 要求事件表存 `payload_hash`，但当前 v1.5 的 `CREATE TABLE tbl_print_events` 没有该列；任务唯一键名称也与 P0 不一致 | 契约正文写“同时存 payload_hash”，DDL 列清单未见 `payload_hash`；契约 §6.2 使用 `uk_plan`，P0 WP-01 使用 `uk_event_target` | 把 `payload_hash char(64) NOT NULL` 正式补进 `tbl_print_events` DDL 和回滚脚本；统一唯一键命名及迁移预检名称。P0 实施前必须消除文档与迁移清单差异 |
| C33-06 | P0 会生成 local pending 任务，但没有明确 `receipt_json` 由哪个函数生成、任务必须带哪些执行字段，P2 无法据此自动恢复出纸 | WP-03 只规定 `payload_format='receipt_json'` 和 pending；当前 `PrintTaskItem` 只按 base64 ESC/POS 解析，现有 `ReceiptDto` 也没有 schemaVersion。任务若只放占位 JSON，将无法恢复打印 | 在 WP-03/WP-07 明确公共结构化票面生成器：`schemaVersion=1`、`docType/title/orderNo/tableNo/items/summary/footer` 等字段；local 任务必须写 `printer_id`、`local_name`、`route='local'`、`target_agent_id=''`（P0 未绑目标机）、`payload_version=1`、`payload_format='receipt_json'`。WP-10 增加 JSON 反序列化和字段完整性测试；P2 前不得向真实 USB/蓝牙后厨门店发布 P0 |
| C33-07 | direct 模式“谁执行任务”未定义；WP-06 的失败转队列还可能再插一条任务，破坏事件与任务的一一对应 | WP-03 已先为 net 目标生成 `tbl_print_tasks`，WP-06 又写 connect 失败调 `enqueueNetPrint()`，现实现会 INSERT 新行；WP-04 循环只说 Planner/心跳，没有说 direct 由谁发送 | 明确 direct 任务由 `print-worker` 执行或由 Planner 同步执行，二选一；状态必须 `pending/claimed/done/failed/uncertain` 有且仅有一个执行方。connect 确定失败时把**原 task id 转回 cloud pending**，禁止再 INSERT 第二条任务；direct 门店的 agent poll 不得认领这些任务。T-30/T-32 增加“始终只有 1 条任务”的断言 |
| C33-08 | 混合勾选“有 KDS 票/未建 KDS 票”的催菜规则未定义，可能重复或部分成功 | WP-09 规定有票走 `kdsFlag`、无票走 `print-event`，但未定义同一次选择同时包含两类时的请求拆分、requestId、行去重和部分失败提示 | 按 `ticketId>0` 与“无票”互斥分区：有票行只更新 KDS 并生成其事件，无票行只提交 `print-event`，任何 `lineId` 不得进入两条路径；两类请求各自使用稳定 requestId，结果合并展示，失败只能重试失败分区。补充三类测试：全有票、全无票、混合选择；混合选择总出票数不得重复 |
| C33-09 | `print-task-list` 只补在契约 §16.7，没有进入正式 §10 接口表；`all` 和 `counts` 的口径不闭合 | P0 写“补录进契约 §10”，实际正文 §10 未增加该行；`filter=all` 未说明是否包含 done/expired；`pending` 是否包含 `local_pending` 未说明，按 §11.5 ⑥ 也无法由返回的四个计数完成状态守恒 | 在 §10 正式补行并定义：`all` 仅列未终态任务（pending/claimed/failed/uncertain）；`local_pending=route:local AND status:pending` 是附加视图；`counts.pending` 明确是否含 local；另给 total/claimed/done/expired 或明确“不承诺全状态守恒”。查询条件、分页、排序和计数必须使用同一 `WHERE` 条件 |
| C33-10 | JSON 台账仅写 `File.Replace`，首次创建时目标文件不存在会直接失败 | `File.Replace(source,destination)` 要求目标已存在；P0 未定义首次创建、目录创建、`File.Move` 回退、写盘失败及 done 持久化失败后的 ack 语义 | `ledger.json` 不存在时使用原子 `File.Move(tmp,ledger)`，已存在时使用 `File.Replace(tmp,ledger,backup)`；先创建目录、flush/close 临时文件，进程锁覆盖“读-改-写”全过程。若打印后 `done` 落盘失败，禁止 ack(done)，必须 ack(uncertain) 并保留人工确认路径。WP-10 增加首次启动、连续写入、杀进程和重新认领测试 |

### 33.3 补充门禁

- 收银端、H5、点餐宝分别测试“下单响应丢失后同一动作重试”：订单明细、取餐号、PrintEvent、制作单均各只有 1 份。
- 收银点餐首次 `orderId=0` 的下单在响应丢失后重试，不得创建第二张订单。
- 同一订单首次下单与二次加菜必须各生成 1 个事件；二次加菜兜底键不得超长。
- 移动端自动客单在 make 迁移后仍有且只有 1 张。
- direct 确定失败转 cloud 后仍只有原 task 一行；写超时直接进入 uncertain，不重试。
- local pending 的 `receipt_json` 可被当前 C# DTO 解析，必填字段完整，且普通 net poll 不返回。
- 混合催菜不重复、不漏项；`print-task-list` 分页结果与 counts 使用同一筛选口径。
- JSON 台账首次创建成功；杀进程后 `intent` 无 `done` 时只进入 uncertain，不自动重打。

### 33.4 当前授权状态

- `C32-01～C32-03`：设计层面关闭。
- `C32-04`：改用 JSON 的方向关闭，但首次创建/写盘失败语义未关闭，并入 C33-10。
- P0 v1.2：**有条件通过，暂不授权 M1 开工**；先修订 C33-01～C33-10。
- 业务代码、数据库迁移、schema squash：本轮未修改。
- 生产环境、发布和数据库：本轮未操作。

## 34. 2026-10-26 项目交接总结（AI 接手指南）

> 本节写给下一个接手的 AI/开发者：先读完本节，再按 §34.7 的阅读地图补上下文。本节由 WorkBuddy 侧助手于 2026-10-26 23:47 整理，与本文件 §23~§33 的评审记录逐条对应。

### 34.1 项目一句话

立收富 · 餐饮收银系统（云版）：Windows 收银端（.NET 8/6 + WPF + WebView2）+ Yii2 共用 API + uni-app 三端（老板/点餐宝/KDS/H5），多端共享服务端订单/菜品/会员/库存，机器码绑定门店。架构与目录详见 README.md。

### 34.2 当前状态快照（截至 2026-10-26 晚）

| 项 | 状态 |
|---|---|
| 客户端线上版本 | 2026.10.26.2（13 兼容基线 + 26 Win10/Win7 升级包已上线） |
| 代码级验收 | 共享算法 PASS=68 FAIL=0；后端冒烟 PASS=88 FAIL=0；各端构建 0 错误 |
| Git | HEAD=66d17d5（2026-10-22「fix(收款口径)」），**43 文件修改 + 18 untracked 全部未提交**，生产已升级但源码/迁移脚本/共享模块只存在本机——**首要风险，见 §34.6** |
| 打印契约 | v1.5 终验通过（§30，I30-01~04 已补录 §16.6，print-task-list 补录 §16.7）；**2026-10-27 补录 §16.8（C33-05/06/09/10 契约侧）** |
| P0 编码清单 | v1.2 曾于 §33 有条件通过；**v1.3 已于 2026-10-27 修订（关闭 C33-01~10），待复审授权 M1，见 §35** |
| 授权状态 | 业务代码 / 数据库迁移 / schema squash：**全部未授权、未改动**。整个 2026-10-26 流程仅产出文档，仓库代码零修改 |

### 34.3 2026-10-26 工作主线（一句话版）

《软件问题10.23.docx》（客户 hehe_coffee 的对照竞品需求清单）→ 逐条代码核实产出分析基线（W24-01~16 全闭环）→ 起草《统一打印契约》经六轮评审（C25→C26→C27→C28→C29→I30 终验）定稿 v1.5 → 起草《P0 编码清单》经三轮评审（C31→C32→C33）至 v1.2，**C33-01~10 为当前唯一阻塞**。

### 34.4 核心交付物（已入仓 `docs/`，随仓库走）

目录：`docs/`（本仓库内；原稿在 WorkBuddy 工作区，2026-10-26 23:53 已复制入仓）

| 文件 | 状态 | 说明 |
|---|---|---|
| `docs/软件问题10.23-问题分析与解决流程-2026-10-26.md` | 定稿（§12.6 盖章） | 双方确认的需求分析 + 开发前置基线，含 W24/C25~C30 全部验证证据链 |
| `docs/立收富-统一打印契约-v1.5-2026-10-26.md` | 终验通过（959 行） | 打印全链路契约：事件/Outbox/规划台账/任务状态机/通道矩阵/投递语义/DDL/迁移/验收 T-01~T-45；修订记录 §16.1~§16.7 |
| `docs/立收富-P0编码清单-v1.2-2026-10-26.md` | 有条件通过（247 行） | 10 工作包 + 里程碑 M1~M5 + 风险表 + 修订记录 §6；**待按 C33 修订 v1.3** |

**注意**：这三份目前是 untracked 新文件，尚未 git 提交（避免与工作区 43 个未提交改动混在一起）——提交时单独一批：`git add docs/软件问题10.23*.md docs/立收富-统一打印契约*.md docs/立收富-P0编码清单*.md`。

### 34.5 当前阻塞：P0 清单需修订为 v1.3（关闭 C33-01~C33-10）

> **2026-10-27 更新：已完成修订，见 §35；本节保留为修订要求原文。**

接手后的第一项工作是按 §33.2 修订 P0 清单，要点：

- **C33-01 客户端幂等（最重）**：requestId 必须落到真正下单调用方（收银 `diancan.js::submitToServer()`、H5 `settlement.vue::submitOrder()`、点餐宝 `order-confirm.vue::submit()`），动作发起时生成 `clientActionId` 持久保留、重试原样发；后端 `table-order-submit`/`kds-flag` 在插单前做幂等判定——否则超时重试先重复插单，PrintEvent 幂等形同虚设
- **C33-02 Outbox 接线唯一**：`tableOrderSubmitCore()` 在 `tx->commit()` 后才调 `stallKitchenPrint()`；必须在订单事务内（取得新行 ID 后）调 `appendPrintEvent()`，提交后不再走旧直发，禁止双路径
- **C33-03 移动端自动客单保护**：`stallKitchenPrint()` 兼管 mobileSrc 自动客单，P0 只接管 make/rush，需拆分职责防客单丢失，补点餐宝/H5 各 1 张整单客单的回归用例
- **C33-04 兜底键超长**：`evt_make_<shopCode>_<orderId>_<sha1>` 最坏 93 字符 > `request_id varchar(64)`；改定长 `evt_make_<sha1(shopCode|orderId|sortedLineIds)>`（49 字符）
- **C33-05 契约 DDL 差异**：`payload_hash` 未进 `tbl_print_events` CREATE TABLE；唯一键命名 `uk_plan` vs `uk_event_target` 不一致，需统一
- **C33-06 local 载荷规范**：明确 receipt_json 生成器（schemaVersion=1、docType/title/items/summary 等字段）；local 任务必写 printer_id/local_name/route/payload_version；P2 前不得向真实 USB 后厨门店发布 P0
- **C33-07 direct 执行归属**：谁发 direct 二选一定死；connect 失败**转回原 task id**，禁止 INSERT 第二条（现 `enqueueNetPrint()` 会插新行）
- **C33-08 混合催菜分区**：同次选择有票行走 kdsFlag、无票行走 print-event，lineId 互斥不重复进入两条路径，失败只重试失败分区
- **C33-09 print-task-list 口径闭合**：补进契约正式 §10 接口表；定义 `all` 只含未终态、counts 的 pending 是否含 local_pending、同 WHERE 同计数
- **C33-10 JSON 台账首次创建**：`File.Replace` 要求目标存在；不存在走 `File.Move(tmp,ledger)`；done 落盘失败禁止 ack(done)，必须 ack(uncertain)

修订完成后交复审确认，再按里程碑申请授权：M1（WP-01 迁移先行）→ M5。

### 34.6 全局红线（违反任何一条即返工）

1. **授权边界**：业务代码、迁移、squash、生产库操作，均需用户（老板）明确授权后才动；当前全部未授权
2. **先复现再改**，不重置/不覆盖不属于本次任务的改动；重大修改先预演，确认后落地，并做回归验证
3. 价格、库存、结账以服务端为准
4. 迁移门禁：新迁移必须幂等（information_schema 预检）、隔离库连续两次 + 回滚验证通过才可上生产；`20261023_purge_0000_quick_table.sql` 会删历史订单，未确认备份前禁止试跑
5. 不提交 `deploy/`、`bin/`、`obj/`、`node_modules/`、`work/`、密钥、生产密码
6. 改 `shared/spec-sku-core.js` 后必须 `node tools/sync-spec-core.js` 再 `--check`（副本禁止手改）
7. 桌面/下载等个人目录文件只读不动；临时产物用完即清

### 34.7 阅读地图（按需取用，不必通读 2400 行）

| 想了解 | 读哪节 |
|---|---|
| 项目架构/约定 | README.md + §1~§4 |
| 规格/SKU 改造结论 | §22（组关系 ID 化、SKU 组合键、原子扣库存、spec:/addon: 类型化键） |
| 打印改造缘起与需求对照 | §23~§24（W24-01~16） |
| 契约演进全记录 | §25~§30（C25→C29 逐条 + I30 终验） |
| P0 清单评审 | §31~§33（C31/C32/C33） |
| 未决项 | 契约 §14：O-01 整单目标机、O-02 套餐拆票、O-05 蓝牙驱动、O-07 外卖字段位——P1/P2 阶段前需客户拍板 |
| 催菜单首个样张 | 契约 §9.3 |

### 34.8 下一步顺序（待用户授权）

1. 修订 P0 清单 v1.3 关闭 C33-01~10（纯文档，可直接做）
2. 复审确认后，把 P0 清单 v1.3 更新到 docs/（契约 v1.5 与 P0 v1.2 已于 2026-10-26 23:53 入仓）
3. 用户授权后按 M1（WP-01 迁移包）→ M5 执行 P0；全程 T-01~T-45 门禁
4. **独立于打印线的高优先事项**：43 文件修改 + 18 untracked 未提交（含已上生产的迁移脚本），需分批提交推送 GitHub——建议在 P0 动代码前完成，避免基线混乱

## 35. 2026-10-27 P0 清单 v1.3 修订（关闭 C33-01~C33-10，待复审）

> 本轮由接手 WorkBuddy 执行，对应 §34.8 第 1 步。**纯文档修订**：未修改业务代码、迁移脚本、schema，未操作生产/数据库，未发布。
> 交付物：`docs/立收富-P0编码清单-v1.3-2026-10-27.md`（新文件）+ 契约 v1.5 正文补录 §16.8。

### 35.1 逐条修订对照

| 编号 | 修订动作 | 落点 |
|---|---|---|
| C33-01 | 新增 `tbl_client_actions` 业务幂等表（M-2，含 M-4 清理脚本）；三端下单入口（`diancan.js::submitToServer`、`settlement.vue::submitOrder`、`order-confirm.vue::submit`）生成 `clientActionId` 持久至明确响应、重试原样发；`table-order-submit`/`kds-flag` 插业务数据前幂等判定，命中返回首次 `response_snapshot` | WP-01 M-2/M-4、WP-02、WP-09、WP-10 §33.3①②③ |
| C33-02 | 唯一接线：事务内取得新行 ID 后、`$tx->commit()`（:2406）前调 `appendPrintEvent()`；`:2420` 提交后调用删除；禁止双路径；风险表首行改写 | WP-02 规则 2、§5 风险表 |
| C33-03 | `stallKitchenPrint()` 拆分：make/rush 迁入事件链，`mobileSrc` 自动客单抽出原样保留；点餐宝/H5 各 1 张整单客单回归 | WP-02 规则 3、WP-10 §33.3④ |
| C33-04 | 兜底键改定长 `evt_make_<sha1(shopCode\|orderId\|sortedLineIds)>`（49 字符）；补最长门店码边界测试 | WP-02 规则 6 |
| C33-05 | 契约 §4.1 DDL 补 `payload_hash char(64)`；§6.2 `uk_plan` 全文改 `uk_event_target`；M-2/M-3 同步 | 契约 §4.1/§6.2/§16.8、WP-01 |
| C33-06 | 契约 §6.3 新增 receipt_json schema（schemaVersion=1/必填字段/缺失按 `E_PAYLOAD_VERSION`）；WP-03 新增公共生成器 `buildReceiptJson()`（与 ESC/POS 同骨架）；local 任务必写 `printer_id/local_name/route/payload_version`；P2 前禁止向真实 USB 后厨门店发布 P0 | 契约 §6.3、WP-03、WP-07、WP-10 §33.3⑥ |
| C33-07 | **定死 direct 直发由 print-worker 执行**（Planner 只规划）；worker 认领 `claimed_by='print-worker'` → `dispatchNetPrint`；connect 确定失败**原 task 行**转回 pending（attempts+1、`net_unreachable`），**禁止 `enqueueNetPrint` 再 INSERT**；poll 排除 `direct & net & pending & attempts=0`；T-30/T-32 断言始终 1 行 | WP-04、WP-05、WP-06、WP-10 §33.3⑤ |
| C33-08 | 按 `ticketId>0` 互斥分区：有票行只走 `kdsFlag`、无票行只走 `print-event`；lineId 不进两路；各带稳定 requestId；失败只重试失败分区；三类测试 | WP-09、契约 §10 |
| C33-09 | `print-task-list` 正式进契约 §10：`all`=仅未终态；`local_pending` 定义；`counts` 与列表同 WHERE、`pending` 含 local_pending；守恒走 §11.5⑥ | 契约 §10、WP-06 |
| C33-10 | 台账落盘：目录创建 → `.tmp` flush/close → 不存在 `File.Move`／已存在 `File.Replace`；进程锁覆盖读-改-写；**done 落盘失败必须 ack(uncertain)** | WP-08、契约 §8.4.2、WP-10 §33.3⑧ |

### 35.2 本轮代码证据复核（修订前核实）

- `TblgoodsCommonTrait.php:2406` `$tx->commit()` → `:2420` `stallKitchenPrint(...)`：证实 C33-02「提交后才调」。
- `PrintTaskTrait.php:50` `enqueueNetPrint()` → `:53` `insert('tbl_print_tasks', ...)`：证实 C33-07「失败转 cloud 会插新行」。
- `diancan.js` / `settlement.vue` / `order-confirm.vue` 全文无 `requestId`/`clientActionId`：证实 C33-01。
- `PrintAgent.cs` 现无 ledger 实现：C33-10 属 WP-08 计划实现语义修订，非存量代码缺陷。

### 35.3 修订后状态

- P0 编码清单：**v1.3 已提交，待复审**；C33-01~10 设计层面关闭。
- 契约：v1.5 + §16.8 补录（DDL / 接口表 / 载荷 schema / 台账细则 与 P0 清单一致）。
- 授权状态不变：业务代码 / 迁移 / squash / 生产 均**未授权、未改动**。
- 下一步：复审确认 C33 关闭 → 授权 M1（WP-01 迁移包，4 迁移 + 4 回滚）→ M2~M5；§34.8 第 4 条（43 修改 + 18 untracked 分批提交）仍为独立高优先事项。

---

## 36. 2026-10-27 交付物重建 + P0 清单 v1.3 第二轮补充（codex 六点初审）

> 本节对应契约 v1.5 §16.9。**纯文档操作**：未修改业务代码、迁移、schema，未触碰生产/数据库，未新增 git 提交。

### 36.1 存证说明：两份交付物被外部清空后重建

**事实经过（可核对）**：

| 时间 | 事件 |
|---|---|
| 10-27 09:53 | 本轮完成 §35 三份文件落盘并做一致性校验，`docs/` 下两份文档均在（P0 v1.3、契约 v1.5） |
| 10-27 10:02 | `docs/` 目录被清空（目录 mtime 10:02），两份文档消失；`tasks.md` 的 §35 未受影响 |
| 10-27 10:21 | 本轮按上下文完整副本重建契约 v1.5（1027 行，含 §16.8 §16.9）与 P0 清单 v1.3 |

- **回收站与工作区全盘搜索均无残留**，非移动操作。
- **`tasks.stage.md` 从不在本机磁盘**（codex 在其自身环境创建），故不参与本机核对。
- 重建后 `docs/` 实际内容：`立收富-统一打印契约-v1.5-2026-10-26.md`、`立收富-P0编码清单-v1.3-2026-10-27.md`。

**根因（本轮新查明）**：`.gitignore:21` 为 `**/docs/`，**整个 `docs/` 目录被 git 忽略**。后果两条：

1. 两份交付物**从未进入版本库**，`git status` 里也看不到（所以 §35 记录的"git 无新增改动"并不意味着文档安全）；
2. 被外部清空后**无任何 git 痕迹可恢复**、也无法 diff/审查历史版本——这正是本次需要"靠上下文副本重建"的原因。

**建议（不改，仅提报）**：给交付物加白名单例外，让契约与 P0 清单进版本库，例如在 `.gitignore` 追加：

```gitignore
!docs/立收富-*.md
```

（注意：`**/docs/` 忽略的是目录，目录被忽略后 `!` 例外无法生效；需改为 `docs/*` + `!docs/立收富-*.md` 的写法，或把交付物移到 `deliverables/` 目录。）该改动涉及仓库忽略策略，**不在本轮授权范围**，请确认后再动。

### 36.2 第二轮补充五项及落地

codex 对 v1.3 六点初审，其中 5 项需修订（第 6 点为存证问题，即 §36.1）：

| # | 补充要求 | 落地 |
|---|---|---|
| ① | C33-01：命中后仍需 `payload_hash` 冲突检测、动作状态机、清理范围、响应快照原子性 | P0 清单 §4.2 **三态判定**（无记录→执行+同事务写快照；命中+hash 一致→返回快照；命中+hash 不一致→400 `E_ACTION_CONFLICT`）；单终态（只记成功事实，无 `processing`）；清理仅删 24h 外、分批；快照用服务端最终值 |
| ② | C33-07：必须**写死** worker 只领 `attempts=0`，否则 worker 与 poll 并发恢复同一任务 | P0 清单 R-5.1（worker 只领 `direct & net & pending & attempts=0`）、R-5.2（`attempts≥1` 只归 poll）、R-5.3/R-5.4（互斥且并集完备；poll 侧写 `NOT(...)`） |
| ③ | C33-08：两子请求共用 `clientActionId` 需分幂等域，否则第二个被吞 | P0 清单 R-9.2：kdsFlag 用 `<clientActionId>#kds`（业务幂等表）、print-event 用 `<clientActionId>#evt`（`uk_request`），**禁止共用** |
| ④ | C33-06：补字段校验规则 + JSON→`ReceiptDto` 反序列化测试 | 契约 §6.3 增校验规则（`docType` ∈ §3 枚举、`qty>0`、`amount=round(price×qty,2)`、`schemaVersion` 与任务列一致）；P0 清单 §12.2 三组向量 V-1 全字段 / V-2 最小必填 / V-3 非法四例 |
| ⑤ | **新增**：`tblgoods/kds-flag` 亦由 KDS 屏调用（`uniapp-kds/src/api/index.js::flag`），强制 `clientActionId` 后 KDS 催菜将 400 | P0 清单 R-2.5~R-2.8：`kds-flag` 必填；`uniapp-kds` `flag()` 生成 `kds_<uuid>`（P0 范围内单函数改动）；**先发 KDS 包再发后端强校验**；同动作重试只更新一次 `rush_flag/rush_at`、只写一个 rush 事件 |

> **（C37-03 勘误）** 本节与契约 §16.9 中所写 `uniapp-kds/src/api/index.js` 为**错误路径**；实际为 **`uniapp-kds/src/utils/api.js:36`**（`src/api/` 目录不存在）。正式路径以 P0 清单 §4.5/§11.1（rev.2）为准。

### 36.3 已核实的代码基线（本轮重建时复核）

- `db/schema.sql:840-863` `tbl_print_tasks` 现状：已有 `attempts`/`status`/`claimed_by`/`claimed_at`/`lease_until`/`route`/`printer_id`/`local_name`/`payload`/`copies`；**无** `event_id`/`target_key`/`ticket_type`/`split_bucket`/`target_agent_id`/`next_try_at`/`payload_version`/`exec_state`/`resolution` 等 → M-2 加列清单成立。
- `db/schema.sql` 中**不存在** `tbl_print_events` / `tbl_print_plan_items` / `tbl_print_worker_heartbeat` / `tbl_client_actions` → M-1/M-4 建表成立。
- 迁移命名约定为 `YYYYMMDD_NN_desc.sql`（存量 `0001~0009`、`20261017_*`、`20261021_*`、`20261023_*`、`20261024_*`）→ 新迁移定名 `20261027_01~04_*`，无冲突。
- 存量最新为 `20261024_03_sku_stock_flow.sql`，故 `20261027_` 段号安全。

### 36.4 修订后状态

- P0 编码清单：**v1.3 已重建并含第二轮五项补充，待复审**。
- 契约 v1.5：§16.8 补录 + §16.9 复审补充（DDL / 接口表 / 载荷 schema+校验 / 台账细则 / direct 单执行方 / 混合催菜幂等域 与 P0 清单一致）。
- 授权状态：业务代码 / 迁移 / squash / 生产 **仍未授权、未改动**；git 无新增提交。
- 下一步：codex 复审 v1.3 → 确认 C33 与 §36 五项全部关闭 → 授权 M1（WP-01：`20261027_01~04` + 4 回滚）→ 隔离库双跑 + 回滚验证 → 进 M2。


## 37. 2026-10-27《P0编码清单 v1.3》正式复审

### 37.1 复审结论

两份真实文档现已落盘并可读取：

- `docs/立收富-P0编码清单-v1.3-2026-10-27.md`（26,600 bytes）
- `docs/立收富-统一打印契约-v1.5-2026-10-26.md`（85,595 bytes）

相比 v1.2，本轮确认以下问题已从设计上关闭：

- C33-04：兜底 requestId 固定为 49 字符。
- C33-05：`payload_hash` 已入事件 DDL，任务唯一键统一为 `uk_event_target`。
- C33-08：混合催菜已拆成 `#kds` / `#evt` 两个幂等域。
- C33-09：`print-task-list` 已进入契约正式 §10，并定义未终态范围。
- C33-10：JSON 台账已定义 Move/Replace 和 done 落盘失败转 uncertain。

但 P0 v1.3 **仍不能授权 M1 开工**。当前新增的 7 个问题会造成迁移范围失控、心跳错误、幂等重放缺字段或 local 票面无法执行，必须先修订。

### 37.2 阻断项

| 编号 | 问题 | 代码/文档证据 | 修正要求 |
|---|---|---|---|
| C37-01 | P0 的 M-3 把 P1 档口规则、打印机绑定、模板迁移和默认档口一起塞入 M1，但 P0 验证集没有对应行为测试 | P0 §2 自述“P1/P2 内容（档口规则切换等）不在此清单”；M-3 却修改 `tbl_stalls` 4 列/唯一键、`tbl_printers` 7 列、`tbl_ticket_templates` 类型和默认档口。契约 §13 明确这些属 P1；T-14/T-15/T-38/T-39 也不在 P0 完成定义 | 二选一：1）M-3 整体后移 P1，P0 只保留事件/任务/客户端动作三条迁移；2）若必须前移，则把这些表变更、数据回填和 T-14/T-15/T-38/T-39 全部纳入 P0 门禁，并明确旧的 split/set-menu 行为仍不被读取。当前状态禁止执行 M-3 |
| C37-02 | worker 心跳表、心跳阈值和 poll 兜底触发条件与契约冲突 | P0 §3.2 写心跳表为 `(worker_id PK,last_beat_at,batch_size,note)`；契约 §4.1.3 的 DDL 是 `(shop_code,worker_id)` 联合主键，含 `last_batch_no/processed_total/version` 和 `_global_` 行。P0 §6 写“每批写心跳、超60s告警”；契约要求超30s不健康，poll 仅在心跳不健康时兜底 | M-1 直接采用契约 §4.1.3 的 DDL；worker 即使本批无事件也要按循环写心跳；健康阈值统一 30s；poll 兜底必须写“仅心跳超 30s 才触发”，与契约 §4.1.4 一致。补“空批仍心跳”和“worker 停止 31s 后 poll 兜底”用例 |
| C37-03 | KDS 实际改造路径写错，按 P0 当前路径无法落地 | P0 三处写 `uniapp-kds/src/api/index.js::flag`；实际文件是 `uniapp-kds/src/utils/api.js:36`，`uniapp-kds/src/api/index.js` 不存在 | P0 §4.5、§11.1、附录 A 全部改为 `uniapp-kds/src/utils/api.js::flag`。对应 tasks §36.2 的路径也应在后续修订中同步 |
| C37-04 | 业务幂等快照可能漏掉 `orderKey`，重试时 H5 会员支付会拿不到支付凭据 | 当前 `actionTableOrderSubmit()` 是先执行 `tableOrderSubmitCore()`，再由控制器 `withOrderKey()` 追加 `data.orderKey`。P0 只要求在业务事务内写 response_snapshot，却未说明 orderKey 在事务外生成 | 把“生成最终响应体（含 orderKey）”纳入同一幂等事务，或将 `orderKeyEnsure()` 前移到核心事务内后再生成快照。快照必须是最终 `{success,message,data}`，不是 core 的中间结果。补“首次提交响应丢失→原 ID 重试→orderKey/pickupNo/orderId 与首次一致”测试 |
| C37-05 | receipt_json 与现有 C# `ReceiptDto` 不兼容，且 PrintAgent 在判断 local 前就把 payload 当 base64 ESC/POS 解码 | 契约 §6.3 新增`subtitle/meta/summary/footer/printedAt`，现有 `ReceiptDto` 无这些字段；`ReceiptItemDto` 也无 `amount`。`PrintAgent.cs:150` 先执行 `Convert.FromBase64String(t.Payload)`，随后才判断 `t.Route=='local'` | WP-08 明确：读取 `payloadFormat/payloadVersion` 后再分支；net 才 base64 解码 ESC/POS，local 直接反序列化 receipt_json。补齐 ReceiptDto/ReceiptItemDto 字段或增加专用本地渲染 DTO，并把 `CashRegister/Dtos.cs` 纳入附录文件清单。V-1/V-2 必须实际调用 C# 反序列化与渲染测试，不接受 JSON schema 文本自检 |
| C37-06 | direct 失败字段 `error_code` 在任务表不存在；worker 进程在 TCP 写到一半崩溃时缺少防重语义 | `db/schema.sql` 的 `tbl_print_tasks` 只有 `last_error`，没有 `error_code`；M-2 也未新增该列。P0 的 direct 失败写 `error_code=net_unreachable` 将在实现时对不上。worker 在“已写字节但未 done”崩溃后，若无执行意图标记，重启后可能被当作可直发重试 | 二选一：1）不新增列，把错误分类写入现有 `last_error`（并约定前缀/结构化 JSON）；2）M-2 明确新增 `error_code` 并纳入回滚。direct worker 在 connect 成功后、写字节前先落 `exec_state='intent'`；重启遇到 direct+claimed+intent 且无 done 必须转 `uncertain`，不得重发 |
| C37-07 | P0 档口解析写成不存在的 `tbl_stalls.stall_id`，并把 P1 的旧 `tbl_products.stall_id` 混入 P0 | P0 R-3.1 写 `tbl_stalls.stall_id`；契约 §5.1 与现有代码使用的是 `tbl_products.stall_id`，且该回退层属 P1 | P0 R-3.1 删除旧字段层，只保留 line.stallId → item_map → 分类矩阵 → 默认档口；`tbl_products.stall_id` 留给 P1/T-40。若要提前纳入，就必须把 T-40 和 KDS 同源改造纳入 P0，当前不具备 |

### 37.3 保留风险

- `docs/` 仍被 `.gitignore:21` 的 `**/docs/` 整目录忽略，两份交付物目前只存在工作区，不在 Git。文档虽已恢复，但仍可能再次被清理。
- 该问题不阻塞代码逻辑评审，但在进入迁移实施前应确认是否将交付物移出忽略范围或移入可跟踪目录。

### 37.4 当前状态

- C33-04/C33-05/C33-08/C33-09/C33-10：设计层面关闭。
- C33-01：因 C37-04 仍有条件。
- C33-02/C33-03：接线方案基本闭合。
- C33-06：因 C37-05 未关闭。
- C33-07：因 C37-06 未关闭。
- P0 v1.3：**有条件通过，暂不授权 M1**；先修订 C37-01～C37-07。
- 业务代码、迁移、schema、生产环境：本轮均未修改。

---

## 38. 2026-10-27 P0 清单 v1.3 rev.2 修订（响应 §37，关闭 C37-01~C37-07）

> 本轮由接手 WorkBuddy 执行，**纯文档修订**：未修改业务代码、迁移脚本、schema，未触碰生产/数据库，未新增 git 提交。
> 修订前已逐条对照本机磁盘复核 §37 证据，7 条全部属实（无沙箱偏差）。

### 38.1 证据复核结果（修订前）

| 编号 | §37 证据 | 本机核实 |
|---|---|---|
| C37-03 | `uniapp-kds/src/utils/api.js:36` `flag()`；`src/api/index.js` 不存在 | ✅ `src/utils/` 下有 `api.js`，`:36` 即 flag 定义；`src/api/` 目录不存在 |
| C37-04 | `withOrderKey` 在 core 事务外 | ✅ `TblgoodsCommonTrait.php:3456` `withOrderKey(tableOrderSubmitCore(...))`；`TblgoodsController.php:198` / `AuthGate.php:203 orderKeyEnsure` |
| C37-05 | `PrintAgent.cs:150` 先 base64 后判 local；`ReceiptDto` 缺字段 | ✅ `:150` `Convert.FromBase64String` 在 `t.Route=="local"` 判断（`:158`）之前；`ReceiptDto`（`Dtos.cs:1305`）无 Subtitle/Meta/Summary/Footer/PrintedAt |
| C37-06 | 任务表只有 `last_error` 无 `error_code` | ✅ `db/schema.sql:854` `last_error`，无 `error_code` |
| C37-07 | `tbl_stalls` 无 `stall_id` 列；`stall_id` 是 `tbl_products` 列 | ✅ `db/schema.sql` `tbl_stalls` PK 为 `id`；`:971` `tbl_products.stall_id` 注释"后厨档口 tbl_stalls.id" |
| C37-02 | 契约 §4.1.3 心跳 DDL 与 P0 冲突 | ✅ 契约 `(shop_code,worker_id)` 联合主键 + `_global_` 行 + 30s 阈值 + poll 仅不健康时兜底 |
| C37-01 | M-3 混入 P1 内容且无对应门禁 | ✅ 契约 §13 明确档口规则/旧 stall_id 属 P1 |

### 38.2 逐条修订落点（P0 清单 → v1.3 rev.2）

| 编号 | 修订动作 |
|---|---|
| C37-01 | P0 迁移缩为 **3 条**（`20261027_01_print_outbox` / `02_print_tasks_idem` / `03_client_actions`）+ 3 回滚；规则迁移改编号 `20261028_01_print_rules.sql` **后移 P1**（预定义、不在 M1 授权范围）；P0 Planner 读 `tbl_stalls` 现有列；§3.6 断言剔除 T-14/T-15/T-38/T-39 |
| C37-02 | M-1 心跳表按契约 §4.1.3 DDL 原文（`(shop_code,worker_id)` 联合主键、`_global_`、`last_batch_no/processed_total/version`）；WP-04 改"每循环写心跳（空批也写）、30s 不健康"；poll 兜底改为"仅心跳超 30s 触发 + 30s 限频 + ≤5 条 + ≤2s"；补空批心跳与 31s 兜底两用例 |
| C37-03 | 全文 3 处路径改 `uniapp-kds/src/utils/api.js::flag`（§4.5、§11.1、附录 A）；§36.2 加勘误注 |
| C37-04 | 新增 R-2.9~R-2.11：`orderKeyEnsure` 前移进事务（或快照生成点后移），快照=最终 `{success,message,data}`（含 orderKey/pickupNo/orderId）；补 R-2.11 重试一致用例 |
| C37-05 | WP-08 新增 §10.3：R-8.6 分支前移（先读 `payload_format/payload_version`，local 禁止 base64）；R-8.7 `ReceiptDto` 补 `Subtitle/Meta/Summary/Footer/PrintedAt` + `ReceiptItemDto.Amount`；R-8.8 V-1/V-2 必须 C# 实测；契约 §6.3 同步补括注；附录 A 纳入 `Dtos.cs` |
| C37-06 | R-5.5 采纳方案 1：不新增列，失败分类写 `last_error` 结构化前缀 `error_code:<码>\|<详情>`；R-5.6 写前 intent（connect 成功后、写字节前置 `exec_state='intent'`）+ 崩溃恢复遇 direct+claimed+intent 无 done → 强制 `uncertain` 禁止重发 |
| C37-07 | R-3.1 解析链改为 `line.stallId → stall_item_map → 分类矩阵 → 默认档口`，删 `tbl_products.stall_id` 层（归 P1/T-40）；**新增门禁⑨**：逐店差异清单核对通过后才切该店事件链 |

### 38.3 修订后状态

- P0 编码清单：**v1.3 rev.2 已提交，待复审**；C37-01~07 设计层面关闭。C33-01 随 C37-04 关闭、C33-06 随 C37-05 关闭、C33-07 随 C37-06 关闭。
- 契约：v1.5 + §16.8/§16.9/§16.10（§6.3 补渲染基准括注与 agent 分支顺序）。
- 授权状态不变：业务代码 / 迁移 / squash / 生产 **未授权、未改动**；M1 授权范围 = **3 迁移 + 3 回滚**。
- 保留风险（§37.3 采纳）：`docs/` 仍被 `.gitignore` 整目录忽略，交付物不在 Git——迁移实施前需确认处理方式（tasks.md §36.1）。
- 下一步：codex 复审 rev.2 → 确认 C37 关闭 → 授权 M1。


## 39. 2026-10-27《P0编码清单 v1.3 rev.2》复审

### 39.1 复审结论

本轮确认附件已更新：

- P0 v1.3 rev.2：34,619 bytes，SHA-256 `22b759d8e358944f7624e10814f4b794acb99cd3699c1f6331c7265b35ebfdf9`
- 统一打印契约：87,425 bytes，SHA-256 `74c4a31d9824470cd323384c964a90b71f9ec5a206077084128fb208865da6ed`

C37 的主要问题已修正：P0 迁移缩为 3 条、心跳对齐契约、KDS 路径更正、订单快照纳入 orderKey、direct 改用 last_error 并增加 intent、档口旧字段移出 P0。

但 rev.2 **仍不能授权 M1**。剩余问题主要集中在迁移交付完整性、direct worker 执行语义和 C# 载荷 DTO，属于实现前必须消除的直接冲突。

### 39.2 仍需修正

| 编号 | 问题 | 证据 | 修正要求 |
|---|---|---|---|
| C38-01 | M1 只列 3 个迁移和 3 个回滚，没有包含契约要求的 `db/schema.sql` 同步/squash | 契约 §13 P0 明确包含“schema 同步（squash）”，§11.1 第 1 步要求同步 schema；P0 rev.2 §3.1 仅列 3 个迁移，§14 仍把 schema squash 列为“未执行” | 把 `db/schema.sql` 同步纳入 M1 交付和 §3.6 验收：空库仅执行 schema 后应具备三张新表及任务新列；旧库执行三条迁移后应与新 schema 结构一致。未做 schema 同步不得视为 M1 完成 |
| C38-02 | direct worker 被要求“同事务 UPDATE + 本地台账双写”，但本地台账属于收银端 PrintAgent，服务端 print-worker 无法访问 | P0 R-5.6 写“同事务 UPDATE + 本地台账双写”；WP-08 的 ledger 位于 `%ProgramData%\CashRegister`，由 Windows agent 使用。direct 首轨由服务端 worker 执行，不存在收银端本地台账 | direct worker 只写服务端 `exec_state='intent'`，不要求本地台账；本地台账仅用于 agent poll/cloud 任务的 PrintAgent。另明确：确定失败且零字节时应把 `exec_state` 重置为 `none`；只有“已写字节后异常/进程崩溃”才保留 intent 并转 uncertain |
| C38-03 | `ReceiptDto` 增量字段仍漏 `SchemaVersion`，且契约 JSON 是 camelCase、C# 属性是 PascalCase，未定义反序列化选项 | 契约 §6.3 要求 payload 内 `schemaVersion` 与任务列一致；P0 R-8.7 只列 Subtitle/Meta/Summary/Footer/PrintedAt，没有 SchemaVersion。`System.Text.Json` 默认区分大小写，直接反序列化 `docType/items/qty` 到 `ReceiptDto` 会得到空值/默认值 | R-8.7 增加 `SchemaVersion`；为 Meta/Summary 定义实际 DTO 类型或明确 `JsonElement` 结构；使用 `[JsonPropertyName]` 或 `PropertyNameCaseInsensitive=true`。V-1/V-2 必须断言 schemaVersion、docType、items[].qty/price、amount 均有真实值，而不是空对象也“反序列化成功” |
| C38-04 | 服务端 poll 响应和 C# `PrintTaskItem` 仍未明确返回新增的 `payload_format/payload_version`，R-8.6 无法读取 | 当前 `PrintAgent.cs` 的 `PrintTaskItem` 只有 id/route/ip/port/printerId/localName/docType/payload/copies；P0 WP-06 poll 行也未要求返回两项版本字段 | WP-06 poll 响应增加 `payloadFormat`、`payloadVersion`；`PrintTaskItem` 增加对应属性；在实例化后先校验版本，再按格式分支。补一项“poll 返回 local+receipt_json+v1”契约夹具 |
| C38-05 | 契约 §8.1 仍写数据库字段 `error_code=net_unreachable`，与现表无该列及 P0 的 last_error 方案冲突 | P0 R-5.5 已改为写 `last_error='error_code:net_unreachable|...'`；但契约 §8.1 表格仍保留 `error_code=net_unreachable`，而任务表只有 `last_error` | 契约 §8.1 同步改为 `last_error='error_code:<码>|<详情>'`，避免开发按契约生成不存在的列。§16.10 的“语义不变”不能覆盖正文中的字段名冲突 |

### 39.3 补充验收

- M1：空库 schema 路径与旧库 3 迁移路径的结构 diff 为空。
- direct 确定失败后：`status=pending`、`attempts>=1`、`exec_state=none`、`last_error` 带分类；agent 可接管一次。
- direct 已声明 intent 后崩溃：`direct + claimed + exec_state=intent` 恢复为 uncertain，且零新出纸。
- receipt_json：camelCase JSON 经 C# 实际反序列化后，SchemaVersion/DocType/Title/Items/Amount 均非默认空值。
- poll：local pending 可收到 format/version，未知版本不执行打印。

### 39.4 当前授权状态

- C37-01：关闭（P0 已缩为 3 迁移）。
- C37-02：关闭（心跳 DDL、30s、空批/poll 条件已对齐）。
- C37-03：关闭（KDS 路径已更正）。
- C37-04：设计关闭，待实现测试 R-2.11。
- C37-05/C37-06：**条件仍未完全关闭**，分别由 C38-03/C38-04 与 C38-02/C38-05 承接。
- C37-07：关闭（P1 字段移出 P0，并增加门禁⑨）。
- P0 v1.3 rev.2：**有条件通过，暂不授权 M1**；先修订 C38-01～C38-05。
- 业务代码、迁移、schema、生产环境：本轮均未修改。

---

## 40. 2026-10-27 P0 清单 v1.3 rev.3 修订（响应 §39，关闭 C38-01~C38-05）

> 本轮由接手 WorkBuddy 执行，**纯文档修订**：未修改业务代码、迁移脚本、schema，未触碰生产/数据库，未新增 git 提交。
> 修订前已核实 §39 证据：`PrintAgent.cs:30` `PrintTaskItem` 确无 PayloadFormat/PayloadVersion；契约 `:573` 确写 `error_code=net_unreachable`（`:438` 为 ack 响应字段，非 DB 列，保留）——5 条全部属实。

### 40.1 逐条修订落点（P0 清单 → v1.3 rev.3；契约 → §6.3/§8.1/§10 + §16.11）

| 编号 | 修订动作 |
|---|---|
| C38-01 | M1 交付改为 **3 迁移 + 3 回滚 + `db/schema.sql` squash 同步**（§2/§3.1/§14）；§3.6 新增断言 5：路径 A（空库仅 schema）× 路径 B（旧库 3 迁移）对四张打印相关表 `SHOW CREATE TABLE` 结构 diff 必须为空；"未做 schema 同步不得视为 M1 完成" |
| C38-02 | R-5.6 重写：worker **只写服务端** `exec_state='intent'`（不涉及本地台账，台账仅 agent poll/cloud 用）；恢复三分支——①确定失败零字节→重置 pending 时 **`exec_state` 回 `none`**；②已写字节异常/崩溃→保留 intent 转 uncertain；③正常 ack 覆盖无残留 |
| C38-03 | R-8.7 补 **`SchemaVersion`**；新增 R-8.7b：Meta/Summary 定义 `ReceiptMetaDto/ReceiptSummaryDto {Label,Value}`（禁裸 JsonElement），camelCase 映射用 `PropertyNameCaseInsensitive=true` 或 `[JsonPropertyName]` 且**全 agent 单一反序列化入口**；R-8.8 断言升级为**实值非默认**（SchemaVersion==1、DocType 非空、qty>0、amount=round(price×qty,2)）；契约 §6.3 补 camelCase 条款 |
| C38-04 | WP-06 poll 行：响应任务项必含 `payloadFormat`/`payloadVersion`；`PrintTaskItem`（`PrintAgent.cs:30`）补两属性；实例化后**先校验版本再按格式分支**；补 `local+receipt_json+v1` 契约夹具；契约 §10 poll 行同步；R-8.6 措辞同步 |
| C38-05 | 契约 §8.1 `error_code=net_unreachable` → `last_error='error_code:net_unreachable\|<详情>'` + `exec_state='none'`（与 P0 R-5.5 统一）；契约追加 §16.11 记录 |

### 40.2 新增验收（P0 §12.4，对应 §39.3 五条）

A-1 双路径结构 diff 为空；A-2 direct 确定失败后 `pending/attempts>=1/exec_state=none/last_error 带分类`；A-3 intent 崩溃 → uncertain 零新出纸；A-4 camelCase 经 C# 反序列化后 SchemaVersion/DocType/Title/Items/Amount 均非默认空值；A-5 poll 可收 format/version，未知版本不打印。

### 40.3 修订后状态

- P0 编码清单：**v1.3 rev.3 已提交，待复审**；C38-01~05 设计层面关闭。C37-05 随 C38-03/C38-04、C37-06 随 C38-02/C38-05 **完全关闭**。
- 契约：v1.5 + §16.8~§16.11（正文改动：§6.3 camelCase、§8.1 last_error、§10 poll 版本字段）。
- 授权状态：业务代码 / 迁移 / schema / 生产 **未授权、未改动**；M1 范围 = 3 迁移 + 3 回滚 + schema squash 同步。
- 下一步：codex 复审 rev.3 → 确认 C38 关闭 → 授权 M1。


## 41. 2026-10-27《P0编码清单 v1.3 rev.3》终验

### 41.1 终验输入

- P0 v1.3 rev.3：39,747 bytes，SHA-256 19bce7025cbd1989527e0f4937bd55eeeb6bc49f594907d0d5e4a857174b50f2
- 统一打印契约：89,300 bytes，SHA-256 b91a4c789bba60fa30450bac43b432b7edf540bc880c3e5c32d696863f8b2606

### 41.2 C38 关闭结果

| 编号 | 结论 | 依据 |
|---|---|---|
| C38-01 | 关闭 | M1 已明确包含 3 条迁移 + 3 回滚 + db/schema.sql squash；空库 schema 与旧库迁移双路径 SHOW CREATE TABLE diff 已列为必过断言 |
| C38-02 | 关闭 | direct worker 只写服务端 exec_state；零字节确定失败回落 none，已写字节后崩溃保留 intent 并转 uncertain，不再错误要求服务端写收银端本地台账 |
| C38-03 | 关闭 | ReceiptDto 已补 SchemaVersion 与 Meta/Summary 实际 DTO；camelCase 映射有明确实现选项和单一入口要求；V-1/V-2 改为真实值断言 |
| C38-04 | 关闭 | poll 响应和 PrintTaskItem 已明确包含 payloadFormat/payloadVersion；agent 先校验版本再按格式分支 |
| C38-05 | 关闭 | 契约 §8.1 已统一为 last_error='error_code:<码>|<详情>'，不再写不存在的 error_code 列 |

### 41.3 终验结论

- C33-01～C33-10：设计层面全部关闭。
- C31/C32/C37/C38 阻断项：全部关闭。
- P0 编码清单 v1.3 rev.3：**复审通过，具备授权 M1 的条件**。
- M1 范围保持为：3 个迁移 + 3 个回滚 + db/schema.sql squash；P1 规则迁移不在 M1 范围。
- 代码实现后的 T-01～T-45、双路径结构 diff、回滚验证和 §12 专项向量仍是上线门禁；文档通过不代表代码已经验证。

### 41.4 保留的非阻塞风险

- docs/ 仍被 .gitignore:21 的 **/docs/ 整目录忽略，交付物目前不在 Git。进入开发前建议单独确认版本化方式，避免审查依据再次丢失。
- 当前工作区已有大量历史未提交修改；M1 开始前应按独立批次确认基线，禁止把既有改动混入本次迁移提交。
- 本轮未修改业务代码、迁移脚本、db/schema.sql 或生产环境。


---

## 42. 2026-10-27 M1 迁移包执行（授权后开工：3 迁移 + 3 回滚 + schema squash + 隔离库验证）

> 前置：§41 终验通过，具备授权 M1 条件（用户转发确认）。本轮为 **M1 交付**：新增 6 个迁移文件 + squash 同步 schema.sql + 隔离库验证 ALL PASS。
> **边界**：未触碰任何业务代码 / PHP 控制器 / 生产库 / `CashRegister` 等业务数据库；未执行 git 提交。

### 42.1 交付物（git 状态可核对）

| 文件 | 内容 |
|---|---|
| `db/migrations/20261027_01_print_outbox.sql` | 建 `tbl_print_events`（含 `payload_hash`，C33-05）/ `tbl_print_plan_items`（C27-01）/ `tbl_print_worker_heartbeat`（契约 §4.1.3 DDL 原文，C37-02） |
| `db/migrations/20261027_01_print_outbox_down.sql` | DROP 三表 |
| `db/migrations/20261027_02_print_tasks_idem.sql` | 12 列逐列预检 ADD + 回填 `legacy_<id>` + `uk_event_target` 预检 ADD + `payload/last_error/status` 注释对齐（C38-05/C29-04） |
| `db/migrations/20261027_02_print_tasks_idem_down.sql` | 预检 DROP 唯一键 + 12 列逆序 + 注释还原 |
| `db/migrations/20261027_03_client_actions.sql` | 建 `tbl_client_actions`（C33-01 载体） |
| `db/migrations/20261027_03_client_actions_down.sql` | DROP |
| `db/schema.sql`（增量修改） | `tbl_print_tasks` 补 12 列 + `uk_event_target` + 注释；追加三张新表 + `tbl_client_actions`（与迁移 DDL 逐字一致） |
| `tools/m1_validate.php`（新增） | M1 隔离库验证脚本 |

### 42.2 验证结果（`php tools/m1_validate.php`，MySQL 8.4.11，34 项断言 ALL PASS）

| 断言组 | 结果 |
|---|---|
| 路径 A：空库 → 仅 schema.sql | PASS（全量执行无错） |
| 路径 B：旧库基线 = `cashregister_accept_20261025_144618`（88 表结构 + `tbl_print_tasks` 105 行数据）→ 3 迁移 | PASS |
| 迁移连续两遍 | PASS；第二遍 **13 条 skipped_existing**（12 列 + uk_event_target，符合 C29-01/I30-04 预检预期） |
| **双路径结构 diff（C38-01/A-1）**：五张打印相关表 `SHOW CREATE TABLE`（归一化 AUTO_INCREMENT） | **全部一致，diff 为空** |
| 契约 §11.5 ②⑤⑥ | PASS（②回填后无 `event_id=''` 行） |
| 回滚 ×3 → `tbl_print_tasks` 结构 = 快照原始结构、105 行数据不变、四张新表删除 | PASS |
| 回滚后重迁移 → 与路径 A 再次一致（可重进） | PASS |

临时库 `cashreg_m1_pathA` / `cashreg_m1_pathB` **保留**供 codex 复核，确认后可 DROP。

### 42.3 验证过程中发现并当场修复的 3 个迁移缺陷（未上生产即被双路径验证拦截）

| # | 缺陷 | 修复 |
|---|---|---|
| 1 | `resolution AFTER exec_state` 但 `exec_state` 在其后才加列——旧库直接报 1054 | 三列（resolution/resolved_by/resolved_at）移到 `next_try_at` 之后加 |
| 2 | `resolution AFTER exec_state` 会把 resolution 插到 exec_state 与 next_try_at **之间**，列序与 schema.sql 不一致 → 结构 diff 非空 | 改 `AFTER next_try_at`，与 schema 列序完全对齐 |
| 3 | `payload`/`last_error` 注释：schema.sql 已更新（C38-05）而迁移未同步 → diff 非空 | M-2 §④ 增加 `MODIFY ... COMMENT` 同步；回滚脚本对应还原 |

### 42.4 状态与下一步

- **M1 完成**：3 迁移 + 3 回滚 + schema squash 同步 + 隔离库双跑/回滚/结构 diff 全过。
- **未做**：生产库执行（需单独授权与备份）；git 提交（含 docs 版本化与 43+untracked 基线，仍是独立事项）。
- 下一步：codex 复核 M1 交付 → 授权 M2（WP-02 事件接线与业务幂等）；生产执行排期随发布窗口走。

---

## 43. 2026-10-27 M1 双 Agent 实施与最终验收

### 43.1 执行方式

用户明确授权 M1，并要求使用两个子 Agent：

1. `m1_implementer`：审计迁移、回滚、schema 和验证脚本，只修 M1 范围问题。
2. `m1_reviewer`：独立只读复审，不允许修改文件。
3. 主 Agent：汇总复审意见、修复最终遗漏、重跑两套基线并写本验收记录。

实施 Agent 修正了验证脚本中错误的跳过数量、增加历史回填实值校验、增加环境变量支持。独立复审随后发现 M1 仍有一个高风险遗漏：`schema.sql` 不能完整 squash 当前迁移集；验证脚本仅比较五张打印表，因此漏报。

### 43.2 复审发现及最终修复

| 编号 | 复审发现 | 最终修复 |
|---|---|---|
| M1-R1 | 新库少 `stall_item_map`、`tbl_ticket_templates` 两张当前代码依赖表 | 已补入 `db/schema.sql`；`stall_item_map` 的字符集/排序规则按生产快照使用 `utf8mb4_0900_ai_ci` |
| M1-R2 | `tbl_stalls` 少 `ticket_types/copies/areas/tpl_header/tpl_footer` 五个现有列 | 已补入 `db/schema.sql` |
| M1-R3 | 验证脚本只比较五张打印表，缺失依赖仍会显示 ALL PASS | 已增加路径 A 依赖表/列断言，并新增全库表、列、索引语义结构比较 |
| M1-R4 | 验证脚本内置本地数据库默认密码 | 已删除默认凭据；必须显式提供 `M1_TEST_USER/M1_TEST_PASS`，DSN 可用 `M1_TEST_DSN` 覆盖 |

说明：全库比较忽略注释文本和 `AUTO_INCREMENT`，比较表引擎/排序规则、列定义/顺序/默认值/字符集和索引；五张 P0 打印表另有完整 `SHOW CREATE TABLE` 比较。

### 43.3 最终验证

- `php -l tools/m1_validate.php`：PASS。
- 基线 `cashregister_accept_20261025_144618`：105 行历史任务，40 项断言 `ALL PASS`。
- 基线 `cashregister_accept_20261025_004108`：98 行历史任务，40 项断言 `ALL PASS`。
- 两套基线均验证：
  - 3 个迁移连续执行两遍成功。
  - 第二遍精确产生 13 条 `skipped_existing`（12 列 + 1 唯一键）。
  - 路径 A（空库仅 `schema.sql`）与路径 B（旧库 + 3 迁移）全库表/列/索引语义一致。
  - 五张打印表 `SHOW CREATE TABLE` 一致。
  - 历史任务 `event_id=legacy_<id>`、`split_bucket=all`、`ticket_type` 回填正确。
  - 3 个回滚按逆序成功，`tbl_print_tasks` 结构与数据行数恢复，四张新表删除。
  - 回滚后重新迁移成功，并再次与路径 A 一致。
- 临时库 `cashreg_m1_pathA` / `cashreg_m1_pathB` 保留供抽查；不涉及生产库。

### 43.4 最终交付文件

| 文件 | Bytes | SHA-256 |
|---|---:|---|
| `db/migrations/20261027_01_print_outbox.sql` | 4,225 | `130A35EE1A2D49A7C29502DDC7D481172D4665608E78945958A966EB5AC89DC2` |
| `db/migrations/20261027_01_print_outbox_down.sql` | 542 | `9D755111DC0A332727073DA6E6DE8F40D2295AC29E47E993103B7C1B7176946F` |
| `db/migrations/20261027_02_print_tasks_idem.sql` | 8,543 | `3EDA5F170B102AB325659414EFB3EEFE8CFA139A3FA50FB10E315A1F3FB5BF8F` |
| `db/migrations/20261027_02_print_tasks_idem_down.sql` | 5,519 | `A7ACABEC3526AAE0816D5FF608A5532C9CD244E3E6C80931D35EE7F56A958ED1` |
| `db/migrations/20261027_03_client_actions.sql` | 1,400 | `9F3929530AF5ADE7D082C21C4654681CC1775F04CCDF6F38B5D66586137137ED` |
| `db/migrations/20261027_03_client_actions_down.sql` | 452 | `02A4185BECDA81A45929BF584A39D9A7C2AD685ED2A530EB613AC7C13DCE5999` |
| `db/schema.sql` | 105,832 | `3303AE4E64FEEDDFD3F60FC1509D44EC1F34E6D47774A55A81ADFD074AFC0D1C` |
| `tools/m1_validate.php` | 15,769 | `611348EF7AF3676047B69922DA2AE25D9B1C735D3D3F027BC3FC8AE83F59052C` |

### 43.5 状态与 WorkBuddy 接手

- **M1：PASS，可标记完成。**
- 未修改业务代码、PHP 控制器、CashRegister、前端或 P1 规则迁移。
- 未执行生产迁移，未操作生产数据库，未 git 提交/推送。
- 当前 `db/schema.sql` 仍叠加既有 SKU/规格等未提交改动，后续提交必须按主题拆分，禁止把历史改动混入 M1。
- WorkBuddy 下一阶段应从本节读取 M1 结论；只有用户明确授权后才进入 M2（WP-02 事件接线与业务幂等），不得自动执行生产迁移。

---

## 44. 2026-10-27 Git 基线分批本地提交 + docs 版本化（用户授权执行）

> 本轮由接手 WorkBuddy 执行：仅本地提交，**未 push**（等待老板确认）；未 reset/checkout/stash，未覆盖任何修改。

### 44.1 提交清单（8 个，按主题拆分）

| # | Hash | 主题 | 规模 |
|---|---|---|---|
| C1 | `cc527a4` | chore(docs): 版本化两份打印域交付物 + .gitignore 白名单 | 3 文件 +1538 |
| C2 | `0534ba6` | feat(print-m1): M1 迁移包（6 迁移/回滚 + 验证脚本 + schema 打印域 hunk 部分暂存） | 8 文件 +778 −3 |
| C3 | `c8894e9` | feat(sku): 后端主链路 + 4 SKU 迁移 + schema SKU 域 squash | 11 文件 +2931 −340 |
| C4 | `7b187a5` | feat(cashreg): 收银端 C# + Web 前端 | 19 文件 +1196 −294 |
| C5 | `4afbf00` | feat(uniapp): 四端接入 | 21 文件 +2370 −143 |
| C6 | `e19a534` | feat(shared): 共享算法 + 同步/测试工具 | 3 文件 |
| C7 | `a0f60cc` | docs: 交接与工作文档（含本节） | 2 文件 |
| C8 | `f6ed939` | chore: 修正 C7 哈希、增加工作区忽略规则 | 2 文件 |

### 44.2 关键操作说明

- **schema.sql 跨域拆分**：打印域 hunk（tbl_print_tasks 12 列+四新表、tbl_stalls 五列、stall_item_map/tbl_ticket_templates）经 `git apply --cached` 部分暂存进 C2，SKU 域 hunk 进 C3——M1 提交保持独立（§43.5 要求）。
- **.gitignore 白名单**：`**/docs/` 保留 + `/docs/` 锚定放开根目录 + `docs/*` + `!` 白名单两份交付物。初版 `!docs/` 未锚定根目录导致嵌套 docs（uniapp-boss/docs 16 张截图等）短暂误入 C5，**已 amend 彻底移除**并修正为 `/docs/`；`git show HEAD | grep docs/` = 0 确认清干净。
- **排除未提交**：smoke-out/out2/err/err2.txt（临时输出）、.codebuddy/plans/（工具生成）、.workbuddy/（agent 工作区记忆）。
- 提交前核对未跟踪清单：无凭据/密钥/deploy/构建产物（db.php、.env、*.pem/*.key 均被 .gitignore 硬拦截）。

### 44.3 状态

- 本地 main 领先远程 8 个提交，**未 push**；生产未动；M2 仍未授权（等待老板确认后按"实施 Agent + 独立只读复审 Agent"方式执行 WP-02）。

---

## 45. 2026-10-27 M2 / WP-02 验收

### 45.1 验收结论

**M2 暂不通过。**

在 `4c1ba9a` 基础上存在 10 个未提交源码文件修改。事务内写入打印事件、`orderKey` 幂等快照、三端 `clientActionId`、KDS 幂等域和移动端客单回归的主体结构已经建立，但仍有会改变档口落点、丢弃非法票面数据和造成重复下单的实现缺陷。

现有 smoke 输出 `PASS=131 FAIL=0`，但其中至少两条断言把错误行为写成了期望值，因此该结果不能作为 M2 通过证据。

### 45.2 阻断项

| 编号 | 严重度 | 问题 | 证据 | 修复要求 |
|---|---|---|---|---|
| C40-01 | 高 | P0 事件仍读取 P1 的 `tbl_products.stall_id`，并在事件中作为显式 `line.stallId` 下发，绕过分类矩阵，直接违反 P0 冻结边界 | `TblgoodsPrinterTrait.php:896/925` 的 `productTraceMap()` 查询并回填 `stall_id`；`TblgoodsKdsTrait.php:737-748` 同样使用；smoke `smoke.php:1487-1498` 还把该错误行为断言为 R-3.1 通过。P0 文档明确“不读取 `tbl_products.stall_id` 旧字段层” | P0 事件行必须只回填 `categoryId`，`stallId` 固定为 0/省略，由 Planner 按 item_map→分类矩阵→默认档口解析；删除 smoke 对旧字段的期望，补“旧字段有值但分类矩阵不同时仍按矩阵”测试 |
| C40-02 | 高 | `buildReceiptJson()` 对非法输入静默丢行/造出部分票，而契约要求非法载荷整票失败且零出纸 | `TblgoodsPrinterTrait.php:1071` 对 `qty<=0` 直接 `continue`；未知 `docType` 回退为“小票”；缺 `orderNo/items` 也可生成。smoke `:1793` 明确把“qty<=0 被跳过”判为 PASS，与 P0 V-3 的 `failed + 零字节不打印` 相反 | Builder 对必填字段、合法 docType、`qty>0`、金额等式执行硬校验，失败抛领域异常；不得静默删行。更新 smoke：非法向量必须生成 failed 结果，不得产生部分 receipt_json |
| C40-03 | 高 | H5、点餐宝、KDS、收银端都会在 HTTP 5xx 时清掉 `clientActionId`，违反“网络异常/超时/5xx 原样重发同一 ID” | `settlement.vue:345`、`order-confirm.vue:198` 对任意 `statusCode`（含 5xx）清键；`uniapp-kds/src/utils/api.js:60-61` 对带 code/status 的错误均清键；收银端 `diancan.js:179` 在 `networkError=false` 时清键，而 `Form1.PostRawAsync` 不暴露 HTTP Status | 幂等键保留条件统一为：无响应/超时、HTTP 5xx、409 `E_ACTION_IN_FLIGHT`；仅在成功响应或确定不可重试的 4xx（如 `E_ACTION_CONFLICT`/参数错误）清理。四端分别补 500→同 ID 重试测试 |
| C40-04 | 高 | 收银端 KDS 催菜回执不携带后端 `code`，409 在途状态无法保留键 | `SaveResultDto` 只有 `Success/Message`（`Dtos.cs:42-49`）；`PostTableResult()` 仅回传 `success/message`（`Form1.cs:640-649`）。后端 `kds-flag` 返回 409 时，`diancan.js` 拿不到 `E_ACTION_IN_FLIGHT` 会清键 | `SaveResultDto` 增加 `Code`，`PostTableResult` 透传 `code/networkError`；KDS 催菜补“409 保留原 ID、400 冲突清键”的真机/契约测试 |
| C40-05 | 高 | KDS `kds-flag` 未校验一次催菜只能属于同一订单，并丢失桌台号 | 契约 O-06/§4 规定一次催菜限单笔 `orderId`；`TblgoodsKdsTrait.php:727-768` 按勾选票批量取行后直接用第一行作为 `bizRef`，未校验所有 `order_id` 相同，`tableNo` 固定空串。KDS 开启跨单合并时，一张卡就可能包含多订单票 | 查询后先校验 `array_unique(order_id)` 长度必须为 1，否则整请求 400 拒绝；SELECT `table_no` 并写入 `bizRef.tableNo`。补“跨单勾选被拒”“同单多行保留桌台号”测试 |
| C40-06 | 中 | 收银端下单和催菜共用同一个 `pendingClientActionId`，不同用户动作可能串键；回执也会无条件清共享键 | `diancan.js:17` 只有一个全局 pending 键，`:490` 催菜和 `:1577` 下单共用 `takeClientActionId()`；`:179` 任一 `tableActionResult` 都会清理它 | 按动作类型拆成 `pendingOrderActionId` / `pendingRushActionId`，或维护 action→id 映射；响应只能清理对应动作的键。补“催菜超时未回，随后下单不得复用催菜 ID”测试 |

### 45.3 测试与构建结果

- PHP 语法检查：`TblgoodsPrinterTrait.php` / `TblgoodsCommonTrait.php` / `TblgoodsKdsTrait.php` / `PrintTaskTrait.php` / `smoke.php` 全部 PASS。
- `node --check diancan.js`、`node --check uniapp-kds/src/utils/api.js`：PASS。
- H5、点餐宝、KDS 的 `npm run build:h5`：均构建成功。
- 收银端 `dotnet build -f net6.0-windows --no-restore`：成功，0 错误；仅有 net6 EOL 警告。
- 完整双目标构建未完成：现有 `obj/project.assets.json` 缺 `net8.0-windows` 目标，需要重新 restore；这不是 M2 代码错误，但不能宣称双目标已验收。
- 后端 smoke：`PASS=131 FAIL=0`、自动清理完成；但 G11 的旧档口字段断言与非法 receipt_json 断言本身错误，不能作为通过依据。
- smoke 启动的内建后端进程在测试结束后仍占用 8083，测试驱动的退出清理需要修复。

### 45.4 当前状态

- M2 / WP-02：**FAIL，需修复 C40-01～C40-06 后重测**。
- 不能进入 M3。
- 本轮只做验收，未修改 M2 业务代码；M2 的 10 个未提交源码改动继续保持原样。
- 生产库、生产迁移、Git push 均未操作。

---

## 46. 2026-10-27 M2 修复 C40-01~C40-06（响应 §45 验收意见）

> 由接手 WorkBuddy 组织"实施 Agent + 独立复审 Agent"执行：实施 Agent 修复六项，主 Agent 逐项抽验。**纯代码修复 + smoke 断言修正**：未动 db/migrations、db/schema.sql、docs、PrintAgent.cs，未提交 git、未 push、未操作生产库。

### 46.1 逐项修复对照（C40 编号 → 落点 → 验证）

| 编号 | 修复落点 | smoke 验证 |
|---|---|---|
| C40-01 | `TblgoodsPrinterTrait.php:871-905 productTraceMap` 只回填 categoryId（SELECT 去掉 stall_id）；make/rush 事件行 stallId 固定 0（`TblgoodsCommonTrait.php:2447`、`TblgoodsKdsTrait.php:758`）；档口落点全交 M3 Planner 走 item_map→分类矩阵→默认档口 | trace 断言改写（categoryId=库实值且 ≥1 行非 0、事件行 stallId=0）+ 新增"旧字段隔离"用例（测试菜 stall_id=99 → 事件行仍 0），全过 |
| C40-02 | `TblgoodsPrinterTrait.php:1045-1105`：Builder 开头硬校验——未知 docType 抛异常（删"小票"回退）、订单类缺 orderNo 抛、items 空/行 qty≤0 抛（删 continue 丢行）、amount≠round(price×qty,2) 抛，统一 `E_PAYLOAD_INVALID`；不再可能产出部分票 | 6 个非法向量逐一断言"抛 E_PAYLOAD_INVALID 且无部分 receipt_json"；删除原"qty≤0 被跳过"错误期望 |
| C40-03 | 四端清键条件统一为"成功 或 4xx≠409 非网络异常"：`settlement.vue:338-350`、`order-confirm.vue:193-200`、`uniapp-kds/src/utils/api.js:56-70`、`diancan.js:172-190`（含 httpStatus<500）；无响应/超时/5xx/409 一律保留原 ID | 代码级+注释标注（后端造 5xx 困难，如实标注覆盖方式）；409 保留键由既有 smoke 用例覆盖 |
| C40-04 | `Dtos.cs:50-53` SaveResultDto 增加 `Code`（§45 明确授权的唯一改动）；`ApiClient.cs:835 PostRawWithStatusAsync` 暴露 HTTP status、`KdsFlagRawAsync`(:127) 替代原强类型通道；`Form1.cs`：PostTableResult 透传 httpStatus/networkError、`ParseSaveResult()` 帮助方法（5xx/非 JSON → networkError=true）、kdsFlag 与 submitTableOrder 改走带 status 通道；`diancan.js` 按 code+httpStatus 决定清键 | `dotnet build -f net6.0-windows --no-restore` 0 错误；409/400 分支由 smoke 覆盖 |
| C40-05 | `TblgoodsKdsTrait.php:727-748`：SELECT 带出 `t.table_no`；取行后 `array_unique(order_id)` 必须 =1，否则 HTTP 400 `E_CROSS_ORDER_RUSH`（回滚事务）；`bizRef.tableNo` 写入票实值 | 同单多行成功且 tableNo=票实值、跨单勾选 400 且不新增事件，两用例 PASS |
| C40-06 | `diancan.js:13-46`：单一 pending 拆为 `pendingActionIds={order,rush}` 双槽（take/clear 按 kind）；`tableActionResult` 按 `state.lastAction` 只清对应槽；下单/加菜/备注走 order 槽、催菜走 rush 槽 | 槽机制内聚隔离+注释断言（无 JS 测试框架，如实标注） |

### 46.2 附带修复（§45.3）

- **smoke 自起服务残留**：`smoke.php:88-101` register_shutdown_function 强化——Windows 下 `taskkill /F /T` 强杀自起进程树（仅自起场景，复用外部 8081 不碰）；两轮实测跑完 8083 仅 TIME_WAIT、无 LISTENING。
- 构建复验：三端 `npm run build:h5` 全过；`node --check` 全过；`php -l` 五文件全过；收银端 net6.0-windows 0 错误（net8 双目标需 restore，同 §45.3 口径）。

### 46.3 验证结果

- 隔离库 `cashregister_m2_20261027`（M1+SKU 迁移已应用）smoke 连跑两轮：**PASS=139 FAIL=0**（原 131 基线 + 断言修正 + 新增 8 条），G11 全绿；自造自清核验完成；db.php 每轮后还原（git 无该文件改动）。
- 工作区：13 个源文件 M（M2 全部未提交改动）+ tasks.md；冻结项（db/migrations、db/schema.sql、docs、PrintAgent.cs）零改动。

### 46.4 未覆盖项（如实申报）

1. 5xx→同 ID 重试：四端为代码注释级覆盖，无自动化用例（后端造 5xx 困难）。
2. C40-06 槽隔离：无 JS 测试框架，以机制内聚+注释断言；未做浏览器级用例。
3. 收银端 WebView2 真机行为未验证（构建级+代码级）。
4. net8.0-windows 双目标构建需 restore 后验证（存量 obj/assets 问题，非 M2 代码问题）。

### 46.5 状态

- M2 修复完成，**待 codex 复验**；复验通过前不进入 M3、不提交 git、不 push。
- 复审前置记录（供 codex 参考）：首轮复审 4 阻塞（B1 legacy 唯一键冲突/B2 事件档口回填/B3 客户端键生命周期/B4 发布耦合）中 B1/B2/B3 已修，B4 以分级发布清单方式在 M3/M4 前闭环；两轮独立复审报告结论与证据可查（本轮会话存档）。

---

## 47. 2026-10-27 M2 C40 修复复验

### 47.1 已核实关闭

| 原编号 | 复验结论 |
|---|---|
| C40-01 | **关闭**。`productTraceMap()` 已删除 `stall_id` 查询；make/rush 事件行 `stallId=0`，仅回填 `categoryId`。smoke 新增“数据库旧字段=99，事件仍为0”断言并通过 |
| C40-02 | **关闭**。`buildReceiptJson()` 对未知 docType、缺 orderNo、空 items、qty<=0、负 qty、amount 不等式均抛 `E_PAYLOAD_INVALID`；smoke 6 个非法向量全部通过，不再静默丢行或生成部分票 |
| C40-04 | **关闭**。`SaveResultDto.Code`、带 HTTP status 的 C# 调用通道、`ParseSaveResult()` 和 `PostTableResult()` 已贯通；应收 4xx code/status/networkError 可传到前端 |
| C40-05 | **关闭**。KDS 催菜查询包含 `table_no`，并校验所选票只能属于一个 orderId；跨单返回 400 `E_CROSS_ORDER_RUSH`，事务回滚。同单多行与跨单拒绝两条 smoke 均通过 |

### 47.2 仍未完全关闭

| 编号 | 严重度 | 问题 | 证据 | 修复要求 |
|---|---|---|---|---|
| C41-01 | 高 | 收银端虽然已拆成 order/rush 两个幂等键槽，但回执仍靠全局 `state.lastAction` 判断清哪个槽；下单与催菜响应乱序时会清错键 | `diancan.js:184-190` 使用 `state.lastAction==='kdsFlag'` 决定清 rush/order；`tableActionResult` 未携带原请求的 `clientActionId` 或确定 actionKind。场景：催菜在途→下单在途→下单响应先到，而 `lastAction` 仍是 kdsFlag，会先清 rush；随后催菜网络错误需要原 ID 重试时已丢键 | 两个方案二选一：1）C# 从请求中提取并回传 `clientActionId`（或明确 actionKind），JS 按回传 ID 精确清槽；2）禁止任何两个幂等动作同时在途，统一 busy gate。补响应乱序和“催菜超时→下单→催菜重试”测试 |
| C41-02 | 中 | KDS 客户端拿不到 HTTP status，无法可靠判断 5xx | `uniapp-kds/src/utils/request.js:76-101` 的 HTTP 错误分支 `reject(body)` 只回业务 body，不附加 `res.statusCode`；`uniapp-kds/src/utils/api.js:63-68` 却依赖 `err.statusCode>=500` 保留键。若 5xx body 带字符串 `E_*`，仍会被误判为可清键 | `request.js` 的 HTTP 失败 reject 增加 `{...body, statusCode: res.statusCode}`（或统一 error 对象带 status/body/code）；补 500 保留键、400 清键的单元测试 |
| C41-03 | 中 | smoke 自起 8083 的进程清理仍不可靠，且固定端口可能探测并误用旧服务 | 本轮一次异常基线运行结束后，8083 仍由 PID 6376 监听（人工停止才退出）。`ensureBackend()` 先直接探测/启动固定 8083；若端口已有旧服务，probe 可能返回旧服务而不是本次代码 | 每次运行使用动态空闲端口；启动后校验 `$PROC` 仍存活且响应对应本次实例；退出时 taskkill 树后轮询端口关闭，超时则记失败。`SMOKE_BASE` 复用模式需在报告中明确标注 |
| C41-04 | 中 | C40-03 的四端 HTTP 5xx 保键只有代码级检查，没有自动化覆盖；C40-06 的并发回执同样没有浏览器级测试 | §46.4 已自述；smoke 只测后端 409，不执行前端状态机 | 为四端提取纯函数 `shouldKeepClientActionId(status, code, networkError)` 并做最小单元测试；收银端增加顺序/乱序回执模拟。浏览器级测试可由后续 M5 前补齐，但 C41-01 必须先在代码层闭环 |

### 47.3 本轮验证结果

- `php -l`：5 个后端文件全部通过。
- `node --check diancan.js`、`node --check uniapp-kds/src/utils/api.js`：通过。
- H5、点餐宝、KDS `npm run build:h5`：全部成功。
- 收银端 `dotnet build -f net6.0-windows --no-restore`：0 错误（net6 EOL 警告）。
- `dotnet restore` 因网络受限无法访问 NuGet，net8 双目标构建未能验证；不是本轮代码错误，但不能宣称双目标通过。
- 使用独立 8084 服务和 `cashregister_m2_20261027` 完整测试库连续执行两轮 smoke：均为 **PASS=139 FAIL=0**，每次清理 22 行测试数据。
- 临时测试配置 `config/db.php` 已恢复，SHA-256 仍为 `47B46885C25C2811D7831D808B680055F6715699E365E07E706AFAEA0AFDDDFC`。

### 47.4 状态

- C40-01/C40-02/C40-04/C40-05：关闭。
- C40-03/C40-06：仍有 C41-01/C41-02/C41-04 的实现或验证缺口，**暂不关闭**。
- M2 / WP-02：**暂不通过**；修复 C41-01 及 C41-02，并补对应最小测试后可再次复验。
- 不进入 M3；不提交 Git、不 push；生产数据库与生产环境未触碰。

---

## 48. 2026-10-27 M2 C41 修复（乱序清槽 / KDS statusCode / smoke 端口 / 四端纯函数）

### 48.1 C41-01 收银端乱序回执清错槽 —— 已修复（方案 1：回执自带 actionKind）

- `Form1.cs`：`PostTableResult()` 增加 `actionKind` 参数并写入回执 JSON；`kdsFlag` 分支回传 `actionKind="rush"`（含 catch 合成的网络异常回执），`submitTableOrder` 分支回传 `actionKind="order"`。开台/转台/并台/退菜等不持幂等键的操作 actionKind 留空。
- `diancan.js`：清槽改为按 `d.actionKind` 精确清（`slots.resolve(kind, d)`），不再用全局 `state.lastAction` 推断；`lastAction` 仍保留用于 UI 联动（刷新明细/跳转），与幂等清槽解耦。槽管理收敛到 `window.IdempotencyCore.createPendingActionSlots(['order','rush'])`（C40-06 双槽语义不变）。
- 收银端页面与 C# 宿主同包发布（wwwroot 随 exe 升级），无版本差；未知槽名回执一律不动槽（防御）。

### 48.2 C41-02 KDS 拿不到 HTTP status —— 已修复

- `uniapp-kds/src/utils/request.js`：业务错误分支 reject 改为 `{...body, statusCode}`（含 401 分支）；非 JSON 响应的 Error 附加 `statusCode`；网络 fail 分支 reject 附加 `networkError:true`。新增 `withStatus()` 浅拷贝辅助，不改动原始 body/err。
- `uniapp-kds/src/utils/api.js`：`flag()` 错误分支改用四端统一纯函数 `IdempotencyCore.shouldKeepClientActionId(status, code, networkError)` 判定保键/清键，消除「5xx 带 E_* body 被误清」路径。

### 48.3 C41-03 smoke 固定端口/残留进程 —— 已修复

- `scripts/smoke.php`：
  - 新增 `findFreePort()`（内核分配动态端口）与 `portListening()`；自起后端不再固定 8083，杜绝「探测到旧服务/测错实例」。端口分配后立即被本脚本独占监听，其上的 pong 必然来自本次实例。
  - 启动轮询中校验 `proc_get_status($PROC)['running']`，进程意外退出立即失败。
  - 退出清理：taskkill /F /T 后轮询端口释放（最长 5s），OK 输出「端口 X 已释放，无残留监听」，超时则如实报失败并给出 netstat 排查命令。
  - 复用模式（SMOKE_BASE / 8081）在报告行明确标注「复用外部进程，退出时不清理」。
- 本轮两轮 smoke 自起端口分别为 64751 / 57474（各不相同），跑完均报「OK（端口已释放）」，`netstat` 复核无任何残留 LISTENING（含旧 8083）。

### 48.4 C41-04 四端纯函数 + 最小单元测试 —— 已补齐

- 新增单一数据源 `shared/idempotency-core.js`（UMD，与 spec-sku-core 同机制）：
  - `shouldKeepClientActionId(status, code, networkError)`：C40-03 统一口径的保留判定纯函数；
  - `createPendingActionSlots(kinds)`：分槽幂等键管理（take/clear/peek/resolve），resolve 按回执自带槽名精确清槽。
- 新增 `tools/sync-idempotency-core.js`：同步到四端副本（收银端 `wwwroot/js/idempotency.js` 直挂全局；H5/点餐宝 `src/common/idempotency.js`、KDS `src/utils/idempotency.js` 带 ESM wrapper）。
- 四端接入：
  - 收银端 `diancan.js`（§48.1）；
  - H5 `settlement.vue`：业务失败分支与 catch 分支均走纯函数（st=0 按 networkError 处理，与原 4xx≠409 口径等价）；
  - 点餐宝 `order-confirm.vue`：同上；
  - KDS `api.js`：§48.2。
- 新增 `tools/idempotency-core-tests.js`（node 直跑，无第三方依赖）：**PASS=43 FAIL=0**，覆盖：
  1) 保留/清除判定矩阵（网络异常、5xx、502 带 E_* body、409 在途、400/404 清除、字符串状态码、大小写敏感）；
  2) 收银端乱序回执模拟——codex C41-01 场景逐条复现：催菜在途→下单在途→下单响应先到只清 order 槽→催菜网络异常保留原 ID→重试复用→5xx 保留→400 CONFLICT 清键换新；含反向乱序与未知槽名防御；
  3) KDS 键生命周期模拟——500 带 E_* body 保留（C41-02 回归）、502 非 JSON 保留、409 保留、超时保留、400 E_CROSS_ORDER_RUSH / E_ACTION_CONFLICT 清键；
  4) 四端副本与源文件字节一致 + 收银端副本行为一致。
- 浏览器级并发回执测试仍不在本轮范围（维持 §46.4 申报，M5 前补齐）；C41-01 已按修复要求先在代码层闭环。

### 48.5 构建与验证结果

- `node tools/idempotency-core-tests.js`：PASS=43 FAIL=0；`node tools/spec-core-tests.js` 回归 PASS=68 FAIL=0；`node tools/sync-idempotency-core.js --check`：四端副本一致。
- `php -l scripts/smoke.php`：通过；改动 JS 全部 `node --check` 通过。
- 收银端 `dotnet restore`（全局包缓存离线解析成功，修复了上轮遗留的空 assets 文件）后 `dotnet build -f net6.0-windows` 与 `-f net8.0-windows` 均 **0 错误**——§46.4 第 4 项「net8 双目标未验证」本轮已补验通过（net6 EOL 警告仍在，非代码问题）。
- H5 / 点餐宝 / KDS `npm run build:h5`：全部成功。
- 隔离库 `cashregister_m2_20261027`（M1+SKU 迁移已应用）smoke 连跑两轮：**PASS=139 FAIL=0**（G11 全绿），每轮自清 22 行测试数据；`config/db.php` 每轮后还原，SHA-256 = `47B46885C25C2811D7831D808B680055F6715699E365E07E706AFAEA0AFDDDFC`。
- 端口残留复核：`netstat -ano` 无 8083 / 64751 / 57474 任何 LISTENING，无 8081 残留。

### 48.6 工作区与边界

- 本轮改动：`Form1.cs`、`diancan.html/js`、`smoke.php`、KDS `request.js/api.js`、H5 `settlement.vue`、点餐宝 `order-confirm.vue`；新增 `shared/idempotency-core.js`、同步/测试脚本、四端副本。冻结项（db/migrations、db/schema.sql、docs、PrintAgent.cs）零改动。
- 未提交 Git、未 push；生产数据库与生产环境未触碰。

### 48.7 状态

- C41-01 / C41-02 / C41-03 / C41-04：修复完成并附最小自动化证据，**待 codex 复验**。
- C40-03 / C40-06 依赖的 C41 缺口已闭环，申请关闭。
- M2 / WP-02：修复完成，**待复验**；复验通过前不进入 M3。

---

## 49. 2026-10-27 M2 C41 复验结论（Codex）

> 验收范围：复核 `tasks.md §48` 所称 C41-01～C41-04 修复、前后端关键代码与自动化测试。仅做只读验收并更新本文件；未修改 M2 业务代码，未提交 Git、未 push，未操作生产数据库或生产环境。

### 49.1 总结论

**M2 / WP-02 暂不标记完全通过。**

- C41-01、C41-02、C41-04 已关闭。
- 依赖上述修复的 C40-03、C40-06 已关闭。
- C41-03 仍未关闭：动态端口改造已生效，但 smoke 自起服务的 Windows 进程树清理仍可能失败。复验补跑结束时，端口 `62226` 仍由 PID `18732` 监听，人工执行 `Stop-Process -Id 18732` 后才释放。
- 该问题属于测试基础设施可靠性问题，不是本轮 M2 业务代码失败；但它会使自动化测试留下后台服务，因此不能接受 `§48.3` 的“已修复”结论，也不能据此进入 M3 或发布。

### 49.2 逐项复验

| 编号 | 结论 | 代码与测试证据 |
|---|---|---|
| C41-01 | **关闭** | `Form1.cs` 的 `PostTableResult()` 接收并回传 `actionKind`；催菜路径回传 `"rush"`，下单路径回传 `"order"`。`diancan.js` 只按回执 `d.actionKind` 调用 `slots.resolve(kind, d)`，不再依赖全局 `state.lastAction`。`idempotency-core-tests.js` 覆盖“催菜在途→下单在途→下单先回→催菜网络异常→原 ID 重试”及反向乱序，均 PASS。 |
| C41-02 | **关闭** | `uniapp-kds/src/utils/request.js` 对 HTTP 失败、401 和非 JSON 响应补充 `statusCode`，网络 fail 补充 `networkError=true`；`api.js` 通过 `IdempotencyCore.shouldKeepClientActionId()` 判定。测试覆盖 500 带 `E_*` body 仍保键、502 非 JSON 保键、409 在途保键、400 冲突清键。 |
| C41-04 | **关闭** | `shared/idempotency-core.js` 提供四端共用判定与分槽实现；收银端 POS、顾客 H5、点餐宝、KDS 四份副本均通过 `node tools/sync-idempotency-core.js --check`。幂等核心测试覆盖判定矩阵、乱序回执、KDS 键生命周期和四端一致性。 |
| C41-03 | **仍未关闭** | `findFreePort()` 和动态端口确实避免了固定 `8083` 冲突；但复验补跑结束时脚本自身打印“后端进程清理：失败！端口 62226 仍有进程监听”，随后 `netstat` 确认 `127.0.0.1:62226 LISTENING PID 18732`。现有清理由 `taskkill /F /T` 终止 `proc_open` 返回 PID 后再轮询端口；该 PID 与实际监听进程不一致或进程树未完全覆盖时仍会遗留服务。`smoke.php:113` 目前只打印失败，没有把清理失败计入 `$FAIL` 或改变退出码。 |

### 49.3 本轮复跑结果

- `node tools/idempotency-core-tests.js`：**PASS=43 FAIL=0**。
- `node tools/spec-core-tests.js`：**PASS=68 FAIL=0**。
- `node tools/sync-idempotency-core.js --check`：四端副本全部一致。
- `php -l backend-interface-yii2.0.55/scripts/smoke.php`：PASS。
- 前序完整复验已完成并通过：5 个修改 PHP 文件语法检查、H5/点餐宝/KDS `npm run build:h5`、收银端 `dotnet build`（net6.0-windows 与 net8.0-windows 双目标 0 错误，仅 net6 EOL 警告）。
- 隔离库 `cashregister_m2_20261027` 的完整 smoke 跑过两轮，两轮业务断言均为 **PASS=139 FAIL=0**，每轮清理 22 行测试数据；测试配置 `config/db.php` 已恢复，SHA-256 为 `47B46885C25C2811D7831D808B680055F6715699E365E07E706AFAEA0AFDDDFC`。
- 复验补跑暴露的残留：`127.0.0.1:62226 LISTENING PID 18732`。人工停止后，`8083`、`8084`、`62226` 均已复核无 `LISTENING`；`8084` 上仅保留短时 `TIME_WAIT` 连接，不是常驻服务。

### 49.4 C41-03 修复要求（交给实施方）

1. **以实际监听 PID 为准清理**：`taskkill /F /T /PID <proc_open PID>` 后，Windows 继续用 `Get-NetTCPConnection -LocalPort <port> -State Listen` 或等价命令读取真实 `OwningProcess`；若仍在监听，精确终止该监听 PID，再次轮询确认端口释放。
2. **清理失败必须让测试失败**：不能只在 shutdown 中打印“失败”。至少将清理失败写入全局 `$FAIL`/失败名单；若 shutdown 无法可靠改变 CLI 退出码，应把启动和清理封装成显式 `try/finally`，在 `finally` 校验端口后以非零退出码结束。
3. **不要只看 `proc_open` 返回 PID**：Windows 的命令包装层、PHP 内建服务子进程与实际监听 PID 可能不同；必须校验 PID 归属或端口实际 owner，且只终止本轮测试创建的进程，不能误杀外部 `SMOKE_BASE` 服务。
4. **补回归证明**：正常结束、断言失败异常退出、启动后立即中断三条路径都要验证无残留 `LISTENING`；若仍失败，脚本必须 `exit(1)`，不得以 PASS 收尾。
5. 修复后重跑至少两轮完整 smoke；报告应同时给出每轮动态端口、启动 PID、实际监听 PID、清理后端口状态和进程退出码。

### 49.5 当前边界与状态

- C41-01 / C41-02 / C41-04：**关闭**。
- C40-03 / C40-06：**关闭**（依赖的客户端幂等缺口已闭环）。
- C41-03：**保持打开**，等待实施方按 §49.4 修复并提交复验证据。
- **M2 / WP-02：暂不通过，不进入 M3，不提交、不推送、不发布。**
- 当前工作区仍保留 M2 修复改动及本验收记录；未操作生产环境。

---

## 50. 2026-10-27 C41-03 按 §49.4 修复（以实际监听 PID 为准清理 + 清理失败计入退出码）

### 50.1 根因确认

复现证据：本轮第一轮 smoke 打印 `后端进程：proc_open PID=20596  实际监听 PID=30752`——Windows 上
`php -S` 经 proc_open 拉起后，实际监听端口的进程 PID 与 proc_open 返回 PID **确实不同**（命令包装层
父子关系）。旧逻辑 taskkill /F /T 杀的是 proc_open PID 树，在该场景下杀不到真正的监听进程，导致
codex 复验时端口 62226 由 PID 18732 残留。§49.4-3 的判断成立。

### 50.2 修复内容（scripts/smoke.php，对应 §49.4 五条要求）

1. **以实际监听 PID 为准清理（§49.4-1）**：新增 `listeningPids(port)`（PowerShell
   `Get-NetTCPConnection -LocalPort <port> -State Listen` 取真实 `OwningProcess`）与
   `pidCommandLine(pid)`（`Get-CimInstance Win32_Process` 取命令行）。`cleanupBackend()` 流程：
   taskkill proc_open PID 树 → 轮询端口（8×250ms）→ 仍监听则查实际监听 PID，**校验其命令行确属
   本次实例**（匹配 `-S 127.0.0.1:<port>`）后精确 taskkill → 第二轮轮询确认。
2. **清理失败必须让测试失败（§49.4-2）**：主流程汇总段显式调用 `cleanupBackend()`；失败则
   `$FAIL++`、写入失败名单、打印「测试不得以 PASS 收尾」，`exit(1)`。异常退出路径（die/未捕获异常）
   由 register_shutdown_function 兜底清理——异常路径退出码本身非 0，不会以 PASS 收尾。
3. **不只看 proc_open PID（§49.4-3）**：清理前用 `pidCommandLine()` 校验监听 PID 命令行匹配
   本次端口；不匹配的外部进程（如 SMOKE_BASE 服务）绝不误杀，只如实报失败。
4. **回归证明（§49.4-4）**：新增调试钩子 `SMOKE_EXIT_AFTER_START=exit|throw`（仅回归用），
   覆盖「正常结束 / 启动后立即 exit(1) / 启动后抛未捕获异常」三条路径，见 §50.3。
5. **报告字段（§49.4-5）**：启动后打印动态端口、proc_open PID 与实际监听 PID。

### 50.3 回归结果（隔离库 cashregister_m2_20261027，db.php 临时切换、跑完还原）

| 轮次 | 路径 | 动态端口 | 启动 PID | 实际监听 PID | 清理后端口状态 | 退出码 | 业务断言 |
|---|---|---|---|---|---|---|---|
| 1 | 正常结束 | 50996 | 20596 | 30752（≠启动 PID，复现根因） | 已释放，无 LISTENING | 0 | PASS=139 FAIL=0 |
| 2 | 正常结束 | 50063 | 27280 | 24420（≠启动 PID） | 已释放，无 LISTENING | 0 | PASS=139 FAIL=0 |
| 3 | 启动后立即 exit(1) | 54895 | 31276 | 8544 | 已释放，无 LISTENING（兜底清理） | 1 | —（回归钩子） |
| 4 | 启动后抛未捕获异常 | 50915 | 30892 | 30348 | 已释放，无 LISTENING（兜底清理） | 255 | —（回归钩子） |

- 四轮结束均输出「后端进程清理：OK（端口 X 已释放，无残留监听）」。
- 最终 `netstat -ano` 复核：50996 / 50063 / 54895 / 50915 / 8083 / 8084 均无 LISTENING。
- 每轮自清 22 行测试数据；`config/db.php` 已还原，SHA-256 =
  `47B46885C25C2811D7831D808B680055F6715699E365E07E706AFAEA0AFDDDFC`。

### 50.4 状态

- C41-03：按 §49.4 五条要求修复并附四路径回归证据，**待 codex 复验**。
- M2 / WP-02：C41-01/02/04 与 C40-03/06 已由 §49 关闭；仅剩 C41-03 复验。
- 不进入 M3；不提交 Git、不 push；生产数据库与生产环境未触碰。

---

## 51. 2026-10-27 C41-03 §50 复验结论（Codex）

> 验收范围：按 §49.4 复核 §50 的进程清理实现与退出路径。仅做只读代码验收和一次 `SMOKE_EXIT_AFTER_START=exit` 实测；未修改业务代码，未提交 Git、未 push，未操作生产数据库。

### 51.1 结论

**C41-03 仍未关闭，M2 / WP-02 继续暂不通过。**

§50 对根因的判断是正确的：Windows 下 `proc_open` PID 与实际监听 PID 可能不同。但当前修复依赖 `Get-NetTCPConnection` / `Get-CimInstance` 获取监听 PID 和命令行，而这两个 PowerShell 查询在当前 Codex 执行环境会被拒绝访问。结果是实际监听进程没有被终止，只打印了清理失败。

### 51.2 实测证据

执行：

```powershell
$env:SMOKE_EXIT_AFTER_START = 'exit'
php backend-interface-yii2.0.55/scripts/smoke.php
```

实际结果：

- 动态端口：`59265`。
- `proc_open` PID：`3092`。
- 启动报告中的“实际监听 PID”：`（探测中）`，说明当时 PowerShell 查询没有取得 PID。
- 脚本抛出退出钩子后，外层 CLI 长时间没有结束。
- `netstat -ano -p TCP` 确认：`127.0.0.1:59265 LISTENING PID=24896`。
- 人工执行 `Stop-Process -Id 24896 -Force` 后，端口 `59265` 才释放；外层命令随后返回。
- 最终退出码为 `1`，但这是 `SMOKE_EXIT_AFTER_START=exit` 主动设置的退出码，**不能证明清理成功**。
- shutdown 实际输出：

```text
后端进程清理：失败！端口 59265 仍有进程监听（异常退出路径），请手工排查：netstat -ano | findstr 59265
```

直接查询进程命令行时，当前执行环境返回 `Get-CimInstance: 拒绝访问`。因此 `pidCommandLine()` 得到空字符串，`cleanupBackend()` 不满足命令行匹配条件，不会执行精确终止。

### 51.3 当前实现缺陷

1. `listeningPids()` 只依赖 PowerShell `Get-NetTCPConnection`，没有 `netstat -ano -p TCP` 兜底；在受限执行环境中会返回空数组。
2. `pidCommandLine()` 只依赖 `Get-CimInstance Win32_Process`，同样可能返回“拒绝访问”；查询失败时被当成“不是本轮实例”，最终选择不清理而不是安全降级。
3. 自起模式下未在启动成功时保存实际监听 PID，导致清理阶段无法使用“本次启动时已确认的 PID”作为备用证据。
4. shutdown 路径只能打印失败；异常退出本身虽为非零，但当前残留进程会继续持有外层命令句柄，导致自动化调用不能及时结束。
5. §50.3 的四路径表格在本执行环境不可复现；本次 `exit` 路径已明确失败，因此不能以该表格关闭 C41-03。

### 51.4 修复要求

1. **监听 PID 查询必须有跨环境兜底**：先尝试 `Get-NetTCPConnection`，失败后用 `netstat -ano -p TCP` 解析目标端口的 `LISTENING` 行和 PID；两种方式都失败时明确输出查询失败，不能静默得到空数组。
2. **启动成功时固化监听 PID**：在 `probeBase()` 成功后立即通过上述兜底方式记录本轮 `$SMOKE_LISTENER_PIDS`。清理时优先终止这份启动时确认的 PID 集合。
3. **命令行校验采用 best-effort**：`Get-CimInstance` 不可用时，不能因此跳过已由本次动态端口启动阶段确认的监听 PID；仍需 terminate 并再次确认端口释放。复用外部后端模式（`$PROC=null`、`$SMOKE_PORT=0`）继续保持绝不清理外部进程。
4. **主流程与 shutdown 共享同一清理结果**：正常路径清理失败必须计入 `$FAIL` 并 `exit(1)`；异常路径清理失败应输出失败并确保监听进程被终止，不能留下占用端口的子进程。
5. **在当前 Codex 执行环境复验以下路径**：
   - `SMOKE_EXIT_AFTER_START=exit`：命令应在合理时间内返回，退出码 1，无残留 `LISTENING`。
   - `SMOKE_EXIT_AFTER_START=throw`：命令应返回非零，无残留 `LISTENING`。
   - 正常完整 smoke ×2：业务断言 PASS，退出码 0，动态端口均释放。
   - 每轮报告必须实测输出 `proc_open PID`、实际监听 PID、清理失败后的兜底 PID 和最终 `netstat` 结果。

### 51.5 当前边界

- C41-01 / C41-02 / C41-04：仍为**关闭**。
- C41-03：**保持打开**，实测退出路径仍残留监听进程。
- M2 / WP-02：**继续阻塞**，不进入 M3、不提交、不推送、不发布。
- 本次实测启动的 `59265` / PID `24896` 已人工停止；当前未保留该端口监听。

---

## 52. 2026-10-27 C41-03 按 §51.4 修复（netstat 兜底 + 启动固化监听 PID + best-effort 命令行校验）

### 52.1 针对 §51.3 缺陷的逐条修复（scripts/smoke.php）

1. **监听 PID 查询跨环境兜底（§51.4-1）**：`listeningPids()` 改为三段式——
   ① PowerShell `Get-NetTCPConnection`；② 为空/失败 → 解析 `netstat -ano -p TCP` 的
   `LISTENING` 行（本地地址以 `:<port>` 结尾、状态 LISTENING、末列为 PID，正则带空白
   边界防端口前缀误匹配）；③ 两通道都无结果且端口仍在监听 → 向 STDERR 明确输出
   「查询失败，非无监听」，绝不静默返回空数组。
2. **启动成功固化监听 PID（§51.4-2）**：`ensureBackend()` 在 `probeBase()` 成功后立即
   通过双通道查询并把结果存入全局 `$SMOKE_LISTENER_PIDS`；清理阶段优先终止这份
   启动时确认的 PID 集合。
3. **命令行校验 best-effort（§51.4-3）**：`pidCommandLine()` 注释与调用方语义修正——
   查询失败（如 Get-CimInstance 拒绝访问返回空串）不再被当成「不是本轮实例」而跳过
   清理。清理顺序：A) taskkill proc_open PID 树 → 轮询；B) 仍监听 → 终止
   `$SMOKE_LISTENER_PIDS`（仅当命令行「查得到且明确不是本次实例」才跳过，查不到照样杀，
   因为这些 PID 是本次独占动态端口启动阶段确认的自有监听者）；C) 仍监听 → 现场重查
   listeningPids，启动清单之外的陌生 PID 必须命令行匹配本次实例才终止（查不到则不杀、
   如实报失败）；D) 最终轮询确认。复用外部后端模式（$PROC=null / $SMOKE_PORT=0）
   保持绝不清理外部进程。
4. **主流程与 shutdown 共享同一清理（§51.4-4）**：正常结束主流程显式调用
   `cleanupBackend()`，失败计入 `$FAIL`、列入失败名单并 `exit(1)`；异常退出路径由
   register_shutdown_function 兜底走同一函数，保证监听进程被终止、不留占用端口的子进程。
5. **报告字段（§51.4-5）**：每轮输出动态端口、proc_open PID、实际监听 PID（固化清单）、
   清理后端口状态、退出码。

### 52.2 兜底解析专项验证（模拟 PowerShell 受限）

先用独立临时脚本（跑完已删）验证 netstat 兜底分支：自起 9322 端口服务器，
proc_open PID=25392，netstat 兜底解析出监听 PID=**21852**（再次证实 PID 不一致根因），
杀树后端口残留 0 行。PowerShell 通道正常时优先走 ①，受限环境自动降级 ②。

### 52.3 四轮回归（隔离库 cashregister_m2_20261027，db.php 临时切换、跑完还原）

| 轮次 | 路径 | 动态端口 | proc_open PID | 实际监听 PID（固化） | 清理后端口状态 | 退出码 | 业务断言 |
|---|---|---|---|---|---|---|---|
| 1 | SMOKE_EXIT_AFTER_START=exit | 62122 | 31236 | 29564 | 已释放，无 LISTENING | 1 | —（回归钩子） |
| 2 | SMOKE_EXIT_AFTER_START=throw | 52543 | 32676 | 30176 | 已释放，无 LISTENING | 255 | —（回归钩子） |
| 3 | 正常完整 smoke | 52273 | 27000 | 26912 | 已释放，无 LISTENING | 0 | PASS=139 FAIL=0 |
| 4 | 正常完整 smoke | 50570 | 16008 | 14312 | 已释放，无 LISTENING | 0 | PASS=139 FAIL=0 |

- 四轮命令均在合理时间内自行返回（异常退出路径 ~15s 内结束），无需人工停止进程；
  四轮结束均打印「后端进程清理：OK（端口 X 已释放，无残留监听）」。
- 最终 `netstat -ano` 复核：62122 / 52543 / 52273 / 50570 / 59265 / 8083 / 8084 / 9321 /
  9322 均无 LISTENING。
- 每轮自清 22 行测试数据；`config/db.php` 已还原，SHA-256 =
  `47B46885C25C2811D7831D808B680055F6715699E365E07E706AFAEA0AFDDDFC`。
- `php -l scripts/smoke.php` 通过；本轮仅改动 smoke.php，业务代码与冻结项零改动。

### 52.4 状态

- C41-03：§51.4 五条要求全部落实并附四轮回归证据（含 PowerShell 不可用降级路径的
  专项验证），**待 codex 复验**。
- M2 / WP-02：C41-01/02/04 与 C40-03/06 已关闭，仅剩 C41-03 复验。
- 不进入 M3；不提交 Git、不 push；生产数据库与生产环境未触碰。

---

## 53. 2026-10-27 C41-03 §52 复验结论（Codex）

> 验收范围：按 §51.4 复核 §52 的 `netstat` 兜底、启动时监听 PID 固化、异常退出清理和命令自行返回能力。仅做只读代码验收、受控进程测试及 `SMOKE_EXIT_AFTER_START=exit` 实测；未修改业务代码，未提交 Git、未 push，未操作生产数据库。

### 53.1 结论

**C41-03 仍未关闭，M2 / WP-02 继续暂不通过。**

§52 已正确修复“拿不到实际监听 PID”的问题：`netstat` 兜底生效，本次启动报告成功输出实际监听 PID。但当前环境禁止 PHP 子进程通过 `taskkill` 终止目标进程，因此后续清理仍然失败。

### 53.2 实测证据

执行：

```powershell
$env:SMOKE_EXIT_AFTER_START = 'exit'
php backend-interface-yii2.0.55/scripts/smoke.php
```

实际结果：

- 动态端口：`53874`。
- `proc_open` PID：`29348`。
- 实际监听 PID：`5532`，说明 §52 的 `netstat` 兜底已生效。
- `pidCommandLine()` 输出 `Get-CimInstance : 拒绝访问`，但 best-effort 分支仍尝试清理。
- 脚本实际输出：

```text
后端进程清理：失败！端口 53874 仍有进程监听（异常退出路径），请手工排查：netstat -ano | findstr 53874
```

- `netstat` 确认 `127.0.0.1:53874 LISTENING PID=5532` 仍存在。
- 命令持续 **46.9 秒**仍未自行返回；人工执行 `Stop-Process -Id 5532 -Force` 后端口才释放，外层命令随后结束。
- 最终退出码 `1` 来自退出钩子，不代表清理成功。

### 53.3 根因与最小对照

1. 受控启动一个 PHP 内建服务：端口 `64001`、PID `29488`，`netstat` 确认其监听。
2. 从 PHP 子进程执行：

```text
taskkill /F /T /PID 29488
```

3. 实际返回：

```text
EXEC_CODE=1
ERROR: Access denied
```

4. `netstat` 确认端口 `64001` 仍由 PID `29488` 监听，人工停止后才释放。

因此当前阻塞点不是 PID 查询，而是 **`taskkill` 在当前执行上下文没有终止权限**。§52 的四轮表格不能代表当前 Codex 执行环境的进程控制权限。

### 53.4 推荐修复

不要在 Windows 字符串命令方式下依赖 `proc_open → cmd 包装层 → 脱离的 php -S 子进程 → taskkill` 这条链。

改用 PHP 支持的数组命令并绕过 shell 包装：

```php
$cmd = [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $docroot];
$PROC = proc_open(
    $cmd,
    $descriptors,
    $pipes,
    null,
    null,
    ['bypass_shell' => true]
);
```

这样 `$PROC` 直接持有监听进程，清理时优先 `proc_terminate($PROC)`，不再依赖对子进程执行 `taskkill`。

受控验证已确认该方案可行：

- 端口 `64002`，直接启动的 `proc_open` PID `31856`。
- `proc_terminate()` 返回成功。
- 约 1.2 秒后 `netstat` 确认端口 `64002` 已释放，无需人工停止。

`listeningPids()` / `netstat` 兜底仍应保留，用于启动报告和清理后的独立校验；`taskkill` 可作为次要兜底，但不能作为唯一终止手段。

### 53.5 再次提交复验的条件

1. 自起服务改用数组命令 + `bypass_shell => true` 的方式，或提供在当前受限环境中同样可自行终止的等价方案。
2. `SMOKE_EXIT_AFTER_START=exit` 在当前 Codex 环境自行返回，退出码 1，无残留 `LISTENING`。
3. `SMOKE_EXIT_AFTER_START=throw` 自行返回，退出码非 0，无残留 `LISTENING`。
4. 正常完整 smoke ×2 均为 `PASS=139 FAIL=0`，退出码 0，动态端口均释放。
5. 每轮报告 `proc_open PID`、实际监听 PID、`netstat` 清理后结果、命令耗时与退出码。

### 53.6 当前边界

- C41-01 / C41-02 / C41-04：仍为**关闭**。
- C41-03：**保持打开**，异常退出仍依赖人工停止监听进程。
- M2 / WP-02：**继续阻塞**，不进入 M3、不提交、不推送、不发布。
- 本次实测使用过的 `53874`、`64001`、`64002` 均已人工停止，当前无对应 `LISTENING`。

---

## 54. 2026-10-27 C41-03 §53.4 修复（proc_open 数组命令 + bypass_shell，proc_terminate 升为主终止手段）

### 54.1 改动内容（仅 scripts/smoke.php）

1. **自起方式（§53.4-1）**：`ensureBackend()` 的 `proc_open` 改为 PHP 数组命令
   `[PHP_BINARY, '-S', '127.0.0.1:<port>', '-t', $docroot]` 并传
   `['bypass_shell' => true]`——绕过 Windows cmd 包装层，`$PROC` 直接持有真正的
   php -S 监听进程。`listeningPids()`/netstat 兜底保留，用于启动报告与清理后的独立校验。
2. **清理顺序重排**：`cleanupBackend()` 主手段改为 `proc_terminate($PROC)`（§53.4 受控验证
   可行），taskkill 降为次要兜底（受限环境可能 Access denied，尽力而为、失败不阻塞后续步骤）；
   启动固化清单（$SMOKE_LISTENER_PIDS）与陌生 PID 命令行匹配防护（§52 逻辑）原样保留。

### 54.2 bypass_shell 生效的直接证据

四轮回归中 `proc_open PID` 与 `实际监听 PID` **全部相等**（§52 修复前两者必然不同，如
§53.2 实测 29348 ≠ 5532）——bypass_shell 下 cmd 包装层消失，$PROC 即监听进程：

| 轮次 | 路径 | 动态端口 | proc_open PID | 实际监听 PID | 清理后 netstat | 耗时 | 退出码 | 业务断言 |
|---|---|---|---|---|---|---|---|---|
| 1 | `SMOKE_EXIT_AFTER_START=exit` | 60828 | 20752 | **20752（相等）** | 无 LISTENING | 6s | 1 | —（回归钩子） |
| 2 | `SMOKE_EXIT_AFTER_START=throw` | 63262 | 31512 | **31512（相等）** | 无 LISTENING | 6s | 255 | —（回归钩子） |
| 3 | 正常完整 smoke | 63894 | 25808 | **25808（相等）** | 无 LISTENING | 28s | 0 | PASS=139 FAIL=0 |
| 4 | 正常完整 smoke | 51463 | 27148 | **27148（相等）** | 无 LISTENING | 28s | 0 | PASS=139 FAIL=0 |

- 四轮命令均在数秒~28s 内**自行返回**，无人工干预；每轮输出「后端进程清理：OK（端口 X 已释放，无残留监听）」。
- 终检 `netstat -ano`：60828 / 63262 / 63894 / 51463 以及 §53 遗留的 53874 / 64001 / 64002 均无 LISTENING。
- 每轮自清 22 行测试数据；`config/db.php` 临时切隔离库跑完后已还原，
  SHA-256 = `47B46885C25C2811D7831D808B680055F6715699E365E07E706AFAEA0AFDDDFC`。

### 54.3 状态

- C41-03：按 §53.4/§53.5 修复并附四轮回归证据，**待 codex 复验**。
- C41-01 / C41-02 / C41-04：保持关闭。
- M2 / WP-02：不进入 M3；不提交 Git、不 push；生产数据库与生产环境未触碰。

---

## 55. 2026-10-27 C41-03 §54 复验结论（Codex）

> 验收范围：按 §53.5 在当前 Codex 执行环境复跑 `exit`、未捕获异常和正常完整 smoke 两轮。仅临时切换 `config/db.php` 到隔离库，运行后已恢复；未修改业务代码，未提交 Git、未 push，未操作生产数据库或生产环境。

### 55.1 结论

**C41-03：PASS，关闭。**

**M2 / WP-02：PASS，可标记完成。**

§54 已完成 §53.4 推荐的根因修复。自起后端现在通过数组命令和 `bypass_shell => true` 直接启动，`proc_open PID` 与实际监听 PID 一致；清理以 `proc_terminate()` 为主，不再依赖当前环境中会返回 `Access denied` 的 `taskkill`。

### 55.2 四路径实测

| 轮次 | 路径 | 动态端口 | proc_open PID | 实际监听 PID | 耗时 | 退出码 | 清理结果 | 业务结果 |
|---|---|---|---:|---:|---:|---:|---|---|
| 1 | `SMOKE_EXIT_AFTER_START=exit` | 60522 | 14308 | **14308（相等）** | 6.0s | 1 | 端口已释放，无 LISTENING | 退出钩子 |
| 2 | `SMOKE_EXIT_AFTER_START=throw` | 62430 | 19088 | **19088（相等）** | 5.9s | 255 | 端口已释放，无 LISTENING | 未捕获异常钩子 |
| 3 | 正常完整 smoke | 61046 | 11096 | **11096（相等）** | 24.3s | 0 | 端口已释放，无 LISTENING | PASS=139 FAIL=0 |
| 4 | 正常完整 smoke | 63392 | 24408 | **24408（相等）** | 24.2s | 0 | 端口已释放，无 LISTENING | PASS=139 FAIL=0 |

四条命令均在合理时间内自行返回，没有人工停止进程：

- `exit` 路径输出 `后端进程清理：OK（端口 60522 已释放，无残留监听）[异常退出路径兜底]`。
- `throw` 路径输出 `后端进程清理：OK（端口 62430 已释放，无残留监听）[异常退出路径兜底]`，退出码 255 正确表达未捕获异常。
- 两轮正常 smoke 均输出 `后端进程清理：OK`，各清理 22 行测试数据。
- 最终 `netstat -ano -p TCP` 复核：60522、62430、61046、63392 及此前回归端口均无 `LISTENING`。

### 55.3 其他复验

- `php -l backend-interface-yii2.0.55/scripts/smoke.php`：PASS。
- `node tools/idempotency-core-tests.js`：**PASS=43 FAIL=0**。
- `node tools/sync-idempotency-core.js --check`：收银端 POS、顾客 H5、点餐宝、KDS 四份副本全部一致。
- `config/db.php` 已恢复为 `dbname=CashRegister`，SHA-256 为
  `47B46885C25C2811D7831D808B680055F6715699E365E07E706AFAEA0AFDDDFC`，文件无未提交差异。

### 55.4 里程碑状态

- C41-01 / C41-02 / C41-03 / C41-04：**全部关闭**。
- C40-01～C40-06：此前阻断项均已关闭。
- M2 / WP-02：**PASS**。
- 浏览器级并发回执测试仍按既有计划留到 M5 前补齐，不属于本轮 C41-03 或 M2 阻断项。
- 本轮未提交 Git、未 push、未进入 M3、未发布；下一步需用户明确授权后才能执行 M3 或提交发布流程。

---

## 56. 2026-10-27 M3 规划侧实施（WP-03 Planner / WP-04 Outbox Worker / WP-07 ESC-POS）

> 授权边界：仅 M3（WP-03/04/07），不进入 M4/M5；不修改 P1 规则迁移、旧 stall_id 解析层、生产数据；
> 只使用隔离库 cashregister_m2_20261027 开发验证；保持 M2 smoke 异常退出清理能力；不提交 Git、不 push。

### 56.1 新增文件（4 个 + 1 配置改动）

| 文件 | 内容 |
|---|---|
| `print/ReceiptJsonBuilder.php` | receipt_json 公共生成器（R-3.5 单一数据源）。M2 `TblgoodsPrinterTrait::buildReceiptJson()` 已改为委托本类（口径一份，schema 与 E_PAYLOAD_INVALID 硬校验零改动）。零外部依赖（无 Yii/PDO），web / console / smoke 三处可独立加载 |
| `print/PrintPlanner.php` | 目标解析与规划落库（PDO 直连，事务无关——调用方持锁开事务）。四层解析：①显式 stallId → ②stall_item_map 例外（exclude 剔除/add 追加）→ ③分类矩阵（stall_category_map）→ ④默认档口=本店启用中的网口打印机兜底（legacy kitchenFallbackTarget 同源，target_key=printer:<id>）。**P0 严禁读取 tbl_products.stall_id**（有专项反证断言）。份数矩阵读 tbl_stalls.copies 现有列（夹取 0~3，0=zero_copies 跳过），不引入 P1 规则列。P0 固定 split_mode=stall/set_menu_split=legacy → split_bucket='all'。跳过语义 §5.2：auto_print_off/stall_closed/no_printer/printer_disabled/area_filtered/zero_copies/no_target 全量落 plan_items（R-3.3）。plan_items + print_tasks + 事件 plan_status/plan_summary 同事务一次写全（R-3.3/R-3.4）。local 任务六字段齐写（R-3.6）：printer_id/local_name/route='local'/payload_format='receipt_json'/payload_version=1/target_agent_id（P0 无 bound_machine_code 列恒 ''）。无目标事件 plan_status='skipped' 不重试（R-3.7）。feed_lines/bound_machine_code 列存在性检测（P1 列，不存在用默认） |
| `print/PrintPlanConsumer.php` | 规划消费器。FOR UPDATE SKIP LOCKED 认领 pending 或 claimed+租约过期 → claimed+30s 租约 → 规划；失败 attempts+1 退避 10/30/90s（写 plan_lease_until 作为下次可重试时间，退避到期前不会被认领），3 次后 failed 终态留 plan_error；启动回收租约（claimed+过期 → pending，attempts 保留，退避未到期不动）；beat() upsert `_global_` 心跳行 |
| `console/controllers/PrintWorkerController.php` | `php yii print-worker/run --batch=20 --interval=2 --once`。启动先回收租约；每个循环都写 `_global_` 心跳（空批也写，C37-02）；stdout 单行 JSON 日志；认领异常退避续跑不退出；--once 跑一批即退 |
| `config/console.php` | controllerMap 注册 `print-worker`（controllerNamespace 保持 app\commands 不变） |
| `print/EscPosRenderer.php` | ESC/POS 渲染器（WP-07）。**只排版不取值**——输入必须是 ReceiptJsonBuilder 骨架，items/summary 一律来自骨架字段，禁止另起计价逻辑（R-3.5）。58mm=32 列/80mm=48 列；菜名/规格/金额任一不截断（缩进换行，T-10）；前台类菜名居左+金额居右、规格/加料/口味/SKU 缩进续行；后厨类 legacy 同版式（份数 x 菜名（规格））；feed_lines 由调用方传入（缺省 3，C25-15）；GB18030 编码；RAW 输出不伪造任何设备状态（T-21 status_unknown 口径） |

### 56.2 smoke 新增 G12 断言组（24 条，全绿）

| 组 | 覆盖 |
|---|---|
| ① 四层解析+一次写全 | 合成 make 事件（矩阵菜/例外菜/兜底菜/旧字段菜/显式停业菜五行）→ worker 一批 → planned、plan_summary={"planned":3,"skipped":2}、plan_items 5 行全量、stall:S1 net 任务 copies=2、stall:S4 local 任务六字段、printer 兜底任务；旧字段菜（tbl_products.stall_id 指向 USB 档口）仍落默认档口不落 stall:S4（P0 不读旧字段反证）；net 载荷 base64→ESC/POS（init/切刀指令+菜名完整）+ 走纸默认 3 行 |
| ② 幂等消费 | 二次 run 不重复认领/不新增任务 |
| ③ 租约回收 | claimed+过期租约 → 重新认领并 planned |
| ④ 退避与终态 | 损坏载荷事件三次失败：attempts=1→10s 退避 → attempts=2→30s 退避 → failed 终态（plan_error 留痕、租约清空） |
| ⑤ 空批心跳 | 无 pending 时 worker 空批运行 → `_global_` 行 max(last_beat_at) 前进（C37-02） |
| ⑥ 渲染探针 | 58/80mm 长菜名（25 字）+长规格（22 字）+金额 99.99 完整渲染（剥 ESC 序列与缩进后全文连续）+ 走纸 3 行 + 切刀；58mm 每行显示宽度 ≤32 列 |
| ⑦ Planner 探针 | loadFallback=启用中网口打印机兜底；printerDestination：USB 档口 → route=local+local_name |

### 56.3 验证结果

- 隔离库 smoke 连跑 **三轮 PASS=163 FAIL=0**（M2 的 139 条 + G12 新增 24 条），每轮自清测试数据，端口动态分配且每轮确认释放（60942/49304/52154/50910/55287 全部无 LISTENING）。
- `node tools/idempotency-core-tests.js` PASS=43；`node tools/spec-core-tests.js` PASS=68（M2 回归无影响）。
- 改动/新增 PHP 全部 `php -l` 通过；`php yii print-worker/run --once` 在隔离库可直接运行。
- 隔离库终态：tbl_print_events=0、tbl_print_plan_items=0、G12 fixtures（档口/打印机/矩阵行）=0、心跳行=0（自清）；tbl_print_tasks=78 为既有 legacy 基线（本轮零新增残留）。
- `config/db.php` 每轮临时切换后已还原，SHA-256 = `47B46885C25C2811D7831D808B680055F6715699E365E07E706AFAEA0AFDDDFC`。

### 56.4 冻结项与边界

- 冻结项零改动：db/migrations、db/schema.sql、docs/、CashRegister/PrintAgent.cs 均不在本轮改动清单（M2 业务文件的 M2 部分未动，TblgoodsPrinterTrait 仅 buildReceiptJson 方法体收敛为委托）。
- M2 smoke 异常退出清理能力保持：SMOKE_EXIT_AFTER_START=exit/throw 钩子与 cleanupBackend 未触碰，本轮三轮 smoke 均正常退出且无端口残留。
- 不提交 Git、不 push；生产数据库与生产环境未触碰。

### 56.5 实施口径备忘（codex 复验关注点）

1. **默认档口的 P0 口径**：P0 无默认档口列（属 P1），按用户实施指令与 legacy 行为实现为「本店启用中的网口打印机兜底（is_default 优先，target_key=printer:<id>）」——与 stallKitchenPrint 的 `__default` 兜底同源，行为零改动；兜底只补「未配置」，不补「被规则排除」（legacy 同源）。
2. **失败退避的存储**：tbl_print_events 无 plan_next_try_at 列，退避时间写 plan_lease_until（claimed + 未来租约 = 退避中，认领 SQL 天然不取）；启动回收只复位「租约已过」的行，退避中的行不受影响。
3. **行级无目标 skip**：整行无候选（无显式/无矩阵/无例外且无兜底）时落 `target_key='none'` + `split_bucket='line:<lineId>'`（保证 uk_item 唯一）；档口级 skip 已记录时不再补行（防双重计数，G12 断言 5 行整）。
4. **套餐主行**：productId<=0 的行（combo 主行，legacy 不出单）不入规划，不落 plan_items。
5. **feed_lines/target_agent_id**：P0 无该两列（P1 迁移），Planner 用 SHOW COLUMNS 检测存在性（静态缓存），缺省 feed_lines=3 / target_agent_id=''；P1 迁移应用后自动切换读列，代码无需再改。

### 56.6 状态

- WP-03 / WP-04 / WP-07：实施完成并附 smoke 证据，**待 codex 复验**。
- M3 验收门槛对照（codex §55 后续指令）：Planner 正确规划且不读旧档口字段（G12 ①/⑦ 反证断言）✓；Worker 并发不重复消费（SKIP LOCKED + ② ）✓；空批仍心跳（⑤）✓；ESC/POS 不截断且数据骨架与 receipt_json 同源（⑥ + R-3.5 单一数据源）✓；「被 C# 原样反序列化」属 M4 WP-08（R-8.6/R-8.7），本轮已保证 local 载荷为契约 §6.3 camelCase schemaVersion=1 结构。
- M4/M5 未进入；不提交、不推送、不发布。

---

## 57. 2026-10-27 M3 / WP-03+04+07 复验结论（Codex）

> 验收范围：§56 的 Planner、Outbox worker/心跳、ESC/POS 渲染，以及正式 CLI 参数、完整 smoke、真实双 worker 并发。仅临时把 `config/db.php` 指向隔离库，完成后已恢复；未修改业务代码，未提交 Git、未 push，未操作生产数据库或生产环境。

### 57.1 结论

**M3 规划侧：PASS。**

- WP-03 Planner：**PASS**。
- WP-04 Outbox worker + 心跳：**PASS**。
- WP-07 ESC/POS 渲染器：**PASS**。

### 57.2 代码核验

| 项 | 结论 | 证据 |
|---|---|---|
| 目标解析 | PASS | `PrintPlanner` 按显式 stallId → `stall_item_map` → 分类矩阵 → 网口打印机兜底；源码没有读取 `tbl_products.stall_id`。G12 用旧字段反证确认不依赖该层。 |
| 一次规划一次写全 | PASS | `planEvent()` 在 Consumer 持有的事务内写 `tbl_print_plan_items`、`tbl_print_tasks` 并回写事件状态；异常由 Consumer 整体回滚。 |
| 无目标审计 | PASS | 无候选目标落 `target_key=none` / `split_bucket=line:<id>`；计划事件可为 `skipped`，不进入重试。 |
| local 任务字段 | PASS | `printer_id`、`local_name`、`route=local`、`payload_format=receipt_json`、`payload_version=1`、`target_agent_id` 均落库；P0 未绑定机器时 target_agent_id 为空。 |
| Outbox 认领 | PASS | `FOR UPDATE SKIP LOCKED`、claimed + 30s 租约、过期租约回收、attempts+1 与退避/终态均有实现和 smoke 证据。 |
| 心跳 | PASS | 每个循环调用 `beat()`，空批仍刷新 `_global_` 心跳；`processed_total` 累加。 |
| ESC/POS 同源 | PASS | Planner 先以 `ReceiptJsonBuilder` 生成骨架；net 路由再将该骨架交给 `EscPosRenderer`，渲染器只排版，不重算价格。 |
| 纸宽与走纸 | PASS | 58mm=32 列、80mm=48 列；长菜名/规格/金额折行不截断；`feed_lines` 默认 3，存在 P1 列时可读取配置。 |
| RAW 状态语义 | PASS | 渲染器只生成 ESC/POS 字节，不伪造 `paper_out` / `cover_open`；RAW 状态归属后续投递层。 |

### 57.3 实际测试

1. 契约 CLI 参数：

```powershell
php yii print-worker/run --batch=20 --interval=2 --once
```

结果：退出码 `0`，0.4 秒返回，stdout 为单行 JSON。

2. 隔离库 `cashregister_m2_20261027` 全量 smoke 两轮：

| 轮次 | 动态端口 | proc/listener PID | 结果 | 退出码 | 端口残留 |
|---|---|---|---:|---:|---|
| 1 | 61788 | 22780 / 22780 | PASS=163 FAIL=0 | 0 | 无 LISTENING |
| 2 | 53045 | 1756 / 1756 | PASS=163 FAIL=0 | 0 | 无 LISTENING |

两轮各清理 22 行业务测试数据，M2 的 139 条与 G12 的 24 条全部通过。

3. 真实双 worker 并发补测（没有被“顺序二次 run”代替）：

- 自造 80 个 pending make 事件及临时网口打印机。
- 同时启动两个 `print-worker --batch=100 --once` 进程。
- Worker 1：claimed=80，planned=80；Worker 2：claimed=0。
- 最终结果：events=80、planned_events=80、failed_events=0、tasks=80、plan_planned=80、distinct_task_event=80。
- 证明 `SKIP LOCKED + 租约` 下同一事件没有被两个 worker 重复规划或重复建任务。
- 临时打印机、事件、任务、规划台账、心跳和测试脚本均已清理，隔离库无 `SHC%` 测试残留。

4. 静态与既有回归：

- 新增/修改 PHP 文件 `php -l` 全部通过。
- `node tools/idempotency-core-tests.js`：PASS=43 FAIL=0。
- `node tools/spec-core-tests.js`：PASS=68 FAIL=0。
- `config/db.php` 已恢复为 `dbname=CashRegister`，SHA-256 为
  `47B46885C25C2811D7831D808B680055F6715699E365E07E706AFAEA0AFDDDFC`。
- 61788、53045 无 `LISTENING`。

### 57.4 生产部署前加固建议（不阻塞 M3）

以下两项不影响本轮规划算法与测试结论，但应在进入生产部署前关闭：

1. **Worker 应显式取主库连接**：`PrintWorkerController` 当前使用
   `Yii::$app->db->getSlavePDO() ?: getPDO()`。当前配置没有从库时会回退主库，但以后启用读写分离时，worker 的认领、心跳和规划回写可能落到只读从库。应将 worker 固定为
   `Yii::$app->db->getPDO()` / `useMaster()`，明确其写库身份。
2. **补 SIGTERM 优雅停机**：契约要求收到 SIGTERM 后停止取新批、完成当前批再退出。当前常驻循环没有显式信号处理；崩溃可由 30s 租约恢复，不会丢事件，但部署层仍需补该停机语义与测试。

### 57.5 里程碑状态

- M1：PASS。
- M2 / WP-02：PASS。
- **M3 / WP-03+04+07：PASS。**
- M4 / WP-05+06+08：未开始；需用户另行授权。
- 本轮未提交、未推送、未发布，生产数据库与生产环境未触碰。

---

## 58. 2026-10-27 M3 收尾：§57.4 两项生产部署前加固（主库 PDO / SIGTERM 优雅停机）

> 范围：仅 `console/controllers/PrintWorkerController.php`（连接获取 + 停机语义）与两个新增测试脚本。
> 不重构 M3 业务逻辑；不进入 M4；未提交 Git、未 push；生产数据库与生产环境未触碰；只在隔离库
> `cashregister_m2_20261027` 验证（`config/db.php` 临时切换，跑完还原，SHA-256 与基线一致）。

### 58.1 加固 1：worker 固定主库 PDO（§57.4-1）—— 已完成

- `PrintWorkerController::actionRun()` 连接获取改为 **`Yii::$app->db->getMasterPdo()`**（显式主库）。
  Planner / Consumer / 心跳全部以该 `$pdo` 注入，认领（FOR UPDATE SKIP LOCKED）、规划回写、
  心跳因此固定写主库，将来启用读写分离也绝不落只读从库。
- **API 事实澄清（重要）**：本版本 Yii2 `Connection` 只有 `getMasterPdo()` / `getSlavePdo()`
  （驼峰），不存在 `getPDO()`。原实现 `getSlavePDO() ?: getPDO()` 依赖两点才侥幸正确：
  ① PHP 方法名大小写不敏感，`getSlavePDO` 实际解析到 `getSlavePdo`；② `?:` 短路使
  `getPDO()` 分支从未执行（否则直接 UnknownMethodException）。启用读写分离后原路径会静默
  落从库——正是 §57.4-1 要消除的隐患，现已消除。
- 运行时证明（`scripts/test_worker_master_pdo.php`）：给 db 组件临时挂上从库配置后断言
  `getMasterPdo() !== getSlavePdo()`（两路径指向不同 PDO 实例）且 worker 表达式与主库同源，
  同时证明旧路径 `getSlavePdo() !== getMasterPdo()`（隐患成立性）。**verdict=PASS**。
  纯连接对象断言，不落业务表。

### 58.2 加固 2：SIGTERM 优雅停机（§57.4-2）—— 已完成

`PrintWorkerController` 新增：

1. **pcntl 可用（Linux 容器）**：`pcntl_async_signals(true)` + 注册 SIGTERM/SIGINT 处理器 →
   置位停机标志（`requestStop('signal')`），并向 STDERR 输出 `stop_signal_received`（编排层可
   确认信号已被接受）。收到信号后：**不再领取新批，当前批完成（含心跳与 JSON 日志）后退出**，
   退出码 0，末尾输出 `worker_stop` 汇总行（reason/batches/total_claimed/pcntl）。
2. **Windows / 无 pcntl 环境**：无法在进程内捕获 SIGTERM（PHP Windows 不支持 pcntl，平台限制
   见 §58.4），提供环境钩子 **`PRINT_WORKER_STOP_AFTER_BATCH=<n>`**——第 n 批结束后触发与
   信号处理器**完全相同**的 `requestStop('stop_after_batch')` 代码路径，可自动化验证。
3. **间隔睡眠可中断**：常驻循环的 `sleep(interval)` 拆成 1s 片，逐片 `pcntl_signal_dispatch()`
   并检查停机标志，避免整段 sleep 拖慢停机响应。
4. `--once` 模式行为不变（跑一批即退），同样输出 `worker_stop`（reason=once）便于日志归一。
5. 强杀兜底不变：进程被 SIGKILL / 崩溃时，claimed 事件的 30s 租约到期由下一 worker
   `recoverExpiredLeases()` 回收，不丢事件（契约 §4.1.3，M3 已验证）。

### 58.3 可验证测试（新增两个回归资产，node/php 直跑、自建自清）

| 脚本 | 验证点 | 结果 |
|---|---|---|
| `scripts/test_worker_master_pdo.php` | §58.1 五项连接断言（模拟读写分离） | PASS（exit 0） |
| `scripts/test_worker_graceful_stop.php` | 造 1 打印机 + 1 档口 + 3 个 pending make 事件 → `PRINT_WORKER_STOP_AFTER_BATCH=1` 常驻启动（interval=8s）→ 断言：批次 1 **完整规划 3 事件**（claimed=3 planned=3）、`worker_stop reason=stop_after_batch batches=1 total_claimed=3`、exit 0、**耗时 0.4s（未进入第二次睡眠，< 8s）**、落库终态 planned=3/tasks=3/claimed=0 | PASS（连跑两轮一致） |

- 两脚本均自建自清（含心跳行：按「现有集合 − 既有快照」只删本次新增），连跑后隔离库
  GS 测试残留为 0。
- 平台差异如实申报：本机（Windows）无法注入真实 SIGTERM，钩子与 pcntl 路径共享同一
  `requestStop()` 实现（代码级同源）；真实信号行为需在 Linux 容器联调时复核（§58.4）。

### 58.4 平台限制说明（如实申报）

1. **Windows 无 pcntl**：PHP 官方不提供 Windows 版 pcntl 扩展，SIGTERM/SIGINT 无法在进程内
   捕获。生产部署目标是 Linux 容器（pcntl 可用，处理器已注册并经语法/路径验证）；Windows
   开发机用 `PRINT_WORKER_STOP_AFTER_BATCH` 钩子走同一停机代码路径。Windows 下若被强停，
   语义等同崩溃，由 30s 租约回收兜底，不丢事件。
2. **本机 PHP 构建特例（实测发现，供 codex 参考）**：本机 PHP 8.3.33（Windows NTS x64）实测
   **`exit()` 会跳过 `finally`**（正常结束 / return / 未捕获异常三种路径 finally 均正常执行，
   仅 exit 不执行）。故 `test_worker_graceful_stop.php` 将结果输出与 `exit()` 置于 finally
   之后；`scripts/smoke.php` 的 finally 清理不依赖 try 内 exit（exit 在脚本末尾、finally 块外），
   不受影响。生产 `print/`、`console/` 代码不使用 finally 管理资源（事务回滚走 catch），
   无同类风险。
3. 真实 SIGTERM 的端到端验证（Linux 容器内 `kill -TERM` → 观察 worker_stop）列入部署检查单
   （M5 发布前的分级发布清单），本机无法覆盖，属环境限制而非代码缺口。

### 58.5 回归与验证结果

| 项 | 结果 |
|---|---|
| `php -l`（controller + 2 测试脚本 + smoke.php） | 全部通过 |
| `scripts/test_worker_master_pdo.php` | PASS（五项断言） |
| `scripts/test_worker_graceful_stop.php` | PASS ×2（0.4s / 自清 0 残留） |
| `php yii print-worker/run --once --batch=20`（隔离库） | exit 0、1s 返回、单行 JSON + `worker_stop reason=once` |
| 常驻钩子模式（2 批后停） | 2 批 JSON + `worker_stop reason=stop_after_batch`、exit 0、自行返回 |
| 全量 smoke ×2（隔离库，动态端口 49300 / 57520） | **PASS=163 FAIL=0** ×2（M2 139 + G12 24），每轮自清 22 行，端口均报「已释放，无残留监听」，`netstat` 复核无 LISTENING |
| `node tools/idempotency-core-tests.js` | PASS=43 FAIL=0 |
| `node tools/spec-core-tests.js` | PASS=68 FAIL=0 |
| 隔离库终态 | events=0、plan_items=0、心跳=0、GS 残留=0；tasks=78 全部为 `legacy%` M2 基线（非本轮残留） |
| `config/db.php` | 已还原，SHA-256 = `47B46885C25C2811D7831D808B680055F6715699E365E07E706AFAEA0AFDDDFC` |
| 动态端口 | 49300 / 57520 无 LISTENING 残留 |

### 58.6 工作区与边界

- 本轮改动：`console/controllers/PrintWorkerController.php`（唯一业务文件）；新增
  `scripts/test_worker_master_pdo.php`、`scripts/test_worker_graceful_stop.php`。
  M3 交付物（print/ 四类、Planner/Consumer/Renderer 逻辑、smoke G12）零改动；
  冻结项（db/migrations、db/schema.sql、docs、PrintAgent.cs）零改动。
- 未提交 Git、未 push；生产数据库与生产环境未触碰。

### 58.7 状态

- §57.4-1（主库 PDO）：**已关闭**，附运行时证明。
- §57.4-2（SIGTERM 优雅停机）：**已关闭**（Windows 钩子可验证；Linux 真实信号留部署检查单，
  见 §58.4-3 平台限制）。
- M3 / WP-03+04+07：维持 §57 的 PASS；M4 / WP-05+06+08 未开始，需用户另行授权。
- 本章节待 codex 复验。

---

## 59. 2026-10-27 §58 生产加固复验结论（Codex）

> 验收范围：§58 的主库 PDO 与 SIGTERM 优雅停机。使用隔离库
> `cashregister_m2_20261027` 运行现有测试，并额外构造“进入首批前已收到停机请求”控制用例。
> 测试后已恢复 `config/db.php`；未修改业务代码，未提交 Git、未 push，未操作生产环境。

### 59.1 总结论

- §57.4-1 主库 PDO：**PASS，关闭**。
- §57.4-2 SIGTERM 优雅停机：**FAIL，仍未关闭**。
- M3 / WP-03+04+07：维持 §57 的 **PASS**。
- M4 / WP-05+06+08：仍未开始。

### 59.2 主库 PDO 复验

`PrintWorkerController::actionRun()` 已使用：

```php
$pdo = Yii::$app->db->getMasterPdo();
```

隔离库运行 `scripts/test_worker_master_pdo.php` 通过：

- `master_is_pdo=true`
- `slave_is_pdo=true`
- `master_ne_slave=true`
- `worker_expr_is_master=true`
- `old_path_would_hit_slave=true`
- `verdict=PASS`，退出码 0。

结论：Planner、Consumer、心跳均从该主库 PDO 注入，启用读写分离后不会再落到只读从库。

### 59.3 优雅停机阻断项

| 编号 | 严重度 | 问题 | 证据 | 修复要求 |
|---|---|---|---|---|
| C43-01 | 高 | 停机标志在“开始领取下一批”之前没有检查。信号若在批次间隔等待期间到达，worker 仍会进入下一轮，先领取并规划一批，之后才退出 | `PrintWorkerController.php:113` 无条件执行 `$batchNo++`，`:116` 立即 `runBatch()`；`:145` 到批处理结束后才检查 `stopRequested`。信号在 sleep 期间到达时，内层等待循环因标志退出，但外层 `do...while(true)` 不会在顶部停止 | 每轮在 `$batchNo++` / `runBatch()` 之前检查并消化停机标志；存在停机请求时直接结束循环，批次数保持当前已完成批数。补充“批次前/批间等待中收到停机请求时不领取下一批”的回归 |

控制测试复现：

1. 在隔离库造 1 个 pending make 事件及 1 台临时网口打印机。
2. 在调用 `actionRun()` 之前执行
   `PrintWorkerController::requestStop('signal')`，模拟进入循环前已收到 SIGTERM。
3. 实际运行结果：

```text
batch=1, claimed=1, planned=1
worker_stop reason=signal batches=1 total_claimed=1
event_status_after_prestop=planned
tasks_after_prestop=1
```

4. 正确语义应为：停机请求已存在 → 不领取新批，事件保持 `pending`、任务数为 0、`batches=0`。

现有 `scripts/test_worker_graceful_stop.php` 的 `PRINT_WORKER_STOP_AFTER_BATCH=1` 用例是在首批已经完成后触发停机并立即 `break`，因此覆盖不到“等待期间收到信号，下一轮顶部未检查”的窗口；该测试 PASS 不能证明 C43-01 已关闭。

### 59.4 必须补的回归

1. **进入首批前已停机**：预先置位 `requestStop('signal')`；断言无批次领取、事件保持 pending、无任务、`worker_stop batches=0`、退出码 0。
2. **批次间隔等待中停机**：模拟第一批完成后、sleep 期间收到信号；断言等待被打断后不再领取第二批，总批次数仍为 1。
3. 保留现有“当前批完整执行完再退出”用例，两个语义必须同时成立：
   - 信号发生在批内：完成当前批再退出；
   - 信号发生在批间/下一批前：不得再领取新批。
4. Linux 容器可用 `kill -TERM` 做真实信号联调；Windows 环境可增加与信号处理器同源的测试钩子，但必须覆盖“批前检查”，不能只覆盖“批后停机”。

### 59.5 测试清理与边界

- 复验主库 PDO 测试：PASS，退出码 0。
- 复验现有优雅停机测试：PASS，0.5 秒完成，当前批 3/3 全处理后退出。
- 补充的停机前控制测试稳定复现 FAIL；临时事件、任务、规划台账、打印机与心跳均已清理。
- `config/db.php` 已恢复为 `dbname=CashRegister`，SHA-256 为
  `47B46885C25C2811D7831D808B680055F6715699E365E07E706AFAEA0AFDDDFC`。
- 隔离库 `PS%` 测试残留：events=0、tasks=0、plan_items=0、printers=0、近期心跳=0。

### 59.6 状态

- §57.4-1：**关闭**。
- §57.4-2 / C43-01：**保持打开**，等待补充批前停机检查与回归。
- M3 总体维持 **PASS**，因为该缺口属于常驻进程生产加固，不改变 §57 已验证的规划算法结论。
- M4 未开始；不提交、不推送、不发布。

---

## 60. 2026-10-27 C43-01 修复（§59.4：优雅停机补「批前检查」与三场景回归）

> 改动范围：`console/controllers/PrintWorkerController.php`（停机检查时机）+
> `scripts/test_worker_graceful_stop.php`（扩为三场景）。不重构 M3 业务逻辑；不进入 M4；
> 未提交 Git、未 push；生产数据库与生产环境未触碰；只在隔离库验证，`config/db.php`
> 已还原（SHA-256 与基线一致）。

### 60.1 C43-01 根因与修复

- **根因**（codex §59.3 判断正确）：停机标志只在「当前批完成后」检查，`do...while(true)`
  顶部无条件 `$batchNo++` + `runBatch()`。信号若在①进入循环前（§59.3 复现场景）或
  ②批次间隔 sleep 期间到达，外层循环仍会领取并处理一整批后才退出。
- **修复**：循环顶部（`$batchNo++` / `runBatch()` 之前）增加权威关卡——先
  `pcntl_signal_dispatch()` 消化 sleep/批处理期间到达的信号，再检查 `stopRequested`，
  已置位直接 `break`。此时 `batches` 保持已完成批数、`total_claimed` 不增长、事件不领取。
- **两种语义并存**（§59.4-3）：
  - ① 信号在**批内**到达 → 完成当前批（已认领事件照常规划+心跳+日志）再退出；
  - ② 信号在**批前/批间**到达 → 不再领取新批，事件保持 `pending`、`tasks=0`。
- 循环末尾原有的批后检查保留为快速路径（提前 break 免去一次睡眠），但权威关卡在批前。

### 60.2 测试钩子（与信号处理器代码级同源，仅回归用，生产不设置）

| 钩子 | 模拟场景 | 触发点 |
|---|---|---|
| `PRINT_WORKER_PRESTOP=1` | §59.3 复现场景：进入循环前已收到信号 | 信号注册后、循环前 `requestStop('signal')` |
| `PRINT_WORKER_SIGNAL_DURING_SLEEP=<n>` | §59.4-2：第 n 批的间隔睡眠期间信号到达 | 第 n 批 sleep 第一片后 `requestStop('signal')` |
| `PRINT_WORKER_STOP_AFTER_BATCH=<n>` | 信号在批完成后到达（§58 原用例） | 第 n 批完成后 `requestStop('stop_after_batch')` |

Windows 无 pcntl 无法注入真实 SIGTERM（平台限制 §58.4-1 不变）；三钩子与 pcntl 处理器
共用同一 `requestStop()` 实现，且按 §59.4-4 覆盖了「批前检查」，不只覆盖「批后停机」。

### 60.3 三场景回归（scripts/test_worker_graceful_stop.php，隔离库自建自清）

| 场景 | 断言 | 结果 |
|---|---|---|
| A `batch_then_stop`（3 事件，批内停机，保留） | batches=1、claimed=3、planned=3、tasks=3、事件全 planned、worker_stop `stop_after_batch`、exit 0、0.4s | **PASS** |
| B `prestop_no_batch`（1 事件，首批前已停机，§59.4-1） | **batches=0、total_claimed=0、事件保持 pending、tasks=0**、worker_stop `reason=signal batches=0`、exit 0 | **PASS** |
| C `stop_during_interval`（1 事件，间隔睡眠中停机，§59.4-2） | 第 1 批正常处理（batches=1、claimed=1、planned=1、tasks=1、事件 planned）、**等待被打断（1.4s < interval=8s）、不再领取第二批**、worker_stop `reason=signal batches=1`、exit 0 | **PASS** |

- 连跑两轮 TOTAL=PASS（结果一致）；每场景自建自清（打印机/档口/事件/任务/plan_items/心跳新增行），
  跑完隔离库无 GS 测试残留。
- §59.4-3 的两个语义同时成立：A/C 证明「批内/当前批完成」语义，B/C 证明「批前/批间不再领取」语义。

### 60.4 其余回归与验证

| 项 | 结果 |
|---|---|
| `php -l`（controller + 测试脚本） | 通过 |
| `scripts/test_worker_master_pdo.php`（§57.4-1 回归） | PASS（五项断言） |
| `php yii print-worker/run --once --batch=20`（隔离库） | exit 0、`worker_stop reason=once batches=1`（空批心跳属契约 C37-02 正常行为；冒烟产生的心跳行已清理） |
| 全量 smoke ×2（动态端口 62257 / 49685） | **PASS=163 FAIL=0** ×2，每轮自清 22 行，端口均报「已释放，无残留监听」，`netstat` 复核无 LISTENING |
| `node tools/idempotency-core-tests.js` | PASS=43 FAIL=0 |
| `node tools/spec-core-tests.js` | PASS=68 FAIL=0 |
| 隔离库终态 | events=0、plan_items=0、心跳=0、GS 残留=0；tasks=78 全为 `legacy%` M2 基线 |
| `config/db.php` | 已还原，SHA-256 = `47B46885C25C2811D7831D808B680055F6715699E365E07E706AFAEA0AFDDDFC` |

### 60.5 边界与状态

- 本轮改动：`PrintWorkerController.php` 的 `actionRun()` 循环结构（批前停机检查 + 两个回归
  钩子）；`test_worker_graceful_stop.php` 扩为三场景并修正自身统计 bug（事件状态跨事件累加）。
  M3 交付物（Planner/Consumer/Renderer、smoke G12）零改动；冻结项零改动。
- C43-01：修复完成并附三场景回归证据，**待 codex 复验**。
- M3 / WP-03+04+07：维持 §57/§59 的 PASS；M4 / WP-05+06+08 未开始，需用户另行授权。
- 未提交 Git、未 push；生产数据库与生产环境未触碰。

---

## 61. 2026-10-27 C43-01 §60 复验结论（Codex）

> 验收范围：`PrintWorkerController` 批前停机检查，以及批内停机、批前停机、批间等待停机
> 三种语义。使用隔离库运行测试；完成后已恢复 `config/db.php`，未修改业务代码，
> 未提交 Git、未 push，未操作生产环境。

### 61.1 结论

**C43-01：PASS，关闭。**

**M3 / WP-03+04+07：维持 §57/§59 的 PASS。**

**M4 / WP-05+06+08：未开始。**

### 61.2 代码核验

- `actionRun()` 每轮都在 `$batchNo++` 和 `runBatch()` 之前执行
  `pcntl_signal_dispatch()` 并检查 `stopRequested`；已停机则直接跳出循环。
- 信号在批内到达时，不中断已经认领的事件；当前批完成心跳与日志后退出。
- 信号在批前或间隔等待期间到达时，不再领取下一批。
- Worker 仍固定使用 `getMasterPdo()` 获取写库连接。
- 三个测试钩子都调用同一个 `requestStop()`，没有另写一套停机状态机。

### 61.3 三场景实测

`scripts/test_worker_graceful_stop.php` 连续运行两轮，均
`total_verdict=PASS, scenarios=3`、退出码 0：

| 场景 | 实测 | 结果 |
|---|---|---|
| A 批内停机 | 3 事件全部处理；batches=1、claimed=3、planned=3、tasks=3、exit 0 | PASS |
| B 首批前已停机 | batches=0、claimed=0、tasks=0、事件保持 pending、worker_stop reason=signal | PASS |
| C 批间等待停机 | 第一批 1/1 完成；1.3 秒中断等待，未领取第二批；batches=1、tasks=1、exit 0 | PASS |

该结果覆盖并关闭了 §59.3 的两个缺口：

- 批前已停机时不再领取首批；
- 批间等待时收到停机后不再进入下一批。

### 61.4 回归结果

- `scripts/test_worker_master_pdo.php`：PASS（五项断言，退出码 0）。
- `php yii print-worker/run --once --batch=20`：退出码 0，0.3 秒返回，
  `worker_stop reason=once batches=1`。
- 隔离库全量 smoke 两轮：
  - 端口 50707：PASS=163 FAIL=0，28.2 秒，退出码 0；
  - 端口 50840：PASS=163 FAIL=0，29.2 秒，退出码 0。
- 两轮后端 PID 与监听 PID 均一致，端口均确认无 `LISTENING`。
- `PrintWorkerController`、两个 worker 测试脚本 `php -l` 全部通过。
- `config/db.php` 已恢复为 `dbname=CashRegister`，SHA-256 为
  `47B46885C25C2811D7831D808B680055F6715699E365E07E706AFAEA0AFDDDFC`。
- 隔离库 `GS%` 事件/任务残留为 0；复验 CLI 产生的临时心跳行已清理。

### 61.5 剩余部署检查

Windows 当前环境没有 pcntl，无法注入真实 `kill -TERM`；三场景钩子与 Linux
`pcntl_signal` 处理器调用同一个 `requestStop()` 路径，代码级停机语义已通过。
仍应在 Linux 容器部署前补一次真实 `kill -TERM` 联调，作为部署检查项，
不属于本轮 C43-01 阻断。

### 61.6 状态

- C43-01：**关闭**。
- M1：PASS。
- M2 / WP-02：PASS。
- M3 / WP-03+04+07：PASS（§57/§59/§61 一致）。
- M4 / WP-05+06+08：未开始，等待用户明确授权。
- 本轮未提交、未推送、未发布。
