#!/usr/bin/env node
'use strict'

/**
 * 收银端订单查询页「撤单 / 撤单记录」UI 事件流测试。
 *
 * 用 headless Chrome 加载真实 orders.html + orders.js，注入 WebView2 消息桥，验证：
 *   - 收银员撤单弹窗：原因必填、密码框显示、校验失败不提交；
 *   - 提交携带 reason / cancelPassword / operatorNo / device / clientActionId；
 *   - 成功回执关闭弹窗；失败回执保留弹窗并显示后端真实错误；
 *   - 店长可打开「撤单记录」，列表渲染需求字段，筛选条件正确下发；
 *   - 普通收银员不显示撤单记录入口。
 *
 * 运行：node tools/order-cancel-audit-ui-tests.js
 * 前置：本机安装 Chrome（可用 CHROME_PATH 覆盖）。
 */

const http = require('http')
const fs = require('fs')
const path = require('path')
const os = require('os')
const { spawn, execFileSync } = require('child_process')

const ROOT = path.resolve(__dirname, '..')
const WWW = path.join(ROOT, 'CashRegister', 'wwwroot')
const CHROME = process.env.CHROME_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe'
const CDP_PORT = 9234
const PROFILE = path.join(os.tmpdir(), 'lsf-order-cancel-ui-' + process.pid)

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

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms))

const MIME = {
  '.html': 'text/html; charset=utf-8',
  '.js': 'text/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8',
  '.json': 'application/json; charset=utf-8',
  '.png': 'image/png',
  '.jpg': 'image/jpeg',
  '.jpeg': 'image/jpeg',
  '.gif': 'image/gif',
  '.svg': 'image/svg+xml',
  '.ico': 'image/x-icon',
  '.woff': 'font/woff',
  '.woff2': 'font/woff2',
  '.ttf': 'font/ttf'
}

function startServer() {
  return new Promise((resolve) => {
    const server = http.createServer((req, res) => {
      let rel = decodeURIComponent((req.url || '/').split('?')[0])
      if (rel === '/') rel = '/orders.html'
      const file = path.resolve(WWW, '.' + rel)
      if (!file.startsWith(WWW + path.sep) && file !== WWW) {
        res.writeHead(403)
        res.end('forbidden')
        return
      }
      fs.readFile(file, (err, data) => {
        if (err) {
          res.writeHead(404)
          res.end('not found')
          return
        }
        res.writeHead(200, { 'Content-Type': MIME[path.extname(file).toLowerCase()] || 'application/octet-stream' })
        res.end(data)
      })
    })
    server.listen(0, '127.0.0.1', () => resolve(server))
  })
}

let ws
let seq = 0
const pending = new Map()

async function connectCdp() {
  for (let i = 0; i < 100; i++) {
    try {
      const list = await fetch(`http://127.0.0.1:${CDP_PORT}/json/list`).then((r) => r.json())
      const page = list.find((x) => x.type === 'page')
      if (page) {
        ws = new WebSocket(page.webSocketDebuggerUrl)
        await new Promise((resolve, reject) => {
          ws.onopen = resolve
          ws.onerror = reject
        })
        ws.onmessage = (ev) => {
          const msg = JSON.parse(ev.data)
          if (msg.id && pending.has(msg.id)) {
            const { resolve, reject } = pending.get(msg.id)
            pending.delete(msg.id)
            if (msg.error) reject(new Error(JSON.stringify(msg.error)))
            else resolve(msg.result)
          }
        }
        return
      }
    } catch (e) {
      // Chrome not up yet
    }
    await sleep(100)
  }
  throw new Error('CDP connect timeout')
}

function send(method, params = {}) {
  return new Promise((resolve, reject) => {
    const id = ++seq
    pending.set(id, { resolve, reject })
    ws.send(JSON.stringify({ id, method, params }))
  })
}

async function evalValue(expression) {
  const r = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: false })
  if (r.exceptionDetails) throw new Error('evaluate failed: ' + JSON.stringify(r.exceptionDetails))
  return r.result ? r.result.value : undefined
}

