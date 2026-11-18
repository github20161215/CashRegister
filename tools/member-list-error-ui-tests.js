#!/usr/bin/env node
'use strict'

/**
 * 收银端会员列表异常 UI 事件流测试。
 *
 * 用 headless Chrome 加载真实 CashRegister/wwwroot/member.html + member.js，
 * 注入 WebView2 消息桥，验证：
 *   C# loadMembers 捕获异常 → memberListError → 页面 toast 明确错误 + 空列表；
 *   随后 renderMembers 正常返回时页面可恢复显示会员。
 *
 * 运行：node tools/member-list-error-ui-tests.js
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
const CDP_PORT = 9232
const PROFILE = path.join(os.tmpdir(), 'lsf-member-list-ui-' + process.pid)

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
      if (rel === '/') rel = '/member.html'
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
    await send('Page.navigate', { url: `http://127.0.0.1:${port}/member.html` })
    await waitFor('window.__bridgeReady === true && document.readyState === "complete"', 15000, 'page ready')
    await waitFor('window.__posted && window.__posted.some(function (m) { return m.action === "loadMembers" })', 15000, 'loadMembers post')

    // C# 捕获 loadMembers 异常后回传 memberListError
    await evalValue(`__deliver('memberListError', ${JSON.stringify({ message: '会员列表加载失败：测试异常' })})`)
    await waitFor('!!document.getElementById("toast")', 5000, 'toast shown')
    check('异常提示通过 toast 展示',
      await evalValue('(document.getElementById("toast").textContent || "").indexOf("会员列表加载失败：测试异常") >= 0'),
      await evalValue('document.getElementById("toast").textContent'))
    check('会员列表显示空状态（非白屏）',
      await evalValue('(document.getElementById("memberList").textContent || "").indexOf("暂无会员") >= 0'),
      await evalValue('document.getElementById("memberList").textContent'))
    check('异常路径无未捕获页面错误',
      await evalValue('(window.__pageErrors || []).length === 0'),
      JSON.stringify(await evalValue('window.__pageErrors || []')))

    // 恢复：正常会员数据回传后列表重新渲染
    await evalValue(`__deliver('renderMembers', ${JSON.stringify([{
      id: 1, cardNo: 'M-0001', name: '测试会员', phone: '13700000000', level: '普通',
      levelColor: '#6b7280', gender: '保密', birthday: '', balance: 88.5, giftBalance: 0,
      rechargeTotal: 0, giftTotal: 0, points: 0, totalConsume: 0, consumeCount: 2,
      cardCount: 0, status: '正常', joinedAt: '2026-11-17 10:00:00', cardType: '储值卡', logs: []
    }])})`)
    await waitFor('(document.getElementById("memberList").textContent || "").indexOf("测试会员") >= 0', 5000, 'member rendered')
    check('会员数据回传后页面恢复', true)
    check('恢复后无未捕获页面错误',
      await evalValue('(window.__pageErrors || []).length === 0'),
      JSON.stringify(await evalValue('window.__pageErrors || []')))

    console.log(`\n===== MEMBER LIST ERROR UI PASS=${pass} FAIL=${fail} =====`)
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
