#!/usr/bin/env node
/**
 * 小票模板编辑器 UI 实测 + 九页签截图（2026-11-18）。
 *
 * 真实链路：
 *   Chrome headless ← CDP → tpl.html/tpl.js/tpl.css
 *   mock WebView2 宿主把 loadTpl/tplSave/tplPreview 转发到真实 PHP 后端
 *   （测试库 cashreg_print_planner_test + 独立 shop_code + 设备绑定）
 *
 * 覆盖：
 *   · 九页签切换与截图（含预留类型灰显）；
 *   · 字段开关、字号、对齐、顺序、保存后重载、恢复内置版式；
 *   · 预览请求竞态（旧请求延迟返回不得覆盖新结果）；
 *   · 未保存修改提示；
 *   · 充值单强制全店作用域；预留类型拒绝保存；
 *   · 损坏模板提示、禁止保存、恢复并保存。
 *
 * 运行：node tools/tpl-editor-ui-evidence.mjs
 * 证据：docs/evidence/tpl-editor-20261118/*.png + summary.json
 * 测试数据在 finally 清理。
 */

import { spawn, execFileSync } from 'node:child_process'
import fs from 'node:fs'
import net from 'node:net'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const www = path.join(root, 'CashRegister/wwwroot')
const web = path.join(root, 'backend-interface-yii2.0.55/web')
const evidenceDir = path.join(root, 'docs/evidence/tpl-editor-20261118')
const staticDir = path.join(web, 'tpl-evidence')
const chrome = 'C:/Program Files/Google/Chrome/Application/chrome.exe'
const profile = path.join(evidenceDir, 'chrome-profile')
const dbDsn = process.env.LSF_TPL_TEST_DSN
  || 'mysql:host=127.0.0.1;port=3306;dbname=cashreg_print_planner_test;charset=utf8mb4'
const dbUser = process.env.LSF_TPL_TEST_USER || 'wsluser'
const dbPass = process.env.LSF_TPL_TEST_PASS || 'wsluser'

const suffix = Math.random().toString(16).slice(2, 8).toUpperCase()
const shopCode = 'T-UI-TPL-' + suffix
const machineCode = 'UITPL' + suffix
const testStart = php("echo date('Y-m-d H:i:s');").trim()
const results = []
let pass = 0, fail = 0

