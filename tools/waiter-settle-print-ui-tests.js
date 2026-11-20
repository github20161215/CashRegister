#!/usr/bin/env node
'use strict'

/**
 * 点餐宝结账成功页真实打印状态 UI 逻辑测试。
 *
 * 直接执行 pay-success.vue 的 <script> 逻辑（stub 掉 uni/API），覆盖：
 *   - 初始不显示已打印；queued/printing/done/failed/skipped/uncertain 真实状态；
 *   - 1.75s 轮询、30s 超时、终态停止、页面卸载清理定时器；
 *   - 网络异常进入重试，绝不显示已打印；
 *   - 重打真正调用 settle-reprint，并使用新 printEventId 继续查询；
 *   - settle.vue / member-pay.vue 成功回执携带 printEventId。
 *
 * 运行：node tools/waiter-settle-print-ui-tests.js
 */

const fs = require('fs')
const path = require('path')

const ROOT = path.resolve(__dirname, '..')
const WAITER = path.join(ROOT, 'uniapp-waiter', 'src')
const paySuccessFile = path.join(WAITER, 'pages', 'waiter', 'pay-success', 'pay-success.vue')
const settleFile = path.join(WAITER, 'pages', 'waiter', 'settle', 'settle.vue')
const memberPayFile = path.join(WAITER, 'pages', 'waiter', 'member-pay', 'member-pay.vue')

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

function scriptOf(vueSource) {
  const m = vueSource.match(/<script>([\s\S]*?)<\/script>/)
  if (!m) throw new Error('script block not found')
  return m[1]
}

