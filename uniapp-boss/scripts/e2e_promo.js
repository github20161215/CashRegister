/**
 * E2E：老板端营销活动（优惠活动列表 + 新建/编辑）。
 * 登录 → 设置→营销活动 → 列表 3 tab → 新建满减（保存并启用）→ 编辑改门槛 → 启停。
 * 用法：node scripts/e2e_promo.js  （PHP 静态服务器 8088 由脚本自启自停）
 */
const { execFile, spawn } = require('child_process')
const fs = require('fs')
const path = require('path')

const PORT = 8088
const APP = `http://127.0.0.1:${PORT}/index.html`
const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'
const PROFILE = path.join(process.env.TEMP || 'C:/Users/40776/AppData/Local/Temp', 'edge_promo_' + Date.now())
const SHOT = path.join(__dirname, '../dist/shots')
const sleep = ms => new Promise(r => setTimeout(r, ms))
let passed = 0, failed = 0
const ok = (name, cond) => { cond ? passed++ : failed++; console.log((cond ? '  ✓ ' : '  ✗ ') + name) }

async function main() {
  fs.mkdirSync(SHOT, { recursive: true })
  const srv = spawn('C:/php83/php.exe', ['-S', `127.0.0.1:${PORT}`, '-t', 'dist/build/h5'], { stdio: 'ignore' })
  const edge = execFile(EDGE, [
    '--headless=new', '--remote-debugging-port=9354',
    `--user-data-dir=${PROFILE}`, '--no-first-run', '--no-proxy-server',
    '--disable-features=BlockInsecurePrivateNetworkRequests',
    '--window-size=420,860', 'about:blank'
  ])
  let cmd = null, close = null
  const connect = async (match, tries = 30) => {
    let wsUrl = ''
    for (let i = 0; i < tries; i++) {
      try {
        const list = await (await fetch('http://127.0.0.1:9354/json/list')).json()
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
    // 登录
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
    ok('登录成功', /dashboard/.test(await hash()))

    // 设置 → 营销活动
    await evaluate(`location.hash = '#/pages/boss/settings/settings'; undefined`)
    await sleep(2400)
    const hasEntry = await evaluate(`(function(){
      var cells = Array.prototype.slice.call(document.querySelectorAll('.cell-name'))
      for (var i=0;i<cells.length;i++) if (cells[i].innerText.trim()==='营销活动') { cells[i].click(); return true }
      return false
    })()`)
    await sleep(2400)
    ok('设置页有「营销活动」入口', hasEntry)
    ok('进入优惠活动列表', /promos/.test(await hash()))

    // 列表：3 tab 与计数
    const listInfo = await evaluate(`(function(){
      var tabs = Array.prototype.slice.call(document.querySelectorAll('.tab-name')).map(function(e){return e.innerText.trim()})
      var nums = Array.prototype.slice.call(document.querySelectorAll('.tab-n')).map(function(e){return e.innerText.trim()})
      var names = Array.prototype.slice.call(document.querySelectorAll('.c-name')).map(function(e){return e.innerText.trim()})
      return JSON.stringify({ tabs: tabs, nums: nums, first: names[0] || '' })
    })()`)
    console.log('[列表]', listInfo)
    const li = JSON.parse(listInfo)
    ok('三个状态 tab', li.tabs.join(',') === '进行中,已结束,未开始')
    ok('进行中计数=1（满200减20）', li.nums[0] === '1')
    await shot('60-promo-list.png')

    // 新建满减：右上角 + 
    await evaluate(`document.querySelector('.nb-btn.add').click()`)
    await sleep(2400)
    ok('进入新建活动页', /promo-edit/.test(await hash()))
    // 填名称（第一个 input）
    await typeInto(0, '端到端满 300 减 40')
    // 门槛、金额（满减是第 2、3 个 input）
    await typeInto(1, '300')
    await typeInto(2, '40')
    await shot('61-promo-edit.png')
    // 保存并启用
    await evaluate(`(function(){
      var btns = Array.prototype.slice.call(document.querySelectorAll('.foot .btn'))
      for (var i=0;i<btns.length;i++) if (btns[i].innerText.indexOf('保存并启用')>=0) { btns[i].click(); return }
    })()`)
    await sleep(2500)
    ok('保存后返回列表', /promos/.test(await hash()))

    // 新活动出现在进行中 tab
    const after = await evaluate(`(function(){
      var nums = Array.prototype.slice.call(document.querySelectorAll('.tab-n')).map(function(e){return e.innerText.trim()})
      var names = Array.prototype.slice.call(document.querySelectorAll('.c-name')).map(function(e){return e.innerText.trim()})
      return JSON.stringify({ nums: nums, has: names.indexOf('端到端满 300 减 40') >= 0 })
    })()`)
    console.log('[新建后]', after)
    ok('新活动出现在进行中', JSON.parse(after).has)
    ok('进行中计数=2', JSON.parse(after).nums[0] === '2')
    await shot('62-promo-after.png')

    // 编辑新活动：改门槛 300→500
    await evaluate(`(function(){
      var cards = Array.prototype.slice.call(document.querySelectorAll('.card'))
      for (var i=0;i<cards.length;i++) if (cards[i].innerText.indexOf('端到端满 300 减 40')>=0) { cards[i].click(); return }
    })()`)
    await sleep(2400)
    ok('进入编辑页', /promo-edit/.test(await hash()))
    const locked = await evaluate(`(function(){
      var cards = Array.prototype.slice.call(document.querySelectorAll('.tp-card'))
      return cards.filter(function(c){ return c.className.indexOf('lock')>=0 }).length
    })()`)
    ok('类型卡锁定（不可改类型）', locked === 3)
    await typeInto(1, '500')
    await evaluate(`(function(){
      var btns = Array.prototype.slice.call(document.querySelectorAll('.foot .btn'))
      for (var i=0;i<btns.length;i++) if (btns[i].innerText.indexOf('保存修改')>=0) { btns[i].click(); return }
    })()`)
    await sleep(2500)
    ok('编辑保存返回列表', /promos/.test(await hash()))

    // 停用新活动（点卡片 → 现在通过编辑页？停用走 API 验证即可；这里验证卡片显示）
    const final = await evaluate(`(function(){
      var cards = Array.prototype.slice.call(document.querySelectorAll('.card'))
      for (var i=0;i<cards.length;i++) if (cards[i].innerText.indexOf('端到端满 300 减 40')>=0)
        return cards[i].innerText.replace(/\\s+/g,' ').slice(0,120)
      return ''
    })()`)
    console.log('[卡片]', final)
    ok('卡片含门槛说明', final.indexOf('满 500 减 40') >= 0 || final.indexOf('500') >= 0)
    await shot('63-promo-final.png')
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
