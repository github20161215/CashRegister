// 用真实演示设备令牌登录 KDS 页面并截图工作台
const { execFile } = require('child_process')
const fs = require('fs')

const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'
const APP = 'http://127.0.0.1:8090/index.html'
const CDP_PORT = 9228
const SHOT_DIR = 'D:/htdocs/Trae-AI/CashRegisterSys/uniapp-kds/dist/shots'
const PROFILE = 'C:/Users/40776/AppData/Local/Temp/edge_kds_demo'

const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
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
  }
}
async function waitReady(retries = 40) {
  for (let i = 0; i < retries; i++) {
    try { return await (await fetch(`http://127.0.0.1:${CDP_PORT}/json/version`)).json() } catch (e) { await sleep(500) }
  }
  throw new Error('CDP 未就绪')
}
async function shot(name) {
  const { data } = await send('Page.captureScreenshot', { format: 'png' })
  fs.mkdirSync(SHOT_DIR, { recursive: true })
  fs.writeFileSync(`${SHOT_DIR}/${name}.png`, Buffer.from(data, 'base64'))
  console.log('[shot]', name)
}
async function evaluate(expr) {
  const r = await send('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true })
  if (r.exceptionDetails) throw new Error('page exception: ' + (r.exceptionDetails.exception?.description || r.exceptionDetails.text))
  return r.result.value
}

async function main() {
  fs.rmSync(PROFILE, { recursive: true, force: true })
  const edge = execFile(EDGE, [
    '--headless=new', `--remote-debugging-port=${CDP_PORT}`,
    `--user-data-dir=${PROFILE}`, '--no-first-run',
    '--window-size=1280,800', '--no-proxy-server', '--disable-features=Translate', 'about:blank'
  ])
  await waitReady()
  const list = await (await fetch(`http://127.0.0.1:${CDP_PORT}/json/list`)).json()
  const page = list.find((t) => t.type === 'page')
  ws = new WebSocket(page.webSocketDebuggerUrl)
  ws.onmessage = (e) => onMessage(e.data)
  await new Promise((r) => (ws.onopen = r))
  await send('Page.enable')
  await send('Runtime.enable')
  await send('Emulation.setDeviceMetricsOverride', { width: 1280, height: 800, deviceScaleFactor: 1, mobile: false })

  // 登录（真实收银员账号）
  await send('Page.navigate', { url: APP + '#/pages/login/login?v=' + Date.now() })
  await sleep(2600)
  const n = await evaluate(`document.querySelectorAll('.uni-input-input').length`)
  if (n >= 2) {
    await evaluate(`(() => {
      const els = document.querySelectorAll('.uni-input-input')
      const set = (el, v) => { const s = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(el), 'value').set; s.call(el, v); el.dispatchEvent(new Event('input', { bubbles: true })) }
      set(els[0], '13600005511'); set(els[1], '123456')
    })()`)
    await sleep(300)
    await evaluate(`(() => { document.querySelector('.login-btn').click() })()`)
    await sleep(3800)
  }
  console.log('[hash]', await evaluate('location.hash'))
  await shot('demo-01-work-prep')

  // 切到已完成看宫保鸡丁
  await evaluate(`(() => {
    const hit = [...document.querySelectorAll('.tb-tab')].find(e => e.innerText.includes('已完成'))
    if (hit) hit.click()
  })()`)
  await sleep(1800)
  await shot('demo-02-work-done')
  const tabs = await evaluate(`[...document.querySelectorAll('.tb-tab')].map(e => e.innerText.replace(/\\s+/g,' ').trim())`)
  console.log('[tabs]', JSON.stringify(tabs))
  const cards = await evaluate(`[...document.querySelectorAll('.card')].map(e => e.innerText.replace(/\\s+/g,' ').trim().slice(0,60))`)
  console.log('[done cards]', JSON.stringify(cards))

  edge.kill()
  console.log('DONE')
}
main().catch((e) => { console.error('FATAL', e); process.exit(1) })
