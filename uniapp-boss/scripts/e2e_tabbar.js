/**
 * E2E：老板端底部导航栏精简（只留 经营/菜品/设置）
 * 用法：node scripts/e2e_tabbar.js   （PHP 静态服务器 8090 由脚本自启自停）
 */
const { execFile, spawn } = require('child_process')
const fs = require('fs')
const path = require('path')

const PORT = 8090
const APP = `http://127.0.0.1:${PORT}/index.html`
const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'
const PROFILE = path.join(process.env.TEMP || 'C:/Users/40776/AppData/Local/Temp', 'edge_tabbar_' + Date.now())
const SHOT = path.join(__dirname, '../dist/shots')
const sleep = ms => new Promise(r => setTimeout(r, ms))
let passed = 0, failed = 0
const ok = (name, cond) => { cond ? passed++ : failed++; console.log((cond ? '  ✓ ' : '  ✗ ') + name) }

async function main() {
  fs.mkdirSync(SHOT, { recursive: true })
  const srv = spawn('C:/php83/php.exe', ['-S', `127.0.0.1:${PORT}`, '-t', 'dist/build/h5'], { stdio: 'ignore' })
  const edge = execFile(EDGE, [
    '--headless=new', '--remote-debugging-port=9367',
    `--user-data-dir=${PROFILE}`, '--no-first-run', '--no-proxy-server',
    '--disable-features=BlockInsecurePrivateNetworkRequests',
    '--window-size=420,900', 'about:blank'
  ])
  let cmd = null, close = null
  const connect = async (match, tries = 30) => {
    let wsUrl = ''
    for (let i = 0; i < tries; i++) {
      try {
        const list = await (await fetch('http://127.0.0.1:9367/json/list')).json()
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
    const r = await cmd('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true })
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
      const setter = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set
      setter.call(el, '')
      el.dispatchEvent(new Event('input', { bubbles: true }))
      await new Promise(r => setTimeout(r, 120))
      el.value = ''; setter.call(el, '${val}')
      el.dispatchEvent(new Event('input', { bubbles: true }))
      el.dispatchEvent(new Event('change', { bubbles: true }))
    })()`)
    await sleep(250)
  }

  try {
    // ---------- 登录 ----------
    await connect()
    await cmd('Page.navigate', { url: APP })
    await sleep(4500)
    await typeInto(0, '13600005510')
    await typeInto(1, '123456')
    await evaluate(`(() => { var b=document.querySelectorAll('.uni-btn,.btn,uni-button'); if(b.length) b[b.length-1].click() })()`)
    await sleep(3500)
    ok('登录成功', /dashboard/.test(await hash()))
    await sleep(1200)

    // ---------- 底部导航栏 ----------
    const tabs = JSON.parse(await evaluate(`(function(){
      var els = document.querySelectorAll('uni-tabbar .uni-tabbar__label')
      var out = []
      Array.prototype.forEach.call(els, function(e){ out.push(e.innerText.trim()) })
      return JSON.stringify(out)
    })()`))
    console.log('[tabbar]', JSON.stringify(tabs))
    ok('导航栏共 3 项', tabs.length === 3)
    ok('包含 经营', tabs.indexOf('经营') >= 0)
    ok('包含 菜品', tabs.indexOf('菜品') >= 0)
    ok('包含 设置', tabs.indexOf('设置') >= 0)
    ok('已去掉 订单', tabs.indexOf('订单') < 0)
    ok('已去掉 报表', tabs.indexOf('报表') < 0)
    await shot('80-tabbar-3.png')

    // ---------- 订单/报表页仍可从经营页入口进入 ----------
    const entry = await evaluate(`(function(){
      var els = Array.prototype.slice.call(document.querySelectorAll('.q-item'))
      var found = []
      Array.prototype.forEach.call(els, function(e){
        var t = (e.innerText || '').replace(/\\s+/g, '')
        if ((t === '订单' || t === '对账报表') && found.indexOf(t) < 0) found.push(t)
      })
      return JSON.stringify(found)
    })()`)
    console.log('[经营页入口]', entry)
    ok('经营页保留 订单/对账报表 入口', JSON.parse(entry).length === 2)

    // 点击报表入口仍可进入报表页（switchTab 已改 navigateTo）
    const clicked = await evaluate(`(function(){
      var els = Array.prototype.slice.call(document.querySelectorAll('.q-item'))
      for (var i=0;i<els.length;i++) {
        if ((els[i].innerText||'').replace(/\\s+/g,'') === '对账报表') { els[i].click(); return true }
      }
      return false
    })()`)
    await sleep(2500)
    if (clicked) {
      ok('对账报表页仍可进入', /recon/.test(await hash()))
      await shot('81-recon-via-entry.png')
    } else {
      console.log('  - 未找到报表入口，跳过')
    }
  } catch (e) {
    failed++
    console.error('E2E 异常:', e.message)
    try { await shot('99-tabbar-error.png') } catch (e2) {}
  } finally {
    try { close && close() } catch (e) {}
    try { edge.kill() } catch (e) {}
    try { srv.kill() } catch (e) {}
  }
  console.log(`\n结果: ${passed} 通过, ${failed} 失败`)
  process.exit(failed ? 1 : 0)
}
main()