function loadPaySuccess() {
  let src = scriptOf(read(paySuccessFile))
  src = src.replace(/^\s*import .*$/gm, '')
  src = src.replace(/export\s+default\s*\{/, 'return {')
  const factory = new Function('table', 'pay', 'formatMoney', 'storage', 'uni', src)
  return factory
}

function flush() {
  return new Promise((resolve) => setImmediate(resolve))
}

function makeVm(component, options = {}) {
  const vm = Object.assign({}, component.data())
  for (const [key, fn] of Object.entries(component.computed || {})) {
    Object.defineProperty(vm, key, {
      get() { return fn.call(vm) },
      enumerable: true
    })
  }
  for (const [key, fn] of Object.entries(component.methods || {})) {
    vm[key] = fn.bind(vm)
  }
  vm.$t = (key) => key
  Object.assign(vm, options)
  return vm
}

const timers = []
let timerSeq = 0
function installTimers() {
  timers.length = 0
  timerSeq = 0
  global.setTimeout = (fn, ms) => {
    const id = ++timerSeq
    timers.push({ id, fn, ms, cleared: false })
    return id
  }
  global.clearTimeout = (id) => {
    const t = timers.find((x) => x.id === id)
    if (t) t.cleared = true
  }
}
function lastTimer() {
  return timers.length ? timers[timers.length - 1] : null
}

const statusCalls = []
const toastCalls = []
let statusImpl = () => Promise.resolve({ success: true, data: { taskStatus: 'pending' } })
let reprintImpl = () => Promise.resolve({ success: true, data: {} })

const pay = {
  settlePrintStatus(body) {
    statusCalls.push(body)
    return statusImpl(body)
  },
  settleReprint(body) {
    return reprintImpl(body)
  }
}
const table = {
  orderDetail() {
    return Promise.resolve({ success: true, data: { items: [], order: { people: 2 } } })
  }
}
const uni = {
  getStorageSync() { return '' },
  setStorageSync() {},
  showToast(opts) { toastCalls.push(opts) },
  redirectTo() {},
  reLaunch() {},
  navigateBack() {}
}
const storage = { user: { get() { return { name: '测试', employeeNo: 'E01' } } } }
const formatMoney = (n) => Number(n || 0).toFixed(2)

const component = loadPaySuccess()(table, pay, formatMoney, storage, uni)

function newPage(orderId = 123, printEventId = 'ev_test_1') {
  const vm = makeVm(component)
  component.onLoad.call(vm, {
    tableId: '1',
    tableNo: 'T-01',
    orderId: String(orderId),
    payable: '100',
    received: '100',
    change: '0',
    method: encodeURIComponent('现金'),
    memberName: '',
    balanceUsed: '0',
    printEventId: encodeURIComponent(printEventId)
  })
  return vm
}

async function run() {
  installTimers()
  statusCalls.length = 0
  toastCalls.length = 0
  statusImpl = () => Promise.resolve({ success: true, data: { taskStatus: 'pending' } })
  reprintImpl = () => Promise.resolve({ success: true, data: {} })

  // ---- 静态契约 ----
  const paySuccessSrc = read(paySuccessFile)
  const settleSrc = read(settleFile)
  const memberPaySrc = read(memberPayFile)
  check('成功页不再硬编码“前台小票已打印”', !paySuccessSrc.includes('frontPrinted'))
  check('settle.vue 成功回执携带 printEventId',
    /printEventId=\$\{encodeURIComponent\(d\.printEventId \|\| ''\)\}/.test(settleSrc))
  check('member-pay.vue 成功回执携带 printEventId',
    /printEventId=\$\{encodeURIComponent\(d\.printEventId \|\| ''\)\}/.test(memberPaySrc))
  check('member-pay.vue 从组合支付结果中取真正 settled 的一笔',
    /results\.filter\(r => r && r\.success && r\.data && r\.data\.settled\)\[0\]/.test(memberPaySrc))
  check('member-pay.vue 会员余额只计 balanceUsed，不重复计入 amount',
    /method: '会员余额', amount: 0/.test(memberPaySrc))
  check('成功页轮询间隔 1.75s、网络重试 2s', /1750/.test(paySuccessSrc) && /2000/.test(paySuccessSrc))
  check('成功页最长轮询 30s', /30000/.test(paySuccessSrc))
  check('页面卸载清理轮询', /onUnload\(\)[\s\S]*?stopPrintPolling\(\)/.test(paySuccessSrc))
  check('重打真正调用 settleReprint', /pay\.settleReprint\(/.test(paySuccessSrc))

  // ---- 初始态 ----
  let page = newPage()
  await flush()
  check('初始状态为查询中，不是已打印',
    page.printState === 'queued' || page.printState === 'checking',
    page.printState)
  check('初始图标不是绿色勾选', page.printIconClass !== 'ok', page.printIconClass)

  // ---- queued ----
  installTimers()
  statusCalls.length = 0
  statusImpl = () => Promise.resolve({
    success: true,
    data: { taskStatus: 'pending', message: '排队中，等待前台打印机', frontPrintTaskId: 7 }
  })
  page = newPage()
  await flush()
  check('pending 显示排队中', page.printState === 'queued', page.printState)
  check('queued 不显示已打印', page.printIconClass !== 'ok')
  check('queued 安排下一次轮询', lastTimer() && lastTimer().ms === 1750, String(lastTimer() && lastTimer().ms))

  // ---- claimed -> printing ----
  installTimers()
  statusImpl = () => Promise.resolve({
    success: true, data: { taskStatus: 'claimed', frontPrintTaskId: 7 }
  })
  page = newPage()
  await flush()
  check('claimed 显示正在打印', page.printState === 'printing', page.printState)
  check('printing 不显示已打印', page.printIconClass !== 'ok')
  check('printing 安排下一次轮询', lastTimer() && lastTimer().ms === 1750)

  // ---- done -> printed, 终态停止 ----
  installTimers()
  statusImpl = () => Promise.resolve({
    success: true,
    data: { taskStatus: 'done', printerName: '前台小票机', route: 'net', printedAt: '2026-11-19 12:00:00' }
  })
  page = newPage()
  await flush()
  check('done 才显示已打印', page.printState === 'done' && page.printIconClass === 'ok', page.printState)
  check('done 显示打印机/路由', page.printPrinterName === '前台小票机' && page.printRoute === 'net')
  check('done 后不再安排轮询', lastTimer() === null, String(timers.length))

  // ---- failed / skipped 真实错误 ----
  installTimers()
  statusImpl = () => Promise.resolve({
    success: true,
    data: { taskStatus: 'failed', message: '打印失败：缺纸' }
  })
  page = newPage()
  await flush()
  check('failed 显示打印失败', page.printState === 'failed' && page.printIconClass === 'bad')
  check('failed 展示后端真实原因', page.printDetail.includes('缺纸'))
  check('failed 后停止轮询', lastTimer() === null)

  installTimers()
  statusImpl = () => Promise.resolve({
    success: true,
    data: { taskStatus: 'skipped_no_printer', message: '未配置前台打印机，请检查打印设置' }
  })
  page = newPage()
  await flush()
  check('skipped_no_printer 显示未打印', page.printState === 'skipped_no_printer')
  check('skipped_no_printer 不是绿色已打印', page.printIconClass !== 'ok')
  check('skipped_no_printer 展示业务原因', page.printDetail.includes('未配置前台打印机'))

  installTimers()
  statusImpl = () => Promise.resolve({
    success: true, data: { taskStatus: 'uncertain', message: '打印结果不确定，请到前台确认' }
  })
  page = newPage()
  await flush()
  check('uncertain 显示待确认', page.printState === 'uncertain' && page.printIconClass === 'uncertain')
  check('uncertain 不显示已打印', page.printIconClass !== 'ok')

  installTimers()
  statusImpl = () => Promise.resolve({
    success: true,
    data: { taskStatus: 'skipped_front_doc_disabled', message: '该单据未开启前台打印' }
  })
  page = newPage()
  await flush()
  check('skipped_front_doc_disabled 显示未开启前台打印',
    page.printState === 'skipped_front_doc_disabled' && page.printIconClass === 'bad')
  check('skipped_front_doc_disabled 是终态且不显示已打印',
    page.printTerminal === true && page.printIconClass !== 'ok' && lastTimer() === null)

  // ---- 网络异常：保留重试，绝不显示已打印 ----
  installTimers()
  statusImpl = () => Promise.reject(new Error('network down'))
  page = newPage()
  await flush()
  check('网络异常进入重试', page.printState === 'retrying', page.printState)
  check('网络异常绝不显示已打印', page.printIconClass !== 'ok')
  check('网络异常按 2s 重试', lastTimer() && lastTimer().ms === 2000, String(lastTimer() && lastTimer().ms))

  // ---- 30s 超时 ----
  installTimers()
  statusCalls.length = 0
  page = newPage()
  page.printPollStartedAt = Date.now() - 31000
  page.pollPrintStatus(page.printPollSeq)
  await flush()
  check('超过 30s 显示未确认', page.printState === 'timeout')
  check('超时不显示已打印', page.printIconClass !== 'ok')

  // ---- 页面卸载清理定时器 ----
  installTimers()
  statusImpl = () => Promise.resolve({ success: true, data: { taskStatus: 'pending' } })
  page = newPage()
  await flush()
  const timer = lastTimer()
  component.onUnload.call(page)
  check('页面卸载清理轮询定时器', timer && timer.cleared === true)

  // ---- 轮询到终态停止 ----
  installTimers()
  let step = 0
  statusImpl = () => {
    step++
    return Promise.resolve({
      success: true,
      data: { taskStatus: step === 1 ? 'pending' : 'done' }
    })
  }
  page = newPage()
  await flush()
  check('第一次 pending 安排下一轮', lastTimer() && lastTimer().ms === 1750)
  lastTimer().fn()
  await flush()
  check('第二轮 done 后终态停止', page.printState === 'done' && page.printPollTimer === null)

  // ---- 重打真正发请求，并使用新事件继续查询 ----
  installTimers()
  statusCalls.length = 0
  toastCalls.length = 0
  statusImpl = () => Promise.resolve({ success: true, data: { taskStatus: 'pending' } })
  let reprintBody = null
  reprintImpl = (body) => {
    reprintBody = body
    return Promise.resolve({
      success: true,
      data: { printEventId: 'ev_reprint_2', frontPrintStatus: 'queued' }
    })
  }
  page = newPage(123, 'ev_auto_1')
  await flush()
  const beforeCalls = statusCalls.length
  page.reprint()
  await flush()
  check('重打发送 orderId + clientActionId',
    reprintBody && reprintBody.orderId === 123 && /^waiter-rpt-/.test(reprintBody.clientActionId || ''))
  check('重打后使用新 printEventId', page.printEventId === 'ev_reprint_2', page.printEventId)
  check('重打提交后提示并继续查询',
    toastCalls.some((t) => t.title === 'waiter.paySuccess.reprintSubmitted')
    && statusCalls.length > beforeCalls)
  check('重打后状态不是已打印', page.printIconClass !== 'ok')

  // ---- 重打失败展示业务原因 ----
  installTimers()
  toastCalls.length = 0
  reprintImpl = () => Promise.resolve({ success: false, message: '仅已结账订单可重打结账单' })
  page = newPage(123, 'ev_auto_1')
  await flush()
  page.reprint()
  await flush()
  check('重打失败展示后端业务原因',
    toastCalls.some((t) => t.title === '仅已结账订单可重打结账单'))

  console.log(`\nWAITER SETTLE PRINT UI PASS=${pass} FAIL=${fail}`)
  process.exit(fail === 0 ? 0 : 1)
}

run().catch((e) => {
  console.error('UI TEST CRASH', e)
  process.exit(2)
})
