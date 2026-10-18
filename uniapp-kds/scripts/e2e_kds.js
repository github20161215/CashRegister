/**
 * 立收富 KDS 端到端验证（CDP headless Edge，1280x800 横屏）
 * 流程：连接页 → 登录 → 工作模式 → 工作台（四页签/筛选/划菜/撤销/标记） → 设置
 * 运行：node scripts/e2e_kds.js
 */
const { execFile } = require('child_process')
const fs = require('fs')
const http = require('http')

const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'
const APP = 'http://127.0.0.1:8090/index.html'
const CDP_PORT = 9226
const SHOT_DIR = 'D:/htdocs/Trae-AI/CashRegisterSys/uniapp-kds/dist/shots'
const PROFILE = 'C:/Users/40776/AppData/Local/Temp/edge_kds_e2e'

const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

let ws, msgId = 0
const pending = new Map()
const pageErrors = []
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
    const t = m.params.args.map((a) => a.value || a.description || '').join(' ')
    pageErrors.push(t)
    console.log('[page-error]', t)
  } else if (m.method === 'Runtime.exceptionThrown') {
    const t = m.params.exceptionDetails?.exception?.description || m.params.exceptionDetails?.text || ''
    pageErrors.push(t)
    console.log('[page-exception]', t)
  }
}

async function waitReady(retries = 40) {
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
  fs.mkdirSync(SHOT_DIR, { recursive: true })
  fs.writeFileSync(`${SHOT_DIR}/${name}.png`, Buffer.from(data, 'base64'))
  console.log('[shot]', name)
}

