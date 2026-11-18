#!/usr/bin/env node
'use strict'

/**
 * 收银端「规格组/加料组」前端事件流测试。
 *
 * 用 headless Chrome 加载真实的 CashRegister/wwwroot/products.html + products.js，
 * 通过注入的 WebView2 消息桥模拟 C# 宿主，验证：
 *   保存成功 → 自动拉取选项 → 自动勾选新建组 → 抽屉重新渲染 → 保存菜品带上组 ID。
 *
 * 运行：node tools/product-group-ui-flow-tests.js
 * 前置：本机安装 Chrome（默认 C:\Program Files\Google\Chrome\Application\chrome.exe，
 *       可用 CHROME_PATH 覆盖）。
 */

const http = require('http')
const fs = require('fs')
const path = require('path')
const os = require('os')
const { spawn, execFileSync } = require('child_process')

const ROOT = path.resolve(__dirname, '..')
const WWW = path.join(ROOT, 'CashRegister', 'wwwroot')
const CHROME = process.env.CHROME_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe'
const CDP_PORT = 9231
const OUT_DIR = path.join(ROOT, 'work', 'fix-2026.11.17')
const PROFILE = path.join(os.tmpdir(), 'lsf-product-group-ui-' + process.pid)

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

// ---------- static server ----------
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
      if (rel === '/') rel = '/products.html'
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

// ---------- CDP ----------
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
  if (r.exceptionDetails) {
    throw new Error('evaluate failed: ' + JSON.stringify(r.exceptionDetails))
  }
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

// ---------- bridge injected before page scripts ----------
const BRIDGE = `
(function () {
  var listeners = [];
  var posted = [];
  window.__posted = posted;
  window.chrome = window.chrome || {};
  window.chrome.webview = {
    postMessage: function (msg) { posted.push(msg); },
    addEventListener: function (type, fn) { if (type === 'message') listeners.push(fn); }
  };
  window.__deliver = function (action, data) {
    var ev = { data: { action: action, data: data } };
    listeners.slice().forEach(function (fn) {
      try { fn(ev); } catch (e) { window.__deliverError = String((e && e.stack) || e); }
    });
  };
  window.__bridgeReady = true;
})();
`

