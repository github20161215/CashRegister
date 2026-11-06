/**
 * 跨渠道 / 全额退款前端渲染证据：真实收银端 report.js + 老板端 H5 构建。
 *
 * 前置：
 *   - PHP 8081 指向隔离库 cashreg_ui_boss_20261031
 *   - 组合场景：work/ui-boss-fixture.php（origin 部分退 50 + 现金全退 100）
 *   - 全额场景：work/ui-boss-full-fixture.php（扫码 100 + 现金全退 100）
 *   - uniapp-boss/dist/build/h5 已复制到 backend-interface-yii2.0.55/web/boss-test
 * 运行：
 *   php work/ui-boss-fixture.php && node tools/boss-net-ui-evidence.mjs
 *   php work/ui-boss-full-fixture.php && node tools/boss-net-ui-evidence.mjs --full
 */
import { spawn } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const fullOnly = process.argv.includes('--full')
const suffix = fullOnly ? 'full' : 'net'
const outDir = path.join(root, 'work/退菜撤单与KDS一致性-2026-10-31/ui-net')
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe'
const profile = path.join(outDir, 'chrome-profile')
const port = 9223
fs.mkdirSync(outDir, { recursive: true })
fs.rmSync(profile, { recursive: true, force: true })

const proc = spawn(chrome, [
  '--headless=new', `--remote-debugging-port=${port}`, `--user-data-dir=${profile}`,
  '--no-first-run', '--no-default-browser-check', '--disable-gpu', '--hide-scrollbars',
  '--window-size=1280,1000', 'about:blank'
], { stdio: 'ignore' })
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))
let ws, seq = 0, send
const pending = new Map()

