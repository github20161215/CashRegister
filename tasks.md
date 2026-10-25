# 立收富餐饮收银系统：AI 协作与开发任务说明

- 更新时间：2026-10-25
- 当前客户端发布版本：`2026.10.25.14`
- 当前 Git 分支：`main`
- Git 远端：`github`
- 最新验收状态：**代码级验收通过。菜品级库存并发与跨规格组归属校验均已修复，迁移、88 项后端冒烟、63 项共享算法测试及三端构建全部通过**，详见第 20 节
- 最新发布状态：**2026-10-25 已发布生产更新清单 `2026.10.25.14`；22 个升级包和四个 H5 入口已上线**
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
