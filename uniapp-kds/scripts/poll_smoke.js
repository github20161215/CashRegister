// KDS poll 冒烟：请求后端并输出概要
const http = require('http')
const body = JSON.stringify({})
const req = http.request({
  host: '127.0.0.1', port: 8081, path: '/index.php?r=tblgoods/kds-poll', method: 'POST',
  headers: { 'Content-Type': 'application/json', 'Content-Length': body.length, 'X-Kds-Token': '759931c2f322c2ac68adc1d62f572aaf', 'X-Machine-Code': 'KDS-E2E-01' }
}, (res) => {
  let raw = ''
  res.on('data', (c) => { raw += c })
  res.on('end', () => {
    console.log('raw =', raw.slice(0, 300))
    const j = JSON.parse(raw)
    const d = j.data || j
    console.log('counts =', JSON.stringify(d.counts))
    for (const t of d.tickets) {
      console.log([t.id, t.name, 'x' + t.totalQty, t.state, 'T' + t.tableNo, t.spec, t.orderRemark].join(' | '))
    }
    console.log('returns =', d.returns.length)
  })
})
req.on('error', (e) => console.error('ERR', e.message))
req.write(body)
req.end()
