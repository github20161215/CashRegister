# 立收富 - 扫码点餐H5（9 屏全量实现）

顾客手机扫码 → 选桌 → 点餐 → 会员余额支付 → 自动同步主收银并驱动后厨。对照《04-H5扫码点餐》设计稿 9 屏，数据全部来自真实后端（与收银机/点餐宝同一套 tblgoods/* 接口）。

## ⚠️ 依赖版本铁律（勿改）
`@vue/compiler-core/dom/sfc` 与 `@vue/shared` 必须 **3.4.21**（uni 编译插件精确依赖）；`vue`/`@vue/runtime-core` 用 **3.5.13**。升到 3.5.x 编译器会导致全站动态绑定（:class/:disabled 等）静默失效。详见 uniapp-waiter 项目同款踩坑记录。

## 页面清单（对照设计稿 9 屏）
| # | 屏 | 路径 | 说明 |
|---|-----|------|------|
| 01 | 扫码落地·选桌 | /pages/index/index | 二维码参数 tableId/shopCode/people；桌台校验、人数步进、今日招牌、换桌弹层 |
| 02 | 点餐主页 | /pages/h5/menu/menu | 分类侧栏+沽清置灰+加购徽标+购物车条+优惠实时提示 |
| 03 | 菜品详情 | /pages/h5/dish/dish | 价格/原价/会员价、备注、数量步进 |
| 04 | 已选清单 | /pages/h5/cart/cart | 数量步进、清空、小计/满减/合计 |
| 05 | 会员登录 | /pages/common/login/login | 手机号+短信验证码（未接网关时 devCode 自动回填）、「暂不登录」 |
| 06 | 结算页 | /pages/h5/settlement/settlement | 活动让利（最优一条）、会员等级折扣预估、余额抵扣开关、支付方式 |
| 07 | 下单成功 | /pages/h5/order-success/order-success | 真实取餐号（tbl_pickups）、进度 timeline、订单信息 |
| 08 | 同步状态 | /pages/h5/sync/sync | 菜品校验/订单写入/桌台更新/支付/出票 按真实数据逐项展示 |
| 09 | 休息中 | /pages/h5/closed/closed | business_hours 实时判定，可逛菜单不可下单，恢复营业自动返回 |

## 二维码约定
```
http://<H5地址>/#/pages/index/index?shopCode=SH-1027&tableId=38&people=2
```
shopCode=店铺编号（tbl_sys_shop_info），tableId=桌台 id（tbl_tables）。缺省 tableId 时自动选第一张空闲桌（演示模式）。

## 后端接口（本项目新增/扩展，均在 TblgoodsController）
| 路由 | 说明 |
|------|------|
| shop-info | 扩展：无机器码时按 shopCode 查店铺公开信息（含 business_hours） |
| h5-member-sendcode | 会员验证码下发（tbl_sms_codes，60s 频控/5 分钟有效，devCode 回传） |
| h5-member-login | 验证码校验 → 匹配本店会员（含 levelRate 等级折扣率） |
| h5-order-status | 订单状态汇总：应收（含活动/会员/券折让）、已收、取餐号、桌台状态 |
| pos-menu | 扩展：补 origPrice/image 字段 |

复用接口：table-list / table-open / table-order-submit（含赠品行）/ pos-promo-match / pos-order-pay / pos-order-pay-info。

## 支付口径（重要）
`pos-order-pay` 中 `amount`=现金/扫码入账部分，`balanceUsed`=余额抵扣部分，二者相加=本笔收款。**纯余额支付必须 amount=0, balanceUsed=全额**，两个都传全额会被「超过剩余应收」拒绝（事务回滚）。会员等级折扣由服务端首笔收款权威重算；前端按同口径预估（member_price > member_discount > rate 折算），预估不符时用报错里的「剩余应收 ¥X」真值重试一次。活动让利只落最优一条（promoId/promoName/promoAmount 上报）。

## 运行
```bash
npm install --registry=https://registry.npmmirror.com
npm run dev:h5       # 开发（5174，api 自动探测 8081）
npm run build:h5     # 产物 dist/build/h5（hash 路由 + base './'，可放任意静态目录/后端 web 下）
```
静态托管：`php -S 127.0.0.1:8090 -t dist/build/h5`。同域部署（8081）时 API 自动走同源。
