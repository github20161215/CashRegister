// KDS 划菜/撤销/标记 冒烟：多步状态机验证
const http = require('http')
const TOKEN = '759931c2f322c2ac68adc1d62f572aaf'
const DEV = 'KDS-E2E-01'

function call(route, body) {
  return new Promise((resolve, reject) => {
    const data = JSON.stringify(body || {})
    const req = http.request({
      host: '127.0.0.1', port: 8081, path: '/index.php?r=tblgoods/' + route, method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Content-Length': data.length, 'X-Kds-Token': TOKEN, 'X-Machine-Code': DEV }
    }, (res) => {
      let raw = ''
      res.on('data', (c) => { raw += c })
      res.on('end', () => { try { resolve(JSON.parse(raw)) } catch (e) { reject(new Error(raw.slice(0, 200))) } })
    })
    req.on('error', reject)
    req.write(data)
    req.end()
  })
}

async function pollState(id) {
  const r = await call('kds-poll', {})
  const t = (r.data.tickets || []).find((x) => x.id === id)
  return t ? `${t.name} state=${t.state} done=${t.doneQty}/${t.totalQty}` : 'NOT FOUND'
}

async function main() {
  // 票 2 宫保鸡丁 x2
  console.log('A0:', await pollState(2))
  let r = await call('kds-prep', { stage: 'prep', items: [{ id: 2, qty: 1 }] })
  console.log('A1 prep划1份:', r.message, '→', await pollState(2))
  r = await call('kds-prep', { stage: 'prep', items: [{ id: 2, qty: 1 }] })
  console.log('A2 prep再划1份:', r.message, '→', await pollState(2), '(应 pending_cook)')
  r = await call('kds-prep', { stage: 'cook', items: [{ id: 2, qty: 2 }] })
  console.log('A3 cook划2份:', r.message, '→', await pollState(2), '(应 pending_serve)')
  r = await call('kds-prep', { stage: 'serve', items: [{ id: 2, qty: 2 }] })
  console.log('A4 serve划2份:', r.message, '→', await pollState(2), '(应 done)')

  // 撤销：done → pending_prep
  r = await call('kds-revert', { to: 'pending_prep', items: [{ id: 2 }] })
  console.log('A5 撤销到待配菜:', r.message, '→', await pollState(2))

  // 等叫/起菜/催菜标记
  r = await call('kds-flag', { flag: 'call', on: 1, items: [{ id: 3 }] })
  console.log('B1 等叫:', r.message, '→', await pollState(3))
  r = await call('kds-flag', { flag: 'rush', on: 1, items: [{ id: 3 }] })
  console.log('B2 催菜:', r.message, '→', await pollState(3))
  r = await call('kds-flag', { flag: 'none', on: 0, items: [{ id: 3 }] })
  console.log('B3 清标记:', r.message, '→', await pollState(3))
}
main().catch((e) => { console.error('FAIL', e.message); process.exit(1) })
