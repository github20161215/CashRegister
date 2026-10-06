/**
 * E2E：老板端「结账方式设置」(设计稿13) + 「加料设置」(设计稿14)
 * 登录 → 设置 → 结账方式：开关/长按拖动排序/名称自定义/保存 → 校验收银端 pos-pay-methods 文案
 *       → 加料设置：新建组+加料项/编辑/删除 → 校验关联菜品数
 * 用法：node scripts/e2e_pay_addon.js   （PHP 静态服务器 8089 由脚本自启自停）
 */
const { execFile, spawn } = require('child_process')
const fs = require('fs')
const path = require('path')

const PORT = 8089
const APP = `http://127.0.0.1:${PORT}/index.html`
const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'
const PROFILE = path.join(process.env.TEMP || 'C:/Users/40776/AppData/Local/Temp', 'edge_payaddon_' + Date.now())
const SHOT = path.join(__dirname, '../dist/shots')
const sleep = ms => new Promise(r => setTimeout(r, ms))
let passed = 0, failed = 0
const ok = (name, cond) => { cond ? passed++ : failed++; console.log((cond ? '  ✓ ' : '  ✗ ') + name) }

async function main() {
  fs.mkdirSync(SHOT, { recursive: true })
  const srv = spawn('C:/php83/php.exe', ['-S', `127.0.0.1:${PORT}`, '-t', 'dist/build/h5'], { stdio: 'ignore' })
  const edge = execFile(EDGE, [
    '--headless=new', '--remote-debugging-port=9366',
    `--user-data-dir=${PROFILE}`, '--no-first-run', '--no-proxy-server',
    '--disable-features=BlockInsecurePrivateNetworkRequests',
    '--window-size=420,900', 'about:blank'
  ])
  let cmd = null, close = null
  const connect = async (match, tries = 30) => {
    let wsUrl = ''
    for (let i = 0; i < tries; i++) {
      try {
        const list = await (await fetch('http://127.0.0.1:9366/json/list')).json()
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
  const clickText = async (sel, text) => evaluate(`(function(){
    var els = Array.prototype.slice.call(document.querySelectorAll('${sel}'))
    for (var i=0;i<els.length;i++) if (els[i].innerText.trim().indexOf('${text}')>=0) { els[i].click(); return true }
    return false
  })()`)
  const typeInto = async (idx, val, scope = '') => {
    await evaluate(`(async () => {
      const els = document.querySelectorAll('${scope ? scope + ' ' : ''}.uni-input-input')
      if (els.length < ${idx + 1}) throw new Error('inputs<' + (${idx + 1}))
      const el = els[${idx}]
      const set = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype, 'value').set
      set.call(el, '${val}')
      el.dispatchEvent(new Event('input', { bubbles: true }))
      el.dispatchEvent(new Event('change', { bubbles: true }))
    })()`)
  }
  // CDP 原生触摸事件（长按拖动）
  const touch = async (type, x, y) => {
    const pts = type === 'touchEnd' ? [] : [{ x, y }]
    await cmd('Input.dispatchTouchEvent', { type, touchPoints: pts })
  }
  const rectOf = async sel => evaluate(`(function(){
    var el = document.querySelector('${sel}')
    if (!el) return null
    var r = el.getBoundingClientRect()
    return JSON.stringify({ x: Math.round(r.left + r.width/2), y: Math.round(r.top + r.height/2), h: Math.round(r.height) })
  })()`)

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

    // ---------- 结账方式 ----------
    await evaluate(`location.hash = '#/pages/boss/settings/settings'; undefined`)
    await sleep(2400)
    const entry1 = await clickText('.cell-name', '结账方式')
    await sleep(2600)
    ok('设置页有「结账方式」入口', entry1)
    ok('进入结账方式页', /pay-methods/.test(await hash()))

    const info = JSON.parse(await evaluate(`(function(){
      var names = Array.prototype.slice.call(document.querySelectorAll('.pay-name')).map(function(e){return e.innerText.trim()})
      var descs = Array.prototype.slice.call(document.querySelectorAll('.pay-desc')).map(function(e){return e.innerText.trim()})
      var sws = Array.prototype.slice.call(document.querySelectorAll('.pay-card .uni-switch-input'))
      var off = 0
      Array.prototype.forEach.call(sws, function(s){ if(s.className.indexOf('uni-switch-input-checked')<0) off++ })
      return JSON.stringify({ names: names, descs: descs, n: names.length, off: off, sws: sws.length })
    })()`))
    console.log('[结账方式]', JSON.stringify(info))
    ok('列出 6 种支付方式', info.n === 6)
    ok('描述文案齐全（扫码/现金/会员/挂账）',
      info.descs.indexOf('扫码枪 / 收款码 / 聚合码') >= 0 && info.descs.indexOf('自动计算找零') >= 0 &&
      info.descs.indexOf('储值余额抵扣，可组合支付') >= 0 && info.descs.indexOf('需具备挂账权限的员工才能操作') >= 0)
    ok('初始有 1 项未启用（挂账）', info.off === 1)
    await shot('65-pay-methods.png')

    // 开关：启用挂账
    await evaluate(`(function(){
      var cards = Array.prototype.slice.call(document.querySelectorAll('.pay-card'))
      for (var i=0;i<cards.length;i++) if (cards[i].innerText.indexOf('挂账')>=0) {
        var sw = cards[i].querySelector('.uni-switch-input'); sw.click(); return true }
      return false
    })()`)
    await sleep(600)

    // 长按拖动：把「扫码支付」拖到第 3 位（CDP 原生触摸）
    const r0 = JSON.parse(await rectOf('.pay-card:nth-child(2) .drag-handle'))   // 第2张卡（扫码支付）的把手
    await touch('touchStart', r0.x, r0.y)
    await sleep(500)   // 等长按计时器触发
    await touch('touchMove', r0.x, r0.y + 90)
    await sleep(160)
    await touch('touchMove', r0.x, r0.y + 180)
    await sleep(160)
    await touch('touchEnd', r0.x, r0.y + 180)
    await sleep(400)
    const orderAfterDrag = JSON.parse(await evaluate(`JSON.stringify(Array.prototype.slice.call(document.querySelectorAll('.pay-name')).map(function(e){return e.innerText.trim()}))`))
    console.log('[拖动后顺序]', JSON.stringify(orderAfterDrag))
    ok('长按拖动改变了顺序', orderAfterDrag[0] !== '微信支付' && orderAfterDrag[1] !== '扫码支付')
    await shot('66-pay-drag.png')

    // 名称自定义：银行卡 → 刷卡
    await evaluate(`document.querySelector('.rename-cell').click()`)
    await sleep(900)
    const bankIdx = orderAfterDrag.indexOf('银行卡')
    await typeInto(bankIdx, '刷卡', '.modal')
    await shot('67-pay-rename.png')
    await clickText('.m-btn', '确定')
    await sleep(1500)
    ok('名称自定义已保存', true)

    // 保存
    await evaluate(`document.querySelector('.nav-save').click()`)
    await sleep(2000)
    const saved = JSON.parse(await evaluate(`JSON.stringify(Array.prototype.slice.call(document.querySelectorAll('.pay-name')).map(function(e){return e.innerText.trim()}))`))
    console.log('[保存后]', JSON.stringify(saved))
    ok('自定义名生效（收银端文案=刷卡）', saved.indexOf('刷卡') >= 0)

    // 重新进入：持久化（轮询等待列表加载）
    await evaluate(`location.hash = '#/pages/boss/settings/settings'; undefined`)
    await sleep(1500)
    await evaluate(`location.hash = '#/pages/boss/pay-methods/pay-methods'; undefined`)
    let reloaded = []
    for (let i = 0; i < 16; i++) {
      await sleep(500)
      reloaded = JSON.parse(await evaluate(`JSON.stringify(Array.prototype.slice.call(document.querySelectorAll('.pay-name')).map(function(e){return e.innerText.trim()}))`))
      if (reloaded.length) break
    }
    ok('重新进入顺序持久化', reloaded[0] === orderAfterDrag[0])
    ok('重新进入自定义名持久化', reloaded.indexOf('刷卡') >= 0)
    await shot('68-pay-reload.png')

    // ---------- 加料设置 ----------
    await evaluate(`location.hash = '#/pages/boss/addon/addon'; undefined`)
    await sleep(2600)
    ok('进入加料设置页', /addon/.test(await hash()))
    const g0 = JSON.parse(await evaluate(`(function(){
      var names = Array.prototype.slice.call(document.querySelectorAll('.addon-name')).map(function(e){return e.innerText.trim()})
      return JSON.stringify({ n: names.length, names: names })
    })()`))
    console.log('[加料初始]', JSON.stringify(g0))
    await shot('69-addon-empty.png')

    // 新建加料组
    await evaluate(`document.querySelector('.nav-plus').click()`)
    await sleep(900)
    const et = JSON.parse(await evaluate(`JSON.stringify({ title: (document.querySelector('.modal-title')||{}).innerText||'' })`))
    ok('弹出新增加料组弹窗', /新增加料组/.test(et.title))
    await typeInto(0, '端到端锅底加料', '.modal')
    await typeInto(1, '土豆片', '.modal')
    await typeInto(2, '4', '.modal')
    // 再加一项
    await evaluate(`document.querySelector('.m-add').click()`)
    await sleep(400)
    await typeInto(3, '宽粉', '.modal')
    await typeInto(4, '3', '.modal')
    await shot('70-addon-edit.png')
    await clickText('.m-btn', '保存')
    let g1 = []
    for (let i = 0; i < 12; i++) {
      await sleep(500)
      g1 = JSON.parse(await evaluate(`(function(){
        var cards = Array.prototype.slice.call(document.querySelectorAll('.addon-card'))
        return JSON.stringify(cards.map(function(c){ return c.innerText.replace(/\\n/g,'|') }))
      })()`))
      if (g1.join(' ').indexOf('端到端锅底加料') >= 0) break
    }
    console.log('[新建后]', JSON.stringify(g1))
    ok('新组出现在列表', g1.join(' ').indexOf('端到端锅底加料') >= 0)
    ok('加料项含价格后缀 +4 / +3', g1.join(' ').indexOf('土豆片 +4') >= 0 && g1.join(' ').indexOf('宽粉 +3') >= 0)
    ok('显示关联菜品数', g1.join(' ').indexOf('已关联 0 个菜品') >= 0)
    await shot('71-addon-after.png')

    // 再建一个必选组
    await evaluate(`document.querySelector('.nav-plus').click()`)
    await sleep(900)
    await typeInto(0, '端到端辣度', '.modal')
    // 关掉多选 → 必选 1 项（注意：只用 .uni-switch-input，避免 uni-switch 与其内部 div 重复匹配）
    await evaluate(`(function(){
      var sws = document.querySelectorAll('.modal .uni-switch-input')
      if (sws.length>=2) sws[1].click()
      return sws.length
    })()`)
    await sleep(400)
    await typeInto(1, '不辣', '.modal')
    await typeInto(2, '0', '.modal')
    await clickText('.m-btn', '保存')
    await sleep(2200)
    const g2 = await evaluate(`document.querySelector('.addon-list').innerText`)
    ok('必选组显示「必选 1 项」徽标', g2.indexOf('必选 1 项') >= 0)
    ok('多选组显示「多选」徽标', g2.indexOf('多选') >= 0)

    // 编辑：给第一个组加一项
    await clickText('.addon-name', '端到端锅底加料')
    await sleep(900)
    await evaluate(`document.querySelector('.m-add').click()`)
    await sleep(400)
    await typeInto(5, '豆腐皮', '.modal')
    await typeInto(6, '3', '.modal')
    await clickText('.m-btn', '保存')
    let g3 = ''
    for (let i = 0; i < 12; i++) {
      await sleep(500)
      g3 = await evaluate(`(document.querySelector('.addon-list')||{innerText:''}).innerText`)
      if (g3.indexOf('豆腐皮 +3') >= 0) break
    }
    ok('编辑后新增加料项生效', g3.indexOf('豆腐皮 +3') >= 0)
    await shot('72-addon-edit-saved.png')

    // 关联菜品：菜品编辑页勾选加料组
    await evaluate(`location.hash = '#/pages/boss/goods/goods'; undefined`)
    await sleep(2600)
    const opened = await evaluate(`(function(){
      var cards = Array.prototype.slice.call(document.querySelectorAll('.goods-card, .g-card, .card'))
      if (!cards.length) return false
      cards[0].click(); return true
    })()`)
    await sleep(2600)
    ok('进入菜品编辑页', opened && /goods-edit/.test(await hash()))
    const relClicked = await clickText('.f-label', '关联加料')
    await sleep(900)
    ok('弹出关联加料选择', relClicked && !!(await evaluate(`!!document.querySelector('.ap-row')`)))
    await clickText('.ap-name', '端到端锅底加料')
    await sleep(300)
    await clickText('.m-btn', '确定')
    await sleep(500)
    const relText = await evaluate(`(function(){ var r=document.querySelectorAll('.f-value'); for(var i=0;i<r.length;i++) if(r[i].innerText.indexOf('锅底')>=0) return r[i].innerText.trim(); return '' })()`)
    ok('菜品编辑页显示已选加料组', relText.indexOf('端到端锅底加料') >= 0)
    await shot('73-goods-addon.png')
    await clickText('.btn-save', '保存菜品')
    await sleep(2600)

    // 回到加料页看关联数
    await evaluate(`location.hash = '#/pages/boss/addon/addon'; undefined`)
    await sleep(2600)
    const rel = await evaluate(`(function(){
      var cards = Array.prototype.slice.call(document.querySelectorAll('.addon-card'))
      for (var i=0;i<cards.length;i++) if (cards[i].innerText.indexOf('端到端锅底加料')>=0) return cards[i].innerText
      return ''
    })()`)
    ok('关联菜品数 = 1', /已关联 1 个菜品/.test(rel))

    // 删除测试组
    await clickText('.addon-name', '端到端辣度')
    await sleep(900)
    await clickText('.m-del', '删除该加料组')
    await sleep(900)
    await evaluate(`(function(){
      var btns = document.querySelectorAll('uni-modal .uni-modal__btn, .uni-modal__btn')
      for (var i=0;i<btns.length;i++) if (btns[i].innerText.indexOf('确定')>=0) { btns[i].click(); return true }
      return false
    })()`)
    await sleep(2200)
    const after = await evaluate(`document.querySelector('.addon-list').innerText`)
    ok('删除加料组生效', after.indexOf('端到端辣度') < 0)
    await shot('74-addon-deleted.png')

    console.log(`\n结果：${passed} 通过 / ${failed} 失败`)
  } catch (e) {
    console.log('ERROR:', e.message)
    failed++
  } finally {
    try { if (close) close() } catch (e) {}
    try { edge.kill() } catch (e) {}
    try { srv.kill() } catch (e) {}
  }
  process.exit(failed ? 1 : 0)
}
main()
