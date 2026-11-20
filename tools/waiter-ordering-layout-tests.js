#!/usr/bin/env node
'use strict'

/**
 * 点餐宝「已点菜品」右侧面板布局回归（headless Chrome）。
 *
 * 直接使用 ordering.vue 的真实 <style scoped> CSS，在 H5 结构等价物中渲染
 * 1/8/20/50 个菜品，覆盖 1366×768、1280×720、1024×600：
 *   - 底部合计与「下单」按钮始终完整可见、可点击；
 *   - 20/50 项时右侧清单可独立滚动，能滚到第一项和最后一项；
 *   - 滚动右侧清单后 footer 位置不变；
 *   - 长菜名/长规格不产生横向溢出；
 *   - 左侧分类与中栏菜品仍可独立滚动；
 *   - 保存 50 项截图到 work/waiter-ordering-layout-2026-11-20/screenshots。
 *
 * 运行：node tools/waiter-ordering-layout-tests.js
 */

const http = require('http')
const fs = require('fs')
const path = require('path')
const os = require('os')
const { spawn, execFileSync } = require('child_process')

const ROOT = path.resolve(__dirname, '..')
const VUE = path.join(ROOT, 'uniapp-waiter', 'src', 'pages', 'waiter', 'ordering', 'ordering.vue')
const OUT = path.join(ROOT, 'work', 'waiter-ordering-layout-2026-11-20')
const SHOTS = path.join(OUT, 'screenshots')
const CHROME = process.env.CHROME_PATH || 'C:/Program Files/Google/Chrome/Application/chrome.exe'
const CDP_PORT = 9237
const PROFILE = path.join(os.tmpdir(), 'lsf-waiter-layout-' + process.pid)

let pass = 0
let fail = 0
function check(name, ok, detail = '') {
  if (ok) { pass++; console.log(`PASS ${name}${detail ? ' — ' + detail : ''}`) }
  else { fail++; console.log(`FAIL ${name}${detail ? ' — ' + detail : ''}`) }
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

function sourceCss() {
  const src = fs.readFileSync(VUE, 'utf8')
  const m = src.match(/<style scoped>([\s\S]*?)<\/style>/)
  if (!m) throw new Error('ordering.vue style block not found')
  return m[1]
}

function buildHarness() {
  const css = sourceCss()
  return `<!doctype html>
<html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<style>
html,body{margin:0;padding:0;width:100%;height:100%;overflow:hidden;font-family:Arial,"Microsoft YaHei",sans-serif;}
.row{display:flex;align-items:center;}
.ellipsis{overflow:hidden;white-space:nowrap;text-overflow:ellipsis;}
.cats{overflow-y:auto;}
.goods{overflow-y:auto;}
.harness-scroll{height:100%;overflow-y:auto;box-sizing:border-box;}
${css}
</style></head>
<body>
<div class="page">
  <div class="topbar"><div class="back">‹</div><div class="col"><text class="title">桌台 A01 · 2 人</text><text class="sub">已点 0 项 · ¥0.00</text></div></div>
  <div class="main">
    <div class="cats harness-scroll" id="cats"></div>
    <div class="goods harness-scroll" id="goods"></div>
    <div class="ordered" id="ordered">
      <div class="row od-head"><text class="od-title">已点菜品</text><text class="od-clear">清空</text></div>
      <text class="od-sub" id="odSub">已点 0 项</text>
      <div class="od-list" id="list"><div class="harness-scroll" id="listInner"></div></div>
      <div class="od-foot" id="foot">
        <div class="col"><text class="od-total-label">合计</text><text class="od-total" id="total">¥0.00</text></div>
        <div class="od-submit" id="submit"><text>下单</text></div>
      </div>
    </div>
  </div>
</div>
<script>
window.render = function (count) {
  var cats = document.getElementById('cats');
  var goods = document.getElementById('goods');
  var list = document.getElementById('listInner');
  var colors = ['#FEF3E2','#FDE8E8','#E8F5EE','#EEF2FF','#F3E8FF'];
  cats.innerHTML = Array.from({length: 12}, function (_, i) {
    return '<div class="cat' + (i === 0 ? ' active' : '') + '"><text class="cat-name">分类 ' + (i + 1) + '</text><text class="cat-cnt">' + (i + 3) + '</text></div>';
  }).join('');
  goods.innerHTML = Array.from({length: 30}, function (_, i) {
    return '<div class="gcard"><div class="gicon" style="background:' + colors[i % colors.length] + '"><div class="gicon-ball"></div></div>' +
      '<div class="ginfo"><div class="row"><text class="gname ellipsis">' + (i % 3 === 0 ? '超长菜名测试——招牌秘制黑椒牛柳配时蔬' : '菜品 ' + (i + 1)) + '</text></div>' +
      '<text class="gdesc ellipsis">月售 ' + (i + 1) + ' 份</text><div class="row"><text class="gprice">¥18.00</text><div class="gadd">＋</div></div></div></div>';
  }).join('');
  list.innerHTML = Array.from({length: count}, function (_, i) {
    var longName = i === 0 || i === count - 1;
    var name = longName ? '超长菜名测试——招牌秘制黑椒牛柳配时蔬加量版' : '菜品 ' + (i + 1);
    var spec = i % 2 === 0 ? '超长规格：大份 + 加蛋 + 加辣 + 不要葱姜蒜 + 少油少盐' : '标准份';
    return '<div class="od-item" data-index="' + i + '">' +
      '<text class="od-name ellipsis">' + name + '</text>' +
      '<text class="od-spec ellipsis">' + spec + '</text>' +
      '<div class="od-ctrl"><div class="od-btn">−</div><text class="od-qty">1</text><div class="od-btn plus">＋</div></div>' +
      '</div>';
  }).join('');
  document.getElementById('odSub').textContent = '已点 ' + count + ' 项';
  document.getElementById('total').textContent = '¥' + (count * 18).toFixed(2);
};
</script>
</body></html>`
}

let ws
let seq = 0
const pending = new Map()
async function connectCdp() {
  for (let i = 0; i < 100; i++) {
    try {
      const list = await fetch(`http://127.0.0.1:${CDP_PORT}/json/list`).then((r) => r.json())
      const page = list.find((x) => x.type === 'page')
      if (page) {
        ws = new WebSocket(page.webSocketDebuggerUrl)
        await new Promise((resolve, reject) => { ws.onopen = resolve; ws.onerror = reject })
        ws.onmessage = (ev) => {
          const msg = JSON.parse(ev.data)
          if (msg.id && pending.has(msg.id)) {
            const { resolve, reject } = pending.get(msg.id)
            pending.delete(msg.id)
            if (msg.error) reject(new Error(JSON.stringify(msg.error))); else resolve(msg.result)
          }
        }
        return
      }
    } catch (e) { /* not up */ }
    await sleep(100)
  }
  throw new Error('CDP connect timeout')
}
function send(method, params = {}) {
  return new Promise((resolve, reject) => {
    const id = ++seq
    pending.set(id, { resolve, reject })
    ws.send(JSON.stringify({ id, method, params }))
  })
}
async function evaluate(expression) {
  const r = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true })
  if (r.exceptionDetails) throw new Error('evaluate failed: ' + JSON.stringify(r.exceptionDetails))
  return r.result ? r.result.value : undefined
}