async function evaluate(expr) {
  const r = await send('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true })
  if (r.exceptionDetails) throw new Error('page exception: ' + (r.exceptionDetails.exception?.description || r.exceptionDetails.text))
  return r.result.value
}

/** 等某个选择器出现 */
async function waitFor(sel, timeout = 8000) {
  const t0 = Date.now()
  while (Date.now() - t0 < timeout) {
    const ok = await evaluate(`!!document.querySelector(${JSON.stringify(sel)})`)
    if (ok) return true
    await sleep(200)
  }
  return false
}

/** 向选择器对应的输入框键入文本 */
async function typeInto(selector, text) {
  const ok = await evaluate(`!!document.querySelector(${JSON.stringify(selector)})`)
  if (!ok) throw new Error('no input: ' + selector)
  await evaluate(`(() => {
    const el = document.querySelector(${JSON.stringify(selector)})
    const proto = Object.getPrototypeOf(el)
    const setter = Object.getOwnPropertyDescriptor(proto, 'value').set
    setter.call(el, '')
    el.dispatchEvent(new Event('input', { bubbles: true }))
  })()`)
  for (const ch of String(text)) {
    await evaluate(`(() => {
      const el = document.querySelector(${JSON.stringify(selector)})
      const proto = Object.getPrototypeOf(el)
      const setter = Object.getOwnPropertyDescriptor(proto, 'value').set
      setter.call(el, el.value + ${JSON.stringify(ch)})
      el.dispatchEvent(new Event('input', { bubbles: true }))
    })()`)
    await sleep(12)
  }
}

/** 按可见文本点击元素 */
async function clickText(text, tag = '*') {
  const r = await evaluate(`(() => {
    const els = [...document.querySelectorAll(${JSON.stringify(tag)})]
    const hit = els.reverse().find(e => e.innerText && e.innerText.trim() === ${JSON.stringify(text)} && e.offsetParent !== null)
    if (!hit) return false
    hit.click()
    return true
  })()`)
  if (!r) console.log('  [warn] clickText miss:', text)
  return r
}

/** 点击包含文本的元素 */
async function clickContains(text, tag = 'button,div,span') {
  const r = await evaluate(`(() => {
    const els = [...document.querySelectorAll(${JSON.stringify(tag)})]
    const hit = els.reverse().find(e => e.innerText && e.innerText.includes(${JSON.stringify(text)}) && e.offsetParent !== null && e.children.length <= 4)
    if (!hit) return false
    hit.click()
    return true
  })()`)
  if (!r) console.log('  [warn] clickContains miss:', text)
  return r
}

/** 收集断言结果 */
const results = []
function check(name, ok, extra = '') {
  results.push({ name, ok, extra })
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${extra ? '  |  ' + extra : ''}`)
}

async function main() {
  fs.rmSync(SHOT_DIR, { recursive: true, force: true })
  fs.mkdirSync(SHOT_DIR, { recursive: true })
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
  await send('Network.enable')
  const apiHits = []
  const orig = ws.onmessage
  ws.onmessage = (e) => {
    const m = JSON.parse(e.data)
    if (m.method === 'Network.responseReceived') {
      const u = m.params.response.url
      if (u.includes('tblgoods/')) apiHits.push({ r: u.split('?')[1] || '', s: m.params.response.status })
    }
    orig(e)
  }
  await send('Emulation.setDeviceMetricsOverride', { width: 1280, height: 800, deviceScaleFactor: 1, mobile: false })

  // ============ 1. 登录页 ============
  await send('Page.navigate', { url: APP + '#/pages/login/login?v=' + Date.now() })
  await sleep(2800)
  await shot('01-login')
  const loginHas = await evaluate(`(() => {
    const t = document.body.innerText
    return { brand: /立收富/.test(t), kds: /KDS/.test(t), phone: /手机号/.test(t), pwd: /密码/.test(t), ip: /IP|服务地址|连接/.test(t) }
  })()`)
  check('登录页渲染（品牌+KDS+手机号+密码）', loginHas.brand && loginHas.kds && loginHas.phone && loginHas.pwd, JSON.stringify(loginHas))
  check('登录页有手动 IP 入口', !!loginHas.ip)

  // ============ 2. 连接页（先走连不上时的手动 IP 页） ============
  await send('Page.navigate', { url: APP + '#/pages/connect/connect?v=' + Date.now() })
  await sleep(2000)
  await shot('02-connect')
  const connHas = await evaluate(`(() => {
    const t = document.body.innerText
    return { ip: /IP|地址/.test(t), conn: /连接/.test(t), guide: /步骤|指引|1|2|3/.test(t) }
  })()`)
  check('连接页渲染（IP 输入 + 连接 + 指引）', connHas.ip && connHas.conn, JSON.stringify(connHas))

  // ============ 3. 登录流程 ============
  await send('Page.navigate', { url: APP + '#/pages/login/login?v=' + Date.now() })
  await sleep(2500)
  // 清除旧登录态，保证走完整登录
  await evaluate(`(() => { try { localStorage.removeItem('kds_token'); localStorage.removeItem('kds_device'); localStorage.removeItem('kds_user') } catch(e){} return true })()`)
  await send('Page.navigate', { url: APP + '#/pages/login/login?v=' + Date.now() })
  await sleep(2200)

  const inputs = await evaluate(`document.querySelectorAll('.uni-input-input').length`)
  console.log('[login inputs]', inputs)
  if (inputs >= 2) {
    await typeInto('.uni-input-input', '13600005511')
    await evaluate(`(() => {
      const els = document.querySelectorAll('.uni-input-input')
      window.__pwd = els[1]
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
        setter.call(el, el.value + ${JSON.stringify(ch)})
        el.dispatchEvent(new Event('input', { bubbles: true }))
      })()`)
      await sleep(12)
    }
    await shot('03-login-filled')
    await evaluate(`(() => { const b = document.querySelector('.login-btn'); if (!b) throw new Error('no .login-btn'); b.click() })()`)
    await sleep(3500)
  }
  const hashAfterLogin = await evaluate('location.hash')
  console.log('[hash after login]', hashAfterLogin)
  check('登录成功（已签发令牌）', await evaluate(`!!localStorage.getItem('kds_token')`))
  check('登录后进入工作台', /work\/work/.test(hashAfterLogin), hashAfterLogin)
  await shot('04-after-login')

  // ============ 4. 工作模式页 ============
  await send('Page.navigate', { url: APP + '#/pages/mode/mode?v=' + Date.now() })
  await sleep(2200)
  await shot('05-mode')
  const modeHas = await evaluate(`(() => {
    const t = document.body.innerText
    return { prep: /配菜/.test(t), cook: /制作/.test(t), serve: /传菜/.test(t), rec: /推荐|组合/.test(t) }
  })()`)
  check('工作模式页（配菜/制作/传菜三选）', modeHas.prep && modeHas.cook && modeHas.serve, JSON.stringify(modeHas))

  // ============ 5. 工作台 ============
  await send('Page.navigate', { url: APP + '#/pages/work/work?v=' + Date.now() })
  await sleep(4000)
  await shot('06-work-prep')
  const workHas = await evaluate(`(() => {
    const t = document.body.innerText
    return {
      tabPrep: /配菜/.test(t), tabCook: /制作/.test(t), tabServe: /传菜/.test(t), tabDone: /完成/.test(t),
      filterAll: /全部/.test(t), filterCall: /等叫/.test(t), filterPack: /打包/.test(t),
      cards: document.querySelectorAll('.card,.tk-card,.kds-card').length
    }
  })()`)
  check('工作台四页签（配菜/制作/传菜/完成）', workHas.tabPrep && workHas.tabCook && workHas.tabServe && workHas.tabDone, JSON.stringify(workHas))
  check('工作台筛选行（全部/等叫/打包）', workHas.filterAll && workHas.filterCall && workHas.filterPack)
  const tabNames = await evaluate(`[...document.querySelectorAll('.tb-tab')].map(e => e.innerText.replace(/\\s+/g, ' ').trim())`)
  console.log('[tabs]', JSON.stringify(tabNames))
  const cardCount = await evaluate(`document.querySelectorAll('.card').length`)
  console.log('[card count]', cardCount)
  const bodyText = await evaluate('document.body.innerText.slice(0,900)')
  console.log('--- work body text ---\n' + bodyText + '\n---')

  /** 按 .tb-tab 文本切换页签 */
  async function switchTab(name) {
    await evaluate(`(() => {
      const hit = [...document.querySelectorAll('.tb-tab')].find(e => e.innerText.includes(${JSON.stringify(name)}))
      if (!hit) throw new Error('no tab: ${name}')
      hit.click()
    })()`)
    await sleep(1500)
  }

  // 依次切换页签截图
  await switchTab('待制作'); await shot('07-work-cook')
  await switchTab('待传菜'); await shot('08-work-serve')
  await switchTab('已完成'); await shot('09-work-done')
  await switchTab('待配菜')

  // 筛选：等叫
  await evaluate(`(() => {
    const hit = [...document.querySelectorAll('.chip')].find(e => e.innerText.includes('等叫'))
    if (hit) hit.click()
  })()`)
  await sleep(1200)
  await shot('10-work-filter-call')
  await evaluate(`(() => {
    const hit = [...document.querySelectorAll('.chip')].find(e => e.innerText.includes('全部'))
    if (hit) hit.click()
  })()`)
  await sleep(1200)

  // 搜索
  const hasSearch = await evaluate(`!!document.querySelector('.uni-input-input')`)
  check('工作台有搜索输入', hasSearch)

  // ============ 6. 设置页 ============
  await send('Page.navigate', { url: APP + '#/pages/settings/settings?v=' + Date.now() })
  await sleep(2500)
  await shot('11-settings')
  const setHas = await evaluate(`(() => {
    const t = document.body.innerText
    return {
      basic: /基础/.test(t), prep: /配菜/.test(t), cook: /制作/.test(t), serve: /传菜/.test(t),
      mode: /工作模式|档口|来源|语音|超时/.test(t)
    }
  })()`)
  check('设置页左侧四节（基础/配菜/制作/传菜）', setHas.basic && setHas.prep && setHas.cook && setHas.serve, JSON.stringify(setHas))

  /** 点击设置页 row-card 行 */
  async function clickRow(name) {
    const r = await evaluate(`(() => {
      const hit = [...document.querySelectorAll('.row-card')].find(e => e.innerText.includes(${JSON.stringify(name)}))
      if (!hit) return false
      hit.click()
      return true
    })()`)
    if (!r) console.log('  [warn] clickRow miss:', name)
    return r
  }

  // 点开「工作模式」设置
  await clickRow('工作模式')
  await sleep(1600)
  await shot('12-settings-mode-modal')
  const modalOpen = await evaluate(`(() => {
    const m = document.querySelector('.kds-modal')
    return { open: !!m, ok: m ? /保存|确定/.test(m.innerText) : false, cancel: m ? /取消/.test(m.innerText) : false }
  })()`)
  check('设置弹窗可打开（工作模式）', modalOpen.open && (modalOpen.ok || modalOpen.cancel), JSON.stringify(modalOpen))
  await evaluate(`(() => { const b = [...document.querySelectorAll('.kds-btn')].find(e => e.innerText.includes('取消')); if (b) b.click() })()`)
  await sleep(1000)

  // 超时设置（重进设置页避免残留浮层；用「一级超时」精确匹配，防误中「订单显示范围」的副标题）
  await send('Page.navigate', { url: APP + '#/pages/settings/settings?v=' + Date.now() })
  await sleep(2500)
  await clickRow('一级超时')
  await sleep(1500)
  await shot('13-settings-timeout-modal')
  const timeoutOpen = await evaluate(`(() => {
    const m = document.querySelector('.kds-modal')
    return m ? /超时/.test(m.innerText) : false
  })()`)
  check('超时弹窗可打开', timeoutOpen)
  await evaluate(`(() => { const b = [...document.querySelectorAll('.kds-btn')].find(e => e.innerText.includes('取消')); if (b) b.click() })()`)
  await sleep(800)

  // ============ 7. 汇总 ============
  console.log('\n[api hits]', JSON.stringify(apiHits.slice(-25)))
  console.log('[page errors]', pageErrors.length)
  const pass = results.filter((r) => r.ok).length
  console.log(`\n===== E2E 结果: ${pass}/${results.length} 通过 =====`)
  results.filter((r) => !r.ok).forEach((r) => console.log('  ✗', r.name, r.extra))

  edge.kill()
  console.log('DONE')
}

main().catch((e) => { console.error('FATAL', e); process.exit(1) })
