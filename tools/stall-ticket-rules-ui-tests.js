#!/usr/bin/env node
'use strict'

/**
 * 档口设置页「四类单据独立开关/份数」UI 测试（真实 stall.html + headless Chrome）。
 *
 * 覆盖：
 *   - 不再显示客单；四行复选框 + 各自份数下拉；
 *   - 回填四类规则；未勾选行份数禁用；
 *   - 全部不勾选可保存，保存请求携带结构化 ticketRules；
 *   - 保存后列表摘要显示“未配置后厨单据”；
 *   - 重新打开仍是全不勾选；
 *   - 卡片摘要显示 制作单×2、催菜单×1。
 *
 * 运行：node tools/stall-ticket-rules-ui-tests.js
 */

const http = require('http')
const fs = require('fs')
const path = require('path')
const os = require('os')
const { spawn } = require('child_process')

const ROOT = path.resolve(__dirname, '..')
const WWW = path.join(ROOT, 'CashRegister', 'wwwroot')
const CHROME = process.env.CHROME_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe'
const CDP_PORT = 9237
const PROFILE = path.join(os.tmpdir(), 'lsf-stall-rules-ui-' + process.pid)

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
  '.png': 'image/png', '.jpg': 'image/jpeg', '.svg': 'image/svg+xml',
  '.woff': 'font/woff', '.woff2': 'font/woff2', '.ttf': 'font/ttf'
}