async function main() {
  if (!fs.existsSync(CHROME)) throw new Error('Chrome not found: ' + CHROME)
  fs.mkdirSync(OUT_DIR, { recursive: true })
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
    await send('Page.navigate', { url: `http://127.0.0.1:${port}/products.html` })
    await waitFor('window.__bridgeReady === true && document.readyState === "complete"', 15000, 'page ready')
    await waitFor('window.__posted && window.__posted.some(function (m) { return m.action === "loadProductGroups" })', 15000, 'initial loadProductGroups')
    await waitFor('window.__posted.some(function (m) { return m.action === "loadProductPage" })', 15000, 'initial loadProductPage')

    // 初始选项 + 菜品列表（菜品 1 已关联规格组 7）
    await evalValue(`__deliver('productGroupOptionsResult', ${JSON.stringify({
      success: true,
      data: { specGroups: [{ id: 7, name: '份量' }], addonGroups: [{ id: 9, name: '加料' }] }
    })})`)
    await evalValue(`__deliver('productPageResult', ${JSON.stringify({
      success: true,
      data: {
        page: 1,
        total: 1,
        pageSize: 15,
        categories: [{ name: '热菜', count: 1 }],
        stats: { onSale: 1, offSale: 0, tempPrice: 0 },
        list: [{
          id: 1, code: 'T001', name: '测试菜', category: '热菜', price: 12,
          memberPrice: null, taxRate: 6, taxType: '价内含税', tag: '', unit: '份',
          stockQty: 100, alertQty: 10, useStock: false,
          memberDiscount: true, promoDiscount: true,
          specGroupIds: [7], addonGroupIds: []
        }]
      }
    })})`)
    await waitFor('document.querySelector("#categoryTabs .cat-tab") !== null', 5000, 'product list rendered')

    // 打开菜品抽屉：已有组 7 自动勾选
    await evalValue('openDishForm(1)')
    check('抽屉打开', await evalValue('document.getElementById("dishOverlay").hidden === false'))
    check('已有规格组自动勾选', await evalValue('!!document.querySelector("#dishSpecGroups input[value=\\"7\\"]") && document.querySelector("#dishSpecGroups input[value=\\"7\\"]").checked === true'))
    check('加料组选项已渲染', await evalValue('!!document.querySelector("#dishAddonGroups input[value=\\"9\\"]")'))

    // 新建规格组并保存
    await evalValue('openGroupCreate("spec")')
    check('新建组弹窗打开', await evalValue('document.getElementById("groupOverlay").hidden === false'))
    await evalValue(`
      document.getElementById('groupName').value = '温度';
      document.getElementById('groupItems').value = '热 +0\\n冰 +2';
      saveGroupCreate();
    `)
    const beforeFetch = await evalValue('window.__posted.filter(function (m) { return m.action === "loadProductGroups" }).length')
    const saveMsg = await evalValue('(function () { var a = window.__posted.filter(function (m) { return m.action === "saveProductGroup" }); return a[a.length - 1] || null })()')
    check('保存请求已发送', !!saveMsg)
    check('保存请求 kind=spec', !!saveMsg && saveMsg.data.kind === 'spec')
    check('保存请求名称=温度', !!saveMsg && saveMsg.data.name === '温度')
    check('选项价格解析正确', !!saveMsg && saveMsg.data.items.length === 2 &&
      saveMsg.data.items[0].name === '热' && saveMsg.data.items[0].price === 0 &&
      saveMsg.data.items[1].name === '冰' && saveMsg.data.items[1].price === 2)
    check('保存按钮进入禁用态', await evalValue('document.getElementById("groupSaveBtn").disabled === true'))

    // 宿主返回保存成功 → products.js 应关闭弹窗并自动拉取
    await evalValue(`__deliver('productGroupSaveResult', ${JSON.stringify({
      success: true, data: { kind: 'spec', id: 42, message: '已新增' }
    })})`)
    check('新建组弹窗已关闭', await evalValue('document.getElementById("groupOverlay").hidden === true'))
    await waitFor(`window.__posted.filter(function (m) { return m.action === "loadProductGroups" }).length > ${beforeFetch}`, 5000, 'auto loadProductGroups after save')
    check('保存后自动拉取规格组', true)

    // 宿主返回新选项 → 新组自动勾选，抽屉仍打开
    await evalValue(`__deliver('productGroupOptionsResult', ${JSON.stringify({
      success: true,
      data: { specGroups: [{ id: 7, name: '份量' }, { id: 42, name: '温度' }], addonGroups: [{ id: 9, name: '加料' }] }
    })})`)
    await waitFor('!!document.querySelector("#dishSpecGroups input[value=\\"42\\"]")', 5000, 'new group checkbox rendered')
    check('新组自动勾选', await evalValue('document.querySelector("#dishSpecGroups input[value=\\"42\\"]").checked === true'))
    check('原组仍保持勾选', await evalValue('document.querySelector("#dishSpecGroups input[value=\\"7\\"]").checked === true'))
    check('抽屉保持打开（重新渲染）', await evalValue('document.getElementById("dishOverlay").hidden === false'))

    // 保存菜品应携带两个规格组 ID
    await evalValue('saveDish()')
    const saveDishMsg = await evalValue('(function () { var a = window.__posted.filter(function (m) { return m.action === "productSave" }); return a[a.length - 1] || null })()')
    check('菜品保存请求已发送', !!saveDishMsg)
    check('菜品保存携带规格组 ID [7,42]', !!saveDishMsg &&
      JSON.stringify(saveDishMsg.data.specGroupIds) === JSON.stringify([7, 42]))
    check('菜品保存分类正确', !!saveDishMsg && saveDishMsg.data.category === '热菜')

    const deliverErr = await evalValue('window.__deliverError || null')
    check('消息处理无异常', deliverErr === null, deliverErr || '')

    console.log(`\n===== PRODUCT GROUP UI FLOW PASS=${pass} FAIL=${fail} =====`)
    return fail === 0 ? 0 : 1
  } finally {
    try { ws && ws.close() } catch (e) {}
    try { chrome.kill() } catch (e) {}
    if (process.platform === 'win32') {
      // Chrome leaves renderer children holding the profile; kill the whole tree.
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
      // Chrome may still hold the temp profile briefly; the OS temp cleanup will
      // remove it. Never fail an otherwise passing test because of this.
    }
  }
}

main().then((code) => process.exit(code)).catch((err) => {
  console.error('FATAL', err)
  process.exit(2)
})
