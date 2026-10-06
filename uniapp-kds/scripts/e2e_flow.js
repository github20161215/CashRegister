/**
 * KDS 划菜流转 UI 交互 E2E（CDP headless Edge）
 * 流程：登录 → 待配菜划菜 → 撤销浮窗撤销 → 再划 → 制作→传菜→完成 → 恢复
 * 运行：node scripts/e2e_flow.js
 */
const { execFile } = require('child_process')
const fs = require('fs')

const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'
const APP = 'http://127.0.0.1:8090/index.html'
const CDP_PORT = 9227
const SHOT_DIR = 'D:/htdocs/Trae-AI/CashRegisterSys/uniapp-kds/dist/shots'
const PROFILE = 'C:/Users/40776/AppData/Local/Temp/edge_kds_flow'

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

const results = []
function check(name, ok, extra = '') {
  results.push({ name, ok })
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${extra ? '  |  ' + extra : ''}`)
}

/** 读四页签计数，如 ['待配菜 4','待制作 0',...] */
async function tabCounts() {
  return evaluate(`[...document.querySelectorAll('.tb-tab')].map(e => e.innerText.replace(/\\s+/g, ' ').trim())`)
}
function countOf(tabs, name) {
  const hit = tabs.find((t) => t.startsWith(name))
  return hit ? parseInt(hit.replace(/\D+/g, '')) || 0 : -1
}
/** 点含指定菜名的卡片 */
async function clickCard(name) {
  return evaluate(`(() => {
    const hit = [...document.querySelectorAll('.card')].find(e => e.innerText.includes(${JSON.stringify(name)}))
    if (!hit) return false
    hit.click()
    return true
  })()`)
}
async function switchTab(name) {
  await evaluate(`(() => {
    const hit = [...document.querySelectorAll('.tb-tab')].find(e => e.innerText.includes(${JSON.stringify(name)}))
    if (!hit) throw new Error('no tab ${name}')
    hit.click()
  })()`)
  await sleep(1300)
}

async function main() {
  fs.rmSync(PROFILE, { recursive: true, force: true })
  const edge = execFile(EDGE, [
    '--headless=new', `--remote-debugging-port=${CDP_PORT}`,
    `--user-data-dir=${PROFILE}`, '--no-first-run',
    '--window-size=1280,800', '--no-proxy-server',
    '--disable-features=Translate', 'about:blank'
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

  // 1. 登录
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
    await sleep(3500)
  }
  check('登录进入工作台', /work\/work/.test(await evaluate('location.hash')), await evaluate('location.hash'))
  await sleep(1500)

  let tabs = await tabCounts()
  console.log('[初始]', JSON.stringify(tabs))
  const prep0 = countOf(tabs, '待配菜')
  check('初始待配菜>0', prep0 > 0, '待配菜=' + prep0)

  // 2. 划菜：点「凉拌木耳」卡片（全量 ×3）
  await clickCard('凉拌木耳')
  await sleep(1400)
  const undoShown = await evaluate(`!!document.querySelector('.undo-toast')`)
  check('划菜后撤销浮窗出现', undoShown)
  await shot('f1-after-prep')
  tabs = await tabCounts()
  console.log('[划菜后]', JSON.stringify(tabs))
  check('划菜后待配菜-1、待制作+1', countOf(tabs, '待配菜') === prep0 - 1 && countOf(tabs, '待制作') === 1, JSON.stringify(tabs))

  // 3. 撤销
  await evaluate(`(() => { const b = document.querySelector('.undo-btn'); if (b) b.click() })()`)
  await sleep(1600)
  tabs = await tabCounts()
  console.log('[撤销后]', JSON.stringify(tabs))
  check('撤销后回到待配菜 ' + prep0, countOf(tabs, '待配菜') === prep0 && countOf(tabs, '待制作') === 0, JSON.stringify(tabs))
  await shot('f2-after-undo')

  // 4. 再划走
  await clickCard('凉拌木耳')
  await sleep(1600)

  // 5. 制作环节
  await switchTab('待制作')
  await shot('f3-cook-tab')
  await clickCard('凉拌木耳')
  await sleep(1600)

  // 6. 传菜环节
  await switchTab('待传菜')
  await shot('f4-serve-tab')
  await clickCard('凉拌木耳')
  await sleep(1600)

  // 7. 已完成
  await switchTab('已完成')
  await shot('f5-done-tab')
  tabs = await tabCounts()
  console.log('[完成后]', JSON.stringify(tabs))
  check('完成页签显示 1 条', countOf(tabs, '已完成') === 1, JSON.stringify(tabs))
  const doneText = await evaluate(`(() => { const c = [...document.querySelectorAll('.card')].find(e => e.innerText.includes('凉拌木耳')); return c ? c.innerText.replace(/\\s+/g, ' ').slice(0, 80) : '' })()`)
  console.log('[done card]', doneText)

  // 8. 恢复（撤销传菜）：点「恢复」→ uni.showActionSheet 弹出选项 → 点「恢复为待传菜」
  await evaluate(`(() => { const b = document.querySelector('.cd-restore'); if (b) b.click() })()`)
  await sleep(1000)
  const sheetHit = await evaluate(`(() => {
    const cells = [...document.querySelectorAll('.uni-actionsheet__cell, .uni-actionsheet td, .uni-actionsheet .uni-actionsheet__cell')]
    const hit = cells.reverse().find(e => e.innerText && e.innerText.includes('待传菜'))
    if (!hit) return false
    hit.click()
    return true
  })()`)
  console.log('[actionsheet]', sheetHit)
  await sleep(1800)
  tabs = await tabCounts()
  console.log('[恢复后 t+1.8s]', JSON.stringify(tabs))
  if (!(countOf(tabs, '已完成') === 0 && countOf(tabs, '待传菜') === 1)) {
    // uni H5 ActionSheet 回调可能带动画延迟，多等一会再读
    await sleep(3000)
    tabs = await tabCounts()
    console.log('[恢复后 t+4.8s]', JSON.stringify(tabs))
  }
  check('恢复后已完成 0、待传菜 1', countOf(tabs, '已完成') === 0 && countOf(tabs, '待传菜') === 1, JSON.stringify(tabs))
  await shot('f6-after-restore')

  // 汇总：把测试票行恢复到 pending_prep（便于复查/清理）
  const pass = results.filter((r) => r.ok).length
  console.log(`\n===== 流转 E2E: ${pass}/${results.length} 通过 =====`)
  results.filter((r) => !r.ok).forEach((r) => console.log('  ✗', r.name))
  edge.kill()
  console.log('DONE')
}

main().catch((e) => { console.error('FATAL', e); process.exit(1) })