async function connect() {
  for (let i = 0; i < 60; i++) {
    try {
      const list = await fetch(`http://127.0.0.1:${port}/json/list`).then((r) => r.json())
      const page = list.find((x) => x.type === 'page')
      if (page) {
        ws = new WebSocket(page.webSocketDebuggerUrl)
        await new Promise((resolve, reject) => { ws.onopen = resolve; ws.onerror = reject })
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
  await sleep(1000)
}
async function screenshot(name) {
  const r = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false })
  fs.writeFileSync(path.join(outDir, name), Buffer.from(r.data, 'base64'))
  console.log('SHOT', name)
}

function ensureReportHarness() {
  const www = path.join(root, 'CashRegister/wwwroot')
  const web = path.join(root, 'backend-interface-yii2.0.55/web')
  for (const f of ['common.css', 'report.css', 'echarts.min.js', 'i18n.js', 'common.js', 'report.js', 'report.html']) {
    fs.copyFileSync(path.join(www, f), path.join(web, f))
  }
  const combinedFixture = {
    Range: { Label: '今日', Start: '2026-10-31 08:00', End: '2026-10-31 23:59' },
    Stats: {
      Revenue: 50, Orders: 1, AvgPrice: 50, TableOrders: 1, QuickOrders: 0,
      TableRevenue: 50, QuickRevenue: 0, Turnover: 1, DineIn: 1, Takeaway: 0,
      LunchTurnover: 1, RevPrev: 0, RevPrevWeek: 0, AvgPrev: 0, TurnoverPrev: 0
    },
    Granularity: 'hour',
    Hourly: [{ Hour: '12:00', Amount: 50 }],
    Payments: { scan: 50, cash: 0, card: 0, member: 0, group: 0 },
    SalesPayments: { scan: 100, cash: 0, card: 0, member: 0, group: 0 },
    RefundPayments: { scan: 50, cash: 0, card: 0, member: 0, group: 0 },
    NetPayments: { scan: 50, cash: 0, card: 0, member: 0, group: 0 },
    RefundByFundMode: { cash: 100, member: 0, origin: 50 },
    RefundByFundModeCounts: { cash: 1, member: 0, origin: 1 },
    TopProducts: [], PeakText: ''
  }
  const fullFixture = {
    Range: { Label: '今日', Start: '2026-10-31 08:00', End: '2026-10-31 23:59' },
    Stats: {
      Revenue: 0, Orders: 0, AvgPrice: 0, TableOrders: 0, QuickOrders: 0,
      TableRevenue: 0, QuickRevenue: 0, Turnover: 0, DineIn: 0, Takeaway: 0,
      LunchTurnover: 0, RevPrev: 0, RevPrevWeek: 0, AvgPrev: 0, TurnoverPrev: 0
    },
    Granularity: 'hour',
    Hourly: [{ Hour: '12:00', Amount: 0 }],
    Payments: { scan: 0, cash: 0, card: 0, member: 0, group: 0 },
    SalesPayments: { scan: 0, cash: 0, card: 0, member: 0, group: 0 },
    RefundPayments: { scan: 0, cash: 0, card: 0, member: 0, group: 0 },
    NetPayments: { scan: 0, cash: 0, card: 0, member: 0, group: 0 },
    RefundByFundMode: { cash: 100, member: 0, origin: 0 },
    RefundByFundModeCounts: { cash: 1, member: 0, origin: 0 },
    TopProducts: [], PeakText: ''
  }
  const fixture = fullOnly ? fullFixture : combinedFixture
  const mock = `<script>
localStorage.setItem('lsf_locale','zh-CN');
window.chrome = { webview: { _ls: [], postMessage: function(p){
  if (p.action === 'loadReport') setTimeout(function(){
    var resp = {action:'renderReport',data:{success:true,message:'',data:${JSON.stringify(fixture)}}};
    window.chrome.webview._ls.forEach(function(fn){ fn({data:resp}); });
  }, 30);
}, addEventListener: function(t,fn){ if(t==='message') window.chrome.webview._ls.push(fn); } } };
</script>`
  const html = fs.readFileSync(path.join(www, 'report.html'), 'utf8')
    .replace('<script src="i18n.js"></script>', mock + '\n    <script src="i18n.js"></script>')
  fs.writeFileSync(path.join(web, 'report-evidence.html'), html)
}

const failures = []
function check(name, ok, detail = '') {
  if (ok) console.log('PASS', name)
  else { failures.push(name); console.log('FAIL', name, detail) }
}
function documentHas(text, ...parts) {
  return parts.every((part) => text.includes(part))
}

async function main() {
  ensureReportHarness()
  await connect()
  await send('Page.enable')
  await send('Runtime.enable')

  // 1) 收银端报表：Sales 100 / Refund -50 / Net 50，不得出现 200%
  await send('Emulation.setDeviceMetricsOverride', {
    width: 1280, height: 1000, deviceScaleFactor: 1, mobile: false,
    screenWidth: 1280, screenHeight: 1000
  })
  await navigate('http://127.0.0.1:8081/report-evidence.html')
  await waitFor(`!!document.querySelector('#paymentLegend') && document.body.innerText.includes('退款资金方式')`, 10000)
  await sleep(500)
  const reportText = await js('document.body.innerText')
  fs.writeFileSync(path.join(outDir, `report-${suffix}.txt`), reportText)
  await screenshot(`report-${suffix}.png`)
  if (!fullOnly) {
    check('收银报表显示销售扫码 100', reportText.includes('扫码支付') && reportText.includes('100.00'), reportText.slice(0, 800))
    check('收银报表单独显示退款扫码 -50', reportText.includes('退款') && reportText.includes('-¥50.00'), reportText.slice(0, 800))
    check('收银报表显示退款资金方式：现金 100/1 笔', reportText.includes('退款资金方式')
      && documentHas(reportText, '现金', '-¥100.00', '1 笔'), reportText.slice(0, 1200))
    check('收银报表显示退款资金方式：原路返回 50/1 笔', /原路(返回|退回)/.test(reportText)
      && reportText.includes('-¥50.00') && reportText.includes('1 笔'), reportText.slice(0, 1200))
    check('收银报表显示净额 50', reportText.includes('净收入') && /净收入[^0-9]*¥50\.00/.test(reportText), reportText.slice(0, 800))
    check('收银报表不出现 200% 占比', !/200(\.0+)?%/.test(reportText), reportText.slice(0, 800))
  } else {
    check('全额退款报表显示退款资金方式现金 100/1 笔', reportText.includes('退款资金方式')
      && documentHas(reportText, '现金', '-¥100.00', '1 笔'), reportText.slice(0, 1200))
    check('全额退款报表仅一条资金方式行，不混入部分退款/净额',
      await js(`document.querySelectorAll('.fund-mode-row').length === 1
        && !document.querySelector('.legend-refund:not(.fund-mode-row)')
        && !document.body.innerText.includes('净收入')`), reportText.slice(0, 1200))
    check('全额退款报表不出现 200% 占比', !/200(\.0+)?%/.test(reportText), reportText.slice(0, 800))
  }

  // 2) 老板首页 / 营业明细 / 对账：真实 H5 构建 + 隔离库
  await navigate('http://127.0.0.1:8081/boss-test/index.html')
  const now = Date.now()
  const wrap = (value) => JSON.stringify({ value, expire: 0, timestamp: now })
  await js(`(() => {
    localStorage.setItem('lsf_locale','zh-CN');
    localStorage.setItem('lsf_token', ${JSON.stringify(wrap('ui-boss-token'))});
    localStorage.setItem('lsf_shop_info', ${JSON.stringify(wrap({ shopName: 'UI净额测试店', shopCode: 'SH-1027' }))});
    return true;
  })()`)

  await navigate('http://127.0.0.1:8081/boss-test/index.html#/pages/boss/dashboard/dashboard')
  await waitFor(`!!document.querySelector('.pay-fund-mode')`, 12000)
  await sleep(500)
  const dashText = await js('document.body.innerText')
  fs.writeFileSync(path.join(outDir, `dashboard-${suffix}.txt`), dashText)
  await screenshot(`dashboard-${suffix}.png`)
  if (!fullOnly) {
    check('老板首页销售扫码 100', dashText.includes('100') && !/200(\.0+)?%/.test(dashText), dashText.slice(0, 800))
    check('老板首页退款单独红色 -50', !!dashText.match(/退款[\s\S]*?50/), dashText.slice(0, 800))
    check('老板首页退款资金方式现金 100/1 笔', await js(`(() => {
      const el = document.querySelector('.pay-fund-mode'); return !!el && el.innerText.includes('现金') && el.innerText.includes('100') && el.innerText.includes('1 笔');
    })()`), dashText.slice(0, 1200))
    check('老板首页退款资金方式原路返回 50/1 笔', await js(`(() => {
      const el = document.querySelector('.pay-fund-mode'); return !!el && /原路(返回|退回)/.test(el.innerText) && el.innerText.includes('50') && el.innerText.includes('1 笔');
    })()`), dashText.slice(0, 1200))
    check('老板首页净额 50', dashText.includes('净收入') && dashText.includes('50'), dashText.slice(0, 800))
  } else {
    check('全额退款首页资金方式现金 100/1 笔', await js(`(() => {
      const el = document.querySelector('.pay-fund-mode'); return !!el && el.innerText.includes('现金') && el.innerText.includes('100') && el.innerText.includes('1 笔');
    })()`), dashText.slice(0, 1200))
    check('全额退款首页无部分退款/净额区块', await js(`
      !document.querySelector('.pay-refund:not(.pay-fund-mode)') && !document.querySelector('.pay-net')`),
      dashText.slice(0, 1200))
  }

  await navigate('http://127.0.0.1:8081/boss-test/index.html#/pages/boss/sales/sales')
  await waitFor(`!!document.querySelector('.pay-fund-mode')`, 12000)
  await sleep(500)
  const salesText = await js('document.body.innerText')
  fs.writeFileSync(path.join(outDir, `sales-${suffix}.txt`), salesText)
  await screenshot(`sales-${suffix}.png`)
  if (!fullOnly) {
    check('营业明细销售扫码 100', salesText.includes('100') && !/200(\.0+)?%/.test(salesText), salesText.slice(0, 800))
    check('营业明细退款 -50 独立显示', salesText.includes('-¥50.00') || salesText.includes('-50.00'), salesText.slice(0, 800))
    check('营业明细退款资金方式现金 100/1 笔', await js(`(() => {
      const el = document.querySelector('.pay-fund-mode'); return !!el && el.innerText.includes('现金') && el.innerText.includes('100') && el.innerText.includes('1 笔');
    })()`), salesText.slice(0, 1200))
    check('营业明细退款资金方式原路返回 50/1 笔', await js(`(() => {
      const el = document.querySelector('.pay-fund-mode'); return !!el && /原路(返回|退回)/.test(el.innerText) && el.innerText.includes('50') && el.innerText.includes('1 笔');
    })()`), salesText.slice(0, 1200))
    check('营业明细净额 50', salesText.includes('净收入') && salesText.includes('50'), salesText.slice(0, 800))
  } else {
    check('全额退款营业明细资金方式现金 100/1 笔', await js(`(() => {
      const el = document.querySelector('.pay-fund-mode'); return !!el && el.innerText.includes('现金') && el.innerText.includes('100') && el.innerText.includes('1 笔');
    })()`), salesText.slice(0, 1200))
    check('全额退款营业明细无部分退款/净额区块', await js(`
      !document.querySelector('.pay-refund:not(.pay-fund-mode)') && !document.querySelector('.pay-net')`),
      salesText.slice(0, 1200))
  }

  await navigate('http://127.0.0.1:8081/boss-test/index.html#/pages/boss/recon/recon')
  await waitFor(`!!document.querySelector('.fund-mode-card')`, 12000)
  await sleep(500)
  const reconText = await js('document.body.innerText')
  fs.writeFileSync(path.join(outDir, `recon-${suffix}.txt`), reconText)
  await screenshot(`recon-${suffix}.png`)
  if (!fullOnly) {
    check('对账销售渠道扫码 100', reconText.includes('销售额') && reconText.includes('100'), reconText.slice(0, 1000))
    check('对账退款渠道扫码 -50 且 count=1', reconText.includes('-¥50.00') && /退款[\s\S]*?1\s*笔/.test(reconText), reconText.slice(0, 1000))
    check('对账退款资金方式现金 100/1 笔', await js(`(() => {
      const el = document.querySelector('.fund-mode-card'); return !!el && el.innerText.includes('现金') && el.innerText.includes('100.00') && el.innerText.includes('1 笔');
    })()`), reconText.slice(0, 1400))
    check('对账退款资金方式原路返回 50/1 笔', await js(`(() => {
      const el = document.querySelector('.fund-mode-card'); return !!el && /原路(返回|退回)/.test(el.innerText) && el.innerText.includes('50.00') && el.innerText.includes('1 笔');
    })()`), reconText.slice(0, 1400))
    check('对账净额渠道扫码 50', reconText.includes('净收入') && reconText.includes('¥50.00'), reconText.slice(0, 1000))
    check('对账不出现 200% 占比', !/200(\.0+)?%/.test(reconText), reconText.slice(0, 1000))
  } else {
    check('全额退款对账资金方式现金 100/1 笔', await js(`(() => {
      const el = document.querySelector('.fund-mode-card'); return !!el && el.innerText.includes('现金') && el.innerText.includes('100.00') && el.innerText.includes('1 笔');
    })()`), reconText.slice(0, 1400))
    check('全额退款对账无退款渠道/净额行', await js(`
      !document.querySelector('.card:not(.fund-mode-card) .ch-amt') && !document.body.innerText.includes('净收入')`),
      reconText.slice(0, 1400))
    check('全额退款对账不出现 200% 占比', !/200(\.0+)?%/.test(reconText), reconText.slice(0, 1000))
  }

  ws.close()
  proc.kill()
  if (failures.length) {
    console.error('RESULT FAIL', failures.join(' | '))
    process.exit(1)
  }
  console.log('RESULT PASS')
}

main().catch((e) => {
  console.error('FAIL', e)
  try { proc.kill() } catch {}
  process.exit(1)
})
