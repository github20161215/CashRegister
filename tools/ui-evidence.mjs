/**
 * 本任务视觉证据：用本机 Chrome headless + CDP 驱动真实 H5/KDS 构建产物。
 * 前置：PHP 8081 服务已启动（隔离库），H5/KDS 构建已复制到 web/h5-test、web/kds-test。
 *
 * 运行：node tools/ui-evidence.mjs
 */
import { spawn, execFileSync } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const outDir = path.join(root, 'work/退菜撤单与KDS一致性-2026-10-31/ui')
const fixtures = JSON.parse(fs.readFileSync(path.join(outDir, 'fixtures.json'), 'utf8'))
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe'
const profile = path.join(root, 'work/退菜撤单与KDS一致性-2026-10-31/ui/chrome-profile')
const port = 9222
fs.mkdirSync(outDir, { recursive: true })
fs.rmSync(profile, { recursive: true, force: true })

const proc = spawn(chrome, [
  '--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${profile}`,
  '--no-first-run', '--no-default-browser-check', '--disable-gpu', '--hide-scrollbars',
  '--window-size=1280,900', 'about:blank'
], { stdio: 'ignore' })

const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
const screenshot = async (name) => {
  const r = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false })
  fs.writeFileSync(path.join(outDir, name), Buffer.from(r.data, 'base64'))
  console.log('SHOT', name)
}
let ws
let seq = 0
const pending = new Map()
let send

async function connect() {
  for (let i = 0; i < 60; i++) {
    try {
      const list = await fetch(`http://127.0.0.1:${port}/json/list`).then((r) => r.json())
      const page = list.find((x) => x.type === 'page')
      if (page) {
        ws = new WebSocket(page.webSocketDebuggerUrl)
        await new Promise((resolve, reject) => {
          ws.onopen = resolve
          ws.onerror = reject
        })
        ws.onmessage = (ev) => {
          const msg = JSON.parse(ev.data)
          if (msg.id && pending.has(msg.id)) {
            const { resolve, reject } = pending.get(msg.id)
            pending.delete(msg.id)
            if (msg.error) reject(new Error(JSON.stringify(msg.error)))
            else resolve(msg.result)
          }
        }
        send = (method, params = {}) => new Promise((resolve, reject) => {
          const id = ++seq
          pending.set(id, { resolve, reject })
          ws.send(JSON.stringify({ id, method, params }))
        })
        return
      }
    } catch { /* retry */ }
    await sleep(250)
  }
  throw new Error('Chrome CDP not reachable')
}

async function js(expression, awaitPromise = true) {
  const r = await send('Runtime.evaluate', { expression, awaitPromise, returnByValue: true })
  if (r.exceptionDetails) throw new Error('JS: ' + JSON.stringify(r.exceptionDetails))
  return r.result?.value
}
async function waitFor(expression, timeout = 12000) {
  const deadline = Date.now() + timeout
  while (Date.now() < deadline) {
    try { if (await js(expression)) return true } catch { /* retry */ }
    await sleep(200)
  }
  return false
}
async function navigate(url) {
  await send('Page.navigate', { url })
  await sleep(1200)
}
async function setViewport(width, height, mobile = false) {
  await send('Emulation.setDeviceMetricsOverride', {
    width, height, deviceScaleFactor: 1, mobile,
    screenWidth: width, screenHeight: height
  })
}

async function click(selector) {
  return js(`(() => { const el = document.querySelector(${JSON.stringify(selector)});
    if (!el) return false; el.scrollIntoView({block:'center'}); el.click(); return true; })()`)
}

