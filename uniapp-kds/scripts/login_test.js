// kds-login 接口手工验证
const http = require('http')
const body = JSON.stringify({ phone: '13600005511', password: '123456', deviceCode: 'KDS-E2E-01', deviceName: 'E2E后厨屏' })
const req = http.request({
  host: '127.0.0.1', port: 8081, path: '/index.php?r=tblgoods/kds-login', method: 'POST',
  headers: { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(body), 'X-Machine-Code': 'KDS-E2E-01' }
}, (res) => {
  let raw = ''
  res.on('data', (c) => (raw += c))
  res.on('end', () => console.log(res.statusCode, raw.slice(0, 400)))
})
req.on('error', (e) => console.error('ERR', e.message))
req.write(body)
req.end()
