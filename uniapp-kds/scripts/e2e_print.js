/**
 * 立收富 KDS 打印功能端到端验证（CDP headless Edge，1280x800 横屏）
 * 覆盖：卡片下方打印按钮 / 详情弹窗打印按钮 / 顶部批量补打 / 设置页打印小节
 * 运行：node scripts/e2e_print.js
 */
const { execFile } = require('child_process')
const fs = require('fs')
const path = require('path')
const http = require('http')

const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'
const H5_DIR = 'D:/htdocs/Trae-AI/CashRegisterSys/uniapp-kds/dist/build/h5'
const SRV_PORT = 8091
const APP = `http://127.0.0.1:${SRV_PORT}/index.html`
const CDP_PORT = 9200 + (process.pid % 500)
const SHOT_DIR = 'D:/htdocs/Trae-AI/CashRegisterSys/uniapp-kds/dist/shots-print'
const PROFILE = 'C:/Users/40776/AppData/Local/Temp/edge_kds_print_' + process.pid

/** 内建静态服务器：随脚本生命周期，避免外部进程被回收 */
const MIME = { '.html': 'text/html; charset=utf-8', '.js': 'application/javascript; charset=utf-8', '.css': 'text/css; charset=utf-8', '.json': 'application/json; charset=utf-8', '.png': 'image/png', '.jpg': 'image/jpeg', '.svg': 'image/svg+xml', '.ico': 'image/x-icon', '.woff2': 'font/woff2', '.ttf': 'font/ttf' }
let srv = null
let srvIsExternal = false
/** 静态服务：本环境 Edge 无法访问 Node 内建服务器（请求打不进），
 *  因此要求外部先起好 PHP 静态服务；内建服务器仅作兜底。 */