/** 直接改隔离库的 KDS fixture（截图前后态用，不触碰生产库） */
function setKdsFixtureState(mode) {
  const before = mode === 'before'
  const sql = before
    ? `UPDATE tbl_order_items oi JOIN tbl_orders o ON o.Id=oi.order_id
          SET oi.return_qty=0 WHERE o.shop_code='S-UI-KDS';
       UPDATE tbl_kds_tickets SET return_qty=0, returned=0, last_return_qty=0,
          return_reason='', return_at=NULL, return_notified=1 WHERE shop_code='S-UI-KDS';`
    : `UPDATE tbl_order_items oi JOIN tbl_orders o ON o.Id=oi.order_id
          SET oi.return_qty = CASE o.OrderNo WHEN 'UI-K1' THEN 1 WHEN 'UI-K3' THEN 1 ELSE 0 END
        WHERE o.shop_code='S-UI-KDS';
       UPDATE tbl_kds_tickets SET
          return_qty = CASE order_no WHEN 'UI-K1' THEN 1 WHEN 'UI-K3' THEN 1 ELSE 0 END,
          returned = CASE order_no WHEN 'UI-K1' THEN 1 WHEN 'UI-K3' THEN 1 ELSE 0 END,
          last_return_qty = CASE order_no WHEN 'UI-K1' THEN 1 WHEN 'UI-K3' THEN 1 ELSE 0 END,
          return_reason = CASE order_no WHEN 'UI-K1' THEN '顾客改单' WHEN 'UI-K3' THEN '客人离店' ELSE '' END,
          return_at = CASE order_no WHEN 'UI-K1' THEN NOW() WHEN 'UI-K3' THEN NOW() ELSE NULL END,
          return_notified = 1
        WHERE shop_code='S-UI-KDS';`
  const code = `$p=new PDO('mysql:host=127.0.0.1;port=3306;dbname=cashreg_task_20261031','wsluser','wsluser'); $p->exec(${JSON.stringify(sql)}); echo 'ok';`
  execFileSync('php', ['-r', code], { cwd: root })
}

function ensureOrdersHarness() {
  const www = path.join(root, 'CashRegister/wwwroot')
  const web = path.join(root, 'backend-interface-yii2.0.55/web')
  for (const f of ['common.css', 'orders.css', 'i18n.js', 'common.js', 'orders.js']) {
    fs.copyFileSync(path.join(www, f), path.join(web, f))
  }
  const fixture = JSON.parse(fs.readFileSync(path.join(outDir, 'orders-detail-fixture.json'), 'utf8'))
  const list = {
    id: fixture.id, orderNo: fixture.orderNo, orderMode: fixture.orderMode,
    tableNo: fixture.tableNo, people: fixture.people, status: fixture.status,
    time: fixture.time, settledAmount: fixture.settledAmount, amount: fixture.amount,
    itemCount: fixture.itemCount, qtyCount: fixture.qtyCount, payMethod: 'cash',
    cashier: fixture.cashier, refundAmount: fixture.refundAmount
  }
  const mock = `<script>
localStorage.setItem('lsf_locale','zh-CN');
localStorage.setItem('currentUser', JSON.stringify({employeeNo:'UI-MGR',name:'演示店长',role:'店长'}));
window.__DETAIL_FIXTURE__ = ${JSON.stringify(fixture)};
window.chrome = { webview: { _ls: [], postMessage: function(p){ setTimeout(function(){
  var resp;
  if (p.action === 'ordersList') resp = {action:'ordersListResult',data:{success:true,message:'',data:{list:${JSON.stringify([list])},total:1,pages:1,counts:{all:1,ongoing:0,done:1,pending:0,refunded:0,approval:0},summary:{count:1,amount:180},cashiers:[]}}};
  else if (p.action === 'ordersDetail') resp = {action:'ordersDetailResult',data:{success:true,message:'',data:window.__DETAIL_FIXTURE__}};
  else resp = {action:p.action+'Result',data:{success:true,message:'',data:null}};
  window.chrome.webview._ls.forEach(function(fn){ fn({data:resp}); });
},30); }, addEventListener: function(t,fn){ if(t==='message') window.chrome.webview._ls.push(fn); } } };
</script>`
  const html = fs.readFileSync(path.join(www, 'orders.html'), 'utf8')
    .replace('<script src="i18n.js"></script>', mock + '\n    <script src="i18n.js"></script>')
  fs.writeFileSync(path.join(web, 'orders-evidence.html'), html)
}

