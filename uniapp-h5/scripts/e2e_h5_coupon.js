/**
 * E2E：点餐 H5 领券中心。预置会员登录态 → 菜单页点「券」→ 浮层显示券 → 领取 → 已领取。
 * 用法：node scripts/e2e_h5_coupon.js  （PHP 静态服务器 8089 由脚本自启自停）
 */
const { execFile, spawn } = require('child_process')
const fs = require('fs')
const path = require('path')

const PORT = 8089
const APP = `http://127.0.0.1:${PORT}/index.html`
const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'
const PROFILE = path.join(process.env.TEMP || 'C:/Users/40776/AppData/Local/Temp', 'edge_h5cp_' + Date.now())
const SHOT = path.join(__dirname, '../dist/shots')
const sleep = ms => new Promise(r => setTimeout(r, ms))
let passed = 0, failed = 0
const ok = (name, cond) => { cond ? passed++ : failed++; console.log((cond ? '  ✓ ' : '  ✗ ') + name) }

async function main() {
  fs.mkdirSync(SHOT, { recursive: true })
  const srv = spawn('C:/php83/php.exe', ['-S', `127.0.0.1:${PORT}`, '-t', 'dist/build/h5'], { stdio: 'ignore' })
  const edge = execFile(EDGE, [
    '--headless=new', '--remote-debugging-port=9355',
    `--user-data-dir=${PROFILE}`, '--no-first-run', '--no-proxy-server',
    '--disable-features=BlockInsecurePrivateNetworkRequests',
    '--window-size=420,860', 'about:blank'
  ])
  let cmd = null, close = null
  const connect = async (tries = 30) => {
    let wsUrl = ''
    for (let i = 0; i < tries; i++) {
      try {
        const list = await (await fetch('http://127.0.0.1:9355/json/list')).json()
        const page = list.find(t => t.type === 'page')
        if (page) { wsUrl = page.webSocketDebuggerUrl; break }
      } catch (e) {}
      await sleep(400)
    }
    if (!wsUrl) throw new Error('CDP 连接失败')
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

  try {
    await connect()
    await cmd('Page.navigate', { url: APP })
    await sleep(2500)
    // 预置会员登录态（张伟 13200008845）
    await evaluate(`(function(){
      var m = { id: 8, cardNo: '', name: '张伟', phone: '13200008845', level: '普通会员', balance: 0, points: 0 };
      localStorage.setItem('lsf_h5_member', JSON.stringify(m));
      localStorage.setItem('lsf_token', JSON.stringify({ value: 'e2e', expire: Date.now() + 3600e3, timestamp: Date.now() }));
    })()`)
    await cmd('Page.navigate', { url: APP + '#/pages/h5/menu/menu' })
    await sleep(6000)

    // 菜单页有券按钮
    const hasBtn = await evaluate(`!!document.querySelector('.coupon-btn')`)
    ok('菜单页有「券」入口', hasBtn)
    await evaluate(`document.querySelector('.coupon-btn').click()`)
    await sleep(2000)
    const panel = await evaluate(`(function(){
      var items = Array.prototype.slice.call(document.querySelectorAll('.cp-item'))
      return JSON.stringify({
        shown: !!document.querySelector('.cp-panel'),
        count: items.length,
        first: items[0] ? items[0].innerText.replace(/\\s+/g,' ').slice(0,80) : ''
      })
    })()`)
    console.log('[浮层]', panel)
    const pj = JSON.parse(panel)
    ok('领券浮层打开', pj.shown)
    ok('显示可领券', pj.count >= 1 && pj.first.indexOf('国庆 5 元无门槛券') >= 0)
    await shot('70-h5-coupons.png')

    // 领取
    await evaluate(`(function(){
      var b = document.querySelector('.cp-item .cpi-btn')
      if (b) b.click()
    })()`)
    await sleep(2200)
    const after = await evaluate(`(function(){
      var b = document.querySelector('.cp-item .cpi-btn')
      return JSON.stringify({ btn: b ? b.innerText.trim() : '' })
    })()`)
    console.log('[领取后]', after)
    ok('按钮变为已领取', JSON.parse(after).btn === '已领取')
    await shot('71-h5-claimed.png')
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