async function startServer() {
  for (let i = 0; i < 6; i++) {
    try {
      const r = await fetch(`http://127.0.0.1:${SRV_PORT}/index.html`, { signal: AbortSignal.timeout(1500) })
      if (r.ok) { console.log('[srv] 复用外部静态服务 :' + SRV_PORT); srvIsExternal = true; return }
    } catch (e) { /* 继续 */ }
    await sleep(500)
  }
  console.log('[srv] ⚠️ 未检测到外部静态服务，回退内建服务器（可能白屏）')
  await new Promise((resolve) => {
    srv = http.createServer((req, res) => {
      let p = decodeURIComponent(req.url.split('?')[0])
      if (p === '/' || p === '') p = '/index.html'
      const full = path.join(H5_DIR, p)
      if (!full.startsWith(H5_DIR)) { res.writeHead(403); return res.end('forbidden') }
      fs.readFile(full, (err, buf) => {
        if (err) { res.writeHead(404, { 'Content-Type': 'text/plain' }); return res.end('404') }
        res.writeHead(200, { 'Content-Type': MIME[path.extname(full).toLowerCase()] || 'application/octet-stream' })
        res.end(buf)
      })
    })
    srv.listen(SRV_PORT, '0.0.0.0', () => { console.log('[srv] 内建静态服务已启动 :' + SRV_PORT); resolve() })
  })
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

let ws, msgId = 0
const pending = new Map()
const pageErrors = []
const printCalls = []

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

/** 导航到指定 hash 页面并等待关键选择器出现
 *  重要：uni-app H5 的静态资源用相对路径（base './'），若直接带 hash+query 导航，
 *  浏览器相对路径基准会错乱（表现为资源请求打到畸形主机名 → 白屏）。
 *  因此统一采用「先加载根 index.html，再用 location.hash 切页」两步走。 */
async function gotoHash(hash, waitSel, timeout = 25000) {
  const sel = waitSel.split(',').map((s) => s.trim())
  if (!hashNavReady) {
    await send('Page.navigate', { url: APP })
    await waitRoot()
    hashNavReady = true
  }
  await evaluate(`(() => { location.hash = ${JSON.stringify(hash)}; return true })()`)
  const t0 = Date.now()
  while (Date.now() - t0 < timeout) {
    const ok = await evaluate(sel.map((s) => `!!document.querySelector(${JSON.stringify(s)})`).join(' || '))
    if (ok) return true
    await sleep(400)
  }
  return false
}

/** 等根文档就绪（有 script 且 body 有内容）
 *  注意：Page.navigate 之后不要立刻发 CDP 命令，先静默等待，否则会打断导航 */
async function waitRoot(timeout = 20000) {
  await sleep(3500)
  const t0 = Date.now()
  while (Date.now() - t0 < timeout) {
    const st = await evaluate(`JSON.stringify({n:document.querySelectorAll('script').length, len:(document.body?document.body.innerText.length:0)})`)
    try { const o = JSON.parse(st); if (o.n > 0 && o.len > 20) return true } catch (e) { /* ignore */ }
    await sleep(500)
  }
  return false
}
let hashNavReady = false

const results = []
function check(name, ok, extra = '') {
  results.push({ name, ok, extra })
  console.log(`${ok ? 'PASS' : 'FAIL'}  ${name}${extra ? '  |  ' + extra : ''}`)
}

async function switchTab(name) {
  await evaluate(`(() => {
    const hit = [...document.querySelectorAll('.tb-tab')].find(e => e.innerText.includes(${JSON.stringify(name)}))
    if (!hit) throw new Error('no tab')
    hit.click()
  })()`)
  await sleep(1500)
}

async function main() {
  await startServer()
  fs.rmSync(SHOT_DIR, { recursive: true, force: true })
  fs.mkdirSync(SHOT_DIR, { recursive: true })
  fs.rmSync(PROFILE, { recursive: true, force: true })

  const edge = execFile(EDGE, [
    '--headless=new', `--remote-debugging-port=${CDP_PORT}`,
    `--user-data-dir=${PROFILE}`, '--no-first-run',
    '--window-size=1280,800', '--no-proxy-server',
    '--disable-features=Translate',
    APP   // 直接以目标 URL 启动，避免 CDP 导航在 headless 下被静默丢弃
  ])

  await waitReady()
  await sleep(1200)
  const targets = await (await fetch(`http://127.0.0.1:${CDP_PORT}/json/list`)).json()
  const pages = targets.filter((t) => t.type === 'page')
  console.log('[targets]', pages.map((t) => t.url).join(' | '))
  // 优先选已经指向本站的 target；其次 about:blank；绝不选 edge:// 等内部页
  const page = pages.find((t) => t.url.includes(`127.0.0.1:${SRV_PORT}`))
    || pages.find((t) => /^about:blank/.test(t.url))
    || pages.find((t) => !/^edge:|^chrome:|^devtools:/.test(t.url))
  if (!page) throw new Error('未找到可用的 page target，targets=' + pages.map((t) => t.url).join(','))
  console.log('[CDP target]', page.url)
  ws = new WebSocket(page.webSocketDebuggerUrl)
  ws.onmessage = (e) => onMessage(e.data)
  await new Promise((r) => (ws.onopen = r))

  await send('Page.enable')
  await send('Runtime.enable')
  // 打印请求监听：先只挂 onmessage 包装，Network.enable 延后到首屏加载完成后再开，
  // 避免 headless 首帧受网络域影响（实测：Network.enable 在主文档加载前开启会导致空白文档）
  const origOnMsg = ws.onmessage
  ws.onmessage = (e) => {
    const m = JSON.parse(e.data)
    if (m.method === 'Network.requestWillBeSent') {
      const u = m.params.request.url
      if (u.includes('kds-print')) {
        let body = m.params.request.postData || ''
        try { body = JSON.stringify(JSON.parse(body)) } catch (err) { /* keep */ }
        printCalls.push(body)
        console.log('[kds-print 请求]', body)
      }
    }
    origOnMsg(e)
  }
  await send('Emulation.setDeviceMetricsOverride', { width: 1280, height: 800, deviceScaleFactor: 1, mobile: false })

  // ============ 登录 ============
  // Edge 已直接以 index.html 启动，这里只需等根文档就绪 + 清登录态后 reload。
  // （uni-app H5 资源是相对路径，统一用 location.hash 切页，避免资源基准错乱）
  console.log('[首屏根文档]', (await waitRoot(25000)) ? 'OK' : '空白')
  await send('Network.enable')
  await evaluate(`(() => { try { localStorage.removeItem('kds_token'); localStorage.removeItem('kds_device') } catch(e){} return true })()`)
  await send('Page.reload', { ignoreCache: true })
  await waitRoot(25000)
  hashNavReady = true
  await evaluate(`(() => { location.hash = '#/pages/login/login'; return true })()`)
  // 轮询等待登录页渲染完成（uni统计上报被沙箱拦截会拖慢首屏）
  let inputs = 0
  for (let i = 0; i < 40; i++) {
    inputs = await evaluate(`document.querySelectorAll('.uni-input-input').length`)
    if (inputs >= 2) break
    await sleep(500)
  }
  console.log('[登录页 input 数]', inputs, '| hash=', await evaluate('location.hash'), '| title=', await evaluate('document.title'))
  if (inputs < 2) {
    const diag = await evaluate(`JSON.stringify({ready:document.readyState, bodyLen:(document.body?document.body.innerText.length:-1), title:document.title, scripts:[...document.querySelectorAll('script')].map(s=>s.src), inputs:document.querySelectorAll('input').length})`)
    console.log('[诊断]', diag)
    check('登录页输入框存在', false, 'inputs=' + inputs)
    return finish(edge)
  }

  async function typeIdx(idx, text) {
    await evaluate(`(() => {
      const el = document.querySelectorAll('.uni-input-input')[${idx}]
      const proto = Object.getPrototypeOf(el)
      const setter = Object.getOwnPropertyDescriptor(proto, 'value').set
      setter.call(el, '')
      el.dispatchEvent(new Event('input', { bubbles: true }))
    })()`)
    for (const ch of text) {
      await evaluate(`(() => {
        const el = document.querySelectorAll('.uni-input-input')[${idx}]
        const proto = Object.getPrototypeOf(el)
        const setter = Object.getOwnPropertyDescriptor(proto, 'value').set
        setter.call(el, el.value + ${JSON.stringify(ch)})
        el.dispatchEvent(new Event('input', { bubbles: true }))
      })()`)
      await sleep(12)
    }
  }
  await typeIdx(0, '13600005511')
  await typeIdx(1, '123456')
  await sleep(800)
  const dbg = await evaluate(`(() => {
    const els = [...document.querySelectorAll('.uni-input-input')]
    return { n: els.length, v: els.map(e => e.value), btn: !!document.querySelector('.login-btn') }
  })()`)
  console.log('[login 调试]', JSON.stringify(dbg))
  // 触发 Vue 组件实际绑定的值（uni input 是受控组件，需再次派发一次事件确认绑定）
  await evaluate(`(() => {
    ;[0,1].forEach(i => { const el = document.querySelectorAll('.uni-input-input')[i]; if (el) el.dispatchEvent(new Event('change', { bubbles: true })) })
    return true
  })()`)
  await sleep(300)
  await evaluate(`document.querySelector('.login-btn').click()`)
  // 轮询等 token 落库（登录→跳转是异步的）
  let loggedIn = false
  for (let i = 0; i < 24; i++) {
    loggedIn = await evaluate(`!!localStorage.getItem('kds_token')`)
    if (loggedIn) break
    await sleep(500)
  }
  await sleep(1500)
  if (!loggedIn) {
    console.log('[登录失败现场] body=', (await evaluate('document.body.innerText')).slice(0, 200))
  }
  console.log('[login 后 hash]', await evaluate('location.hash'), ' token=', loggedIn)
  check('登录成功', loggedIn)
  check('进入工作台', /work\/work/.test(await evaluate('location.hash')))

  // ============ 工作台：卡片打印按钮 ============
  await gotoHash('#/pages/work/work', '.tb-tabs, .card, .empty-hint', 25000)
  await sleep(1200)
  await shot('01-work-prep')

  const cardCount = await evaluate(`document.querySelectorAll('.card').length`)
  const printBtns = await evaluate(`document.querySelectorAll('.cd-print').length`)
  console.log('[卡片数]', cardCount, ' [卡片打印按钮数]', printBtns)
  check('卡片下方有「🖨 打印」按钮', printBtns > 0, `按钮 ${printBtns} 个 / 卡片 ${cardCount} 个`)
  check('每个未完成卡片都有打印按钮', printBtns === cardCount, `${printBtns} vs ${cardCount}`)

  // ============ 防误触：点卡片主体必须弹确认框（不直接划菜） ============
  const prepBefore = await evaluate(`document.querySelectorAll('.card').length`)
  await evaluate(`document.querySelector('.card').click()`)
  await sleep(1400)
  await shot('01b-card-confirm')
  const confirmTxt = await evaluate(`document.body.innerText`)
  const hasConfirmModal = /确认划菜/.test(confirmTxt) && /本单状态|桌台/.test(confirmTxt)
  check('点卡片主体弹出「确认划菜」确认框', hasConfirmModal)
  check('确认框未确认时卡片未被划走', (await evaluate(`document.querySelectorAll('.card').length`)) === prepBefore,
    `${await evaluate(`document.querySelectorAll('.card').length`)} vs ${prepBefore}`)
  // 点取消
  await evaluate(`(() => {
    const btn = [...document.querySelectorAll('.uni-modal__btn,button,div')]
      .find(e => e.innerText && e.innerText.trim() === '取消' && e.offsetParent !== null)
    if (btn) btn.click()
  })()`)
  await sleep(1200)
  check('取消后回到工作台且卡片仍在', (await evaluate(`document.querySelectorAll('.card').length`)) === prepBefore)

  // ============ 详情弹窗：下单时间必须显示真实值 ============
  let dtOpen = false
  for (let i = 0; i < 3 && !dtOpen; i++) {
    await evaluate(`(() => { const e = document.querySelector('.cd-detail'); if (e) e.click() })()`)
    dtOpen = await waitFor('.kds-modal', 3000)
  }
  check('点底栏「详情 ›」可打开详情弹窗', dtOpen)
  if (dtOpen) {
    const orderTimeVal = await evaluate(`(() => {
      const stats = [...document.querySelectorAll('.dt-stat')]
      const hit = stats.find(s => s.innerText.includes('下单时间'))
      if (!hit) return 'NO_FIELD'
      const v = hit.querySelector('.ds-val')
      return v ? v.innerText.trim() : 'NO_VALUE'
    })()`)
    console.log('[详情·下单时间]', orderTimeVal)
    check('详情显示下单时间真实值', !!orderTimeVal && orderTimeVal !== '—' && orderTimeVal !== 'NO_VALUE' && orderTimeVal !== 'NO_FIELD',
      orderTimeVal)
    check('下单时间格式含时分（今天 HH:MM:SS 或 月-日 HH:MM）',
      /今天 \d{2}:\d{2}:\d{2}/.test(orderTimeVal) || /\d{2}-\d{2} \d{2}:\d{2}/.test(orderTimeVal), orderTimeVal)
    // 关掉弹窗
    await evaluate(`(() => { const b=[...document.querySelectorAll('.kds-btn-ghost')].find(e=>e.innerText.includes('关闭')); if(b) b.click() })()`)
    await sleep(1000)
  }

  const batchBtn = await evaluate(`(() => { const e = document.querySelector('.bulk-print'); return e ? e.innerText.trim() : '' })()`)
  console.log('[批量按钮]', batchBtn)
  check('顶部有「批量补打」按钮', /批量补打/.test(batchBtn), batchBtn)

  // 点第一张卡片的打印按钮
  const before = printCalls.length
  await evaluate(`document.querySelector('.cd-print').click()`)
  await sleep(3000)
  await shot('02-card-print')
  check('卡片打印触发 kds-print 接口', printCalls.length > before, printCalls[printCalls.length - 1] || '')
  // 已打印标记：轮询等待（客户端标记，接口返回后立即出现）
  const flagOk = await waitFor('.flag.printed', 5000)
  check('卡片出现「已打印」标记', flagOk, (await evaluate(`document.querySelectorAll('.flag.printed').length`)) + ' 个')

  // ============ 详情弹窗打印按钮 ============
  let modalOpened = false
  for (let i = 0; i < 3 && !modalOpened; i++) {
    await evaluate(`(() => { const e = document.querySelector('.cd-detail'); if (e) e.click() })()`)
    modalOpened = await waitFor('.kds-modal', 3000)
  }
  await shot('03-detail-modal')
  check('详情弹窗可打开', modalOpened)
  if (modalOpened) {
    const detailPrintBtn = await evaluate(`(() => {
      const b = [...document.querySelectorAll('.kds-btn-print')]
      return b.length ? b[0].innerText.trim() : ''
    })()`)
    console.log('[详情打印按钮]', detailPrintBtn)
    check('详情弹窗有打印按钮', /打印/.test(detailPrintBtn), detailPrintBtn)

    const b2 = printCalls.length
    await evaluate(`(() => { const e = document.querySelector('.kds-btn-print'); if (e) e.click() })()`)
    await sleep(3000)
    await shot('04-detail-printed')
    check('详情弹窗打印触发接口', printCalls.length > b2, printCalls[printCalls.length - 1] || '')
  }

  // ============ 顶部批量补打 ============
  await evaluate(`(() => { const e = document.querySelector('.bulk-print'); if (e) e.click() })()`)
  await sleep(1200)
  await shot('05-batch-confirm')
  const modalTxt = await evaluate(`(() => { const e = document.querySelector('.uni-modal,.uni-modal__bd,uni-modal'); return e ? e.innerText : document.body.innerText.slice(0,200) })()`)
  const hasConfirm = await evaluate(`/批量补打|确认继续/.test(document.body.innerText)`)
  check('批量补打弹出确认框', hasConfirm, (modalTxt || '').slice(0, 60))

  // 点确认
  const b3 = printCalls.length
  await evaluate(`(() => {
    const btn = [...document.querySelectorAll('.uni-modal__btn,.uni-modal__btn_primary,button,div')]
      .find(e => e.innerText && e.innerText.trim() === '确定' && e.offsetParent !== null)
    if (btn) btn.click()
  })()`)
  await sleep(3500)
  await shot('06-batch-printed')
  check('批量补打触发接口', printCalls.length > b3, printCalls[printCalls.length - 1] || '')

  // ============ 设置页打印小节 ============
  await gotoHash('#/pages/settings/settings', '.side-item', 25000)
  await sleep(1000)
  // 切到「制作设置」
  await evaluate(`(() => {
    const hit = [...document.querySelectorAll('.side-item')].find(e => e.innerText.includes('制作设置'))
    if (hit) hit.click()
  })()`)
  await sleep(1500)
  // 滚动到打印设置区域（长页面需要滚下去）
  await evaluate(`(() => {
    const el = [...document.querySelectorAll('.sec-label')].find(e => e.innerText.includes('打印设置'))
    if (el) el.scrollIntoView({ block: 'start' })
  })()`)
  await sleep(800)
  await shot('07-settings-print')
  const setTxt = await evaluate('document.body.innerText')
  check('设置页有「打印设置」小节', /打印设置/.test(setTxt))
  check('有「划菜后自动打印」开关', /划菜后自动打印/.test(setTxt))
  check('有配菜/制作/传菜三个环节开关', /配菜环节出单/.test(setTxt) && /制作环节出单/.test(setTxt) && /传菜环节出单/.test(setTxt))
  check('有「指定打印机」项', /指定打印机/.test(setTxt))
  check('有「打印份数」项', /打印份数/.test(setTxt))
  check('有「按档口分开出单」开关', /按档口分开出单/.test(setTxt))
  check('有「打印测试页」项', /打印测试页/.test(setTxt))
  check('指定打印机默认为自动择优', /自动择优/.test(setTxt))

  // 打开自动打印弹窗
  await evaluate(`(() => {
    const hit = [...document.querySelectorAll('.row-card')].find(e => e.innerText.includes('划菜后自动打印'))
    if (hit) hit.click()
  })()`)
  await sleep(1200)
  await shot('08-settings-autoprint-modal')
  const apTxt = await evaluate('document.body.innerText')
  check('自动打印弹窗可打开且含开关说明', /配菜环节出单/.test(apTxt) && /未开启的环节仍可/.test(apTxt))
  // 关掉
  await evaluate(`(() => { const b=[...document.querySelectorAll('.kds-btn-ghost')].find(e=>e.innerText.includes('取消')); if(b) b.click() })()`)
  await sleep(900)
  // 滚回打印设置区
  await evaluate(`(() => {
    const el = [...document.querySelectorAll('.sec-label')].find(e => e.innerText.includes('打印设置'))
    if (el) el.scrollIntoView({ block: 'start' })
  })()`)
  await sleep(600)

  // 打开指定打印机弹窗
  await evaluate(`(() => {
    const hit = [...document.querySelectorAll('.row-card')].find(e => e.innerText.includes('指定打印机'))
    if (hit) hit.click()
  })()`)
  // 弹窗内的打印机列表是异步拉的，轮询等它就绪
  let prTxt = ''
  for (let i = 0; i < 16; i++) {
    prTxt = await evaluate('document.body.innerText')
    if (/自动择优/.test(prTxt) && /XP-80TS/.test(prTxt)) break
    await sleep(500)
  }
  await shot('09-settings-printer-modal')
  check('打印机弹窗列出可选设备', /自动择优/.test(prTxt) && /XP-80TS/.test(prTxt), prTxt.replace(/\n/g, ' | ').slice(0, 120))
  // 关掉
  await evaluate(`(() => { const b=[...document.querySelectorAll('.kds-btn-ghost')].find(e=>e.innerText.includes('取消')); if(b) b.click() })()`)
  await sleep(900)

  // ==================================================================
  //  以下为「5 项用户反馈」专项验证
  // ==================================================================

  // ---------- #3 配菜/制作/传菜 卡片展示超时文案 ----------
  await gotoHash('#/pages/work/work', '.tb-tabs, .card, .empty-hint', 25000)
  await sleep(1200)
  await evaluate(`(() => {
    const el = [...document.querySelectorAll('.sec-label')].find(e => e.innerText.includes('待配菜'))
    if (el) el.scrollIntoView({ block: 'start' })
  })()`)
  await sleep(600)
  await shot('10-over-text')
  const overStats = await evaluate(`(() => {
    const cards = [...document.querySelectorAll('.card')]
    const out = { total: cards.length, withOver: 0, withDone: 0, texts: [] }
    cards.forEach(c => {
      const over = c.querySelector('.cd-over')
      if (over && over.offsetParent !== null) { out.withOver++; if (out.texts.length < 5) out.texts.push(over.innerText.replace(/⏰/g,'').trim()) }
      if (c.classList.contains('done')) out.withDone++
    })
    return out
  })()`)
  console.log('[超时徽标]', JSON.stringify(overStats))
  check('未完成卡片展示超时/距超时文案', overStats.withOver > 0, `有超时文案 ${overStats.withOver} 张 / 共 ${overStats.total} 张`)
  check('超时文案格式正确（已超时X分钟 / 距超时X分钟）',
    overStats.texts.length > 0 && overStats.texts.every((t) => /已超时 ?\d+ ?分钟/.test(t) || /距超时 ?\d+ ?分钟/.test(t)),
    overStats.texts.join(' ｜ '))

  // ---------- #1 工作台顶部「退出」按钮 ----------
  const exitTxt = await evaluate(`(() => { const e = document.querySelector('.tb-exit'); return e ? e.innerText.trim() : '' })()`)
  console.log('[工作台退出按钮]', exitTxt)
  check('工作台顶部有「退出」按钮', /退出/.test(exitTxt), exitTxt)

  // ---------- #4 设置页「打印机管理」 ----------
  await gotoHash('#/pages/settings/settings', '.side-item', 25000)
  await sleep(1000)
  await evaluate(`(() => { const hit = [...document.querySelectorAll('.side-item')].find(e => e.innerText.includes('制作设置')); if (hit) hit.click() })()`)
  await sleep(1500)
  await evaluate(`(() => { const el = [...document.querySelectorAll('.sec-label')].find(e => e.innerText.includes('打印机管理')); if (el) el.scrollIntoView({ block: 'start' }) })()`)
  await sleep(2500)
  await shot('11-settings-printer-mgr')
  const pm = await evaluate(`(() => {
    const rows = [...document.querySelectorAll('.printer-row')]
    return {
      hasLabel: /打印机管理/.test(document.body.innerText),
      count: rows.length,
      names: rows.slice(0, 6).map(r => { const n = r.querySelector('.pr-name'); return n ? n.innerText.trim() : '' }),
      hasDefaultTag: !!document.querySelector('.printer-row .pr-tag.default'),
      hasAdd: !!document.querySelector('.add-row'),
      opsOk: rows.length > 0 && [...rows[0].querySelectorAll('.pr-btn')].length >= 2
    }
  })()`)
  console.log('[打印机管理]', JSON.stringify(pm))
  check('设置页有「打印机管理」小节', pm.hasLabel)
  check('打印机管理列出本店打印机', pm.count > 0, `${pm.count} 台：${pm.names.join(' / ')}`)
  check('打印机列表有默认标记', pm.hasDefaultTag)
  check('打印机行有操作按钮（测试/设默认/停用）', pm.opsOk)
  check('有「新增打印机」入口', pm.hasAdd)

  // 打开「新增打印机」弹窗，验证表单字段
  await evaluate(`(() => { const e = document.querySelector('.add-row'); if (e) e.click() })()`)
  await sleep(1200)
  await shot('12-printer-edit-modal')
  const pfTxt = await evaluate('document.body.innerText')
  check('打印机编辑弹窗可打开', /新增打印机/.test(pfTxt))
  check('弹窗含设备名称/类型/连接方式/纸张规格',
    /设备名称/.test(pfTxt) && /设备类型/.test(pfTxt) && /连接方式/.test(pfTxt) && /纸张规格/.test(pfTxt))
  await evaluate(`(() => { const b=[...document.querySelectorAll('.kds-btn-ghost')].find(e=>e.innerText.includes('取消')); if(b) b.click() })()`)
  await sleep(900)

  // ---------- #5 设置页「档口管理」默认打印机 / 可绑定其他打印机 ----------
  await evaluate(`(() => { const el = [...document.querySelectorAll('.sec-label')].find(e => e.innerText.includes('档口管理')); if (el) el.scrollIntoView({ block: 'start' }) })()`)
  await sleep(2000)
  await shot('13-settings-stall-mgr')
  const sm = await evaluate(`(() => {
    const rows = [...document.querySelectorAll('.stall-row')]
    const unbound = rows.filter(r => r.querySelector('.sr-printer.warn'))
    const bound = rows.filter(r => { const p = r.querySelector('.sr-printer'); return p && !p.classList.contains('warn') })
    return {
      hasLabel: /档口管理/.test(document.body.innerText),
      count: rows.length,
      unboundTxt: unbound.length ? unbound[0].querySelector('.srp-txt').innerText.trim() : '',
      boundTxt: bound.length ? bound[0].querySelector('.srp-txt').innerText.trim() : '',
      hasSwitch: !!document.querySelector('.stall-row .switch.small'),
      hasAdd: [...document.querySelectorAll('.add-row')].some(e => e.innerText.includes('新增档口'))
    }
  })()`)
  console.log('[档口管理]', JSON.stringify(sm))
  check('设置页有「档口管理」小节', sm.hasLabel)
  check('档口管理列出本店档口', sm.count > 0, `${sm.count} 个档口`)
  check('未绑定档口显示「默认连接默认打印机」', /默认连接默认打印机/.test(sm.unboundTxt), sm.unboundTxt)
  check('已绑定档口显示所绑打印机', sm.boundTxt.length > 0, sm.boundTxt)
  check('档口行有自动出单开关', sm.hasSwitch)
  check('有「新增档口」入口', sm.hasAdd)

  // 打开档口编辑弹窗，验证「不绑定/绑定其他打印机」选项
  await evaluate(`(() => { const e = document.querySelector('.stall-row'); if (e) e.click() })()`)
  await sleep(1300)
  await shot('14-stall-edit-modal')
  const seTxt = await evaluate('document.body.innerText')
  check('档口编辑弹窗可打开', /编辑档口/.test(seTxt) || /新增档口/.test(seTxt))
  check('弹窗含「不绑定 · 用默认打印机」选项', /不绑定/.test(seTxt) && /默认打印机/.test(seTxt))
  const bindCount = await evaluate(`document.querySelectorAll('.bind-item').length`)
  check('弹窗可绑定其他打印机（列出设备）', bindCount >= 2, `bind-item ${bindCount} 个`)
  check('弹窗含「下单后自动出厨房单」开关', /自动出厨房单/.test(seTxt))
  await evaluate(`(() => { const b=[...document.querySelectorAll('.kds-btn-ghost')].find(e=>e.innerText.includes('取消')); if(b) b.click() })()`)
  await sleep(800)

  // ---------- #2 登录页不点「切换」也能输入账号 ----------
  await evaluate(`(() => { try { localStorage.removeItem('kds_token'); localStorage.removeItem('kds_device') } catch(e){} return true })()`)
  await send('Page.reload', { ignoreCache: true })
  await waitRoot(25000)
  await evaluate(`(() => { location.hash = '#/pages/login/login'; return true })()`)
  for (let i = 0; i < 30; i++) {
    if ((await evaluate(`document.querySelectorAll('.uni-input-input').length`)) >= 2) break
    await sleep(500)
  }
  await sleep(600)
  await shot('15-login-default')
  const loginState = await evaluate(`(() => {
    const els = [...document.querySelectorAll('.uni-input-input')]
    return {
      n: els.length,
      disabled: els.map(e => e.disabled === true || e.hasAttribute('disabled') || e.readOnly === true),
      editable: els.map(e => e.disabled !== true && !e.hasAttribute('disabled') && e.readOnly !== true)
    }
  })()`)
  console.log('[登录页输入框]', JSON.stringify(loginState))
  check('登录页账号输入框默认可编辑（不需点切换）', loginState.editable[0] === true, JSON.stringify(loginState.disabled))
  check('登录页密码输入框默认可编辑', loginState.editable[1] === true)
  // 实际输入账号
  await evaluate(`(() => {
    const el = document.querySelectorAll('.uni-input-input')[0]
    const setter = Object.getOwnPropertyDescriptor(Object.getPrototypeOf(el), 'value').set
    setter.call(el, '13600005511')
    el.dispatchEvent(new Event('input', { bubbles: true }))
  })()`)
  await sleep(500)
  await shot('16-login-typed')
  const typed = await evaluate(`document.querySelectorAll('.uni-input-input')[0].value`)
  check('账号可直接输入真实值', typed === '13600005511', typed)

  // ---------- #1 退出后无令牌不能再进工作台 ----------
  // 真实路径：无凭证时整页直达 work 页，onLoad 守卫应 reLaunch 回登录页。
  // 判定用「页面内容」而不是 hash —— reLaunch 到默认首页时 hash 会归零为 #/
  const noToken = !(await evaluate(`!!localStorage.getItem('kds_token')`)) && !(await evaluate(`!!localStorage.getItem('kds_device')`))
  await send('Page.navigate', { url: APP + '#/pages/work/work' })
  await sleep(5000)
  let guard = { hash: '', title: '', cards: -1, isLogin: false }
  for (let i = 0; i < 16; i++) {
    guard = await evaluate(`JSON.stringify({
      hash: location.hash,
      title: document.title,
      cards: document.querySelectorAll('.card').length,
      isLogin: document.querySelectorAll('.uni-input-input').length >= 2
    })`)
    try { guard = JSON.parse(guard) } catch (e) { guard = { hash: '', title: '', cards: -1, isLogin: false } }
    if (guard.isLogin) break
    await sleep(500)
  }
  await shot('17-guard-login')
  console.log('[无 token 直达 work]', JSON.stringify(guard), '| 无凭证=', noToken)
  check('无令牌进入工作台被守卫拦回登录页',
    noToken && guard.isLogin === true && guard.cards === 0,
    `noToken=${noToken} 登录页=${guard.isLogin} 卡片=${guard.cards} title=${guard.title}`)

  check('页面无 JS 异常', pageErrors.length === 0, pageErrors.slice(0, 2).join(' | '))

  finish(edge)
}

function finish(edge) {
  const pass = results.filter((r) => r.ok).length
  console.log('\n===== KDS 打印 E2E 结果: ' + pass + '/' + results.length + ' =====')
  const failed = results.filter((r) => !r.ok)
  if (failed.length) {
    console.log('失败项：')
    failed.forEach((f) => console.log('  - ' + f.name + (f.extra ? '  | ' + f.extra : '')))
  }
  try { ws && ws.close() } catch (e) { /* ignore */ }
  try { edge.kill() } catch (e) { /* ignore */ }
  try { srv && srv.close() } catch (e) { /* ignore */ }
  setTimeout(() => process.exit(failed.length ? 1 : 0), 300)
}

main().catch((e) => { console.error('E2E 异常：', e); try { srv && srv.close() } catch (x) {} process.exit(1) })