function startServer() {
  return new Promise((resolve) => {
    const server = http.createServer((req, res) => {
      let rel = decodeURIComponent((req.url || '/').split('?')[0])
      if (rel === '/') rel = '/stall.html'
      const file = path.resolve(WWW, '.' + rel)
      if (!file.startsWith(WWW + path.sep) && file !== WWW) {
        res.writeHead(403); res.end('forbidden'); return
      }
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
            if (msg.error) reject(new Error(JSON.stringify(msg.error)))
            else resolve(msg.result)
          }
        }
        return
      }
    } catch (e) { /* Chrome not up */ }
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
  var listeners = [], posted = [];
  window.__posted = posted; window.__pageErrors = [];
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

const STALL = {
  id: 1, name: '热菜档', code: 'R', status: '营业中', autoPrint: true,
  printerId: 1, printerIds: [1],
  printers: [{ id: 1, name: '热菜厨打机' }],
  printerName: '热菜厨打机', printerConnection: '网口', printerAddress: '127.0.0.1:9100',
  printerStatus: '在线', printerLocalName: '', offlineMinutes: 0,
  todayRevenue: 0, todayOrders: 0, todayTickets: 0, productCount: 3,
  ticketRules: {
    make: { enabled: true, copies: 2 },
    refund_cancel: { enabled: false, copies: 1 },
    transfer_merge: { enabled: false, copies: 1 },
    rush: { enabled: true, copies: 1 }
  },
  rulesSummary: '制作单×2、催菜单×1',
  ticketTypes: '制作单', copies: 2,
  areas: [], tplHeader: '', tplFooter: ''
}
const LIST_DATA = {
  list: [STALL],
  summary: { total: 1, open: 1, closed: 0, bound: 1, unmapped: 0 },
  printers: [{ id: 1, name: '热菜厨打机', connection: '网口', address: '127.0.0.1:9100', status: '在线' }],
  areas: []
}

async function main() {
  if (!fs.existsSync(CHROME)) throw new Error('Chrome not found: ' + CHROME)
  try { fs.rmSync(PROFILE, { recursive: true, force: true }) } catch (e) { /* ignore */ }

  const server = await startServer()
  const port = server.address().port
  const chrome = spawn(CHROME, [
    '--headless=new', `--remote-debugging-port=${CDP_PORT}`, `--user-data-dir=${PROFILE}`,
    '--no-first-run', '--no-default-browser-check', '--disable-gpu',
    '--hide-scrollbars', '--window-size=1280,900', 'about:blank'
  ], { stdio: 'ignore' })

  try {
    await connectCdp()
    await send('Page.enable')
    await send('Runtime.enable')
    await send('Page.addScriptToEvaluateOnNewDocument', { source: BRIDGE })
    await send('Page.navigate', { url: `http://127.0.0.1:${port}/stall.html` })
    await waitFor('window.__bridgeReady === true && document.readyState === "complete"', 15000, 'page ready')
    await waitFor('window.__posted.some(function (m) { return m.action === "loadStalls" })', 15000, 'loadStalls post')
    await evalValue(`__deliver('renderStalls', ${JSON.stringify({ success: true, data: LIST_DATA })})`)
    await waitFor('document.querySelectorAll("#stallGrid .stall-card").length >= 1', 5000, 'stall card')

    check('档口页面不再有客单复选框', await evalValue('document.getElementById("fTickets") === null'))
    check('档口页面显示四类单据行', await evalValue('document.querySelectorAll("#fTicketRules .ticket-rule-row").length') === 4)
    const summaryText = await evalValue('(document.querySelector(".auto-text")||{}).textContent || ""')
    check('卡片摘要显示制作单×2、催菜单×1', summaryText.includes('制作单×2') && summaryText.includes('催菜单×1'), summaryText)

    await evalValue('window.openEdit(1)')
    await waitFor('document.getElementById("editMask").hidden === false', 5000, 'edit modal')
    const checked = await evalValue('JSON.stringify(Array.prototype.map.call(document.querySelectorAll("#fTicketRules input:checked"), function (x) { return x.dataset.doc }))')
    check('编辑弹窗回填四类开关', checked === JSON.stringify(['make', 'rush']), checked)
    const copies = await evalValue('JSON.stringify({make:document.querySelector("#fTicketRules select[data-doc=make]").value,refund_cancel:document.querySelector("#fTicketRules select[data-doc=refund_cancel]").value,rush:document.querySelector("#fTicketRules select[data-doc=rush]").value})')
    check('每类单据份数独立回填', copies === JSON.stringify({ make: '2', refund_cancel: '1', rush: '1' }), copies)
    check('未勾选行份数控件禁用', await evalValue('document.querySelector("#fTicketRules select[data-doc=refund_cancel]").disabled === true'))

    await evalValue('Array.prototype.forEach.call(document.querySelectorAll("#fTicketRules input[type=checkbox]"), function (cb) { cb.checked = false; onTicketToggle(cb) })')
    await evalValue('document.getElementById("editOk").click()')
    await waitFor('window.__posted.some(function (m) { return m.action === "stallSave" })', 5000, 'stallSave post')
    const saveMsg = JSON.parse(await evalValue('JSON.stringify(window.__posted.filter(function (m) { return m.action === "stallSave" }).pop())'))
    const rules = saveMsg.data.ticketRules
    check('保存请求携带四类 ticketRules',
      rules && rules.make && rules.refund_cancel && rules.transfer_merge && rules.rush)
    check('全部不勾选可保存', Object.keys(rules).every(function (k) { return rules[k].enabled === false }))

    const updated = JSON.parse(JSON.stringify(LIST_DATA))
    updated.list[0].ticketRules = rules
    updated.list[0].rulesSummary = ''
    updated.list[0].ticketTypes = ''
    await evalValue(`__deliver('stallSaveResult', ${JSON.stringify({ success: true, message: '已保存', data: updated })})`)
    await waitFor('document.getElementById("editMask").hidden === true', 5000, 'modal closed')
    const emptyText = await evalValue('(document.querySelector(".auto-text")||{}).textContent || ""')
    check('全关后卡片显示未配置后厨单据', emptyText.includes('未配置后厨单据'), emptyText)

    await evalValue('window.openEdit(1)')
    await waitFor('document.getElementById("editMask").hidden === false', 5000, 'edit modal reopen')
    const rechecked = await evalValue('document.querySelectorAll("#fTicketRules input:checked").length')
    check('重新打开仍为全不勾选', rechecked === 0, String(rechecked))

    const errors = await evalValue('JSON.stringify(window.__pageErrors)')
    check('页面无 JS 异常', errors === '[]', errors)
  } finally {
    try { chrome.kill() } catch (e) { /* ignore */ }
    server.close()
    await sleep(300)
    try { fs.rmSync(PROFILE, { recursive: true, force: true }) } catch (e) { /* ignore */ }
  }
  console.log(`\nSTALL RULES UI PASS=${pass} FAIL=${fail}`)
  process.exit(fail === 0 ? 0 : 1)
}

main().catch((e) => { console.error('UI TEST CRASH', e); process.exit(2) })
