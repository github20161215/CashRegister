/**
 * 点餐 H5 菜品图端到端验证（验证"收银台上传的图，顾客手机能看到"）
 *
 * 前置：后端 8081 已启动（start-backend.bat），库里至少有一个带图的菜品。
 * 用法：node scripts/e2e_img.js
 *
 * 做法：PHP 起静态服务器托管 dist/build/h5(:8086) → headless Edge 打开
 *      「点餐菜单」页 → 检查 .dimg 的 background-image 是不是绝对地址、
 *      且真的能加载出来（naturalWidth > 0）。
 */
const { spawn, execFile } = require('child_process')
const fs = require('fs')
const http = require('http')
const path = require('path')

const ROOT = path.resolve(__dirname, '..')
const H5_DIR = path.join(ROOT, 'dist', 'build', 'h5')
const APP = 'http://127.0.0.1:8086/index.html#/pages/h5/menu/menu?shopCode=SH-1027&tableId=38'
const EDGE = 'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'
const PHP = 'C:/php83/php.exe'
const PROFILE = 'C:/Users/40776/AppData/Local/Temp/edge_h5_img_e2e'
const SHOTS = path.join(ROOT, 'dist', 'shots')
const CDP_PORT = 9344

const sleep = ms => new Promise(r => setTimeout(r, ms))

function send(ws, payload) {
  return new Promise((resolve, reject) => {
    const id = payload.id
    const onMsg = (buf) => {
      const msg = JSON.parse(buf.toString())
      if (msg.id === id) { ws.off('message', onMsg); msg.error ? reject(new Error(msg.error.message)) : resolve(msg.result) }
    }
    ws.on('message', onMsg)
    ws.send(JSON.stringify(payload))
  })
}

