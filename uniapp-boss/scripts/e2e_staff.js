/**
 * 老板助手 H5 端到端验证：员工管理 + 角色权限
 * 前置：8086 静态服务器伺服 dist/build/h5 + 8081 后端（脚本自启自停静态服务器）
 * 用法：node scripts/e2e_staff.js
 */
const { spawn, execFile } = require('child_process')
const fs = require('fs')
const http = require('http')

const PORT = 8086
const APP = `http://127.0.0.1:${PORT}/index.html`
const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'
const PROFILE = 'C:/Users/40776/AppData/Local/Temp/edge_boss_e2e_staff'
const ROOT = 'D:/htdocs/Trae-AI/CashRegisterSys/uniapp-boss/dist/build/h5'
const SHOTS = 'D:/htdocs/Trae-AI/CashRegisterSys/uniapp-boss/dist/shots'
const CDP_PORT = 9336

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
    // 等 CDP 就绪，连 page target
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

    // 1. 登录（老板）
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

    // 2. 设置页 → 员工管理入口
    await nav('/pages/boss/settings/settings', 2400)
    const hasStaffEntry = await evaluate(`(() => {
      const cells = Array.prototype.slice.call(document.querySelectorAll('.cell-name'))
      return JSON.stringify({ found: cells.some(c => c.innerText.trim() === '员工管理'), names: cells.map(c => c.innerText.trim()) })
    })()`)
    console.log('[settings 入口]', hasStaffEntry)
    await shot('30-settings')

    // 3. 员工账号页
    await nav('/pages/boss/staff/staff', 3000)
    console.log('[staff 概要]', await evaluate(`(() => {
      const t = (s) => { const e = document.querySelector(s); return e ? e.innerText.trim() : null }
      const nums = Array.prototype.slice.call(document.querySelectorAll('.stat-num')).map(e => e.innerText.trim())
      const chips = Array.prototype.slice.call(document.querySelectorAll('.chips .chip')).map(e => e.innerText.trim())
      const rows = Array.prototype.slice.call(document.querySelectorAll('.row')).map(r => r.innerText.replace(/\\s+/g, ' ').trim())
      const lms = Array.prototype.slice.call(document.querySelectorAll('.lm-name')).map(e => e.innerText.trim())
      return JSON.stringify({ stats: nums, chips, rowCount: rows.length, rows: rows.slice(0, 6), loginWays: lms })
    })()`))
    await shot('31-staff')

    // 4. 角色筛选：收银员
    await evaluate(`(() => {
      const chips = Array.prototype.slice.call(document.querySelectorAll('.chips .chip'))
      const c = chips.find(x => x.innerText.trim() === '收银员')
      if (c) c.click()
    })()`)
    await sleep(500)
    console.log('[筛选收银员]', await evaluate(`document.querySelectorAll('.row').length + ' 行'`))
    await shot('32-staff-filter')

    // 5. 新增员工弹窗
    await evaluate(`(() => {
      const nb = document.querySelectorAll('.nb-btn')
      if (nb.length) nb[nb.length - 1].click()
    })()`)
    await sleep(600)
    await shot('33-staff-add-dialog')
    await typeInto(0, '端到端测试员')
    await typeInto(1, '13655554444')
    await typeInto(2, '123456')
    await evaluate(`(() => { const b = document.querySelector('.dbtn.main'); if (b) b.click() })()`)
    await sleep(2200)
    console.log('[新增后]', await evaluate(`(() => {
      const rows = Array.prototype.slice.call(document.querySelectorAll('.row')).map(r => r.innerText.replace(/\\s+/g, ' ').trim())
      return JSON.stringify({ dialogOpen: !!document.querySelector('.dlg'), rows: rows.slice(0, 8) })
    })()`))
    await shot('34-staff-added')

    // 6. 行操作 → 编辑
    await evaluate(`(() => {
      const rows = Array.prototype.slice.call(document.querySelectorAll('.row'))
      const hit = rows.find(r => r.innerText.indexOf('端到端测试员') >= 0)
      if (hit) hit.click()
    })()`)
    await sleep(900)
    await shot('35-staff-actionsheet')
    // 关闭 actionSheet（点遮罩/取消）
    await evaluate(`(() => {
      const cancel = document.querySelector('.uni-actionsheet-cancel')
      if (cancel) cancel.click()
    })()`)
    await sleep(500)

    // 7. 角色权限页（默认第一个角色）
    await nav('/pages/boss/staff-perm/staff-perm', 3000)
    console.log('[perm 概要]', await evaluate(`(() => {
      const chips = Array.prototype.slice.call(document.querySelectorAll('.chips .chip')).map(e => e.innerText.trim())
      const count = (document.querySelector('.count') || {}).innerText || ''
      const cb = document.querySelectorAll('.cb').length
      const cbOn = document.querySelectorAll('.cb.on').length
      return JSON.stringify({ chips, count, checkboxes: cb, checked: cbOn })
    })()`))
    await shot('36-perm')

    // 8. 切到收银员，勾选两项再保存
    await evaluate(`(() => {
      const chips = Array.prototype.slice.call(document.querySelectorAll('.chips .chip'))
      const c = chips.find(x => x.innerText.trim() === '收银员')
      if (c) c.click()
    })()`)
    await sleep(500)
    // 勾上「查看营业额与报表」「查看交班记录」
    await evaluate(`(() => {
      const rows = Array.prototype.slice.call(document.querySelectorAll('.p-row'))
      const hit = rows.filter(r => /查看营业额与报表|查看交班记录/.test(r.innerText))
      hit.forEach(r => {
        const cb = r.querySelector('.cb')
        if (cb && !cb.classList.contains('on')) cb.parentNode.click ? r.click() : null
      })
    })()`)
    await sleep(400)
    console.log('[勾选后]', await evaluate(`document.querySelector('.count').innerText`))
    await shot('37-perm-checked')
    await evaluate(`(() => {
      const s = document.querySelector('.save-btn')
      if (s) s.click()
    })()`)
    await sleep(1800)
    await shot('38-perm-saved')

    // 9. 验证落库（收银员 view_report/view_shift 应为 1）
    console.log('[落库校验]', await evaluate(`(async () => {
      const token = JSON.parse(localStorage.getItem('lsf_token') || '{}').value || ''
      const r = await fetch('http://127.0.0.1:8081/index.php?r=tblgoods/boss-role-perm', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Authorization': 'Bearer ' + token },
        body: '{}'
      })
      const j = await r.json()
      const row = (j.data.roles || []).find(x => x.name === '收银员')
      return JSON.stringify({ view_report: row.permissions.view_report, view_shift: row.permissions.view_shift, checked: row.checked })
    })()`))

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
