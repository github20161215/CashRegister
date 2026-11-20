# 立收富 - 点餐宝安卓APP

服务员端点餐系统，安卓平板横屏（1024×768）使用。对照《交付-立收富第一版四端105屏》
「02-点餐宝APP/截图/横屏版12屏」12 张设计稿逐屏实现，全部对接真实后端（与收银机同一套 Yii2 接口）。

## 技术栈
- UniApp (vue3) + Vite，Pinia，安卓APP平台（横屏）
- 依赖里额外需要 `@dcloudio/uni-app-plus`（app 平台补丁版 vue，缺它报 isInSSRComponentSetup）

## ⚠️ 依赖版本约束（改动前务必读）
| 包 | 版本 | 原因 |
|----|------|------|
| `@vue/compiler-core` / `compiler-dom` / `compiler-sfc` | **3.4.21 固定** | `@dcloudio/vite-plugin-uni`、`uni-cli-shared` 是精确依赖 3.4.21 |
| `@vue/shared` | **3.4.21 固定** | `uni-h5-vue` 的 `initSlots` 里 `def(children,'_',type)` 在 shared ≥3.4.21 的实现下会抛 `Cannot assign to read only property '_'` |
| `vue` / `@vue/runtime-core` | 3.5.13 | 运行时版本，跨小版本兼容 |

**踩过的坑**：若把 compiler 全家升到 3.5.x，`vue/compiler-sfc`（@vitejs/plugin-vue 使用）与 uni 的模板转换插件会各跑一套编译器，
两套 compiler AST 不兼容 → **模板里 `:class` / `:style` / `:disabled` / `:placeholder` / `v-if` 等动态绑定被静默丢弃**。
症状极具迷惑性：首屏渲染正常，data 变化后 DOM 永不更新（只有 `{{ }}` 插值和 `@click` 还活着），控制台不一定报错。
修改依赖后需要：`npm install` → 删 `node_modules/.vite` → 重新启动/构建。

## 页面清单（对照 12 屏）
| 屏 | 页面 | 路径 | 说明 |
|----|------|------|------|
| 01 | 登录·选择工号 | pages/common/login/login | 左品牌栏+工号卡片（staff-list）+密码/记住工号 |
| 02 | 桌台总览 | pages/waiter/table-overview/table-overview | 区域tabs带计数/搜桌号/状态色卡片/开台清台 |
| 03 | 点餐页·三栏 | pages/waiter/ordering/ordering | 分类竖栏/菜品列表（估清灰显）/右侧已点（±件） |
| 04 | 菜品详情 | pages/waiter/goods-detail/goods-detail | 规格档位（spec 按 / 拆）+口味多选+备注+数量 |
| 05 | 下单确认 | pages/waiter/order-confirm/order-confirm | 新增菜品复核+整单备注+打印开关+档口预览 |
| 06 | 加菜·退菜 | pages/waiter/order-detail/order-detail | 已点状态（已上桌/制作中/已退）、加一份、退菜（店长权限） |
| 07 | 换台·并台 | pages/waiter/transfer/transfer | 当前桌信息/空闲桌九宫/换台并台双模式 |
| 08 | 结账单 | pages/waiter/checkout/checkout | 消费明细（含已退红字）+优惠匹配+费用汇总+快捷操作（入口暂隐藏） |
| 09 | 结算方式 | pages/waiter/settle/settle | 快捷金额+支付方式+组合支付（分笔记收款）（入口暂隐藏） |
| 10 | 会员结账 | pages/waiter/member-pay/member-pay | 手机号查询+等级折扣+余额抵扣（入口暂隐藏） |
| 11 | 结账成功 | pages/waiter/pay-success/pay-success | 金额三卡+同步/打印结果+小票预览+重打（入口暂隐藏） |
| 12 | 打印设置 | pages/waiter/print-settings/print-settings | 打印机状态（主收银）+打印开关+后厨单预览 |

## 服务员端结账（预留隐藏）

当前门店统一在收银台 / 吧台结账，服务员端只隐藏结账入口：

- 已下单菜品页只保留「打印加菜单」，不再显示「去结账」按钮；
- 结账单 / 结算 / 会员结账 / 结账完成页面代码、`pages.json` 注册与
  `api/index.js` 中的 `pos-order-pay` / `table-checkout` 等接口全部保留；
- 恢复方式：把 `src/common/features.js` 的 `WAITER_CHECKOUT_ENABLED` 改为 `true`
  并重新构建，结账按钮即恢复显示。

## 后端接口（全部真实可用，已 curl 验证）
- `tblgoods/login` `tblgoods/staff-list` — 登录与员工
- `tblgoods/table-list` `table-open` `table-clean` `table-move` `table-merge` — 桌台
- `tblgoods/table-order-detail` `table-order-submit` `order-item-return`（新增）— 点单/退菜
- `tblgoods/pos-menu` `product/pos-promo-match` — 菜品与优惠
- `tblgoods/pos-member-lookup` `pos-order-pay` `pos-order-pay-info` — 会员与收款
- `tblgoods/printerslist` — 打印机（主收银统一管理）

退菜接口 `order-item-return`：仅店长/管理员；已上桌（served_qty）数量不可退；
tbl_order_items 新增 `return_qty` 列；退菜重算订单金额并回补库存（stockReturnBackCore）+写操作日志。

## 运行
```bash
npm install --registry=https://registry.npmmirror.com

# 浏览器里快速验证业务逻辑（推荐先跑这步）
npm run dev:h5               # 开发服务 http://localhost:5175（局域网 http://<本机IP>:5175）
npm run build:h5             # 产物 dist/build/h5，需静态服务器托管（file:// 打不开）

# 安卓 APP
npm run dev:app-android      # 开发
npm run build:app-android    # 产物 dist/build/app，HBuilderX 导入打安卓包
```
H5 测试前提：后端 8081 已启动；页面按 1024×768 横屏设计，浏览器窗口拉到接近尺寸。
H5 直连 8081 依赖后端 CORS（已开启 `Access-Control-Allow-Origin: *` 且允许 `X-Machine-Code`），无需代理。

## API配置（app_config，App.vue 首次启动写入 localStorage）
- `api_base`：后端地址，默认 `http://192.168.1.10:8081`（与收银机同源）
- `machineCode`：可选，绑定 tbl_device_binds 后按 PAD 识别门店；未绑定回落默认店
- `deviceName`：设备名（如 PAD-03），写操作日志用
