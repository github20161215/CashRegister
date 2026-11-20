#!/usr/bin/env node
'use strict'

/**
 * 收银端「服务器地址」弹窗 LAN URL 展示回归（headless Chrome）。
 *
 * 覆盖 2026-11-20 客户问题 4 的软件内展示要求：
 *   - 离线版显示 LAN URL 和顾客 H5 / 老板端 / KDS / 点餐宝 / 探活完整地址；
 *   - 二维码编码 LAN URL，而不是收银机自己的 127.0.0.1；
 *   - 云版（无 lanUrl）仍显示原 baseUrl，不伪造 LAN 地址；
 *   - 弹窗无未捕获脚本错误。
 *
 * 运行：node tools/cashier-server-address-ui-tests.js
 */

const http = require('http')
const fs = require('fs')
const path = require('path')
const os = require('os')
const net = require('net')
const { spawn, execFileSync } = require('child_process')

const ROOT = path.resolve(__dirname, '..')
const WWW = path.join(ROOT, 'CashRegister', 'wwwroot')
const CHROME = process.env.CHROME_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe'
let CDP_PORT = 0
const PROFILE = path.join(os.tmpdir(), 'lsf-srv-addr-ui-' + process.pid)

let pass = 0
let fail = 0
function check(name, ok, detail = '') {
  if (ok) { pass++; console.log(`PASS ${name}${detail ? ' — ' + detail : ''}`) }
  else { fail++; console.log(`FAIL ${name}${detail ? ' — ' + detail : ''}`) }
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

const HTML = `<!doctype html>
<html><head><meta charset="utf-8"><title>server address test</title>
<link rel="stylesheet" href="common.css">
<script>
window.__posted = [];
window.__listeners = [];
window.__pageErrors = [];
window.addEventListener('error', function (e) { window.__pageErrors.push(String(e.message || e)); });
window.chrome = window.chrome || {};
window.chrome.webview = {
  postMessage: function (m) { window.__posted.push(m); },
  addEventListener: function (type, fn) { if (type === 'message') window.__listeners.push(fn); }
};
window.__deliverMsg = function (action, data) {
  var ev = { data: { action: action, data: data } };
  window.__listeners.slice().forEach(function (fn) { try { fn(ev); } catch (e) { window.__pageErrors.push(String(e)); } });
};
</script>
<script src="i18n.js"></script>
<script src="common.js"></script>
</head><body><div class="network-status"></div></body></html>`

let ws
let seq = 0
const pending = new Map()
function findFreePort() {
  return new Promise((resolve, reject) => {
    const server = net.createServer()
    server.once('error', reject)
    server.listen(0, '127.0.0.1', () => {
      const port = server.address().port
      server.close(() => resolve(port))
    })
  })
}

async function connectCdp() {
  for (let i = 0; i < 300; i++) {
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
async function evaluate(expression) {
  const r = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true })
  if (r.exceptionDetails) throw new Error('evaluate failed: ' + JSON.stringify(r.exceptionDetails))
  return r.result ? r.result.value : undefined
}

function startServer(harnessPath) {
  return new Promise((resolve) => {
    const server = http.createServer((req, res) => {
      let rel = decodeURIComponent((req.url || '/').split('?')[0])
      if (rel === '/') { res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' }); res.end(fs.readFileSync(harnessPath)); return }
      const file = path.resolve(WWW, '.' + rel)
      if (!file.startsWith(WWW + path.sep)) { res.writeHead(403); res.end('forbidden'); return }
      fs.readFile(file, (err, data) => {
        if (err) { res.writeHead(404); res.end('not found'); return }
        const ext = path.extname(file).toLowerCase()
        const mime = ext === '.js' ? 'text/javascript; charset=utf-8' : ext === '.css' ? 'text/css; charset=utf-8' : 'application/octet-stream'
        res.writeHead(200, { 'Content-Type': mime }); res.end(data)
      })
    })
    server.listen(0, '127.0.0.1', () => resolve(server))
  })
}

async function main() {
  if (!fs.existsSync(CHROME)) throw new Error('Chrome not found: ' + CHROME)
  CDP_PORT = await findFreePort()
  fs.rmSync(PROFILE, { recursive: true, force: true })
  const outDir = path.join(ROOT, 'work', 'cashier-server-address-2026-11-20')
  fs.mkdirSync(outDir, { recursive: true })
  const harness = path.join(outDir, 'harness.html')
  fs.writeFileSync(harness, HTML, 'utf8')
  const server = await startServer(harness)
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
    await send('Page.navigate', { url: `http://127.0.0.1:${port}/` })
    // 并行跑多个 headless Chrome 时初始化可能变慢：显式等待，而不是固定 sleep。
    let loaded = false
    for (let i = 0; i < 150; i++) {
      try {
        if (await evaluate('!!(window.App && window.App.openServerDialog)')) { loaded = true; break }
      } catch (e) { /* page still starting */ }
      await sleep(100)
    }
    check('公共脚本已加载', loaded)

    const lanData = {
      baseUrl: 'http://127.0.0.1:8081/',
      lastShopName: '测试店',
      candidates: [],
      lanUrl: 'http://192.168.1.50:8081/',
      lanIp: '192.168.1.50',
      lanFound: true,
      lanEndpoints: {
        h5: 'http://192.168.1.50:8081/',
        boss: 'http://192.168.1.50:8081/boss/',
        kds: 'http://192.168.1.50:8081/kds/',
        waiter: 'http://192.168.1.50:8081/waiter/',
        ping: 'http://192.168.1.50:8081/index.php?r=tblgoods/ping'
      }
    }
    await evaluate('window.App.openServerDialog()')
    await sleep(200)
    await evaluate(`window.__deliverMsg('apiBaseInfoResult', ${JSON.stringify(lanData)})`)
    await sleep(300)
    const lanText = await evaluate('document.getElementById("srvLan").textContent')
    check('离线版显示 LAN URL', lanText.indexOf('192.168.1.50:8081') >= 0, lanText)
    check('离线版显示四端完整地址',
      lanText.indexOf('192.168.1.50:8081/boss/') >= 0 &&
      lanText.indexOf('192.168.1.50:8081/kds/') >= 0 &&
      lanText.indexOf('192.168.1.50:8081/waiter/') >= 0 &&
      lanText.indexOf('index.php?r=tblgoods/ping') >= 0,
      lanText)
    for (let i = 0; i < 50 && !(await evaluate('!!document.querySelector("#srvQrBox canvas")')); i++) await sleep(100)
    const qr = await evaluate('document.getElementById("srvQrBox").title')
    check('二维码使用 LAN URL 而非 127.0.0.1',
      qr === 'http://192.168.1.50:8081/' && qr.indexOf('127.0.0.1') === -1,
      String(qr))
    await evaluate('window.App.closeServerDialog()')

    // 云版：没有 lanUrl 时明确提示未读取到局域网地址，不伪造
    await evaluate('window.App.openServerDialog()')
    await sleep(200)
    await evaluate(`window.__deliverMsg('apiBaseInfoResult', ${JSON.stringify({
      baseUrl: 'https://cashregister.example.com/', lastShopName: '云店', candidates: [],
      lanUrl: '', lanIp: '', lanFound: false, lanEndpoints: null
    })})`)
    await sleep(300)
    const cloudText = await evaluate('document.getElementById("srvLan").textContent')
    check('云版无 LAN 地址时明确提示', cloudText.indexOf('未读取到本机局域网地址') >= 0, cloudText)
    for (let i = 0; i < 50 && !(await evaluate('!!document.querySelector("#srvQrBox canvas")')); i++) await sleep(100)
    const cloudQr = await evaluate('document.getElementById("srvQrBox").title')
    check('云版二维码回退 baseUrl', cloudQr === 'https://cashregister.example.com/', String(cloudQr))

    check('页面无未捕获错误', await evaluate('(window.__pageErrors || []).length === 0'),
      JSON.stringify(await evaluate('window.__pageErrors || []')))

    console.log(`\n===== SERVER ADDRESS UI PASS=${pass} FAIL=${fail} =====`)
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
