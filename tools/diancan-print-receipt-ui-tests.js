#!/usr/bin/env node
'use strict'

/**
 * 收银端点餐页「客单/预结单打印回执」UI 回归（headless Chrome）。
 *
 * 覆盖 2026-11-20 客户问题 2：
 *   - 自动客单打印遇到 E_FRONT_DOC_DISABLED 不弹红色错误，只记录 code/docType；
 *   - 自动打印遇到真实错误（打印机离线/模板损坏等）仍然弹 error；
 *   - 手动打印遇到门店关闭单据时给出明确 warn，不伪装成成功；
 *   - 手动打印成功仍显示 success；
 *   - 预结单被门店关闭时提示「未开启预结单」。
 *
 * 运行：node tools/diancan-print-receipt-ui-tests.js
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
const CDP_PORT = 9236
const PROFILE = path.join(os.tmpdir(), 'lsf-diancan-print-ui-' + process.pid)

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
  '.html': 'text/html; charset=utf-8', '.js': 'text/javascript; charset=utf-8',
  '.css': 'text/css; charset=utf-8', '.json': 'application/json; charset=utf-8',
  '.png': 'image/png', '.jpg': 'image/jpeg', '.jpeg': 'image/jpeg', '.gif': 'image/gif',
  '.svg': 'image/svg+xml', '.ico': 'image/x-icon', '.woff': 'font/woff', '.woff2': 'font/woff2', '.ttf': 'font/ttf'
}

function startServer() {
  return new Promise((resolve) => {
    const server = http.createServer((req, res) => {
      let rel = decodeURIComponent((req.url || '/').split('?')[0])
      if (rel === '/') rel = '/diancan.html'
      const file = path.resolve(WWW, '.' + rel)
      if (!file.startsWith(WWW + path.sep) && file !== WWW) { res.writeHead(403); res.end('forbidden'); return }
      fs.readFile(file, (err, data) => {
        if (err) { res.writeHead(404); res.end('not found'); return }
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
        await new Promise((resolve, reject) => { ws.onopen = resolve; ws.onerror = reject })
        ws.onmessage = (ev) => {
          const msg = JSON.parse(ev.data)
          if (msg.id && pending.has(msg.id)) {
            const { resolve, reject } = pending.get(msg.id)
            pending.delete(msg.id)
            if (msg.error) reject(new Error(JSON.stringify(msg.error))); else resolve(msg.result)
          }
        }
        return
      }
    } catch (e) { /* not up */ }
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
    try { last = await evalValue(expression); if (last) return last } catch (e) { last = e.message }
    await sleep(100)
  }
  throw new Error(`waitFor timeout: ${label} (last=${JSON.stringify(last)})`)
}

const BRIDGE = `
(function () {
  try { localStorage.setItem('currentUser', JSON.stringify({ employeeNo: 'CASH-UI', name: '测试收银员', role: '收银员' })); } catch (e) {}
  var listeners = [];
  var posted = [];
  window.__posted = posted;
  window.__pageErrors = [];
  window.__infos = [];
  window.addEventListener('error', function (e) { window.__pageErrors.push(String(e.message || e)); });
  window.addEventListener('unhandledrejection', function (e) { window.__pageErrors.push('rejection:' + String(e.reason)); });
  window.chrome = window.chrome || {};
  window.chrome.webview = {
    postMessage: function (msg) { posted.push(msg); },
    addEventListener: function (type, fn) { if (type === 'message') listeners.push(fn); }
  };
  window.__deliver = function (action, data) {
    var ev = { data: { action: action, data: data } };
    listeners.slice().forEach(function (fn) { try { fn(ev); } catch (e) { window.__pageErrors.push(String((e && e.stack) || e)); } });
  };
  window.__bridgeReady = true;
})();
`

const ORDER = {
  success: true,
  data: {
    order: {
      id: 19, orderNo: 'P-019', orderMode: 'table', people: 2, openTime: '2026-11-20 10:00:00',
      dishCount: 1, orderedAmount: 20, amount: 20
    },
    table: { tableId: 5, tableNo: 'C3', area: '大厅', people: 2, waiter: '小李' },
    items: [
      { id: 191, name: '测试菜', price: 10, qty: 2, amount: 20, effQty: 2, servedQty: 0, spec: '' }
    ]
  }
}

async function clearToast() {
  await evalValue(`
    (function () {
      var t = document.getElementById('toast');
      if (t) { t.className = 'toast'; t.textContent = ''; }
    })()
  `)
}
async function toastState() {
  return await evalValue(`(function () {
    var t = document.getElementById('toast');
    return t ? { cls: t.className || '', text: t.textContent || '' } : { cls: '', text: '' };
  })()`)
}
async function lastPrint() {
  return await evalValue(`(function () {
    var a = window.__posted.filter(function (m) { return m.action === 'printReceipt' });
    return a[a.length - 1] || null;
  })()`)
}

