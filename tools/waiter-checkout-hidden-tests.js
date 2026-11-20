#!/usr/bin/env node
'use strict'

/**
 * 服务员端（点餐宝）结账按钮隐藏测试。
 *
 * 业务口径：门店暂时统一到收银台 / 吧台结账，服务员端只隐藏「去结账」按钮；
 * 结账页面、路由注册与收款接口全部原样保留，后续把开关改为 true 即可恢复。
 *
 * 覆盖：
 *   - features.js 开关默认 false；
 *   - 已下单菜品页「去结账」按钮由开关控制，关闭时完全不渲染；
 *   - 页面不显示任何结账替代入口；
 *   - pages.json 与 api/index.js 保留结账页面和收款接口（预留）；
 *   - 桌台总览 / 点餐 / 下单确认没有直达结账入口。
 *
 * 运行：node tools/waiter-checkout-hidden-tests.js
 */

const fs = require('fs')
const path = require('path')

const ROOT = path.resolve(__dirname, '..')
const WAITER = path.join(ROOT, 'uniapp-waiter')
const SRC = path.join(WAITER, 'src')

let pass = 0
let fail = 0
function check(name, ok, detail = '') {
  if (ok) {
    pass++
    console.log(`PASS ${name}${detail ? ' — ' + detail : ''}`)
  } else {
    fail++
    console.log(`FAIL ${name}${detail ? ' — ' + detail : ''}`)
  }
}

function read(file) {
  return fs.readFileSync(file, 'utf8')
}

function pageFile(name, file = name) {
  return path.join(SRC, 'pages', 'waiter', name, `${file}.vue`)
}

// ---------- 开关 ----------

const featuresSrc = read(path.join(SRC, 'common', 'features.js'))
check('features.js 定义服务员端结账开关',
  /export const WAITER_CHECKOUT_ENABLED\s*=\s*false\b/.test(featuresSrc))

// ---------- 按钮隐藏 ----------

const orderDetail = read(pageFile('order-detail'))
check('已下单菜品页导入结账开关',
  /import\s*\{\s*WAITER_CHECKOUT_ENABLED\s*\}\s*from\s*'@\/common\/features\.js'/.test(orderDetail))
check('已下单菜品页数据绑定 checkoutEnabled',
  /checkoutEnabled:\s*WAITER_CHECKOUT_ENABLED/.test(orderDetail))
check('去结账按钮仅在开关开启时渲染',
  /v-if="checkoutEnabled"[^>]*@click="goCheckout"/.test(orderDetail))
check('结账按钮没有 v-else 替代入口',
  !/v-else[^>]*(goCheckout|checkout)/.test(orderDetail))

// ---------- 预留页面与接口 ----------

const pagesJson = JSON.parse(read(path.join(SRC, 'pages.json')))
const pagePaths = pagesJson.pages.map((p) => p.path)
for (const pathName of [
  'pages/waiter/checkout/checkout',
  'pages/waiter/settle/settle',
  'pages/waiter/member-pay/member-pay',
  'pages/waiter/pay-success/pay-success'
]) {
  check(`pages.json 保留注册 ${pathName}（预留）`, pagePaths.includes(pathName))
}

const apiSrc = read(path.join(SRC, 'api', 'index.js'))
check('收款接口 pos-order-pay 保留（预留）', apiSrc.includes("post('r=tblgoods/pos-order-pay'"))
check('整单结账接口 table-checkout 保留（预留）', apiSrc.includes("post('r=tblgoods/table-checkout'"))
check('结账单打印状态/重打接口保留（预留）',
  apiSrc.includes("post('r=tblgoods/settle-print-status'")
  && apiSrc.includes("post('r=tblgoods/settle-reprint'"))

// ---------- 其他入口 ----------

for (const name of ['table-overview', 'ordering', 'order-confirm']) {
  const src = read(pageFile(name))
  check(`${name} 无直达结账入口`,
    !/pages\/waiter\/(checkout|settle|member-pay|pay-success)\//.test(src))
}

console.log(`\nWAITER CHECKOUT HIDDEN PASS=${pass} FAIL=${fail}`)
process.exit(fail === 0 ? 0 : 1)
