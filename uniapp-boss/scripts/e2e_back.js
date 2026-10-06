/**
 * E2E：验证返回按钮在「直接打开链接（无浏览历史，页面栈=1）」场景下也能返回。
 * 场景1：登录后新开标签直达 table-qr URL（同 profile 共享 localStorage 登录态）
 *        点左上角返回 → 修复后应兜底 reLaunch 到扫码点餐设置页（修复前毫无反应）。
 * 场景2：正常链路 settings → dine-setting → table-qr，点返回逐级回退。
 * 用法：node scripts/e2e_back.js  （PHP 静态服务器 8087 由脚本自启自停）
 */
const { execFile, spawn } = require('child_process')
const fs = require('fs')
const path = require('path')

const PORT = 8087
const APP = `http://127.0.0.1:${PORT}/index.html`
const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'
const PROFILE = path.join(process.env.TEMP || 'C:/Users/40776/AppData/Local/Temp', 'edge_back_' + Date.now())
const SHOT = path.join(__dirname, '../dist/shots')
const sleep = ms => new Promise(r => setTimeout(r, ms))
let passed = 0, failed = 0
const ok = (name, cond) => { cond ? passed++ : failed++; console.log((cond ? '  ✓ ' : '  ✗ ') + name) }

async function main() {
  fs.mkdirSync(SHOT, { recursive: true })
  const srv = spawn('C:/php83/php.exe', ['-S', `127.0.0.1:${PORT}`, '-t', 'dist/build/h5'], { stdio: 'ignore' })
  const edge = execFile(EDGE, [
    '--headless=new', '--remote-debugging-port=9353',
    `--user-data-dir=${PROFILE}`, '--no-first-run', '--no-proxy-server',
    '--disable-features=BlockInsecurePrivateNetworkRequests',
    '--window-size=420,860', 'about:blank'
  ])
  let cmd = null, close = null

  /** 连接/重连到指定 url 片段的 page target */
  const connect = async (match, tries = 30) => {
    let wsUrl = ''
    for (let i = 0; i < tries; i++) {
      try {
        const list = await (await fetch('http://127.0.0.1:9353/json/list')).json()
        const pages = list.filter(t => t.type === 'page')
        const hit = match ? pages.find(t => t.url.includes(match)) : pages[0]
        if (hit) { wsUrl = hit.webSocketDebuggerUrl; break }
      } catch (e) {}
      await sleep(400)
    }
    if (!wsUrl) throw new Error('CDP 目标未找到: ' + match)
    if (close) try { close() } catch (e) {}
    const ws = new WebSocket(wsUrl)
    await new Promise((res, rej) => { ws.onopen = res; ws.onerror = rej })
    let id = 0
    const pend = new Map()
    ws.addEventListener('message', ev => {
      const m = JSON.parse(ev.data)
      if (m.id && pend.has(m.id)) {
        const p = pend.get(m.id); pend.delete(m.id)
        m.error ? p.reject(new Error(m.error.message)) : p.resolve(m.result)
      }
    })
    cmd = (method, params = {}) => new Promise((res, rej) => {
      const i = ++id; pend.set(i, { resolve: res, reject: rej })
      ws.send(JSON.stringify({ id: i, method, params }))
    })
    close = () => { try { ws.close() } catch (e) {} }
    await cmd('Page.enable'); await cmd('Runtime.enable')
  }
  const evaluate = async expr => {
    const r = await cmd('Runtime.evaluate', { expression: expr, returnByValue: true })
    if (r.exceptionDetails) throw new Error((r.exceptionDetails.exception && r.exceptionDetails.exception.description) || r.exceptionDetails.text)
    return r.result.value
  }
  const shot = async name => {
    const { data } = await cmd('Page.captureScreenshot', { format: 'png' })
    fs.writeFileSync(path.join(SHOT, name), Buffer.from(data, 'base64'))
  }
  const hash = () => evaluate('location.hash')
  const typeInto = async (idx, val) => {
    await evaluate(`(async () => {
      const els = document.querySelectorAll('.uni-input-input')
      if (els.length < ${idx + 1}) throw new Error('inputs<' + (${idx + 1}))
      const el = els[${idx}]
      const set = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set
      set.call(el, '${val}')
      el.dispatchEvent(new Event('input', { bubbles: true }))
      el.dispatchEvent(new Event('change', { bubbles: true }))
    })()`)
  }

  try {
    // —— 1. 真实登录（首个标签） ——
    await connect()
    await cmd('Page.navigate', { url: APP })
    await sleep(4500)
    await typeInto(0, '13600005510')
    await typeInto(1, '123456')
    await evaluate(`(() => {
      const btns = document.querySelectorAll('.uni-btn,.btn,uni-button')
      if (btns.length) btns[btns.length - 1].click()
    })()`)
    await sleep(3500)
    console.log('[登录后]', await hash())
    ok('登录成功进入主页', /dashboard/.test(await hash()))

    // —— 场景 1：新标签直达 table-qr（无浏览历史） ——
    await cmd('Target.createTarget', { url: APP + '#/pages/boss/table-qr/table-qr' })
    await sleep(1500)
    await connect('/pages/boss/table-qr')   // 重连到新标签
    await sleep(4000)
    const h0 = await hash()
    console.log('[直达桌台二维码]', h0)
    ok('直达打开桌台二维码', /table-qr/.test(h0))
    await shot('50-back-before.png')
    await evaluate(`document.querySelector('.nb-btn').click()`)
    await sleep(2500)
    const h1 = await hash()
    console.log('[点返回后]', h1)
    ok('直达无历史 → 兜底 reLaunch 扫码点餐设置页（修复生效）', /dine-setting/.test(h1))
    await shot('51-back-direct.png')

    // —— 场景 2：正常链路逐级进入，点返回逐级回退 ——
    await connect('dashboard')  // 回到已登录的主标签
    await sleep(1200)
    await evaluate(`location.hash = '#/pages/boss/settings/settings'; undefined`)
    await sleep(2400)
    const clicked = await evaluate(`(() => {
      var cells = Array.prototype.slice.call(document.querySelectorAll('.cell-name,.cell,[class*=name]'))
      for (var i = 0; i < cells.length; i++) {
        if (cells[i].innerText.trim() === '扫码点餐') { cells[i].click(); return true }
      }
      return false
    })()`)
    await sleep(2400)
    let h = await hash()
    console.log('[设置→扫码点餐]', clicked, h)
    ok('正常链路进入扫码点餐设置', /dine-setting/.test(h))
    await evaluate(`document.querySelector('.qr-entry').click()`)
    await sleep(2400)
    h = await hash()
    console.log('[进入桌台二维码]', h)
    ok('二级页进入桌台二维码', /table-qr/.test(h))
    await evaluate(`document.querySelector('.nb-btn').click()`)
    await sleep(2500)
    h = await hash()
    console.log('[二级页点返回后]', h)
    ok('二级页返回 → 扫码点餐设置页', /dine-setting/.test(h))
    await shot('52-back-normal.png')
  } finally {
    if (close) try { close() } catch (e) {}
    try { edge.kill() } catch (e) {}
    try { srv.kill() } catch (e) {}
    await sleep(400)
  }
  console.log(`\n通过 ${passed} / 失败 ${failed}`)
  process.exit(failed ? 1 : 0)
}
main().catch(e => { console.error('E2E 失败:', e.message); process.exit(1) })
