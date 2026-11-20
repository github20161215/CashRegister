#!/usr/bin/env node
'use strict'

/**
 * 收银端点餐页「撤单/撤台」UI 事件流测试（headless Chrome）。
 *
 * 验证：
 *   - 直接点餐/桌台撤单都出现真实原因输入；
 *   - 门店开启密码时所有角色（含店长/管理员/老板）都显示密码框；关闭密码时隐藏；
 *   - 原因/密码校验失败不提交；
 *   - 提交携带 reason/cancelPassword/operatorNo/device/clientActionId；
 *   - 成功回执关闭弹窗。
 */

const http = require('http')
const fs = require('fs')
const path = require('path')
const os = require('os')
const { spawn, execFileSync } = require('child_process')

const ROOT = path.resolve(__dirname, '..')
const WWW = path.join(ROOT, 'CashRegister', 'wwwroot')
const CHROME = process.env.CHROME_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe'
const CDP_PORT = 9235
const PROFILE = path.join(os.tmpdir(), 'lsf-diancan-cancel-ui-' + process.pid)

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

const TABLE_ORDER = {
  success: true,
  data: {
    order: {
      id: 7, orderNo: 'D-007', orderMode: 'table', people: 2, openTime: '2026-11-19 10:00:00',
      dishCount: 1, orderedAmount: 20, amount: 20
    },
    table: { tableId: 3, tableNo: 'B2', area: '大厅', people: 2, waiter: '小王' },
    items: [
      { id: 71, name: '测试菜', price: 10, qty: 2, amount: 20, effQty: 2, servedQty: 0, spec: '' }
    ]
  }
}
const QUICK_ORDER = {
  success: true,
  data: {
    order: {
      id: 8, orderNo: 'Q-008', orderMode: 'quick', people: 0, openTime: '2026-11-19 10:00:00',
      dishCount: 1, orderedAmount: 10, amount: 10, pickupNo: 'A-008'
    },
    items: [
      { id: 81, name: '快餐菜', price: 10, qty: 1, amount: 10, effQty: 1, servedQty: 0, spec: '' }
    ]
  }
}

