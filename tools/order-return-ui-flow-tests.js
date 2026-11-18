#!/usr/bin/env node
'use strict'

/**
 * 收银端订单查询页「退菜」UI 事件流测试。
 *
 * 用 headless Chrome 加载真实 CashRegister/wwwroot/orders.html + orders.js，
 * 注入 WebView2 消息桥，验证：
 *   选择进行中订单 → 打开退菜 → 提交携带 clientActionId →
 *   成功回执显示成功提示并关闭弹窗；
 *   业务失败回执显示真实错误提示且页面不崩溃。
 *
 * 运行：node tools/order-return-ui-flow-tests.js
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
const CDP_PORT = 9233
const PROFILE = path.join(os.tmpdir(), 'lsf-order-return-ui-' + process.pid)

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
  orderNo: 'T-001',
  tableNo: 'A1',
  status: '进行中',
  time: '2026-11-17 10:00:00',
  cashier: '测试',
  people: 2,
  amount: 20,
  subtotal: 20,
  discount: 0,
  itemCount: 2,
  qtyCount: 2,
  serviceFee: 0,
  promoAmount: 0,
  memberDiscount: 0,
  couponDiscount: 0,
  payments: [],
  items: [{ id: 11, name: '测试菜', price: 10, qty: 2, returnableQty: 2, servedQty: 0, returnQty: 0, spec: '' }],
  dishes: [{ name: '测试菜', price: 10, qty: 2, spec: '' }]
}

const LIST = {
  page: 1,
  pages: 1,
  total: 1,
  summary: { count: 1, amount: 20 },
  counts: { all: 1, ongoing: 1, done: 0, pending: 0, refunded: 0, approval: 0 },
  cashiers: [],
  list: [{
    id: 1, orderNo: 'T-001', tableNo: 'A1', status: '进行中', time: '2026-11-17 10:00:00',
    cashier: '测试', amount: 20, itemCount: 2, qtyCount: 2, people: 2
  }]
}

async function openReturnWithDetail() {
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

    await openReturnWithDetail()
    await evalValue('window.openReturn()')
    await waitFor('!!document.querySelector("#returnItems .return-qty")', 5000, 'return items rendered')
    check('退菜弹窗打开', await evalValue('document.getElementById("returnModal").hidden === false'))
    check('可退菜品输入框存在', await evalValue('!!document.querySelector("#returnItems .return-qty")'))

    // 成功路径
    await evalValue(`
      document.querySelector('#returnItems .return-qty').value = '1';
      window.submitReturn();
    `)
    const returnMsg = await evalValue('(function () { var a = window.__posted.filter(function (m) { return m.action === "orderItemReturn" }); return a[a.length - 1] || null })()')
    check('退菜请求已发送', !!returnMsg)
    check('退菜请求携带 clientActionId', !!returnMsg && String(returnMsg.data.clientActionId || '').length > 0,
      returnMsg ? String(returnMsg.data.clientActionId || '') : '')
    await evalValue(`__deliver('tableActionResult', ${JSON.stringify({ success: true, message: '已退 1 份', actionKind: 'return' })})`)
    await waitFor('(document.getElementById("toast").textContent || "").indexOf("退菜成功") >= 0', 5000, 'success toast')
    check('成功回执显示成功提示', true)
    check('成功后退菜弹窗关闭', await evalValue('document.getElementById("returnModal").hidden === true'))

    // 失败路径：重新加载详情 → 再次提交 → 业务失败
    await openReturnWithDetail()
    await evalValue('window.openReturn()')
    await waitFor('!!document.querySelector("#returnItems .return-qty")', 5000, 'return items rendered (failure path)')
    await evalValue(`
      document.querySelector('#returnItems .return-qty').value = '1';
      window.submitReturn();
    `)
    await evalValue(`__deliver('tableActionResult', ${JSON.stringify({ success: false, message: '退菜失败：已超过可退数量', actionKind: 'return' })})`)
    await waitFor('(document.getElementById("toast").textContent || "").indexOf("退菜失败：已超过可退数量") >= 0', 5000, 'error toast')
    check('失败回执显示真实错误提示', true)
    check('失败后弹窗保持打开可修正数量', await evalValue('document.getElementById("returnModal").hidden === false'))
    check('失败后退菜按钮恢复可用', await evalValue('document.getElementById("returnSubmit").disabled === false'))

    check('页面无未捕获错误',
      await evalValue('(window.__pageErrors || []).length === 0'),
      JSON.stringify(await evalValue('window.__pageErrors || []')))

    console.log(`\n===== ORDER RETURN UI FLOW PASS=${pass} FAIL=${fail} =====`)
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
