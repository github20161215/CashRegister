/**
 * 老板助手菜品模块端到端验证：登录 → 菜品列表(搜索/批量/分类) → 菜品编辑 → 分类/规格/套餐管理 → 套餐编辑
 * 用法：node scripts/e2e_goods.js（需 8085 静态服务器 + 8081 后端）
 */
const { execFile } = require('child_process')
const fs = require('fs')
const http = require('http')

const APP = 'http://127.0.0.1:8085/index.html'
const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'
const PROFILE = 'C:/Users/40776/AppData/Local/Temp/edge_boss_e2e'
const SHOTS = 'D:/htdocs/Trae-AI/CashRegisterSys/uniapp-boss/dist/shots'
const CDP_PORT = 9333

const sleep = ms => new Promise(r => setTimeout(r, ms))

async function main() {
  fs.mkdirSync(SHOTS, { recursive: true })
  fs.rmSync(PROFILE, { recursive: true, force: true })

  const edge = execFile(EDGE, [
    '--headless=new', `--remote-debugging-port=${CDP_PORT}`,
    `--user-data-dir=${PROFILE}`, '--no-first-run', '--no-proxy-server',
    '--window-size=390,844', '--disable-features=Translate', 'about:blank'
  ])

  let wsUrl = ''
  for (let i = 0; i < 30; i++) {
    try {
      const list = await (await fetch(`http://127.0.0.1:${CDP_PORT}/json/list`)).json()
      const page = list.find(t => t.type === 'page')
      if (page) { wsUrl = page.webSocketDebuggerUrl; break }
    } catch (e) { /* retry */ }
    await sleep(500)
  }
  if (!wsUrl) throw new Error('CDP 端口未就绪')
  const ws = new WebSocket(wsUrl)
  await new Promise(r => ws.onopen = r)

  const pending = new Map()
  let msgId = 0
  ws.onmessage = e => {
    const m = JSON.parse(e.data)
    if (m.id && pending.has(m.id)) {
      const { resolve, reject } = pending.get(m.id)
      pending.delete(m.id)
      m.error ? reject(new Error(m.error.message)) : resolve(m.result)
    }
  }
  const sendCdp = (method, params = {}) => new Promise((resolve, reject) => {
    const id = ++msgId
    pending.set(id, { resolve, reject })
    ws.send(JSON.stringify({ id, method, params }))
  })

  await sendCdp('Page.enable')
  await sendCdp('Runtime.enable')
  await sendCdp('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 2, mobile: true })

  const evaluate = async (expr) => {
    const r = await sendCdp('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true })
    if (r.exceptionDetails) throw new Error('page error: ' + JSON.stringify(r.exceptionDetails.exception?.description || r.exceptionDetails.text))
    return r.result && r.result.value
  }
  const shot = async (name) => {
    const r = await sendCdp('Page.captureScreenshot', { format: 'png' })
    fs.writeFileSync(`${SHOTS}/${name}.png`, Buffer.from(r.data, 'base64'))
    console.log('[shot]', name)
  }
  const nav = async (hash, wait = 2800) => {
    await sendCdp('Page.navigate', { url: APP + '?v=' + Date.now() + '#' + hash })
    await sleep(wait)
  }
  const typeInto = async (idx, text) => {
    await evaluate(`(() => {
      const els = document.querySelectorAll('.uni-input-input')
      if (els.length < ${idx + 1}) throw new Error('inputs<${idx + 1}')
      const el = els[${idx}]
      const proto = Object.getPrototypeOf(el)
      const setter = Object.getOwnPropertyDescriptor(proto, 'value').set
      setter.call(el, '')
      el.dispatchEvent(new Event('input', { bubbles: true }))
      window.__t = el
    })()`)
    for (const ch of text) {
      await evaluate(`(() => {
        const el = window.__t
        const proto = Object.getPrototypeOf(el)
        const setter = Object.getOwnPropertyDescriptor(proto, 'value').set
        setter.call(el, el.value + '${ch}')
        el.dispatchEvent(new Event('input', { bubbles: true }))
      })()`)
      await sleep(12)
    }
  }
  const clickSel = (sel, desc) => evaluate(`(() => {
    const el = document.querySelector(${JSON.stringify(sel)})
    if (!el) return 'miss: ${desc || sel}'
    el.click(); return 'ok'
  })()`)

  // 1. 登录（一次性 set 值 + input/change 事件，逐字符模拟在部分构建下 v-model 不同步）
  await nav('/pages/common/login/login', 3200)
  const loginSet = await evaluate(`(() => {
    const els = document.querySelectorAll('.uni-input-input')
    if (els.length < 2) return 'no inputs'
    const set = (el, v) => {
      const setter = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(el), 'value').set
      setter.call(el, '')
      el.dispatchEvent(new Event('input', { bubbles: true }))
      setter.call(el, v)
      el.dispatchEvent(new Event('input', { bubbles: true }))
      el.dispatchEvent(new Event('change', { bubbles: true }))
    }
    set(els[0], '13600005511')
    set(els[1], '123456')
    return 'set: ' + els[0].value + ' / ' + els[1].value
  })()`)
  console.log('[login set]', loginSet)
  await sleep(500)
  await clickSel('.btn', '登录按钮')
  await sleep(3200)
  console.log('[after login]', await evaluate(`location.hash`))

  // 2. 菜品管理列表
  await nav('/pages/boss/goods/goods', 3000)
  await shot('30-goods-list')
  // 分类 tab：热菜
  await evaluate(`(() => { const chips = document.querySelectorAll('.cat-chip'); chips.length > 2 && chips[2].click() })()`)
  await sleep(1600)
  await shot('31-goods-cat')
  // 拼音搜索
  await typeInto(0, 'sznr')
  await sleep(1500)
  await shot('32-goods-search')
  // 清搜索 → 批量管理
  await nav('/pages/boss/goods/goods', 2800)
  await clickSel('.batch-link', '批量管理')
  await sleep(800)
  await evaluate(`(() => { const c = document.querySelector('.check'); c && c.click() })()`)
  await sleep(600)
  await shot('33-goods-batch')

  // 3. 菜品编辑（点第一张卡）
  await nav('/pages/boss/goods/goods', 2800)
  await evaluate(`(() => { const card = document.querySelector('.goods-card'); card && card.click() })()`)
  await sleep(2800)
  const ovProbe = await evaluate(`(() => {
    const wide = []
    document.querySelectorAll('*').forEach(el => {
      const r = el.getBoundingClientRect()
      if (r.width > 395 && el.tagName !== 'UNI-PAGE-BODY' && el.tagName !== 'UNI-APP') {
        let p = el.parentElement, chain = el.tagName + '.' + String(el.className).split(' ')[0]
        for (let i = 0; i < 3 && p; i++) { chain += ' < ' + p.tagName + '.' + String(p.className).split(' ')[0]; p = p.parentElement }
        wide.push(chain + ' w=' + Math.round(r.width))
      }
    })
    return JSON.stringify({ scrollW: document.documentElement.scrollWidth, wide: wide.slice(0, 8) })
  })()`)
  console.log('[overflow probe]', ovProbe)
  await shot('34-goods-edit')

  // 4. 新增菜品页
  await nav('/pages/boss/goods-edit/goods-edit', 2800)
  await shot('35-goods-new')

  // 5. 分类管理
  await nav('/pages/boss/category-manage/category-manage', 3000)
  await shot('36-category')
  // 编辑弹窗
  await evaluate(`(() => { const b = document.querySelector('.cat-edit'); b && b.click() })()`)
  await sleep(700)
  await shot('37-category-modal')
  await evaluate(`(() => { const b = document.querySelectorAll('.modal-acts .m-btn')[1]; b && b.click() })()`)
  await sleep(500)
  // 回收站
  await evaluate(`(() => { const t = document.querySelector('.trash-card'); t && t.click() })()`)
  await sleep(900)
  await shot('38-category-trash')
  await evaluate(`(() => { const b = document.querySelectorAll('.modal-acts .m-btn')[0]; b && b.click() })()`)
  await sleep(400)

  // 6. 规格管理
  await nav('/pages/boss/spec-manage/spec-manage', 3000)
  await shot('39-spec')
  await evaluate(`(() => { const p = document.querySelector('.spec-pen'); p && p.click() })()`)
  await sleep(800)
  await shot('40-spec-modal')
  await evaluate(`(() => { const b = document.querySelectorAll('.modal-acts .m-btn')[0]; b && b.click() })()`)
  await sleep(400)

  // 7. 套餐管理
  await nav('/pages/boss/combo-manage/combo-manage', 3000)
  await shot('41-combo-list')
  await evaluate(`(() => { const chips = document.querySelectorAll('.tab-chip'); chips.length > 2 && chips[2].click() })()`)
  await sleep(700)
  await shot('42-combo-off')
  await evaluate(`(() => { const chips = document.querySelectorAll('.tab-chip'); chips.length && chips[0].click() })()`)
  await sleep(600)
  await evaluate(`(() => { const card = document.querySelector('.combo-card'); card && card.click() })()`)
  await sleep(2800)
  await shot('43-combo-edit')
  // 打开添加菜品弹窗
  await evaluate(`(() => { const b = document.querySelector('.g-item.add'); b && b.click() })()`)
  await sleep(800)
  await shot('44-combo-picker')

  ws.close()
  edge.kill()
  console.log('E2E DONE')
  process.exit(0)
}

main().catch(e => { console.error('E2E FAIL:', e.message); process.exit(1) })
