/**
 * 老板助手 H5 端到端验证：扫码点餐设置 + 桌台二维码
 * 前置：8081 后端（脚本自启自停 8086 静态服务器）
 * 用法：node scripts/e2e_dine.js
 */
const { spawn, execFile } = require('child_process')
const fs = require('fs')

const PORT = 8086
const APP = `http://127.0.0.1:${PORT}/index.html`
const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'
const PROFILE = 'C:/Users/40776/AppData/Local/Temp/edge_boss_e2e_dine'
const ROOT = 'D:/htdocs/Trae-AI/CashRegisterSys/uniapp-boss/dist/build/h5'
const SHOTS = 'D:/htdocs/Trae-AI/CashRegisterSys/uniapp-boss/dist/shots'
const CDP_PORT = 9337

const sleep = ms => new Promise(r => setTimeout(r, ms))

async function main() {
  fs.mkdirSync(SHOTS, { recursive: true })
  fs.rmSync(PROFILE, { recursive: true, force: true })

  const srv = spawn('C:/php83/php.exe', ['-S', `127.0.0.1:${PORT}`, '-t', ROOT], { stdio: 'ignore' })
  const edge = execFile(EDGE, [
    '--headless=new', `--remote-debugging-port=${CDP_PORT}`,
    `--user-data-dir=${PROFILE}`, '--no-first-run', '--no-proxy-server',
    '--window-size=390,844', '--disable-features=Translate',
    '--disable-features=BlockInsecurePrivateNetworkRequests', 'about:blank'
  ])

  try {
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
    await new Promise((res, rej) => { ws.onopen = res; ws.onerror = rej })

    const pending = new Map()
    let msgId = 0
    ws.addEventListener('message', (ev) => {
      const m = JSON.parse(ev.data)
      if (m.id && pending.has(m.id)) {
        const { resolve, reject } = pending.get(m.id)
        pending.delete(m.id)
        m.error ? reject(new Error(m.error.message)) : resolve(m.result)
      }
    })
    const cmd = (method, params = {}) => new Promise((resolve, reject) => {
      const id = ++msgId
      pending.set(id, { resolve, reject })
      ws.send(JSON.stringify({ id, method, params }))
    })

    await cmd('Page.enable')
    await cmd('Runtime.enable')
    await cmd('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 2, mobile: true })

    const evaluate = async (expr) => {
      const r = await cmd('Runtime.evaluate', { expression: expr, returnByValue: true, awaitPromise: true })
      if (r.exceptionDetails) {
        const d = r.exceptionDetails
        throw new Error('page error: ' + ((d.exception && d.exception.description) || d.text))
      }
      return r.result && r.result.value
    }
    const shot = async (name) => {
      const r = await cmd('Page.captureScreenshot', { format: 'png' })
      fs.writeFileSync(`${SHOTS}/${name}.png`, Buffer.from(r.data, 'base64'))
      console.log('[shot]', name)
    }
    const nav = async (hash, wait = 3000) => {
      await cmd('Page.navigate', { url: APP + '?v=' + Date.now() + '#' + hash })
      await sleep(wait)
    }
    const typeInto = async (idx, text) => {
      await evaluate(`(() => {
        const els = document.querySelectorAll('.uni-input-input')
        if (els.length < ${idx + 1}) throw new Error('inputs<' + (${idx + 1}))
        const el = els[${idx}]
        const proto = Object.getPrototypeOf(el)
        const setter = Object.getOwnPropertyDescriptor(proto, 'value').set
        setter.call(el, '')
        el.dispatchEvent(new Event('input', { bubbles: true }))
        el.dispatchEvent(new Event('change', { bubbles: true }))
        window.__t = el
      })()`)
      await sleep(60)
      await evaluate(`(() => {
        const el = window.__t
        const proto = Object.getPrototypeOf(el)
        const setter = Object.getOwnPropertyDescriptor(proto, 'value').set
        setter.call(el, '${text}')
        el.dispatchEvent(new Event('input', { bubbles: true }))
        el.dispatchEvent(new Event('change', { bubbles: true }))
      })()`)
      await sleep(120)
    }

    // 1. 登录
    await nav('/pages/common/login/login', 3200)
    await typeInto(0, '13600005510')
    await typeInto(1, '123456')
    await evaluate(`(() => {
      const b = document.querySelector('.btn') || document.querySelectorAll('.btn')[0]
      if (b) b.click()
      else {
        const btns = Array.prototype.slice.call(document.querySelectorAll('uni-button'))
        if (btns.length) btns[btns.length - 1].click()
      }
    })()`)
    await sleep(3200)
    console.log('[after login]', await evaluate('location.hash'))

    // 2. 设置页入口
    await nav('/pages/boss/settings/settings', 2400)
    console.log('[设置入口]', await evaluate(`(() => {
      const cells = Array.prototype.slice.call(document.querySelectorAll('.cell-name'))
      return JSON.stringify(cells.map(c => c.innerText.trim()))
    })()`))

    // 3. 扫码点餐设置页
    await nav('/pages/boss/dine-setting/dine-setting', 3000)
    console.log('[dine 概要]', await evaluate(`(() => {
      const modes = Array.prototype.slice.call(document.querySelectorAll('.mode-name')).map(e => e.innerText.trim())
      const cbs = document.querySelectorAll('.cb').length
      const cbOn = document.querySelectorAll('.cb.on').length
      const radios = document.querySelectorAll('.radio').length
      const switches = document.querySelectorAll('uni-switch').length
      return JSON.stringify({ modes, checkboxOn: cbOn + '/' + cbs, radios, switches })
    })()`))
    await shot('40-dine-setting')

    // 4. 勾「外带」+ 切「先吃后付」+ 开「必填就餐人数」+ 填点餐地址 → 保存
    await evaluate(`(() => {
      const rows = Array.prototype.slice.call(document.querySelectorAll('.mode-row'))
      const takeout = rows.find(r => r.innerText.indexOf('外带') >= 0)
      if (takeout) takeout.click()
    })()`)
    await sleep(300)
    await evaluate(`(() => {
      const rows = Array.prototype.slice.call(document.querySelectorAll('.mode-row'))
      const postpay = rows.find(r => r.innerText.indexOf('先吃后付') >= 0)
      if (postpay) postpay.click()
    })()`)
    await sleep(300)
    await evaluate(`(() => {
      const rules = Array.prototype.slice.call(document.querySelectorAll('.rule'))
      const hit = rules.find(r => r.innerText.indexOf('必填就餐人数') >= 0)
      if (hit) {
        const sw = hit.querySelector('uni-switch')
        if (sw) sw.click()
      }
    })()`)
    await sleep(400)
    await typeInto(0, 'http://192.168.1.10:8087')
    await evaluate(`(() => { const s = document.querySelector('.save-btn'); if (s) s.click() })()`)
    await sleep(1800)
    await shot('41-dine-saved')

    // 落库校验
    console.log('[设置落库]', await evaluate(`(async () => {
      const token = JSON.parse(localStorage.getItem('lsf_token') || '{}').value || ''
      const r = await fetch('http://127.0.0.1:8081/index.php?r=tblgoods/boss-dine-setting', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + token },
        body: '{}'
      })
      const j = await r.json()
      return JSON.stringify(j.data)
    })()`))

    // 5. 桌台二维码页
    await evaluate(`(() => { const e = document.querySelector('.qr-entry'); if (e) e.click() })()`)
    await sleep(3000)
    console.log('[qr 概要]', await evaluate(`(() => {
      const chips = Array.prototype.slice.call(document.querySelectorAll('.tchip')).map(e => e.innerText.trim())
      const img = document.querySelector('.pv-img')
      const areas = Array.prototype.slice.call(document.querySelectorAll('.ar-name')).map(e => e.innerText.trim())
      const name = (document.querySelector('.pv-name') || {}).innerText || ''
      return JSON.stringify({ chipCount: chips.length, chips: chips.slice(0, 6), qrLoaded: !!img && (img.src || '').indexOf('data:image') === 0, areas, name })
    })()`))
    await shot('42-table-qr')

    // 6. 切换桌台 A02 预览
    await evaluate(`(() => {
      const chips = Array.prototype.slice.call(document.querySelectorAll('.tchip'))
      const c = chips.find(x => x.innerText.trim() === 'A02')
      if (c) c.click()
    })()`)
    await sleep(1200)
    console.log('[切桌]', await evaluate(`(document.querySelector('.pv-name') || {}).innerText`))
    await shot('43-table-qr-a02')

    // 7. 取消一个区域勾选 + 打开批量下载确认按钮状态
    await evaluate(`(() => {
      const rows = Array.prototype.slice.call(document.querySelectorAll('.area-row'))
      const hit = rows.find(r => r.innerText.indexOf('包间') >= 0)
      if (hit) hit.click()
    })()`)
    await sleep(400)
    await shot('44-table-qr-areas')

    ws.close()
  } finally {
    try { edge.kill() } catch (e) {}
    try { srv.kill() } catch (e) {}
    await sleep(400)
  }
  console.log('E2E DONE')
  process.exit(0)
}

main().catch(e => { console.error('E2E FAIL:', e.message); process.exit(1) })