async function main() {
  fs.mkdirSync(SHOTS, { recursive: true })
  fs.rmSync(PROFILE, { recursive: true, force: true })

  // 1) 静态服务器
  const staticSrv = spawn(PHP, ['-S', '127.0.0.1:8086', '-t', H5_DIR], { stdio: 'ignore' })
  // 2) headless Edge
  const edge = execFile(EDGE, [
    '--headless=new', `--remote-debugging-port=${CDP_PORT}`,
    `--user-data-dir=${PROFILE}`, '--no-first-run', '--no-proxy-server',
    // 测试环境放开跨域/私网访问限制：静态站(8086) 要真连后端(8081) 才有意义
    '--disable-web-security',
    '--disable-features=BlockInsecurePrivateNetworkRequests,PrivateNetworkAccessRestrictions,PrivateNetworkAccessRespectAllowlist',
    '--window-size=390,844', '--disable-features=Translate', 'about:blank'
  ])

  let ws = null
  try {
    // 等 CDP 就绪（必须取 page target）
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
    ws = new WebSocket(wsUrl)
    await new Promise((r, j) => { ws.onopen = r; ws.onerror = j })

    const pending = new Map()
    let msgId = 0
    ws.onmessage = (e) => {
      const m = JSON.parse(e.data)
      if (m.id && pending.has(m.id)) {
        const { resolve, reject } = pending.get(m.id)
        pending.delete(m.id)
        m.error ? reject(new Error(m.error.message)) : resolve(m.result)
      }
    }
    ws.send = ws.send.bind(ws)
    const cmd = (method, params = {}) => new Promise((resolve, reject) => {
      const id = ++msgId
      pending.set(id, { resolve, reject })
      ws.send(JSON.stringify({ id, method, params }))
    })

    await cmd('Page.enable')
    await cmd('Runtime.enable')
    await cmd('Network.enable')
    const logs = []
    const failed = []
    const reqUrl = new Map()
    ws.addEventListener('message', (buf) => {
      const m = JSON.parse(buf.data.toString())
      if (m.method === 'Runtime.consoleAPICalled') {
        const a = (m.params.args || []).map(x => x.value !== undefined ? JSON.stringify(x.value) : (x.description || '')).join(' ')
        logs.push(`[${m.params.type}] ${a}`)
      } else if (m.method === 'Runtime.exceptionThrown') {
        logs.push('[exception] ' + ((m.params.exceptionDetails.exception && m.params.exceptionDetails.exception.description) || m.params.exceptionDetails.text))
      } else if (m.method === 'Network.requestWillBeSent') {
        reqUrl.set(m.params.requestId, m.params.request.url)
      } else if (m.method === 'Network.responseReceived') {
        const s = m.params.response.status
        if (s >= 400) failed.push(s + ' ' + m.params.response.url)
      } else if (m.method === 'Network.loadingFailed') {
        failed.push('ERR ' + (m.params.errorText || '') + ' ' + (m.params.type || '') + ' ← ' + (reqUrl.get(m.params.requestId) || '?'))
      }
    })
    await cmd('Page.navigate', { url: APP })

    // 轮询等 .dimg 出现（最多 20s）
    let info = { count: 0, urls: [] }
    for (let i = 0; i < 20; i++) {
      await sleep(1000)
      const r = await cmd('Runtime.evaluate', {
        expression: `(function(){
          var els = Array.prototype.slice.call(document.querySelectorAll('.dimg'));
          var out = [];
          els.forEach(function(el){
            var bg = getComputedStyle(el).backgroundImage || '';
            out.push(bg.replace(/^url\\("?/, '').replace(/"?\\)$/, ''));
          });
          return JSON.stringify({ count: els.length, urls: out });
        })()`,
        returnByValue: true
      })
      info = JSON.parse(r.result.value)
      if (info.count > 0) break
    }

    const loc = await cmd('Runtime.evaluate', { expression: 'location.href', returnByValue: true })
    console.log('当前地址:', loc.result.value)
    console.log('body 截断:', (await cmd('Runtime.evaluate', { expression: 'document.body.innerText.slice(0,200)', returnByValue: true })).result.value)
    console.log('html 截断:', (await cmd('Runtime.evaluate', { expression: 'document.body.innerHTML.replace(/\\s+/g," ").slice(0,400)', returnByValue: true })).result.value)
    console.log('uni-page 数量:', (await cmd('Runtime.evaluate', { expression: 'document.querySelectorAll("uni-page").length', returnByValue: true })).result.value)
    if (failed.length) console.log('—— 失败请求 ——\n' + failed.slice(0, 15).join('\n'))
    if (logs.length) console.log('—— 控制台 ——\n' + logs.slice(-12).join('\n'))

    console.log('菜单缩略图数量:', info.count)
    info.urls.slice(0, 5).forEach(u => console.log('  background-image:', u))

    // 逐个真实加载校验
    const abs = info.urls.filter(u => /^https?:/.test(u))
    if (!abs.length) {
      console.log('\n[结论] 页面上没有出现绝对地址的菜品图（可能该店菜品都没图）')
    } else {
      const check = `(function(){
        var urls = ${JSON.stringify(abs.slice(0, 5))};
        return Promise.all(urls.map(function(u){
          return new Promise(function(res){
            var im = new Image();
            im.onload = function(){ res({ url:u, ok:true, w:im.naturalWidth, h:im.naturalHeight }); };
            im.onerror = function(){ res({ url:u, ok:false }); };
            im.src = u;
          });
        })).then(function(a){ return JSON.stringify(a); });
      })()`
      const r2 = await cmd('Runtime.evaluate', { expression: check, awaitPromise: true, returnByValue: true })
      const res = JSON.parse(r2.result.value)
      let allOk = true
      res.forEach(x => {
        if (!x.ok) allOk = false
        console.log(`  ${x.ok ? 'OK ' : 'FAIL'} ${x.url} ${x.ok ? x.w + 'x' + x.h : ''}`)
      })
      console.log('\n[结论]', allOk ? '✔ 菜品图在点餐 H5 上全部正常加载' : '✘ 有图片加载失败')
    }

    const shot = await cmd('Page.captureScreenshot', { format: 'png' })
    fs.writeFileSync(path.join(SHOTS, 'h5-menu-image.png'), Buffer.from(shot.data, 'base64'))
    console.log('截图 → dist/shots/h5-menu-image.png')
  } finally {
    try { ws && ws.close() } catch (e) {}
    try { edge.kill() } catch (e) {}
    try { staticSrv.kill() } catch (e) {}
    await sleep(600)
  }
}

main().catch(e => { console.error('E2E 失败：', e.message); process.exit(1) })