async function waitFor(expression, timeoutMs = 10000, label = expression) {
  const deadline = Date.now() + timeoutMs
  let last
  while (Date.now() < deadline) {
    try {
      last = await evalValue(expression)
      if (last) return last
    } catch (e) {
      last = e.message
    }
    await sleep(100)
  }
  throw new Error(`waitFor timeout: ${label} (last=${JSON.stringify(last)})`)
}

const BRIDGE = `
(function () {
  try {
    localStorage.setItem('currentUser', JSON.stringify({ employeeNo: 'CASH-UI', name: '测试收银员', role: '收银员' }));
  } catch (e) { /* ignore */ }
  var listeners = [];
  var posted = [];
  window.__posted = posted;
  window.__pageErrors = [];
  window.addEventListener('error', function (e) { window.__pageErrors.push(String(e.message || e)); });
  window.addEventListener('unhandledrejection', function (e) { window.__pageErrors.push('rejection:' + String(e.reason)); });
  window.chrome = window.chrome || {};
  window.chrome.webview = {
    postMessage: function (msg) { posted.push(msg); },
    addEventListener: function (type, fn) { if (type === 'message') listeners.push(fn); }
  };
  window.__deliver = function (action, data) {
    var ev = { data: { action: action, data: data } };
    listeners.slice().forEach(function (fn) {
      try { fn(ev); } catch (e) { window.__pageErrors.push(String((e && e.stack) || e)); }
    });
  };
  window.__bridgeReady = true;
})();
`

const DETAIL = {
  id: 1,
  orderNo: 'C-001',
  tableNo: 'A1',
  status: '进行中',
  orderMode: 'table',
  time: '2026-11-19 10:00:00',
  cashier: '测试',
  people: 2,
  amount: 20,
  settledAmount: 20,
  subtotal: 20,
  discount: 0,
  itemCount: 2,
  qtyCount: 2,
  serviceFee: 0,
  promoAmount: 0,
  memberDiscount: 0,
  couponDiscount: 0,
  payments: [],
  items: [{ id: 11, name: '测试菜', price: 10, qty: 2, effQty: 2, returnableQty: 2, servedQty: 0, returnQty: 0, spec: '' }],
  dishes: [{ name: '测试菜', price: 10, qty: 2, effectiveQty: 2, spec: '' }]
}

const LIST = {
  page: 1,
  pages: 1,
  total: 1,
  summary: { count: 1, amount: 20 },
  counts: { all: 1, ongoing: 1, done: 0, pending: 0, refunded: 0, approval: 0 },
  cashiers: [],
  list: [{
    id: 1, orderNo: 'C-001', tableNo: 'A1', status: '进行中', time: '2026-11-19 10:00:00',
    cashier: '测试', amount: 20, itemCount: 2, qtyCount: 2, people: 2
  }]
}

const AUDIT = {
  page: 1, pages: 1, total: 1, pageSize: 20,
  summary: { count: 1, amount: 20 },
  operators: [{ operatorNo: 'CASH-UI', operatorName: '测试收银员' }],
  list: [{
    id: 1, batchId: 'b1', orderId: 1, orderNo: 'C-001', orderMode: 'table',
    tableId: 1, tableNo: 'A1', operatorNo: 'CASH-UI', operatorName: '测试收银员',
    operatorRole: '收银员', device: '收银机', reason: '顾客取消', items: [],
    itemCount: 2, totalAmount: 20, passwordRequired: true, passwordVerified: true,
    clientActionId: 'ui_cancel_1', canceledAt: '2026-11-19 10:05:00', requestIp: '127.0.0.1'
  }]
}

async function openDetail() {
  await evalValue('window.selectOrder(1)')
  await waitFor('window.__posted.some(function (m) { return m.action === "ordersDetail" })', 5000, 'ordersDetail post')
  await evalValue(`__deliver('ordersDetailResult', ${JSON.stringify({ success: true, data: DETAIL })})`)
  await waitFor('!!document.querySelector("#detailPanel .dp-card")', 5000, 'order detail rendered')
}