async function main() {
  await connect()
  await send('Page.enable')
  await send('Runtime.enable')

  // ---------- H5 ----------
  await setViewport(390, 844, true)
  const h5Base = 'http://127.0.0.1:8081/h5-test/index.html'
  await navigate(h5Base)
  await js(`localStorage.setItem('lsf_locale','zh-CN'); localStorage.removeItem('lsf_h5_session'); true`)
  // 仅改 hash 不会重新加载 SPA；带一个查询参数强制重新进入入口页。
  const h5Url = `${h5Base}?t=${Date.now()}#/pages/index/index?qrToken=${encodeURIComponent(fixtures.qrToken)}`
  await navigate(h5Url)
  console.log('H5 URL', await js('location.href'), await js('location.hash'), await js('location.search'))
  const ready = await waitFor(`document.body.innerText.includes('开始点餐') || !!document.querySelector('.btn-orange')`)
  console.log('H5 index ready', ready)
  await click('.btn-orange')
  await waitFor(`document.querySelectorAll('.dishrow').length > 0`)
  await sleep(800)
  // 已下单菜品（再次扫码恢复同一订单后只读展示）
  await screenshot('h5-menu-ordered-items.png')

  // 打开菜品详情，填写菜品备注
  await click('.dishrow')
  await waitFor(`!!document.querySelector('textarea.remark')`)
  const remarkFilled = await js(`(() => {
    const wrap=document.querySelector('uni-textarea.remark') || document.querySelector('.remark');
    const ta=(wrap && wrap.querySelector && wrap.querySelector('textarea')) ||
      document.querySelector('.remark textarea') || document.querySelector('textarea');
    if (!ta) return false;
    const set=Object.getOwnPropertyDescriptor(HTMLTextAreaElement.prototype,'value').set;
    set.call(ta,'不要葱'); ta.dispatchEvent(new Event('input',{bubbles:true}));
    ta.blur(); ta.scrollIntoView({block:'center'}); return ta.value; })()`)
  console.log('H5 remark filled', remarkFilled)
  await sleep(300)
  await screenshot('h5-dish-remark-input.png')

  // 加入购物车 → 购物车页（新菜备注 + 已下单旧菜）
  await click('.cartgo')
  await waitFor(`document.querySelectorAll('.dishrow').length > 0`)
  await sleep(500)
  await click('.cartbubble')
  await waitFor(`!!document.querySelector('.cdesc')`)
  await sleep(500)
  await screenshot('h5-cart-remark-and-ordered.png')

  // 结算并提交（H5 下单），订单成功页展示备注
  await click('.cartgo')
  await waitFor(`document.querySelectorAll('.cartgo').length > 0 && document.body.innerText.includes('提交订单')`)
  await sleep(500)
  const submitBtns = await js(`Array.from(document.querySelectorAll('.cartgo')).length`)
  await js(`(() => { const b=Array.from(document.querySelectorAll('.cartgo')).find(x=>x.innerText.includes('提交订单')); if(b){b.scrollIntoView({block:'center'});b.click();return true} return false })()`)
  const submitted = await waitFor(`location.hash.includes('order-success') || document.body.innerText.includes('订单详情')`, 15000)
  console.log('H5 submitted', submitted, 'cartgo=', submitBtns)
  await sleep(800)
  await js(`(() => { const el=Array.from(document.querySelectorAll('*')).find(x=>x.innerText && x.innerText.indexOf('菜品清单')===0); if(el) el.scrollIntoView({block:'start'}); return true })()`)
  await sleep(300)
  await screenshot('h5-order-success-note.png')

  // 返回菜单，刷新后的已下单菜品（旧菜+新菜，无重复）
  await js(`location.hash = '#/pages/h5/menu/menu'`)
  await sleep(1800)
  await waitFor(`document.querySelectorAll('.dishrow').length > 0`)
  await sleep(600)
  await screenshot('h5-menu-after-resubmit.png')

  // ---------- KDS ----------
  await setViewport(1280, 820, false)
  const kdsBase = 'http://127.0.0.1:8081/kds-test/index.html'
  await navigate(kdsBase)
  const now = Date.now()
  const wrap = (value) => JSON.stringify({ value, expire: now + 86400000, timestamp: now })
  const device = fixtures.kdsDevice
  await js(`(() => {
    localStorage.setItem('lsf_locale','zh-CN');
    localStorage.setItem('kds_token', ${JSON.stringify(wrap(fixtures.kdsToken))});
    localStorage.setItem('kds_device', ${JSON.stringify(wrap(JSON.stringify(device)))});
    localStorage.setItem('kds_device_code', ${JSON.stringify(device.deviceCode)});
    return true;
  })()`)
  // 部分退菜前：3 张票都在待配
  setKdsFixtureState('before')
  await navigate(`${kdsBase}#/pages/work/work`)
  await waitFor(`document.querySelectorAll('.card').length > 0`, 15000)
  await sleep(1200)
  const beforeInfo = await js(`(() => ({
    cards: document.querySelectorAll('.card').length,
    tabs: Array.from(document.querySelectorAll('.tb-tab')).map(x=>x.innerText.replace(/\\n/g,' ')),
    chips: Array.from(document.querySelectorAll('.chip')).map(x=>x.innerText.replace(/\\n/g,' '))
  }))()`)
  fs.writeFileSync(path.join(outDir, 'kds-projection-before.json'), JSON.stringify(beforeInfo, null, 2))
  console.log('KDS before', JSON.stringify(beforeInfo))
  await screenshot('kds-before-partial.png')

  // 部分退菜后：UI-K1 退 1 剩 2，UI-K3 整票退回隐藏；顶部/筛选/卡片同源
  setKdsFixtureState('after')
  await navigate(`${kdsBase}?t=${Date.now()}#/pages/work/work`)
  await waitFor(`document.querySelectorAll('.card').length > 0`, 15000)
  await sleep(1200)
  const kdsInfo = await js(`(() => ({
    cards: document.querySelectorAll('.card').length,
    tabs: Array.from(document.querySelectorAll('.tb-tab')).map(x=>x.innerText.replace(/\\n/g,' ')),
    chips: Array.from(document.querySelectorAll('.chip')).map(x=>x.innerText.replace(/\\n/g,' ')),
    names: Array.from(document.querySelectorAll('.cd-name')).map(x=>x.innerText),
    qty: Array.from(document.querySelectorAll('.cd-qty')).map(x=>x.innerText),
    ret: Array.from(document.querySelectorAll('.flag.ret')).map(x=>x.innerText)
  }))()`)
  fs.writeFileSync(path.join(outDir, 'kds-projection.json'), JSON.stringify(kdsInfo, null, 2))
  console.log('KDS projection', JSON.stringify(kdsInfo))
  await screenshot('kds-partial-return-counts.png')

  // ---------- 收银端订单详情（真实 orders.js/orders.css，桥接注入隔离库详情 JSON） ----------
  ensureOrdersHarness()
  await setViewport(1440, 1000, false)
  await navigate('http://127.0.0.1:8081/orders-evidence.html')
  await waitFor(`document.querySelectorAll('.order-item').length > 0`, 10000)
  await click('.order-item')
  await waitFor(`document.querySelectorAll('.dp-amounts').length > 0`, 10000)
  await sleep(500)
  const detailInfo = await js(`(() => ({
    text: (document.querySelector('#detailPanel')||{}).innerText || '',
    payments: Array.from(document.querySelectorAll('#detailPanel .dish-row')).map(x=>x.innerText.replace(/\\n/g,' ')).slice(0,6)
  }))()`)
  fs.writeFileSync(path.join(outDir, 'orders-detail-text.txt'), detailInfo.text)
  console.log('ORDERS detail captured', detailInfo.payments)
  await screenshot('orders-detail-payments.png')
  // 滚动到逐笔收款记录
  await js(`(() => { const el=Array.from(document.querySelectorAll('#detailPanel *')).find(x=>x.innerText && x.innerText.indexOf('收款记录')===0); if(el) el.scrollIntoView({block:'start'}); return true })()`)
  await sleep(300)
  await screenshot('orders-detail-payment-records.png')
  // 部分退款弹窗（真实 orders.js 渲染：可勾选菜品/数量）
  await click('#detailPanel .btn-mini.danger')
  await waitFor(`!document.getElementById('refundModal').hidden`, 5000)
  await sleep(300)
  await js(`(() => { const cb=document.querySelector('[data-rf-check="0"]'); if(cb){cb.click();} return true })()`)
  await sleep(200)
  await screenshot('orders-partial-refund-modal.png')

  ws.close()
  proc.kill()
  console.log('DONE')
}

main().catch((e) => {
  console.error('FAIL', e)
  try { proc.kill() } catch {}
  process.exit(1)
})
