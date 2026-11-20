#!/usr/bin/env node
'use strict'

/**
 * 打印机管理页「前台打印单据」UI 测试（真实 printer.html + headless Chrome）。
 *
 * 覆盖：
 *   - 小票机编辑弹窗显示六个复选框并回填；
 *   - 厨打机隐藏前台单据选择；
 *   - 保存请求携带 frontDocTypes；
 *   - 卡片显示已选单据摘要 / 未勾选提示；
 *   - 保存失败保留弹窗并显示服务端错误。
 *
 * 运行：node tools/front-doc-printer-ui-tests.js
 * 前置：本机 Chrome（可用 CHROME_PATH 覆盖）。
 */

const http = require('http')
const fs = require('fs')
const path = require('path')
const os = require('os')
const { spawn } = require('child_process')

const ROOT = path.resolve(__dirname, '..')
const WWW = path.join(ROOT, 'CashRegister', 'wwwroot')
const CHROME = process.env.CHROME_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe'
const CDP_PORT = 9236
const PROFILE = path.join(os.tmpdir(), 'lsf-front-doc-ui-' + process.pid)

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
  '.svg': 'image/svg+xml',
  '.woff': 'font/woff',
  '.woff2': 'font/woff2',
  '.ttf': 'font/ttf'
}

function startServer() {
  return new Promise((resolve) => {
    const server = http.createServer((req, res) => {
      let rel = decodeURIComponent((req.url || '/').split('?')[0])
      if (rel === '/') rel = '/printer.html'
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
    } catch (e) { /* Chrome not up yet */ }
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

const PRINTER = {
  id: 1,
  key: 'db:1',
  source: 'db',
  name: '前台小票机',
  type: '小票机',
  connection: '网口',
  address: '127.0.0.1:9100',
  localName: '',
  paperSpec: '80mm',
  extra: '',
  status: '在线',
  statusDetail: '',
  offlineMinutes: 0,
  isDefault: true,
  todayPrints: 0,
  enabled: true,
  lastOnlineAt: '',
  lastCheckAt: '',
  boundMachineCode: '',
  frontDocTypes: ['settle', 'shift'],
  printMode: 'direct'
}

const LIST = {
  list: [PRINTER],
  pcNames: [],
  receiptSaved: '',
  receiptEffective: '',
  printMode: 'direct',
  checkedAt: '2026-11-19 12:00:00'
}

async function main() {
  // 本机打印入口静态契约：C# 在真正出纸前必须走同一开关。
  const form1 = fs.readFileSync(path.join(ROOT, 'CashRegister', 'Form1.cs'), 'utf8')
  const policy = fs.readFileSync(path.join(ROOT, 'CashRegister', 'FrontDocPolicy.cs'), 'utf8')
  const storageJs = fs.readFileSync(path.join(WWW, 'storage.js'), 'utf8')
  const reserveJs = fs.readFileSync(path.join(WWW, 'reserve.js'), 'utf8')
  check('C# printReceipt 出纸前检查 docType 开关',
    /FrontDocPolicy\.CheckAsync\(api, receipt\.DocType\)/.test(form1))
  check('C# printShift 出纸前检查 shift 开关',
    /FrontDocPolicy\.CheckAsync\(api, "shift"\)/.test(form1))
  check('C# 未开启时返回 E_FRONT_DOC_DISABLED',
    form1.includes('E_FRONT_DOC_DISABLED') && form1.includes('FrontDocDisabled'))
  check('寄存凭证携带 docType=storage', /docType:\s*'storage'/.test(storageJs))
  check('订金收据携带 docType=deposit（映射 storage）', /docType:\s*'deposit'/.test(reserveJs))
  check('FrontDocPolicy 映射 prebill/refund/deposit',
    policy.includes('case "prebill"') && policy.includes('case "refund"') && policy.includes('case "deposit"'))
  check('FrontDocPolicy 配置未知/无前台机时 fail-closed',
    /if \(!_configKnown\)[\s\S]{0,200}?return false/.test(policy)
    && /if \(!_hasConfig\)[\s\S]{0,200}?return false/.test(policy))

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
    await send('Page.navigate', { url: `http://127.0.0.1:${port}/printer.html` })
    await waitFor('window.__bridgeReady === true && document.readyState === "complete"', 15000, 'page ready')
    await waitFor('window.__posted.some(function (m) { return m.action === "loadPrinters" })', 15000, 'loadPrinters post')
    await evalValue(`__deliver('renderPrinters', ${JSON.stringify(LIST)})`)
    await waitFor('document.querySelectorAll("#printerList .printer-item").length >= 1', 5000, 'printer card rendered')

    const tag = await evalValue('(document.querySelector(".tag-frontdocs")||{}).textContent || ""')
    check('卡片显示已选单据摘要', tag.includes('结账单') && tag.includes('交班单'), tag)

    await evalValue('window.openForm("db:1")')
    await waitFor('document.getElementById("formOverlay").hidden === false', 5000, 'edit modal open')
    const boxes = await evalValue('document.querySelectorAll("#formFrontDocs input[type=checkbox]").length')
    check('小票机编辑弹窗显示六个前台单据复选框', boxes === 6, String(boxes))
    const checked = await evalValue('JSON.stringify(Array.prototype.map.call(document.querySelectorAll("#formFrontDocs input:checked"), function (x) { return x.value }))')
    check('已保存选择正确回填', checked === JSON.stringify(['settle', 'shift']), checked)
    check('小票机显示前台单据分组', await evalValue('document.getElementById("grpFrontDocs").hidden === false'))

    await evalValue('document.getElementById("formType").value = "厨打机"; onTypeChange()')
    check('厨打机隐藏前台单据分组', await evalValue('document.getElementById("grpFrontDocs").hidden === true'))
    await evalValue('document.getElementById("formType").value = "小票机"; onTypeChange()')

    await evalValue('document.getElementById("formSaveBtn").click()')
    await waitFor('window.__posted.some(function (m) { return m.action === "printerSave" })', 5000, 'printerSave post')
    const saveMsg = await evalValue('JSON.stringify(window.__posted.filter(function (m) { return m.action === "printerSave" }).pop())')
    const save = JSON.parse(saveMsg)
    check('保存请求携带 frontDocTypes',
      JSON.stringify(save.data.frontDocTypes) === JSON.stringify(['settle', 'shift']),
      JSON.stringify(save.data.frontDocTypes))
    check('保存中弹窗不提前关闭', await evalValue('document.getElementById("formOverlay").hidden === false'))

    await evalValue(`__deliver('renderPrinters', ${JSON.stringify({
      ...LIST, ok: true, message: '保存成功'
    })})`)
    await waitFor('document.getElementById("formOverlay").hidden === true', 5000, 'modal closes on success')

    await evalValue('window.openForm("db:1")')
    await waitFor('document.getElementById("formOverlay").hidden === false', 5000, 'edit modal reopen')
    await evalValue('document.getElementById("formSaveBtn").click()')
    await waitFor('window.__posted.filter(function (m) { return m.action === "printerSave" }).length >= 2', 5000, 'second save')
    await evalValue(`__deliver('renderPrinters', ${JSON.stringify({
      ...LIST, ok: false, message: '保存失败：非法单据值'
    })})`)
    await waitFor('document.getElementById("formOverlay").hidden === false', 3000, 'modal remains on failure')
    const tip = await evalValue('document.getElementById("formTip").textContent')
    check('保存失败保留弹窗并显示服务端错误', tip.includes('非法单据值'), tip)
    check('保存失败后保存按钮恢复', await evalValue('document.getElementById("formSaveBtn").disabled === false'))

    await evalValue(`__deliver('renderPrinters', ${JSON.stringify({
      ...LIST,
      list: [{ ...PRINTER, frontDocTypes: [] }],
      ok: true
    })})`)
    await waitFor('document.querySelector(".tag-frontdocs") && document.querySelector(".tag-frontdocs").textContent.indexOf("未勾选") >= 0', 5000, 'empty front docs tag')
    check('未勾选时卡片显示未勾选提示', true)

    const errors = await evalValue('JSON.stringify(window.__pageErrors)')
    check('页面无 JS 异常', errors === '[]', errors)
  } finally {
    try { chrome.kill() } catch (e) { /* ignore */ }
    server.close()
    await sleep(300)
    try { fs.rmSync(PROFILE, { recursive: true, force: true }) } catch (e) { /* Chrome may still hold temp files */ }
  }

  console.log(`\nFRONT DOC PRINTER UI PASS=${pass} FAIL=${fail}`)
  process.exit(fail === 0 ? 0 : 1)
}

main().catch((e) => {
  console.error('UI TEST CRASH', e)
  process.exit(2)
})