function check(name, ok, detail = '') {
  if (ok) { pass++; results.push({ name, ok: true }); console.log('PASS ' + name) }
  else { fail++; results.push({ name, ok: false, detail }); console.log('FAIL ' + name + (detail ? ' — ' + detail : '')) }
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

function php(code) {
  return execFileSync('php', ['-r', code], { cwd: root, encoding: 'utf8' })
}
function dbExec(sql) {
  for (const stmt of sql.split(';').map((x) => x.trim()).filter(Boolean)) {
    const code = `$p=new PDO(${JSON.stringify(dbDsn)},${JSON.stringify(dbUser)},${JSON.stringify(dbPass)},[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);$p->exec(${JSON.stringify(stmt)});echo 'ok';`
    php(code)
  }
}
function killTestChrome() {
  try {
    execFileSync('powershell', ['-NoProfile', '-Command',
      "Get-CimInstance Win32_Process -Filter \"Name='chrome.exe'\" | Where-Object { $_.CommandLine -match 'tpl-editor-20261118|lsf-chrome-test' } | ForEach-Object { Stop-Process -Id $_.ProcessId -Force }"
    ], { stdio: 'ignore' })
  } catch {}
}
function freePort() {
  return new Promise((resolve, reject) => {
    const srv = net.createServer()
    srv.listen(0, '127.0.0.1', () => {
      const port = srv.address().port
      srv.close(() => resolve(port))
    })
    srv.on('error', reject)
  })
}

function setupFixtures() {
  // 设备绑定 + 四类已保存模板；kitchen 使用内置 sections（不写库）
  const layouts = {}
  for (const type of ['settle', 'recharge', 'cancel_refund', 'guest']) {
    const code = `
      require ${JSON.stringify(root + '/backend-interface-yii2.0.55/print/TicketTemplateRegistry.php')};
      echo json_encode(app\\print\\TicketTemplateRegistry::defaultLayout(${JSON.stringify(type)}), JSON_UNESCAPED_UNICODE);`
    layouts[type] = JSON.parse(php(code))
  }
  const stmts = [
    `DELETE FROM tbl_ticket_templates WHERE shop_code='${shopCode}'`,
    `DELETE FROM tbl_device_binds WHERE machine_code='${machineCode}'`,
    `INSERT INTO tbl_device_binds (machine_code,shop_code,terminal_no,bind_code,device_name,bound_at,status,created_at)
       VALUES ('${machineCode}','${shopCode}','01','${Math.floor(Math.random() * 90000000 + 10000000)}','tpl-ui',NOW(),'正常',NOW())`,
  ]
  for (const [type, layout] of Object.entries(layouts)) {
    const json = JSON.stringify(layout).replace(/'/g, "\\'")
    stmts.push(`INSERT INTO tbl_ticket_templates (shop_code,stall_id,ticket_type,name,layout,enabled)
      VALUES ('${shopCode}',0,'${type}','UI ${type}','${json}',1)
      ON DUPLICATE KEY UPDATE name=VALUES(name),layout=VALUES(layout),enabled=1`)
  }
  dbExec(stmts.join(';'))
}
function seedCorruptGuest() {
  dbExec(`INSERT INTO tbl_ticket_templates (shop_code,stall_id,ticket_type,name,layout,enabled)
    VALUES ('${shopCode}',0,'guest','bad-guest','{bad',1)
    ON DUPLICATE KEY UPDATE name=VALUES(name),layout=VALUES(layout),enabled=1`)
}
function cleanupFixtures() {
  try {
    dbExec([
      `DELETE FROM tbl_ticket_templates WHERE shop_code='${shopCode}'`,
      `DELETE FROM tbl_device_binds WHERE machine_code='${machineCode}'`,
      `DELETE FROM tbl_op_logs WHERE action IN ('小票模板','小票模板图片') AND created_at >= '${testStart}'`,
    ].join(';'))
  } catch (e) { console.error('cleanup db:', e.message) }
  try { fs.rmSync(staticDir, { recursive: true, force: true }) } catch {}
  try { fs.rmSync(profile, { recursive: true, force: true }) } catch {}
  try {
    const assets = path.join(web, 'receipt-assets', shopCode)
    if (fs.existsSync(assets)) fs.rmSync(assets, { recursive: true, force: true })
    const rootAssets = path.join(web, 'receipt-assets')
    if (fs.existsSync(rootAssets) && fs.readdirSync(rootAssets).length === 0) fs.rmdirSync(rootAssets)
  } catch {}
}

function prepareStaticHarness() {
  fs.rmSync(staticDir, { recursive: true, force: true })
  fs.mkdirSync(staticDir, { recursive: true })
  for (const f of ['common.css', 'tpl.css', 'i18n.js', 'common.js', 'tpl.js']) {
    fs.copyFileSync(path.join(www, f), path.join(staticDir, f))
  }
  const mock = `<script>
localStorage.setItem('lsf_locale','zh-CN');
localStorage.setItem('shopInfo', JSON.stringify({shopName:'示范门店', address:'广州市天河区示例路 1 号', phone:'020-88886666'}));
window.__confirmCalls = 0;
window.confirm = function(){ window.__confirmCalls++; return true; };
window.alert = function(){};
window.__saveCount = 0;
window.__previewCount = 0;
window.__previewResponses = 0;
window.__delayPreviewByPhone = false;
(function(){
  var listeners = [];
  var map = { loadTpl:'tpl-list', tplSave:'tpl-save', tplPreview:'tpl-preview',
              tplImageUpload:'tpl-image-upload', tplImageDelete:'tpl-image-delete' };
  window.chrome = { webview: {
    postMessage: function(p){
      if (typeof p === 'string') { try { p = JSON.parse(p); } catch(e) { return; } }
      var route = map[p.action];
      if (!route) return;
      if (p.action === 'tplSave') window.__saveCount++;
      if (p.action === 'tplPreview') window.__previewCount++;
      var body = p.data || {};
      var delay = 0;
      if (p.action === 'tplPreview' && window.__delayPreviewByPhone) {
        var fs2 = (body.layout && body.layout.fields) || [];
        for (var i=0;i<fs2.length;i++) if (fs2[i].k === 'memberPhone' && fs2[i].on) { delay = 500; break; }
      }
      setTimeout(function(){
        fetch('/index.php?r=tblgoods/' + route, {
          method:'POST',
          headers:{'Content-Type':'application/json','X-Machine-Code':'${machineCode}','X-Locale':'zh-CN'},
          body: JSON.stringify(body)
        }).then(function(r){ return r.text() })
          .then(function(txt){ return JSON.parse(txt) })
          .then(function(raw){
          var success = raw.success === true || raw.code === 200;
          var respAction = p.action === 'loadTpl' ? 'renderTpl' : (p.action + 'Result');
          var resp = { action: respAction, data: {
            success: success, message: raw.message || '',
            data: raw.data != null ? raw.data : null, errorCode: raw.errorCode || ''
          }};
          if (p.action === 'tplPreview') window.__previewResponses++;
          listeners.slice().forEach(function(fn){ fn({ data: resp }); });
        }).catch(function(e){
          listeners.slice().forEach(function(fn){ fn({ data:{ action:p.action+'Result', data:{success:false,message:String(e)} } }); });
        });
      }, delay);
    },
    addEventListener: function(t, fn){ if (t === 'message') listeners.push(fn); },
    removeEventListener: function(t, fn){ var i = listeners.indexOf(fn); if (i >= 0) listeners.splice(i,1); }
  }};
})();
</script>`
  const html = fs.readFileSync(path.join(www, 'tpl.html'), 'utf8')
    .replace('<script src="i18n.js"></script>', mock + '\n    <script src="i18n.js"></script>')
  fs.writeFileSync(path.join(staticDir, 'tpl-evidence.html'), html)
}

// ---------------- CDP ----------------
let ws, seq = 0
const pending = new Map()
let send
async function connect(port) {
  for (let i = 0; i < 80; i++) {
    try {
      const list = await fetch(`http://127.0.0.1:${port}/json/list`).then((r) => r.json())
      const page = list.find((x) => x.type === 'page')
      if (page) {
        ws = new WebSocket(page.webSocketDebuggerUrl)
        await new Promise((resolve, reject) => { ws.onopen = resolve; ws.onerror = reject })
        ws.onmessage = (ev) => {
          const msg = JSON.parse(ev.data)
          if (msg.method === 'Runtime.exceptionThrown') {
            console.log('CHROME EXCEPTION', JSON.stringify(msg.params.exceptionDetails.exception?.description || msg.params.exceptionDetails.text))
          }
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
async function waitFor(expression, timeout = 15000) {
  const deadline = Date.now() + timeout
  while (Date.now() < deadline) {
    try { if (await js(expression)) return true } catch { /* retry */ }
    await sleep(150)
  }
  return false
}
async function previewStable() {
  return waitFor(`(() => {
    const b = document.querySelector('#previewBox');
    return !!b && !b.textContent.includes('正在生成预览') && b.children.length > 0;
  })()`)
}
async function editorStable() {
  return waitFor(`(() => {
    const l = document.querySelector('#editorList');
    return !!l && (l.querySelectorAll('.field-row,.sec-row').length > 0 || !!l.querySelector('.editor-empty,.editor-invalid'));
  })()`)
}
async function shot(name) {
  const r = await send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: true })
  fs.writeFileSync(path.join(evidenceDir, name), Buffer.from(r.data, 'base64'))
  console.log('SHOT ' + name)
}
const typeOrder = ['settle', 'recharge', 'exchange', 'guest', 'cancel_refund',
  'kitchen', 'takeaway_merchant', 'takeaway_customer', 'takeaway_kitchen']

async function main() {
  killTestChrome()
  fs.mkdirSync(evidenceDir, { recursive: true })
  prepareStaticHarness()
  setupFixtures()

  const phpPort = await freePort()
  const server = spawn('php', ['-S', `127.0.0.1:${phpPort}`, '-t', web], {
    cwd: root,
    env: { ...process.env, DB_DSN: dbDsn, DB_USER: dbUser, DB_PASS: dbPass },
    stdio: 'ignore',
  })
  const cdpPort = await freePort()
  const chromeProc = spawn(chrome, [
    '--headless=new', `--remote-debugging-port=${cdpPort}`, `--user-data-dir=${profile}`,
    '--no-first-run', '--no-default-browser-check', '--disable-gpu', '--hide-scrollbars',
    '--window-size=1440,1000', 'about:blank',
  ], { stdio: 'ignore' })

  try {
    // wait for PHP
    const deadline = Date.now() + 15000
    let ready = false
    while (Date.now() < deadline) {
      try {
        const r = await fetch(`http://127.0.0.1:${phpPort}/index.php?r=tblgoods/ping`, { method: 'POST' })
        if (r.ok) { ready = true; break }
      } catch {}
      await sleep(250)
    }
    if (!ready) throw new Error('PHP test server not ready')

    await connect(cdpPort)
    await send('Page.enable')
    await send('Runtime.enable')
    await send('Network.enable')
    await send('Network.setCacheDisabled', { cacheDisabled: true })
    await send('Emulation.setDeviceMetricsOverride', {
      width: 1440, height: 1000, deviceScaleFactor: 1, mobile: false,
      screenWidth: 1440, screenHeight: 1000,
    })
    await send('Page.navigate', {
      url: `http://127.0.0.1:${phpPort}/tpl-evidence/tpl-evidence.html?t=${Date.now()}`,
    })
    const loaded = await waitFor(`document.querySelectorAll('#typeTabs .type-tab').length === 9`, 15000)
    if (!loaded) {
      console.log('DEBUG url=', await js('location.href'))
      console.log('DEBUG title=', await js('document.title'))
      console.log('DEBUG text=', String(await js('document.body ? document.body.innerText.slice(0,600) : "no body"')))
      console.log('DEBUG err=', String(await js('window.__lastError || ""')))
      console.log('DEBUG panel=', String(await js('(document.querySelector(".panel-title")||{}).textContent || ""')))
      console.log('DEBUG tabs=', await js('document.querySelectorAll("#typeTabs .type-tab").length'))
      console.log('DEBUG sw=', await js('typeof switchType'))
      console.log('DEBUG iswv=', await js('!!(window.chrome && window.chrome.webview && window.chrome.webview.postMessage)'))
      console.log('DEBUG appwv=', await js('window.App && App.isWebView'))
      console.log('DEBUG script=', String(await js('Array.from(document.scripts).map(s=>s.src).join("|")')))

    }
    check('编辑器加载九页签', loaded)
    if (!loaded) throw new Error('editor did not load')

    // ---------- 九页签截图 ----------
    const scopeByType = {}
    for (let i = 0; i < typeOrder.length; i++) {
      const k = typeOrder[i]
      await js(`switchType(${JSON.stringify(k)}); true`)
      await editorStable()
      const meta = await js(`(() => {
        const t = document.querySelector('#typeTabs .type-tab.active');
        const sel = document.querySelector('#scopeSel');
        return { active: t ? t.textContent.trim() : '', disabled: !!(sel && sel.disabled),
                 mode: document.querySelector('#editorList .editor-empty') ? 'empty'
                     : (document.querySelector('#editorList .editor-invalid') ? 'invalid' : 'normal') };
      })()`)
      scopeByType[k] = !!(meta && meta.disabled)
      check(`页签切换：${k}`, !!meta && meta.active.length > 0, JSON.stringify(meta))
      if (meta.mode === 'normal') await previewStable()
      await js('window.scrollTo(0,0); true')
      await shot(`0${i + 1}-tab-${k}.png`)
    }
    check('前台票作用域禁用 / 档口模板仍可用',
      scopeByType.settle && scopeByType.recharge && scopeByType.cancel_refund
      && !scopeByType.guest && !scopeByType.kitchen && scopeByType.exchange,
      JSON.stringify(scopeByType))
    // 充值单全店作用域
    await js(`switchType('recharge'); true`)
    await editorStable(); await previewStable()
    const rechargeScope = await js(`(() => {
      const s = document.querySelector('#scopeSel');
      return { disabled: !!(s && s.disabled), value: s ? s.value : '', tip: (document.querySelector('#scopeTip')||{}).textContent || '' };
    })()`)
    check('充值单强制全店（作用域禁用）',
      rechargeScope.disabled && rechargeScope.value === '0' && /全店/.test(rechargeScope.tip),
      JSON.stringify(rechargeScope))

    // ---------- 字段开关 / 字号 / 对齐 / 顺序 ----------
    await js(`switchType('settle'); true`)
    await editorStable(); await previewStable()
    check('结账单默认预览含手机号码', await js(`document.querySelector('#previewBox').textContent.includes('手机号码')`))

    await js(`(() => {
      const row = document.querySelector('.field-row[data-k="memberPhone"]');
      row.querySelector('.switch input').click(); return true;
    })()`)
    await sleep(300); await previewStable()
    check('字段开关关闭后预览不再输出手机号码',
      await js(`!document.querySelector('#previewBox').textContent.includes('手机号码')`))

    await js(`(() => {
      const row = document.querySelector('.field-row[data-k="memberPhone"]');
      row.querySelector('.switch input').click(); return true;
    })()`)
    await sleep(300); await previewStable()
    check('字段开关重新开启后预览恢复手机号码',
      await js(`document.querySelector('#previewBox').textContent.includes('手机号码')`))

    const sizeOk = await js(`(() => {
      const row = document.querySelector('.field-row[data-k="amountDue"]');
      const sel = row.querySelector('select.size-sel');
      sel.value = 'small'; sel.dispatchEvent(new Event('change', {bubbles:true}));
      return true;
    })()`)
    await sleep(300); await previewStable()
    const smallOk = await js(`(() => {
      const rows = [...document.querySelectorAll('#previewBox .pv-line')];
      return rows.some(r => r.textContent.includes('应付金额') && r.classList.contains('size-small'));
    })()`)
    check('字号 small 生效（预览 class）', sizeOk && smallOk)

    await js(`(() => {
      const row = document.querySelector('.field-row[data-k="amountDue"]');
      const sel = row.querySelector('select.size-sel');
      sel.value = 'large'; sel.dispatchEvent(new Event('change', {bubbles:true}));
      return true;
    })()`)
    await sleep(300); await previewStable()
    check('字号 large 生效（预览 class）', await js(`(() => {
      const rows = [...document.querySelectorAll('#previewBox .pv-line')];
      return rows.some(r => r.textContent.includes('应付金额') && r.classList.contains('size-large'));
    })()`))

    await js(`(() => {
      const row = document.querySelector('.field-row[data-k="amountDue"]');
      const btns = row.querySelectorAll('.seg .seg-btn');
      btns[2].click(); return true;
    })()`)
    await sleep(300); await previewStable()
    check('对齐 right 生效（预览 class）', await js(`(() => {
      const rows = [...document.querySelectorAll('#previewBox .pv-line')];
      return rows.some(r => r.textContent.includes('应付金额') && r.classList.contains('a-r'));
    })()`))

    // footer 移到第一位 → 预览首行应为脚注
    await js(`(() => {
      const row = document.querySelector('.field-row[data-k="footer"]');
      const btn = row.querySelectorAll('.mv-btn')[0];
      const m = /fieldMove\\((\\d+)/.exec(btn.getAttribute('onclick') || '');
      if (!m) return false;
      const n = parseInt(m[1], 10);
      for (let i = 0; i < n; i++) fieldMove(n - i, -1);
      return true;
    })()`)
    await sleep(400); await previewStable()
    const firstRow = await js(`(document.querySelector('#previewBox .pv-line') || {}).textContent || ''`)
    check('字段顺序上移生效（footer 首位）', /谢谢光临/.test(firstRow), firstRow)
    await js('window.scrollTo(0,0); true')
    await shot('10-settle-fields-changed.png')

    // ---------- 保存 / 重载 / 恢复 ----------
    const saveBefore = await js('window.__saveCount')
    await js('saveTpl(); true')
    await waitFor(`window.__saveCount > ${saveBefore}`, 8000)
    await sleep(400); await previewStable()
    const savedFirst = await js(`(document.querySelector('#previewBox .pv-line') || {}).textContent || ''`)
    check('保存后预览仍保持 footer 首位', /谢谢光临/.test(savedFirst), savedFirst)

    await send('Page.reload', { ignoreCache: true }); await sleep(1200)
    await waitFor(`document.readyState === 'complete' && typeof switchType === 'function' && document.querySelectorAll('#typeTabs .type-tab').length === 9`, 15000)
    await editorStable(); await previewStable()
    const reloadFirst = await js(`(document.querySelector('#previewBox .pv-line') || {}).textContent || ''`)
    const reloadAlign = await js(`(() => {
      const rows = [...document.querySelectorAll('#previewBox .pv-line')];
      return rows.some(r => r.textContent.includes('应付金额') && r.classList.contains('a-r'));
    })()`)
    check('保存后重载：顺序/对齐已持久化', /谢谢光临/.test(reloadFirst) && reloadAlign,
      JSON.stringify({ reloadFirst, reloadAlign }))

    const confirmBefore = await js('window.__confirmCalls')
    await js('resetLayout(); true')
    await sleep(400); await previewStable()
    const restoredFirst = await js(`(document.querySelector('#previewBox .pv-line') || {}).textContent || ''`)
    check('恢复内置版式：footer 回到末位且弹出确认',
      !/谢谢光临/.test(restoredFirst) && (await js('window.__confirmCalls')) > confirmBefore,
      restoredFirst)
    await js('saveTpl(); true')
    await sleep(600); await previewStable()

    // ---------- 预览请求竞态 ----------
    await js('window.__delayPreviewByPhone = true; window.__previewResponses = 0; preview(); true')
    await sleep(30)
    await js(`(() => {
      const row = document.querySelector('.field-row[data-k="memberPhone"]');
      row.querySelector('.switch input').click(); return true;
    })()`)
    await sleep(1200)
    const raceText = await js(`document.querySelector('#previewBox').textContent`)
    const raceResponses = await js('window.__previewResponses')
    check('预览竞态：慢的旧响应不覆盖新结果',
      !raceText.includes('手机号码') && raceResponses >= 2,
      JSON.stringify({ hasPhone: raceText.includes('手机号码'), raceResponses }))
    await js('window.__delayPreviewByPhone = false; resetLayout(); true')
    await sleep(400); await previewStable()

    // ---------- 未保存修改提示 / 预留类型 ----------
    await js('window.__confirmCalls = 0; true')
    await js(`(() => {
      const row = document.querySelector('.field-row[data-k="memberPhone"]');
      row.querySelector('.switch input').click(); return true;
    })()`)
    await sleep(200)
    await js(`switchType('recharge'); true`)
    await editorStable(); await previewStable()
    const confirmAfter = await js('window.__confirmCalls')
    const activeTab = await js(`(document.querySelector('#typeTabs .type-tab.active')||{}).textContent||''`)
    check('未保存修改切换类型有提示', confirmAfter > 0 && /充值/.test(activeTab),
      JSON.stringify({ confirmAfter, activeTab }))

    await js(`switchType('exchange'); true`)
    await editorStable()
    const reserved = await js(`(() => ({
      disabled: !!document.querySelector('#scopeSel').disabled,
      empty: !!document.querySelector('#editorList .editor-empty'),
      tip: (document.querySelector('#editorList')||{}).textContent || ''
    }))()`)
    const saveBeforeReserved = await js('window.__saveCount')
    await js('saveTpl(); true')
    await sleep(400)
    const saveAfterReserved = await js('window.__saveCount')
    check('预留类型灰显且拒绝保存',
      reserved.disabled && reserved.empty && saveAfterReserved === saveBeforeReserved,
      JSON.stringify({ reserved, saveBeforeReserved, saveAfterReserved }))

    // ---------- 损坏模板：提示 / 阻止保存 / 恢复 ----------
    seedCorruptGuest()
    await send('Page.reload', { ignoreCache: true }); await sleep(1200)
    await waitFor(`document.readyState === 'complete' && typeof switchType === 'function' && document.querySelectorAll('#typeTabs .type-tab').length === 9`, 15000)
    await js(`switchType('guest'); true`)
    await editorStable()
    const invalid = await js(`(() => ({
      invalid: !!document.querySelector('#editorList .editor-invalid'),
      preview: (document.querySelector('#previewBox')||{}).textContent || ''
    }))()`)
    check('损坏模板：编辑器明确提示并停止预览',
      invalid.invalid && /模板已损坏/.test(invalid.preview), JSON.stringify(invalid))
    await js('window.scrollTo(0,0); true')
    await shot('11-invalid-template.png')
    const saveBeforeInvalid = await js('window.__saveCount')
    await js('saveTpl(); true')
    await sleep(400)
    check('损坏模板：禁止直接保存',
      (await js('window.__saveCount')) === saveBeforeInvalid)

    await js(`document.querySelector('#editorList .editor-invalid .btn-primary').click(); true`)
    await editorStable(); await previewStable()
    check('损坏模板：恢复内置版式后编辑器可用',
      await js(`document.querySelectorAll('#editorList .field-row').length > 0`))
    await js('window.scrollTo(0,0); true')
    await shot('12-restored.png')
    await js('saveTpl(); true')
    await waitFor(`window.__saveCount > ${saveBeforeInvalid}`, 8000)
    await sleep(500)
    await send('Page.reload', { ignoreCache: true }); await sleep(1200)
    await waitFor(`document.readyState === 'complete' && typeof switchType === 'function' && document.querySelectorAll('#typeTabs .type-tab').length === 9`, 15000)
    await js(`switchType('guest'); true`)
    await editorStable()
    check('损坏模板：恢复并保存后列表不再标记损坏',
      await js(`!document.querySelector('#editorList .editor-invalid')`))
  } finally {
    try { await send('Browser.close') } catch {}
    try { if (ws) ws.close() } catch {}
    killTestChrome()
    try { execFileSync('taskkill', ['/F','/T','/PID', String(chromeProc.pid)], { stdio: 'ignore' }) } catch { try { chromeProc.kill() } catch {} }
    try { execFileSync('taskkill', ['/F','/T','/PID', String(server.pid)], { stdio: 'ignore' }) } catch { try { server.kill() } catch {} }
    await sleep(300)
    cleanupFixtures()
    fs.writeFileSync(path.join(evidenceDir, 'summary.json'),
      JSON.stringify({ shopCode, machineCode, pass, fail, results }, null, 2) + '\n')
  }
}

main().then(() => {
  console.log(`\n===== TPL EDITOR UI PASS=${pass} FAIL=${fail} =====`)
  process.exit(fail === 0 ? 0 : 1)
}).catch((e) => {
  console.error('FAIL 未处理异常 —', e.message)
  process.exit(1)
})
