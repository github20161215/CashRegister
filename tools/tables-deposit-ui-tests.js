#!/usr/bin/env node
'use strict'

/**
 * M2-R1 UI 逻辑测试：散客占用有订金的预约桌时必须先选择订金去向。
 *
 * - 收银端：在 VM 中加载真实 CashRegister/wwwroot/tables.js，用最小 DOM 桩
 *   驱动「预约桌 → 散客占用 → 开台」流程。
 * - 老板端：从真实 uniapp-boss/src/pages/boss/tables/tables.vue 提取 <script>，
 *   在 VM 中执行组件 methods/computed，驱动同一流程。
 *
 * 运行：node tools/tables-deposit-ui-tests.js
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

const DEPOSIT_DESTS = ['原路退回', '转门店储值', '违约金没收']

// ===================== 收银端 tables.js =====================
class FakeElement {
  constructor(id) {
    this.id = id
    this.hidden = false
    this.textContent = ''
    this.value = ''
    this.dataset = {}
    this._html = ''
    this._cards = []
    this.onclick = null
  }

  set innerHTML(value) {
    this._html = String(value)
    if (this.id === 'tableGrid') {
      this._cards = [...this._html.matchAll(/class="tcard[^"]*"[^>]*data-id="(\d+)"/g)]
        .map(m => ({ dataset: { id: m[1] }, onclick: null }))
    }
  }

  get innerHTML() {
    return this._html
  }

  querySelectorAll(selector) {
    if (this.id === 'tableGrid' && selector === '.tcard') return this._cards
    return []
  }

  querySelector() { return null }
  addEventListener() {}
  closest() { return null }
}

function loadCashier() {
  const posted = []
  const toasts = []
  const elements = new Map()
  const domReady = []
  let onMessage = null

  const documentObject = {
    hidden: false,
    getElementById(id) {
      if (!elements.has(id)) elements.set(id, new FakeElement(id))
      return elements.get(id)
    },
    querySelectorAll() { return [] },
    addEventListener() {}
  }
  const storage = { getItem() { return null }, setItem() {} }
  const windowObject = {
    addEventListener(type, fn) { if (type === 'DOMContentLoaded') domReady.push(fn) },
    sessionStorage: storage
  }
  windowObject.window = windowObject

  const app = {
    isWebView: false,
    t(key, params, fallback) { return fallback !== undefined ? fallback : key },
    escapeHtml(value) { return String(value == null ? '' : value) },
    onMessage(fn) { onMessage = fn },
    post(payload) { posted.push(payload) },
    toast(message, type) { toasts.push({ message, type }) },
    operatorNo() { return 'T001' },
    deviceName() { return 'UI-TEST' },
    navTo() {},
    confirm() { return true },
    onNetwork() {},
    checkNetwork() {},
    renderNetworkStatus() {}
  }

  const context = vm.createContext({
    window: windowObject,
    document: documentObject,
    sessionStorage: storage,
    App: app,
    console
  })
  const source = fs.readFileSync(path.join(root, 'CashRegister', 'wwwroot', 'tables.js'), 'utf8')
  vm.runInContext(source, context, { filename: 'CashRegister/wwwroot/tables.js' })
  domReady.forEach(fn => fn())
  check('收银端 tables.js 注册 UI 消息处理器', typeof onMessage === 'function')

  return { posted, toasts, elements, document: documentObject, window: windowObject, send: onMessage }
}

function reservedTable(id, deposit) {
  return {
    id,
    tableNo: 'T' + id,
    area: 'A区',
    people: 4,
    state: 'reserved',
    stateText: '已预订',
    waiter: '',
    orderedCount: 0,
    servedCount: 0,
    amount: 0,
    duration: 0,
    orderId: 0,
    mergeTo: 0,
    mergeCount: 0,
    customerName: '张三',
    reservedTime: '18:30',
    remainingTime: '30 分钟',
    deposit,
    depositPaid: deposit > 0,
    tableType: '方桌',
    bookable: true,
    enabled: true,
    reservationId: 1,
    reservation: {
      id: 1, depositNo: 'D-UI', customerName: '张三', phone: '13800000000',
      guestCount: 2, startAt: '', endAt: '', status: '待核销', statusCode: 'pending',
      depositAmount: deposit
    }
  }
}

function showReserved(cashier, table) {
  cashier.send({
    data: {
      action: 'renderTables',
      data: {
        areas: ['A区'],
        list: [table],
        summary: { idle: 0, dining: 0, reserved: 1, cleaning: 0, disabled: 0 },
        staff: []
      }
    }
  })
  const grid = cashier.document.getElementById('tableGrid')
  if (!grid._cards.length) throw new Error('桌台卡片未渲染')
  grid._cards[0].onclick()
  cashier.window.chooseWalkIn()
}

function runCashier() {
  console.log('\n=== 收银端 tables.js ===')
  const cashier = loadCashier()

  // 订金 100：散客占用必须显示订金去向
  showReserved(cashier, reservedTable(76, 100))
  const openMask = cashier.document.getElementById('openMask')
  check('订金>0 时打开开台弹层', openMask.hidden === false && openMask.dataset.mode === 'walkin')
  check('订金>0 时显示订金去向选择', cashier.document.getElementById('openDepositRow').hidden === false)
  check('弹层记录订金金额', openMask.dataset.deposit === '100', openMask.dataset.deposit)
  check('订金>0 时提示文案带金额',
    cashier.document.getElementById('openModeHint').textContent.indexOf('¥100') >= 0,
    cashier.document.getElementById('openModeHint').textContent)

  cashier.posted.length = 0
  cashier.toasts.length = 0
  cashier.document.getElementById('openDepositDest').value = ''
  cashier.window.submitOpen()
  check('未选订金去向时拒绝提交', cashier.posted.length === 0)
  check('未选订金去向时提示错误',
    cashier.toasts.length > 0 && cashier.toasts[cashier.toasts.length - 1].message.indexOf('定金去向不正确') >= 0)

  cashier.document.getElementById('openDepositDest').value = '随便写的'
  cashier.window.submitOpen()
  check('非法订金去向时拒绝提交', cashier.posted.length === 0)

  cashier.document.getElementById('openDepositDest').value = '违约金没收'
  cashier.window.submitOpen()
  const sent = cashier.posted[cashier.posted.length - 1]
  check('合法订金去向随 openTable 提交',
    cashier.posted.length === 1 && sent.action === 'openTable' && sent.data.mode === 'walkin' &&
    sent.data.depositDest === '违约金没收', JSON.stringify(sent && sent.data))

  // 订金 0：不显示多余选择，直接开台
  cashier.posted.length = 0
  showReserved(cashier, reservedTable(77, 0))
  check('订金=0 时隐藏订金去向选择', cashier.document.getElementById('openDepositRow').hidden === true)
  check('订金=0 时弹层订金为 0', cashier.document.getElementById('openMask').dataset.deposit === '0')
  cashier.window.submitOpen()
  const sentZero = cashier.posted[cashier.posted.length - 1]
  check('订金=0 时无需选择即可开台',
    cashier.posted.length === 1 && sentZero.data.mode === 'walkin' && sentZero.data.depositDest === undefined,
    JSON.stringify(sentZero && sentZero.data))
}

// ===================== 老板端 tables.vue =====================
function loadBossComponent() {
  const vuePath = path.join(root, 'uniapp-boss', 'src', 'pages', 'boss', 'tables', 'tables.vue')
  const source = fs.readFileSync(vuePath, 'utf8')
  const scriptMatch = source.match(/<script>([\s\S]*?)<\/script>/)
  if (!scriptMatch) throw new Error('未找到 <script> 块')
  let script = scriptMatch[1].replace(/^\s*import\s+.*$/gm, '')
  script = script.replace(/export\s+default\s*\{/, 'const __component = {')
  script += '\n;__component'

  const calls = []
  const toasts = []
  const sheets = []
  let nextPick = null
  const uni = {
    showToast(options) { toasts.push(options) },
    showModal() {},
    showActionSheet(options) {
      sheets.push(options)
      if (nextPick !== null) {
        const idx = nextPick
        nextPick = null
        options.success({ tapIndex: idx })
      }
    },
    navigateTo() {},
    reLaunch() {},
    showLoading() {},
    hideLoading() {},
    stopPullDownRefresh() {},
    getStorageSync() { return '' }
  }
  const boss = {
    tableOpen(tableId, people, mode, depositDest) {
      calls.push([tableId, people, mode, depositDest])
      return Promise.resolve({})
    },
    tableList() { return Promise.resolve({ list: [] }) }
  }
  const context = vm.createContext({
    uni,
    boss,
    storage: { token: { get() { return 'x' } } },
    LsfIcon: {},
    goBackOr() {},
    console
  })
  const component = vm.runInContext(script, context, { filename: 'uniapp-boss/tables.vue<script>' })
  if (!component || !component.methods) throw new Error('组件脚本解析失败')

  const instance = Object.assign({}, component.data(), component.methods)
  instance.$t = (key) => key
  instance.loadTables = () => Promise.resolve()
  for (const [name, getter] of Object.entries(component.computed || {})) {
    Object.defineProperty(instance, name, { get: getter.bind(instance), configurable: true })
  }
  return {
    instance,
    calls,
    toasts,
    sheets,
    pick(index) { nextPick = index },
    template: source
  }
}

async function runBoss() {
  console.log('\n=== 老板端 tables.vue ===')
  const bossUi = loadBossComponent()
  const inst = bossUi.instance

  bossUi.pick(1) // 散客占用
  inst.showReservationChoice({
    id: 11, tableNo: 'T11', people: 4, deposit: 0,
    reservation: { depositAmount: 100, guestCount: 2, customerName: '张三' }
  })
  check('订金>0 时散客开台表单记录订金', inst.openForm.deposit === 100 && inst.openForm.mode === 'walkin')
  check('订金>0 时显示订金去向选择', inst.showDepositDest === true)
  check('未选择时显示占位文案',
    inst.depositDestLabel === 'cashier.tables.depositDestPlaceholder', inst.depositDestLabel)

  bossUi.toasts.length = 0
  await inst.submitOpen()
  check('未选订金去向时拒绝提交', bossUi.calls.length === 0)
  check('未选订金去向时提示错误',
    bossUi.toasts.length > 0 && bossUi.toasts[bossUi.toasts.length - 1].title === 'cashier.tables.depositDestInvalid',
    JSON.stringify(bossUi.toasts))

  inst.onDepositDestChange({ detail: { value: '1' } })
  check('选择「转门店储值」', inst.openForm.depositDest === '转门店储值', inst.openForm.depositDest)
  await inst.submitOpen()
  check('合法订金去向随 boss-table-open 提交',
    bossUi.calls.length === 1 && bossUi.calls[0].join('|') === '11|4|walkin|转门店储值',
    JSON.stringify(bossUi.calls))

  // 订金 0：隐藏选择，无需去向即可开台
  bossUi.pick(1)
  inst.showReservationChoice({
    id: 12, tableNo: 'T12', people: 4, deposit: 0,
    reservation: { depositAmount: 0, guestCount: 2, customerName: '李四' }
  })
  check('订金=0 时隐藏订金去向选择', inst.showDepositDest === false)
  await inst.submitOpen()
  check('订金=0 时无需选择即可开台',
    bossUi.calls.length === 2 && bossUi.calls[1].join('|') === '12|4|walkin|',
    JSON.stringify(bossUi.calls))

  check('模板按 showDepositDest 条件渲染去向下拉',
    bossUi.template.indexOf('<view v-if="showDepositDest" class="fld">') >= 0 &&
    bossUi.template.indexOf('@change="onDepositDestChange"') >= 0)
}

runCashier()
runBoss()
  .then(() => {
    console.log(`\n结果: PASS=${pass} FAIL=${fail}`)
    process.exit(fail === 0 ? 0 : 1)
  })
  .catch(error => {
    console.error('FAIL 老板端测试异常 — ' + (error && error.stack ? error.stack : error))
    process.exit(1)
  })
