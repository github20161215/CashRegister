// poll 响应详细检查
const http = require('http')
const body = JSON.stringify({})
const req = http.request({
  host: '127.0.0.1', port: 8081, path: '/index.php?r=tblgoods/kds-poll', method: 'POST',
  headers: { 'Content-Type': 'application/json', 'Content-Length': body.length, 'X-Kds-Token': '25f5ebc2ce5daafa2bb66c8a419a5044', 'X-Machine-Code': 'KDS-E2E-01' }
}, (res) => {
  let raw = ''
  res.on('data', (c) => (raw += c))
  res.on('end', () => {
    console.log('HTTP', res.statusCode)
    try {
      const j = JSON.parse(raw)
      console.log('top-level keys:', Object.keys(j))
      console.log('code:', j.code, 'message:', j.message)
      const d = j.data || j
      console.log('data keys:', Object.keys(d))
      console.log('counts:', JSON.stringify(d.counts))
      console.log('tickets:', (d.tickets || []).length)
      for (const t of (d.tickets || []).slice(0, 8)) {
        console.log(' -', t.id, t.name, 'x' + t.totalQty, t.state, 'T' + t.tableNo, t.orderTime, 'waitMin=' + t.waitMin)
      }
    } catch (e) { console.log('parse fail:', raw.slice(0, 300)) }
  })
})
req.on('error', (e) => console.error('ERR', e.message))
req.write(body)
req.end()
