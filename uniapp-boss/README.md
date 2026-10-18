# 立收富 - 老板助手H5

老板端经营管理系统：手机号登录 → 门店管理 → 经营数据随时看。

## 技术栈
- UniApp + Vue3 + Vite
- H5 平台
- 后端：与收银端共用同一套 Yii2（`backend-interface-yii2.0.55`，端口 8081）

## 页面清单
| 页面 | 路径 | 说明 |
|------|------|------|
| 登录 | /pages/common/login/login | 手机号+密码（默认）/ 手机号+验证码，Tab 切换 |
| 门店管理 | /pages/boss/store/store | 登录后首页：门店信息卡 + 分组管理入口 + 本店数据 |
| 门店列表 | /pages/boss/shops/shops | 「门店管理」入口进入：全部门店分页列表 + 营业状态 + 生成绑定码 |
| 操作日志 | /pages/boss/logs/logs | 「操作日志查询」入口进入：按员工角色筛选 + 关键词 + 分页 |
| 经营总览 | /pages/boss/dashboard/dashboard | 今日营业额、支付方式、快捷入口 |
| 订单管理 | /pages/boss/orders/orders | 订单列表、状态筛选、详情 |
| 营业报表 | /pages/boss/reports/reports | 营业额趋势、支付占比、销量排行 |
| 会员管理 | /pages/boss/members/members | 会员列表、搜索、新增 |
| 菜品管理 | /pages/boss/goods/goods | 菜品列表、上下架、编辑、新增 |

## 登录说明
- 只放行 **店长 / 管理员 / 老板** 角色（`tbl_cashiers.role`），收银员手机号无法登录。
- 密码登录与收银端同一套「连续输错 5 次锁 15 分钟」规则。
- 验证码登录：6 位码，5 分钟有效、一次性、同号 60 秒限发一次、连错 5 次作废。
  **当前未接短信网关**，后端把验证码放在响应 `devCode` 里回显在页面上，接入网关后删掉该字段即可。
- 登录成功签发 token（存 `tbl_cashiers.token`，7 天有效，重新登录顶掉旧令牌），
  后续请求通过 `Authorization: Bearer <token>` 鉴权，失效自动回登录页。
- 登录后进入「门店管理」，**不提供切换门店**：数据归属按账号的 `shop_code` 决定。

## 老板端接口（Yii2 路由）
| 接口 | 说明 |
|------|------|
| `r=tblgoods/boss-login` | 手机号 + 密码登录 |
| `r=tblgoods/sms-send` | 发送验证码 |
| `r=tblgoods/sms-login` | 手机号 + 验证码登录 |
| `r=tblgoods/boss-shop-info` | 门店管理页数据（需 token） |
| `r=tblgoods/boss-shop-list` | 门店列表，分页（page/pageSize，默认每页 10，需 token） |
| `r=tblgoods/boss-bind-code` | 为指定门店生成 8 位绑定码（需 token，生成时作废该店旧「待使用」码） |
| `r=tblgoods/boss-oplog-list` | 操作日志查询：角色/工号/关键词筛选 + 分页（需 token） |
| `r=tblgoods/boss-account-list` | 老板账号列表（仅 scope=all 可用，列出 pos_visible=0 角色的账号） |
| `r=tblgoods/boss-account-save` | 老板账号新增/编辑（资料、密码；phone 留空 = 不改手机号；仅 scope=all） |
| `r=tblgoods/boss-account-toggle` | 老板账号启用/停用（停用即作废令牌；不能停用自己；仅 scope=all） |
| `r=tblgoods/boss-logout` | 退出登录（作废令牌） |

统一返回 `{code, message, data}`：200 成功、401 未登录、400 参数/业务错误、423 账号锁定、429 限流。

## 运行
```bash
npm install --registry=https://registry.npmmirror.com
npm run dev:h5     # 开发，默认 5174 端口
npm run build:h5   # 产物在 dist/build/h5
```

## API配置
后端地址**运行时自动探测**，无需手工配置（`src/api/request.js` 的 `apiBase()`）：
- 页面与后端同域（80 / 8081 端口）→ 直接用当前来源；
- 页面在其它端口（如 vite dev 5174、静态服务器）→ 取「当前主机名 + 8081」。

这样用 `localhost`、局域网 IP 还是域名打开，都会连到同一台后端；真机上不会再误连设备自己的 8081。
如需强制指定，可在本地存储写入 `app_config` 的 `api_base`（指向 localhost / 127.0.0.1 的旧值会被自动忽略并清除）。
后端已对该控制器统一放行 CORS（`TblgoodsController::beforeAction`）。

## 已知待办
- 门店管理页其余入口（桌台/结账方式/加料/优惠活动/菜品/员工等）目前只做展示与占位，点击提示「开发中」；「门店管理」入口已接入门店列表页。
- tabBar 图标 `static/tab/*.png` 尚未提供（H5 下显示文字不受影响）。
- 短信网关未接入。

## 门店列表页说明（2026-09-30）
- 入口：门店管理页「门店与桌台」分组的**第一项「门店管理」**（桌台管理上方），右侧显示「N 家 · M 家营业中」。
- 列表：全部门店（`tbl_sys_shop_info`），每页 10 家分页；顶部汇总条展示门店总数/营业中/待启用/收银设备数。
- 营业状态：门店有「正常」状态的收银设备（`tbl_device_binds`）即「营业中」，否则「待启用」。
- 点击门店卡弹出详情（编号/业态/地址/营业时间/电话/设备/桌台/员工/会员/最近绑定时间）。
- 每张卡右下角「绑定码」按钮 → 调 `boss-bind-code` 生成 8 位码，弹窗展示大号码 + 复制 + 剩余有效期倒计时（默认 10 分钟、一次性）。
- 截图见 `docs/门店列表-*.png`、`docs/门店管理页-新入口.png`。

