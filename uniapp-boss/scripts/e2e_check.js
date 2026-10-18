/**
 * 老板助手 H5 端到端验证（CDP）
 * 流程：登录 → 经营总览截图 → 切换 5 个 tab 逐一截图
 * 运行：node boss_e2e.js
 */
const { execFile } = require('child_process')
const fs = require('fs')
const http = require('http')

const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'
const APP = 'http://127.0.0.1:8085/index.html'
const CDP_PORT = 9224
const SHOT_DIR = 'D:/htdocs/Trae-AI/CashRegisterSys/uniapp-boss/dist/shots'
const PROFILE = 'C:/Users/40776/AppData/Local/Temp/edge_boss_e2e'

const sleep = ms => new Promise(r => setTimeout(r, ms))

let ws, msgId = 0
const pending = new Map()
function send(method, params = {}) {
  return new Promise((resolve, reject) => {
    const id = ++msgId
    pending.set(id, { resolve, reject })
    ws.send(JSON.stringify({ id, method, params }))
  })
}
function onMessage(raw) {
  const m = JSON.parse(raw)
  if (m.id && pending.has(m.id)) {
    const { resolve, reject } = pending.get(m.id)
    pending.delete(m.id)
    m.error ? reject(new Error(m.error.message)) : resolve(m.result)
  } else if (m.method === 'Runtime.consoleAPICalled' && m.params.type === 'error') {
    console.log('[page-error]', m.params.args.map(a => a.value || a.description || '').join(' '))
  }
}

async function waitReady(retries = 30) {
  for (let i = 0; i < retries; i++) {
    try {
      const res = await fetch(`http://127.0.0.1:${CDP_PORT}/json/version`)
      return await res.json()
    } catch (e) { await sleep(500) }
  }
  throw new Error('CDP 端口未就绪')
}

async function shot(name) {
  const { data } = await send('Page.captureScreenshot', { format: 'png' })
  fs.writeFileSync(`${SHOT_DIR}/${name}.png`, Buffer.from(data, 'base64'))
  console.log('[shot]', name)
}

async function evaluate(expr) {
  const r = await send('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true })
  if (r.exceptionDetails) throw new Error('page exception: ' + JSON.stringify(r.exceptionDetails.exception?.description || r.exceptionDetails.text))
  return r.result.value
}

/** 模拟输入（uni-input 内层 input） */
async function typeInto(selector, text) {
  await evaluate(`(() => {
    const el = document.querySelector('${selector}')
    if (!el) throw new Error('no input: ${selector}')
    const proto = Object.getPrototypeOf(el)
    const setter = Object.getOwnPropertyDescriptor(proto, 'value').set
    setter.call(el, '')
    el.dispatchEvent(new Event('input', { bubbles: true }))
  })()`)
  for (const ch of String(text)) {
    await evaluate(`(() => {
      const el = document.querySelector('${selector}')
      const proto = Object.getPrototypeOf(el)
      const setter = Object.getOwnPropertyDescriptor(proto, 'value').set
      setter.call(el, el.value + '${ch}')
      el.dispatchEvent(new Event('input', { bubbles: true }))
    })()`)
    await sleep(15)
  }
}

async function main() {
  fs.mkdirSync(SHOT_DIR, { recursive: true })
  fs.rmSync(PROFILE, { recursive: true, force: true })

  // 1. 启动 headless Edge
  const edge = execFile(EDGE, [
    '--headless=new', `--remote-debugging-port=${CDP_PORT}`,
    `--user-data-dir=${PROFILE}`, '--no-first-run', '--window-size=390,844',
    '--no-proxy-server', '--disable-features=Translate', 'about:blank'
  ])

  // 2. 等待 CDP
  await waitReady()
  const list = await (await fetch(`http://127.0.0.1:${CDP_PORT}/json/list`)).json()
  const page = list.find(t => t.type === 'page')
  ws = new WebSocket(page.webSocketDebuggerUrl)
  ws.onmessage = e => onMessage(e.data)
  await new Promise(r => ws.onopen = r)

  // 3. 视口 + 开启监听
  await send('Page.enable')
  await send('Runtime.enable')
  await send('Network.enable')
  const apiHits = []
  ws.onmessage2 = null
  const origHandler = ws.onmessage
  ws.onmessage = e => {
    const m = JSON.parse(e.data)
    if (m.method === 'Network.responseReceived') {
      const url = m.params.response.url
      if (url.includes('tblgoods/')) apiHits.push({ url: url.split('?')[0].slice(-40), status: m.params.response.status })
    }
    origHandler(e)
  }
  await send('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 2, mobile: true })

  // 4. 打开登录页
  await send('Page.navigate', { url: APP + '#/pages/common/login/login?v=' + Date.now() })
  await sleep(2500)
  await shot('00-login')

  // 5. 登录（uni-app 将 <input> 编译为 uni-input，内层 class=uni-input-input）
  await sleep(1500)
  await typeInto('.uni-input-input', '13600005511')
  await evaluate(`(() => {
    const inputs = document.querySelectorAll('.uni-input-input')
    if (inputs.length < 2) throw new Error('inputs<2: ' + inputs.length)
    window.__pwd = inputs[1]
    const proto = Object.getPrototypeOf(window.__pwd)
    const setter = Object.getOwnPropertyDescriptor(proto, 'value').set
    setter.call(window.__pwd, '')
    window.__pwd.dispatchEvent(new Event('input', { bubbles: true }))
  })()`)
  for (const ch of '123456') {
    await evaluate(`(() => {
      const el = window.__pwd
      const proto = Object.getPrototypeOf(el)
      const setter = Object.getOwnPropertyDescriptor(proto, 'value').set
      setter.call(el, el.value + '${ch}')
      el.dispatchEvent(new Event('input', { bubbles: true }))
    })()`)
    await sleep(15)
  }
  await shot('01-login-filled')
  await evaluate(`(() => { document.querySelector('.btn')?.click() })()`)
  await sleep(3500)

  const curPage = await evaluate('location.hash')
  console.log('[hash after login]', curPage)

  // 6. 经营总览
  await sleep(1500)
  await shot('02-dashboard')
  const dashData = await evaluate(`(() => {
    const txt = document.body.innerText
    return {
      hasRevenue: /今日营业额/.test(txt),
      hasWeek: /近 7 天营业额/.test(txt),
      hasPay: /今日支付构成/.test(txt),
      hasQuick: /常用功能/.test(txt),
      shopName: document.querySelector('.shop-name')?.textContent || ''
    }
  })()`)
  console.log('[dashboard]', JSON.stringify(dashData))

  // 7. 遍历 tab
  const tabs = [
    ['pages/boss/orders/orders', '03-orders'],
    ['pages/boss/reports/reports', '04-reports'],
    ['pages/boss/goods/goods', '05-goods'],
    ['pages/boss/settings/settings', '06-settings']
  ]
  for (const [path, name] of tabs) {
    await send('Page.navigate', { url: APP + '#/' + path + '?v=' + Date.now() })
    await sleep(2200)
    await shot(name)
  }

  console.log('[api hits]', JSON.stringify(apiHits))
  edge.kill()
  console.log('DONE')
}

main().catch(e => { console.error('FATAL', e); process.exit(1) })
