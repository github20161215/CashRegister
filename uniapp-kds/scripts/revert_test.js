// 手工验证 done 票 revert 到 pending_serve
const http = require('http')

function call(route, body, token) {
  return new Promise((resolve, reject) => {
    const data = JSON.stringify(body)
    const req = http.request({
      host: '127.0.0.1', port: 8081, path: '/index.php?r=tblgoods/' + route, method: 'POST',
      headers: { 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(data), 'X-Kds-Token': token, 'X-Machine-Code': 'KDS-E2E-01' }
    }, (res) => {
      let raw = ''
      res.on('data', (c) => (raw += c))
      res.on('end', () => { try { resolve(JSON.parse(raw)) } catch (e) { reject(new Error(raw.slice(0, 200))) } })
    })
    req.on('error', reject)
    req.write(data)
    req.end()
  })
}

async function main() {
  // 先登录拿新 token（旧 token 可能过期）
  const login = await call('kds-login', { phone: '13600005511', password: '123456', deviceCode: 'KDS-E2E-01', deviceName: '' }, '')
  const token = login.data.token
  console.log('login ok')

  const poll1 = await call('kds-poll', {}, token)
  const t = (poll1.data.tickets || []).find((x) => x.name === '凉拌木耳')
  console.log('before:', t ? `id=${t.id} state=${t.state} done=${t.doneQty}/${t.totalQty} lastStage=${t.lastStage}` : 'NOT FOUND')

  const r = await call('kds-revert', { to: 'pending_serve', items: [{ id: t.id }] }, token)
  console.log('revert:', JSON.stringify(r))

  const poll2 = await call('kds-poll', {}, token)
  const t2 = (poll2.data.tickets || []).find((x) => x.id === t.id)
  console.log('after:', t2 ? `state=${t2.state} done=${t2.doneQty}/${t2.totalQty}` : 'NOT FOUND')
}
main().catch((e) => { console.error('FAIL', e.message); process.exit(1) })
