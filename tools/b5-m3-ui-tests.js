#!/usr/bin/env node
'use strict'

/**
 * B5 M3 UI 逻辑/证据测试：
 * - 老板端会员详情：真实 member-detail.vue <script> 驱动「充值报价 → 选择档位 → 提交」。
 * - 收银端：静态校验实付/交付字段、充值幂等键、短信入口移除、订单列表实付/找零展示。
 * - 老板端订单详情：静态校验实付/找零/实际收入字段展示。
 *
 * 运行：node tools/b5-m3-ui-tests.js
 */

const fs = require('fs')
const path = require('path')
const vm = require('vm')

const root = path.resolve(__dirname, '..')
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

function loadBossMemberDetail() {
  const vuePath = path.join(root, 'uniapp-boss', 'src', 'pages', 'boss', 'member-detail', 'member-detail.vue')
  const source = fs.readFileSync(vuePath, 'utf8')
  const scriptMatch = source.match(/<script>([\s\S]*?)<\/script>/)
  if (!scriptMatch) throw new Error('未找到 <script> 块')
  let script = scriptMatch[1].replace(/^\s*import\s+.*$/gm, '')
  script = script.replace(/export\s+default\s*\{/, 'const __component = {')
  script += '\n;__component'

  const calls = { quote: [], recharge: [] }
  const toasts = []
  const uni = {
    showToast(options) { toasts.push(options) },
    showModal() {},
    showActionSheet() {},
    navigateTo() {},
    reLaunch() {},
    showLoading() {},
    hideLoading() {},
    stopPullDownRefresh() {},
    getStorageSync() { return '' }
  }
  const boss = {
    memberRechargeQuote(payload) {
      calls.quote.push(payload)
      return Promise.resolve({
        memberId: payload.memberId,
        principal: payload.amount,
        gift: payload.amount >= 100 ? 20 : 0,
        creditAmount: payload.amount >= 100 ? payload.amount + 20 : payload.amount,
        promoId: payload.amount >= 100 ? 7 : 0,
        promoName: payload.amount >= 100 ? '充100送20' : '',
        threshold: payload.amount >= 100 ? 100 : 0,
        plans: [
          { promoId: 7, name: '充100送20', threshold: 100, giftAmount: 20, creditAmount: 120, qualified: payload.amount >= 100 },
          { promoId: 8, name: '充200送50', threshold: 200, giftAmount: 50, creditAmount: 250, qualified: payload.amount >= 200 }
        ]
      })
    },
    memberRecharge(payload) {
      calls.recharge.push(payload)
      return Promise.resolve({
        memberId: payload.memberId,
        amount: payload.amount,
        gift: 20,
        creditAmount: payload.amount + 20,
        balance: 120,
        balanceAfter: 120,
        duplicate: false
      })
    }
  }
  const context = vm.createContext({
    uni,
    boss,
    storage: { token: { get() { return 'x' } } },
    goBackOr() {},
    console
  })
  const component = vm.runInContext(script, context, { filename: 'uniapp-boss/member-detail.vue<script>' })
  if (!component || !component.methods) throw new Error('组件脚本解析失败')

  const instance = Object.assign({}, component.data(), component.methods)
  instance.$t = (key, params) => {
    if (!params) return key
    return key + JSON.stringify(params)
  }
  instance.loadData = () => Promise.resolve()
  instance.m = { id: 1, status: '正常', balance: 0, cardNo: 'M3M001', name: '充值甲', levels: [] }
  instance.id = 1
  for (const [name, getter] of Object.entries(component.computed || {})) {
    Object.defineProperty(instance, name, { get: getter.bind(instance), configurable: true })
  }
  return { instance, calls, toasts, template: source }
}

async function runBossMemberDetail() {
  console.log('\n=== 老板端会员详情 ===')
  const ui = loadBossMemberDetail()
  const inst = ui.instance

  inst.openRecharge()
  check('打开充值弹窗并生成幂等键',
    inst.showRecharge === true && typeof inst.rc.clientActionId === 'string' && inst.rc.clientActionId.length > 6,
    inst.rc.clientActionId)

  inst.rc.amount = '100'
  await inst.loadQuote()
  check('报价显示本金/赠送/到账', inst.rc.quote
    && inst.rc.quote.principal === 100 && inst.rc.quote.gift === 20 && inst.rc.quote.creditAmount === 120,
    JSON.stringify(inst.rc.quote))
  check('报价查询携带会员与本金',
    ui.calls.quote.length === 1 && ui.calls.quote[0].memberId === 1 && ui.calls.quote[0].amount === 100,
    JSON.stringify(ui.calls.quote))

  inst.pickPlan({ promoId: 7, threshold: 100, qualified: true })
  await new Promise(resolve => setTimeout(resolve, 10))
  check('选择档位写入 promoId 与本金', inst.rc.promoId === 7 && inst.rc.amount === '100')
  check('档位选择后重新报价携带 promoId',
    ui.calls.quote.length >= 2 && ui.calls.quote[ui.calls.quote.length - 1].promoId === 7,
    JSON.stringify(ui.calls.quote[ui.calls.quote.length - 1]))

  const rechargeCallsBefore = ui.calls.recharge.length
  inst.rc.amount = ''
  await inst.submitRecharge()
  check('未填金额时拒绝提交', ui.calls.recharge.length === rechargeCallsBefore
    && ui.toasts[ui.toasts.length - 1].title === 'boss.memberDetail.enterAmount',
    JSON.stringify(ui.toasts[ui.toasts.length - 1]))

  inst.rc.amount = '100'
  inst.rc.promoId = 7
  inst.rc.payMethod = '现金'
  await inst.submitRecharge()
  const call = ui.calls.recharge[0]
  check('提交充值携带金额/活动/幂等键',
    call && call.memberId === 1 && call.amount === 100 && call.promoId === 7
    && call.payMethod === '现金' && call.clientActionId === inst.rc.clientActionId,
    JSON.stringify(call))
  check('提交后展示本次本金/赠送/到账/余额',
    inst.rc.result && inst.rc.result.amount === 100 && inst.rc.result.gift === 20
    && inst.rc.result.creditAmount === 120 && inst.rc.result.balance === 120,
    JSON.stringify(inst.rc.result))

  check('模板展示可用规则/本金/赠送/到账',
    ui.template.indexOf("$t('boss.memberDetail.availablePlans')") >= 0
    && ui.template.indexOf("$t('boss.memberDetail.principal')") >= 0
    && ui.template.indexOf("$t('boss.memberDetail.gift')") >= 0
    && ui.template.indexOf("$t('boss.memberDetail.credit')") >= 0)
  check('模板展示累计充值/累计赠送',
    ui.template.indexOf("$t('boss.memberDetail.totalRecharge')") >= 0
    && ui.template.indexOf("$t('boss.memberDetail.totalGift')") >= 0)
}

function runCashierStatic() {
  console.log('\n=== 收银端静态证据 ===')
  const memberHtml = fs.readFileSync(path.join(root, 'CashRegister', 'wwwroot', 'member.html'), 'utf8')
  const memberJs = fs.readFileSync(path.join(root, 'CashRegister', 'wwwroot', 'member.js'), 'utf8')
  const payJs = fs.readFileSync(path.join(root, 'CashRegister', 'wwwroot', 'pay.js'), 'utf8')
  const ordersJs = fs.readFileSync(path.join(root, 'CashRegister', 'wwwroot', 'orders.js'), 'utf8')
  const ordersCss = fs.readFileSync(path.join(root, 'CashRegister', 'wwwroot', 'orders.css'), 'utf8')
  const bossOrder = fs.readFileSync(
    path.join(root, 'uniapp-boss', 'src', 'pages', 'boss', 'order-detail', 'order-detail.vue'), 'utf8')

  check('充值短信入口已从会员页移除',
    memberHtml.indexOf('id="rpSms"') < 0 && memberHtml.indexOf('cashier.member.smsRecharge') < 0)
  check('充值请求不再携带 notifySms',
    memberJs.indexOf('notifySms: $(\'rpSms\')') < 0 && payJs.indexOf('notifySms') < 0)
  // 充值 payload 在 App.post 之前组装：clientActionId 可能出现在 action 之前。
  const hasRechargeActionId = (js) =>
    /action:\s*'memberRecharge'[\s\S]{0,400}clientActionId/.test(js) ||
    /clientActionId:\s*rcActionId[\s\S]{0,800}action:\s*'memberRecharge'/.test(js)
  check('会员页充值请求携带 clientActionId', hasRechargeActionId(memberJs))
  check('结账页充值请求携带 clientActionId', hasRechargeActionId(payJs))
  check('结账主流程上报 paidAmount',
    /changeAmount:\s*change,[\s\S]{0,120}paidAmount:\s*paid/.test(payJs))
  check('收银端全部收款入口携带幂等键',
    (payJs.match(/clientActionId:\s*payActionId\(/g) || []).length >= 4,
    String((payJs.match(/clientActionId:\s*payActionId\(/g) || []).length))
  const waiterSettle = fs.readFileSync(
    path.join(root, 'uniapp-waiter', 'src', 'pages', 'waiter', 'settle', 'settle.vue'), 'utf8')
  const waiterMemberPay = fs.readFileSync(
    path.join(root, 'uniapp-waiter', 'src', 'pages', 'waiter', 'member-pay', 'member-pay.vue'), 'utf8')
  check('点餐宝收款入口携带幂等键',
    waiterSettle.indexOf('clientActionId: this.payActionId') >= 0
    && waiterMemberPay.indexOf('clientActionId: this.payActionBase') >= 0)
  check('订单列表展示顾客实交/找零',
    ordersJs.indexOf('oi-tender') >= 0 && ordersJs.indexOf('tenderedAmount') >= 0
    && ordersCss.indexOf('.oi-tender') >= 0)
  check('开卡权益不再渲染新人券',
    memberJs.indexOf("r.scene === '新人'") < 0
    && memberJs.indexOf('newcomerBenefit') < 0)
  check('老板端订单详情展示实付/找零/实际收入',
    bossOrder.indexOf('o.tenderedAmount') >= 0
    && bossOrder.indexOf('o.changeAmount') >= 0
    && bossOrder.indexOf('o.netAppliedAmount') >= 0
    && bossOrder.indexOf('p.tenderedAmount') >= 0)
}

runCashierStatic()
runBossMemberDetail()
  .then(() => {
    console.log(`\n结果: PASS=${pass} FAIL=${fail}`)
    process.exit(fail === 0 ? 0 : 1)
  })
  .catch(error => {
    console.error('FAIL 老板端测试异常 — ' + (error && error.stack ? error.stack : error))
    process.exit(1)
  })