async function measure(count) {
  await evaluate(`window.render(${count})`)
  await sleep(80)
  const metrics = await evaluate(`(function () {
    var vw = window.innerWidth, vh = window.innerHeight;
    var list = document.getElementById('list');
    var inner = document.getElementById('listInner');
    var foot = document.getElementById('foot');
    var submit = document.getElementById('submit');
    var first = inner.querySelector('.od-item[data-index="0"]');
    var last = inner.querySelector('.od-item[data-index="' + (${count} - 1) + '"]');
    var fr = foot.getBoundingClientRect();
    var sr = submit.getBoundingClientRect();
    var hit = document.elementFromPoint(sr.left + sr.width / 2, sr.top + sr.height / 2);
    var innerRect = inner.getBoundingClientRect();
    var initialScrollTop = inner.scrollTop;
    inner.scrollTop = inner.scrollHeight;
    var after = document.getElementById('foot').getBoundingClientRect();
    var lastRect = last ? last.getBoundingClientRect() : null;
    var firstRect = first ? first.getBoundingClientRect() : null;
    inner.scrollTop = 0;
    var firstVisibleTop = first ? first.getBoundingClientRect() : null;
    return {
      count: ${count}, vw: vw, vh: vh,
      footerBottom: fr.bottom, footerTop: fr.top,
      submitBottom: sr.bottom, submitRight: sr.right, submitWidth: sr.width, submitHeight: sr.height,
      submitHit: !!(hit && (hit === submit || submit.contains(hit))),
      listClientHeight: inner.clientHeight, listScrollHeight: inner.scrollHeight,
      listRectTop: innerRect.top, listRectBottom: innerRect.bottom,
      scrolled: inner.scrollTop,
      footerStable: Math.abs(after.top - fr.top) < 0.5 && Math.abs(after.bottom - fr.bottom) < 0.5,
      lastVisible: !!lastRect && lastRect.bottom <= innerRect.bottom + 1 && lastRect.top >= innerRect.top - 1,
      firstVisibleAtTop: !!firstVisibleTop && firstVisibleTop.top >= innerRect.top - 1,
      docScrollWidth: document.documentElement.scrollWidth,
      bodyScrollWidth: document.body.scrollWidth,
      listInnerScrollWidth: inner.scrollWidth, listInnerClientWidth: inner.clientWidth,
      middleScrollable: document.getElementById('goods').scrollHeight > document.getElementById('goods').clientHeight,
      catsScrollable: document.getElementById('cats').scrollHeight > document.getElementById('cats').clientHeight
    };
  })()`)
  return metrics
}