async function main() {
  if (!fs.existsSync(CHROME)) throw new Error('Chrome not found: ' + CHROME)
  fs.rmSync(PROFILE, { recursive: true, force: true })

  const server = await startServer()
  const port = server.address().port
  const chrome = spawn(CHROME, [
    '--headless=new',
    `--remote-debugging-port=${CDP_PORT}`,
    `--user-data-dir=${PROFILE}`,
    '--no-first-run',
    '--no-default-browser-check',
    '--disable-gpu',
    '--hide-scrollbars',
    '--window-size=1280,900',
    'about:blank'
  ], { stdio: 'ignore' })

  try {
    await connectCdp()
    await send('Page.enable')
    await send('Runtime.enable')
    await send('Page.addScriptToEvaluateOnNewDocument', { source: BRIDGE })
    await send('Page.navigate', { url: `http://127.0.0.1:${port}/orders.html` })
    await waitFor('window.__bridgeReady === true && document.readyState === "complete"', 15000, 'page ready')
    await waitFor('window.__posted && window.__posted.some(function (m) { return m.action === "ordersList" })', 15000, 'ordersList post')
    await evalValue(`__deliver('ordersListResult', ${JSON.stringify({ success: true, data: LIST })})`)
    await waitFor('document.querySelectorAll("#orderList .order-item").length >= 1', 5000, 'order list rendered')
    await evalValue(`__deliver('settingsGetResult', ${JSON.stringify({
      success: true, data: { pos: { cashier: { cancelRequirePassword: true } } }
    })})`)

    // 普通收银员不显示撤单记录入口
    check('收银员不显示撤单记录入口', await evalValue('document.getElementById("cancelAuditBtn").hidden === true'))

    await openDetail()
    await evalValue('window.cancelOrder()')
    await waitFor('document.getElementById("cancelModal").hidden === false', 5000, 'cancel modal open')
    check('撤单弹窗打开并显示订单信息',
      await evalValue('!!document.querySelector("#cancelInfo b")'))
    check('收银员撤单显示密码框',
      await evalValue('document.getElementById("cancelPwdWrap").hidden === false'))

    // 原因校验：清空后提交不得发请求
    await evalValue(`
      document.getElementById('cancelReasonText').value = '';
      window.submitCancelOrder();
    `)
    check('空原因显示前端错误',
      await evalValue('(document.getElementById("cancelErr").textContent || "").indexOf("撤单原因") >= 0'))
    check('空原因不提交撤单请求',
      await evalValue('window.__posted.filter(function (m) { return m.action === "cancelTableOrder" }).length === 0'))

    // 密码格式校验：3 位数字不提交
    await evalValue(`
      document.getElementById('cancelReasonText').value = '顾客取消';
      document.getElementById('cancelPassword').value = '123';
      window.submitCancelOrder();
    `)
    check('密码格式错误显示错误',
      await evalValue('(document.getElementById("cancelErr").textContent || "").indexOf("4-8") >= 0'))
    check('密码格式错误不提交撤单请求',
      await evalValue('window.__posted.filter(function (m) { return m.action === "cancelTableOrder" }).length === 0'))

    // 正常提交
    await evalValue(`
      document.getElementById('cancelReasonText').value = '顾客取消';
      document.getElementById('cancelPassword').value = '1234';
      window.submitCancelOrder();
    `)
    const cancelMsg = await evalValue('(function () { var a = window.__posted.filter(function (m) { return m.action === "cancelTableOrder" }); return a[a.length - 1] || null })()')
    check('撤单请求已发送', !!cancelMsg)
    check('撤单请求携带原因/密码/操作员/设备/幂等键',
      !!cancelMsg && cancelMsg.data.reason === '顾客取消'
      && cancelMsg.data.cancelPassword === '1234'
      && cancelMsg.data.operatorNo === 'CASH-UI'
      && !!cancelMsg.data.device
      && String(cancelMsg.data.clientActionId || '').length > 0,
      cancelMsg ? JSON.stringify(cancelMsg.data) : '')

    await evalValue(`__deliver('tableActionResult', ${JSON.stringify({ success: true, message: '订单已取消', actionKind: 'cancel' })})`)
    await waitFor('document.getElementById("cancelModal").hidden === true', 5000, 'cancel modal closed')
    check('成功回执关闭撤单弹窗', true)

    // 失败路径：弹窗保留并显示后端真实错误
    await evalValue('window.cancelOrder()')
    await waitFor('document.getElementById("cancelModal").hidden === false', 5000, 'cancel modal reopen')
    await evalValue(`
      document.getElementById('cancelReasonText').value = '客人换桌';
      document.getElementById('cancelPassword').value = '9999';
      window.submitCancelOrder();
    `)
    await evalValue(`__deliver('tableActionResult', ${JSON.stringify({ success: false, message: '撤单密码不正确', actionKind: 'cancel' })})`)
    await waitFor('(document.getElementById("cancelErr").textContent || "").indexOf("撤单密码不正确") >= 0', 5000, 'backend error shown')
    check('失败回执显示后端真实错误', true)
    check('失败后撤单弹窗保持打开', await evalValue('document.getElementById("cancelModal").hidden === false'))
    check('失败后确认按钮恢复可用', await evalValue('document.getElementById("cancelSubmitBtn").disabled === false'))

    // 未设置密码的收银员：弹窗提前提示联系店长（登录态布尔值，不缓存哈希）
    await evalValue(`localStorage.setItem('currentUser', JSON.stringify({ employeeNo: 'CASH-NO-PWD', name: '未设密码收银员', role: '收银员', hasReturnPwd: false }))`)
    await evalValue('window.cancelOrder()')
    await waitFor('document.getElementById("cancelModal").hidden === false', 5000, 'no-password cancel modal')
    check('未设置退菜/撤单密码时弹窗提前提示',
      await evalValue('(document.getElementById("cancelPwdTip").textContent || "").indexOf("尚未设置") >= 0'))
    await evalValue('window.closeCancel()')

    // 店长角色：撤单记录入口可用；2026-11-20 起撤单也必须输入密码
    await evalValue(`localStorage.setItem('currentUser', JSON.stringify({ employeeNo: 'MGR-UI', name: '测试店长', role: '店长', hasReturnPwd: true }))`)
    await evalValue('window.cancelOrder()')
    await waitFor('document.getElementById("cancelModal").hidden === false', 5000, 'manager cancel modal')
    check('店长撤单显示密码框',
      await evalValue('document.getElementById("cancelPwdWrap").hidden === false'))
    check('店长撤单密码框必填提示可读',
      await evalValue('(document.getElementById("cancelPwdTip").textContent || "").length > 0'))
    await evalValue('window.closeCancel()')

    await evalValue('window.openCancelAudits()')
    await waitFor('document.getElementById("cancelAuditModal").hidden === false', 5000, 'audit modal open')
    const auditMsg = await evalValue('(function () { var a = window.__posted.filter(function (m) { return m.action === "cancelAudits" }); return a[a.length - 1] || null })()')
    check('撤单记录请求已发送并带日期', !!auditMsg && !!auditMsg.data.dateFrom && !!auditMsg.data.dateTo,
      auditMsg ? JSON.stringify(auditMsg.data) : '')
    await evalValue(`__deliver('cancelAuditsResult', ${JSON.stringify({ success: true, data: AUDIT })})`)
    await waitFor('!!document.querySelector("#cancelAuditList .audit-row")', 5000, 'audit row rendered')
    const auditText = await evalValue('document.getElementById("cancelAuditList").textContent')
    check('撤单记录显示订单号/模式/桌号/操作员/设备/原因/金额/项数/密码标记',
      auditText.indexOf('C-001') >= 0 && auditText.indexOf('桌台') >= 0
      && auditText.indexOf('A1') >= 0 && auditText.indexOf('测试收银员') >= 0
      && auditText.indexOf('收银机') >= 0 && auditText.indexOf('顾客取消') >= 0
      && auditText.indexOf('20.00') >= 0 && auditText.indexOf('2 项') >= 0
      && auditText.indexOf('已验证密码') >= 0,
      auditText)
    check('撤单记录不显示密码原文', auditText.indexOf('1234') === -1)

    // 筛选：设置员工/类型/关键字后查询，验证请求参数
    await evalValue(`
      document.getElementById('caOperator').value = 'CASH-UI';
      document.getElementById('caMode').value = 'table';
      document.getElementById('caKeyword').value = 'C-001';
      window.loadCancelAudits(1);
    `)
    const filterMsg = await evalValue('(function () { var a = window.__posted.filter(function (m) { return m.action === "cancelAudits" }); return a[a.length - 1] || null })()')
    check('撤单记录筛选参数正确下发',
      !!filterMsg && filterMsg.data.operatorNo === 'CASH-UI'
      && filterMsg.data.orderMode === 'table' && filterMsg.data.keyword === 'C-001',
      filterMsg ? JSON.stringify(filterMsg.data) : '')

    // 系统设置 → 收银设置：撤单密码开关存在且可保存
    await send('Page.navigate', { url: `http://127.0.0.1:${port}/settings.html` })
    await waitFor('window.__bridgeReady === true && document.readyState === "complete"', 15000, 'settings page ready')
    await waitFor('window.__posted.some(function (m) { return m.action === "loadAllSettings" })', 15000, 'settings load post')
    await evalValue(`__deliver('settingsGetResult', ${JSON.stringify({
      success: true,
      data: {
        shop: {},
        pos: { cashier: { cancelRequirePassword: true, autoEnter: false, autoCashbox: true, receiptCount: 1, roundMode: 'jiao', maxDiscount: 20, callPrefix: 'A-', allowNegative: false, forceCashCheck: true } },
        payments: [],
        stats: {}
      }
    })})`)
    await evalValue('document.querySelector(\'[data-section="cashier"]\').click()')
    await waitFor('!!document.getElementById("ckCancelPwd")', 5000, 'cancel password switch rendered')
    check('收银设置显示「撤台/撤单需要密码」开关',
      await evalValue('document.getElementById("ckCancelPwd").checked === true'))
    await evalValue(`
      document.getElementById('ckCancelPwd').checked = false;
      window.saveSettings();
    `)
    const saveMsg = await evalValue('(function () { var a = window.__posted.filter(function (m) { return m.action === "saveAllSettings" }); return a[a.length - 1] || null })()')
    check('保存设置下发 cancelRequirePassword=false',
      !!saveMsg && saveMsg.data.pos && saveMsg.data.pos.cashier
      && saveMsg.data.pos.cashier.cancelRequirePassword === false,
      saveMsg ? JSON.stringify(saveMsg.data) : '')

    check('页面无未捕获错误',
      await evalValue('(window.__pageErrors || []).length === 0'),
      JSON.stringify(await evalValue('window.__pageErrors || []')))

    console.log(`\n===== ORDER CANCEL/AUDIT UI PASS=${pass} FAIL=${fail} =====`)
    return fail === 0 ? 0 : 1
  } finally {
    try { ws && ws.close() } catch (e) {}
    try { chrome.kill() } catch (e) {}
    if (process.platform === 'win32') {
      try { execFileSync('taskkill', ['/pid', String(chrome.pid), '/T', '/F'], { stdio: 'ignore' }) } catch (e) {}
    }
    await new Promise((resolve) => {
      const timer = setTimeout(resolve, 3000)
      chrome.once('exit', () => { clearTimeout(timer); resolve() })
    })
    server.close()
    try {
      fs.rmSync(PROFILE, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 })
    } catch (e) {
      // OS temp cleanup will handle it
    }
  }
}

main().then((code) => process.exit(code)).catch((err) => {
  console.error('FATAL', err)
  process.exit(2)
})