## 操作日志页说明（2026-09-30）
- 入口：门店管理页顶部，门店信息卡正下方的「操作日志查询」入口条（紫色历史图标）。
- 数据范围：登录账号所在门店的员工操作记录（含这些员工操作其它门店时的留痕）+ 无工号的系统日志（仅「全部」视图）。
- 角色筛选：日志表不存角色，后端按工号回查 `tbl_cashiers.role` 做映射（规避跨表 JOIN 字符集排序冲突）；
  页签显示各角色条数，支持「全部 / 店长 / 收银员 / 系统 / …」。
- 汇总条：记录总数 / 今日操作 / 重要记录（level 非空）/ 涉及员工数。
- 日志卡片：操作人 + 角色标签 + 时间（今天显示时分秒）、操作类型 + 重要/敏感标签、详情、目标与来源设备。
- 分页：每页 10 条，页码器与门店列表页一致；支持下拉刷新。
- 截图见 `docs/操作日志-*.png`、`docs/门店管理页-日志查询入口.png`。

## 老板账号管理页说明（2026-10-01）
- 入口：门店管理页「操作日志查询」正下方的「老板账号管理」入口（蓝色用户图标），**仅 scope=all（老板）登录时显示**。
- 背景：`tbl_roles.pos_visible=0` 的角色账号只在老板助手出现，收银端员工列表/角色管理/员工创建均不可见（见收银端 README）。
- 能力：新增账号（姓名 + 手机号 + 初始密码，工号自动 GX 递增，归属登录人所在门店）、编辑资料、重置密码、启用/停用（停用作废令牌，不能停用当前登录账号）。
- 手机号在 `tbl_cashiers` 全局唯一（老板端登录按手机号全局查找）；编辑时手机号留空表示不修改。
- 页面：`pages/boss/accounts/accounts`；截图见 `docs/老板账号管理-*.png`、`docs/门店管理页-老板账号入口.png`。

## 演示数据
为验证分页效果，向 `tbl_sys_shop_info` 插入了 11 家演示门店（SH-1011~SH-1022，共 13 家），
均带有 `shop_intro='演示数据'` 标记，不需要时一键清理：
```sql
DELETE FROM tbl_sys_shop_info WHERE shop_intro = '演示数据';
```

## 桌台点餐页说明（2026-10-01）
- 入口：门店管理页「门店与桌台」分组 →「桌台管理」（原"页面开发中"占位已接入）。
- 页面：`pages/boss/tables/tables`；顶栏四状态计数（空闲/用餐/预订/待清），操作栏
  「添加桌台 / 并台 / 换台 / 新增预订」，区域页签（全部+各区域）+ 状态图例，双列卡片网格。
- 卡片：用餐中（蓝边、上菜进度条、金额+用餐时长）；空闲（灰、可开台）；已预订（橙底、
  预订金已付/未付、预订人+剩余时间）；待清台（红边、金额+刚结账）。
- 交互：点空闲卡 → 开台（人数弹层，创建"进行中"订单）/ 新增预订；点待清台 → 确认清台；
  点已预订 → 取消预订；点用餐中 → 选换台/并台；顶部按钮进入多步选择模式（源桌→目标桌，不可选桌置灰）。
- 涉及接口：boss-table-list / boss-table-save / boss-table-open / boss-table-clean /
  boss-table-reserve / boss-table-move / boss-table-merge；表：tbl_tables、tbl_orders、tbl_op_logs。
- 演示数据：SH-1027 共 20 桌（大厅 A01-A10 / 包间 B01-B05 / 二楼 C01-C03 / 外卖 W01-W02），
  状态分布 8/8/2/2 与设计稿一致；重新灌入可参考 git 历史中的种子脚本。
- ⚠️ 重要坑：本项目魔改版 Yii2 的 `Command::insert()/update()` **不会自动执行**，
  必须手动链 `->execute()`（见 controllers/TblgoodsController.php 各处写法）。

## 桌台管理页说明（2026-10-01 晚）
- 入口：桌台图页（tables.vue）顶栏齿轮按钮；页面 `pages/boss/table-manage/table-manage`。
- 布局按设计稿 19-桌台管理.png：左栏=区域页签+桌台网格（点卡片同步到右侧），右栏=桌台设置
  表单（所属区域段选+可新增区域、桌号、容纳人数、桌型方桌/圆桌/卡座/包间、开台服务员下拉
  （boss-table-list 返回本店在职员工 staff）、可被预订开关、启用状态开关、押金说明黄条、
  底部「停用桌台」红按钮 +「保存设置」橙按钮）。顶栏含「返回桌台图」。
- 规则：使用中桌台锁定桌号/区域且不能停用（后端强校验）；停用=Enabled 0 + Status '已停用'，
  桌台图（tables.vue filteredList）自动隐藏已停用桌；开台遇停用桌、预订遇 Bookable=0 均被拦截。
- 表新增列：tbl_tables.TableType / Bookable / Enabled；列表 summary 增加 disabled 计数。