async function batchScreenshot(name) {
  const r = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false })
  fs.writeFileSync(path.join(SHOTS, name), Buffer.from(r.data, 'base64'))
}

async function main() {
  if (!fs.existsSync(CHROME)) throw new Error('Chrome not found: ' + CHROME)
  fs.rmSync(OUT, { recursive: true, force: true })
  fs.mkdirSync(SHOTS, { recursive: true })
  const harness = path.join(OUT, 'harness.html')
  fs.writeFileSync(harness, buildHarness(), 'utf8')

  const server = http.createServer((req, res) => {
    const file = req.url === '/' || req.url === '/harness.html' ? harness : ''
    if (!file) { res.writeHead(404); res.end('not found'); return }
    res.writeHead(200, { 'Content-Type': 'text/html; charset=utf-8' })
    res.end(fs.readFileSync(file))
  })
  await new Promise((resolve) => server.listen(0, '127.0.0.1', resolve))
  const port = server.address().port
  const chrome = spawn(CHROME, [
    '--headless=new', `--remote-debugging-port=${CDP_PORT}`, `--user-data-dir=${PROFILE}`,
    '--no-first-run', '--no-default-browser-check', '--disable-gpu', '--hide-scrollbars',
    '--window-size=1366,768', 'about:blank'
  ], { stdio: 'ignore' })

  try {
    await connectCdp()
    await send('Page.enable')
    await send('Runtime.enable')
    await send('Page.navigate', { url: `http://127.0.0.1:${port}/harness.html` })
    await sleep(600)

    const viewports = [
      { width: 1366, height: 768, label: '1366x768' },
      { width: 1280, height: 720, label: '1280x720' },
      { width: 1024, height: 600, label: '1024x600' }
    ]
    const counts = [1, 8, 20, 50]
    for (const vp of viewports) {
      await send('Emulation.setDeviceMetricsOverride', {
        width: vp.width, height: vp.height, deviceScaleFactor: 1, mobile: false
      })
      await sleep(150)
      for (const count of counts) {
        const m = await measure(count)
        const tag = `${vp.label} ${count}项`
        check(`${tag} 下单按钮完整可见`, m.submitBottom <= vp.height + 0.5 && m.footerBottom <= vp.height + 0.5,
          `submitBottom=${m.submitBottom.toFixed(1)} footerBottom=${m.footerBottom.toFixed(1)} vh=${vp.height}`)
        check(`${tag} 下单按钮可点击`, m.submitHit && m.submitWidth > 0 && m.submitHeight > 0,
          `hit=${m.submitHit} ${m.submitWidth}x${m.submitHeight}`)
        check(`${tag} 页面无横向溢出`, m.docScrollWidth <= vp.width + 1 && m.bodyScrollWidth <= vp.width + 1,
          `doc=${m.docScrollWidth} body=${m.bodyScrollWidth} vw=${vp.width}`)
        if (count === 1) {
          check(`${tag} 单菜品列表不需要滚动`, m.listScrollHeight <= m.listClientHeight + 1,
            `scroll=${m.listScrollHeight} client=${m.listClientHeight}`)
        } else {
          check(`${tag} 右侧清单可独立滚动`, m.listScrollHeight > m.listClientHeight,
            `scroll=${m.listScrollHeight} client=${m.listClientHeight}`)
          check(`${tag} 可滚动到第 ${count} 项`, m.lastVisible,
            `lastVisible=${m.lastVisible}`)
        }
        check(`${tag} 滚动后 footer 位置不变`, m.footerStable, `stable=${m.footerStable}`)
        check(`${tag} 第一项可访问`, m.firstVisibleAtTop, `firstAtTop=${m.firstVisibleAtTop}`)
        check(`${tag} 左侧分类与中栏独立滚动`, m.catsScrollable && m.middleScrollable,
          `cats=${m.catsScrollable} middle=${m.middleScrollable}`)
        if (count === 50) await batchScreenshot(`ordering-50-${vp.label}.png`)
      }
    }
    console.log(`\n===== WAITER ORDERING LAYOUT PASS=${pass} FAIL=${fail} =====`)
    return fail === 0 ? 0 : 1
  } finally {
    try { ws && ws.close() } catch (e) {}
    try { chrome.kill() } catch (e) {}
    if (process.platform === 'win32') {
      try { execFileSync('taskkill', ['/pid', String(chrome.pid), '/T', '/F'], { stdio: 'ignore' }) } catch (e) {}
    }
    await new Promise((resolve) => {
      const timer = setTimeout(resolve, 3000)
      chrome.once('exit', () => { clearTimeout(timer); resolve() })
    })
    server.close()
    try { fs.rmSync(PROFILE, { recursive: true, force: true, maxRetries: 10, retryDelay: 200 }) } catch (e) {}
  }
}

main().then((code) => process.exit(code)).catch((err) => {
  console.error('FATAL', err)
  process.exit(2)
})