async function openCancel() {
  await evalValue('window.cancelOrder()')
  await waitFor('document.getElementById("cancelMask").hidden === false', 5000, 'cancel modal open')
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

    // 门店开启撤单密码
    await evalValue(`__deliver('settingsGetResult', ${JSON.stringify({
      success: true, data: { pos: { cashier: { cancelRequirePassword: true }, display: {} } }
    })})`)
    await evalValue(`__deliver('renderTableOrder', ${JSON.stringify(TABLE_ORDER)})`)
    await waitFor('!!document.querySelector("#orderedList .ordered-item")', 5000, 'ordered item rendered')

    await openCancel()
    check('桌台撤单出现原因输入', await evalValue('!!document.getElementById("cancelReason")'))
    check('桌台撤单收银员显示密码框',
      await evalValue('document.getElementById("cancelPwdWrap").hidden === false'))
    check('撤单原因快捷项存在',
      await evalValue('document.querySelectorAll("#cancelReasons .spec-tag").length >= 4'))

    // 空原因不提交
    await evalValue(`
      document.getElementById('cancelReason').value = '';
      window.submitCancelOrder();
    `)
    check('空原因显示错误且不提交',
      await evalValue('(document.getElementById("cancelErr").textContent || "").indexOf("撤单原因") >= 0')
      && await evalValue('window.__posted.filter(function (m) { return m.action === "cancelTableOrder" }).length === 0'))

    // 正确提交
    await evalValue(`
      document.getElementById('cancelReason').value = '顾客取消';
      document.getElementById('cancelPwd').value = '1234';
      window.submitCancelOrder();
    `)
    const msg = await evalValue('(function () { var a = window.__posted.filter(function (m) { return m.action === "cancelTableOrder" }); return a[a.length - 1] || null })()')
    check('点餐页撤单请求携带原因/密码/操作员/设备/幂等键',
      !!msg && msg.data.reason === '顾客取消' && msg.data.cancelPassword === '1234'
      && msg.data.operatorNo === 'CASH-UI' && !!msg.data.device
      && String(msg.data.clientActionId || '').length > 0,
      msg ? JSON.stringify(msg.data) : '')
    await evalValue(`__deliver('tableActionResult', ${JSON.stringify({ success: true, message: '已撤台', actionKind: 'cancel' })})`)
    await waitFor('document.getElementById("cancelMask").hidden === true', 5000, 'cancel modal closed')
    check('点餐页撤单成功关闭弹窗', true)

    // 失败路径：保留弹窗并显示后端真实业务错误
    await openCancel()
    await evalValue(`
      document.getElementById('cancelReason').value = '顾客取消';
      document.getElementById('cancelPwd').value = '9999';
      window.submitCancelOrder();
    `)
    const firstCancelId = await evalValue(`(function () {
      var a = window.__posted.filter(function (m) { return m.action === "cancelTableOrder"; });
      return a[a.length - 1] ? a[a.length - 1].data.clientActionId : '';
    })()`)
    await evalValue(`__deliver('tableActionResult', ${JSON.stringify({
      success: false, message: '撤单密码不正确', code: 'E_CANCEL_PASSWORD_INVALID',
      httpStatus: 200, networkError: false, actionKind: 'cancel'
    })})`)
    await waitFor('(document.getElementById("cancelErr").textContent || "").indexOf("撤单密码不正确") >= 0', 5000, 'backend error shown')
    check('点餐页撤单失败显示后端真实错误', true)
    check('点餐页撤单失败保留弹窗',
      await evalValue('document.getElementById("cancelMask").hidden === false'))
    // 密码错误后改正密码重试：必须复用同一幂等键
    await evalValue(`
      document.getElementById('cancelPwd').value = '1234';
      window.submitCancelOrder();
    `)
    const retryCancelId = await evalValue(`(function () {
      var a = window.__posted.filter(function (m) { return m.action === "cancelTableOrder"; });
      return a[a.length - 1] ? a[a.length - 1].data.clientActionId : '';
    })()`)
    check('撤单密码错误不误清幂等键（重试复用同一 ID）',
      !!firstCancelId && retryCancelId === firstCancelId,
      'first=' + firstCancelId + ' retry=' + retryCancelId)
    await evalValue(`__deliver('tableActionResult', ${JSON.stringify({
      success: true, message: '已撤台', actionKind: 'cancel'
    })})`)
    await waitFor('document.getElementById("cancelMask").hidden === true', 5000, 'retry cancel closed')
    check('改正密码后撤单成功关闭弹窗', true)

    // 2026-11-20：店长/管理员/老板不再免密，门店开启后同样显示密码框
    for (const role of ['店长', '管理员', '老板']) {
      await evalValue(`localStorage.setItem('currentUser', JSON.stringify({ employeeNo: 'MGR-UI', name: '测试${role}', role: '${role}', hasReturnPwd: true }))`)
      await evalValue(`__deliver('renderTableOrder', ${JSON.stringify(QUICK_ORDER)})`)
      await waitFor('document.body.textContent.indexOf("Q-008") >= 0', 5000, 'quick order rendered')
      await openCancel()
      check(`${role}直接点餐撤单显示密码框`,
        await evalValue('document.getElementById("cancelPwdWrap").hidden === false'))
      check(`${role}撤单仍显示原因输入`,
        await evalValue('!!document.getElementById("cancelReason")'))
      await evalValue('window.closeCancelModal()')
    }

    // 门店关闭密码 + 收银员：密码框隐藏，原因仍必填
    await evalValue(`localStorage.setItem('currentUser', JSON.stringify({ employeeNo: 'CASH-UI', name: '测试收银员', role: '收银员' }))`)
    await evalValue(`__deliver('settingsGetResult', ${JSON.stringify({
      success: true, data: { pos: { cashier: { cancelRequirePassword: false }, display: {} } }
    })})`)
    await openCancel()
    check('门店关闭密码后收银员撤单隐藏密码框',
      await evalValue('document.getElementById("cancelPwdWrap").hidden === true'))
    check('关闭密码后原因仍必填',
      await evalValue('!!document.getElementById("cancelReason")'))
    await evalValue('window.closeCancelModal()')

    check('页面无未捕获错误',
      await evalValue('(window.__pageErrors || []).length === 0'),
      JSON.stringify(await evalValue('window.__pageErrors || []')))

    console.log(`\n===== DIANCAN CANCEL UI PASS=${pass} FAIL=${fail} =====`)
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