async function main() {
  if (!fs.existsSync(CHROME)) throw new Error('Chrome not found: ' + CHROME)
  fs.rmSync(PROFILE, { recursive: true, force: true })
  const server = await startServer()
  const port = server.address().port
  const chrome = spawn(CHROME, [
    '--headless=new', `--remote-debugging-port=${CDP_PORT}`, `--user-data-dir=${PROFILE}`,
    '--no-first-run', '--no-default-browser-check', '--disable-gpu', '--hide-scrollbars',
    '--window-size=1280,900', 'about:blank'
  ], { stdio: 'ignore' })

  try {
    await connectCdp()
    await send('Page.enable')
    await send('Runtime.enable')
    await send('Page.addScriptToEvaluateOnNewDocument', { source: BRIDGE })
    await send('Page.navigate', { url: `http://127.0.0.1:${port}/diancan.html` })
    await waitFor('window.__bridgeReady === true && document.readyState === "complete"', 15000, 'page ready')
    await evalValue(`__deliver('renderTableOrder', ${JSON.stringify(ORDER)})`)
    await waitFor('document.getElementById("orderedSection") && document.getElementById("orderedSection").hidden === false', 5000, 'order rendered')
    await evalValue(`
      (function () {
        var orig = console.info;
        console.info = function () {
          window.__infos.push(Array.prototype.slice.call(arguments).join(' '));
          if (orig) orig.apply(console, arguments);
        };
      })()
    `)

    // 1. 自动客单 + 门店关闭客单：不弹 error，日志记录 code/docType
    await clearToast()
    await evalValue('window.printReceipt(true)')
    let posted = await lastPrint()
    check('自动客单请求已发送且 docType=guest',
      !!posted && posted.data && posted.data.docType === 'guest',
      posted ? JSON.stringify(posted.data && posted.data.docType) : '')
    await evalValue(`__deliver('printReceiptResult', ${JSON.stringify({
      success: false, message: '该单据未开启前台打印', printer: '', code: 'E_FRONT_DOC_DISABLED'
    })})`)
    let t = await toastState()
    check('自动打印遇到 E_FRONT_DOC_DISABLED 不弹红色错误',
      t.cls.indexOf('error') === -1 && t.text.indexOf('未开启') === -1,
      JSON.stringify(t))
    const infos = await evalValue('window.__infos.join("\\n")')
    check('自动跳过写入诊断日志（code + docType）',
      infos.indexOf('E_FRONT_DOC_DISABLED') >= 0 && infos.indexOf('docType=guest') >= 0,
      infos)

    // 2. 自动客单 + 真实失败：仍弹 error
    await clearToast()
    await evalValue('window.printReceipt(true)')
    await evalValue(`__deliver('printReceiptResult', ${JSON.stringify({
      success: false, message: '打印机离线', printer: '', code: 'E_PRINTER_OFFLINE'
    })})`)
    t = await toastState()
    check('自动打印真实失败仍弹 error 并显示原因',
      t.cls.indexOf('error') >= 0 && t.text.indexOf('打印机离线') >= 0,
      JSON.stringify(t))

    // 3. 手动客单 + 门店关闭客单：明确 warn，不伪装成成功
    await clearToast()
    await evalValue('window.printReceipt(false)')
    await evalValue(`__deliver('printReceiptResult', ${JSON.stringify({
      success: false, message: '该单据未开启前台打印', printer: '', code: 'E_FRONT_DOC_DISABLED'
    })})`)
    t = await toastState()
    check('手动打印禁用单据提示 warn 且说明未开启客单',
      t.cls.indexOf('warn') >= 0 && t.cls.indexOf('success') === -1 && t.text.indexOf('未开启客单') >= 0,
      JSON.stringify(t))

    // 4. 手动客单成功：仍显示 success
    await clearToast()
    await evalValue('window.printReceipt(false)')
    await evalValue(`__deliver('printReceiptResult', ${JSON.stringify({
      success: true, message: '小票已发送到打印机', printer: '前台小票机', code: ''
    })})`)
    t = await toastState()
    check('手动打印成功显示 success 和打印机名',
      t.cls.indexOf('success') >= 0 && t.text.indexOf('前台小票机') >= 0,
      JSON.stringify(t))

    // 5. 手动预结单 + 任务禁用：提示未开启预结单
    await clearToast()
    await evalValue('window.printPrebill()')
    posted = await lastPrint()
    check('预结单请求 docType=prebill', !!posted && posted.data && posted.data.docType === 'prebill',
      posted ? JSON.stringify(posted.data && posted.data.docType) : '')
    await evalValue(`__deliver('printReceiptResult', ${JSON.stringify({
      success: false, message: '该单据未开启前台打印', printer: '', code: 'E_FRONT_DOC_DISABLED'
    })})`)
    t = await toastState()
    check('手动预结单禁用提示「未开启预结单」',
      t.cls.indexOf('warn') >= 0 && t.text.indexOf('预结单') >= 0,
      JSON.stringify(t))

    check('页面无未捕获错误',
      await evalValue('(window.__pageErrors || []).length === 0'),
      JSON.stringify(await evalValue('window.__pageErrors || []')))

    console.log(`\n===== DIANCAN PRINT UI PASS=${pass} FAIL=${fail} =====`)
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
    try { fs.rmSync(PROFILE, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 }) } catch (e) {}
  }
}

main().then((code) => process.exit(code)).catch((err) => {
  console.error('FATAL', err)
  process.exit(2)
})
