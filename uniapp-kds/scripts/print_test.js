// KDS print endpoint smoke test: login -> poll -> preview -> real print
const BASE = 'http://127.0.0.1:8081/index.php?r='
const DEVICE = 'KDS-DEMO-01'

async function call(path, body, token) {
  const h = { 'Content-Type': 'application/json', 'X-Machine-Code': DEVICE }
  if (token) h['X-Kds-Token'] = token
  const r = await fetch(BASE + path, { method: 'POST', headers: h, body: JSON.stringify(body || {}) })
  return await r.json()
}

;(async () => {
  const login = await call('tblgoods/kds-login', { phone: '13600005511', password: '123456', deviceCode: DEVICE, name: '后厨屏（演示）' })
  const token = login?.data?.token
  if (!token) { console.log('login failed:', JSON.stringify(login)); return }
  console.log('[1] 登录 OK  deviceId=' + login.data.device.id)
  console.log('    printConf:', JSON.stringify(login.data.device.printConf))

  const dg = await call('tblgoods/kds-device-get', {}, token)
  console.log('[2] 可用打印机:', JSON.stringify(dg.data.printers))

  const poll = await call('tblgoods/kds-poll', {}, token)
  const tickets = poll?.data?.tickets || []
  console.log('[3] 出票', tickets.length, '条:', tickets.map(t => `#${t.id} ${t.name}x${t.leftQty}(${t.state})`).join(' | '))

  const prep = tickets.filter(t => t.state === 'pending_prep')
  if (!prep.length) { console.log('无待配菜票行，中止'); return }

  // 4) 预览
  const pv = await call('tblgoods/kds-print', { items: prep.map(t => ({ id: t.id })), stage: 'prep', preview: true }, token)
  console.log('\n[4] 预览 code=' + pv.code + ' ' + pv.message + '  打印机=' + (pv.data?.printer?.name || '-'))
  for (const r of (pv.data?.results || [])) {
    console.log('  +-- ' + r.stallName + ' / 桌台 ' + r.tableNo + ' / ' + r.orderNo)
    for (const line of (r.preview || [])) console.log('  | ' + line)
    console.log('  +----')
  }

  // 5) 真实打印（仅第一张，避免浪费纸）
  const one = prep.slice(0, 1).map(t => ({ id: t.id, qty: 1 }))
  const rp = await call('tblgoods/kds-print', { items: one, stage: 'prep', copies: 1 }, token)
  console.log('\n[5] 真实打印 code=' + rp.code + ' ' + rp.message)
  console.log('    打印机:', JSON.stringify(rp.data?.printer))
  console.log('    结果:', JSON.stringify(rp.data?.results))
})()
