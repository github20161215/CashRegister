// 造单脚本：走真实接口链路 KDS登录 → 开台 → 下单 → KDS出票 → 划菜演练
//
// 用法：
//   node scripts/make_order.js              # 自动选空闲桌台（推荐）
//   node scripts/make_order.js --table=50   # 指定桌台 Id
//   node scripts/make_order.js --clean      # 先释放历史占台（进行中订单改作废 + 桌台置空闲）再开台
//   node scripts/make_order.js --list       # 只看桌台状态
//
// 说明：默认自动挑「Status=空闲」的桌台，挑不到会自动清理一个「待清台」桌台来用，
//       因此不会再出现“桌台 C03 当前不是空闲状态”而中断。
const http = require('http')

const HOST = '127.0.0.1'
const PORT = 8081
const DEVICE = 'KDS-DEMO-01'
const OPERATOR = 'GX0001'      // 张店长
const MACHINE = 'A07C-95D8-5FF0-52D5'   // 收银机机器码（桌台类接口要它做店铺隔离）

function post(route, body, headers = {}) {
  return new Promise((resolve, reject) => {
    const data = JSON.stringify(body || {})
    const req = http.request({
      host: HOST, port: PORT, path: '/index.php?r=tblgoods/' + route, method: 'POST',
      headers: Object.assign({
        'Content-Type': 'application/json',
        'Content-Length': Buffer.byteLength(data),
        'X-Machine-Code': MACHINE
      }, headers)
    }, (res) => {
      let raw = ''
      res.on('data', (c) => (raw += c))
      res.on('end', () => {
        try { resolve(JSON.parse(raw)) } catch (e) { reject(new Error('bad json: ' + raw.slice(0, 200))) }
      })
    })
    req.on('error', reject)
    req.write(data)
    req.end()
  })
}

const sleep = (ms) => new Promise((r) => setTimeout(r, ms))

// ---------- 桌台工具（全部走 HTTP 接口，零子进程依赖） ----------
// table-list 返回 {success, data:{areas:[], list:[{id,tableNo,area,state,stateText,orderId,...}]}}
async function listTables() {
  const r = await post('table-list', {})
  if (!r || !r.success || !r.data) return []
  const list = (r.data.list || []).filter((t) => t.enabled !== false)
  return list.map((t) => ({
    Id: t.id,
    TableNo: t.tableNo,
    Area: t.area,
    Status: t.stateText,
    _state: t.state,
    OrderId: t.orderId
  }))
}

function printTables(rows) {
  const by = {}
  rows.forEach((r) => { by[r.Status || '(空)'] = (by[r.Status || '(空)'] || 0) + 1 })
  console.log('  桌台状态分布:', Object.entries(by).map(([k, v]) => `${k}=${v}`).join('  '))
}

// 复位单个桌台为空闲（走 table-clean；订台需先取消预订）
async function freeTable(tableId) {
  const rows = await listTables()
  const t = rows.find((x) => Number(x.Id) === Number(tableId))
  const body = { tableId, operatorNo: OPERATOR, device: 'KDS演示' }
  if (t && t._state === 'reserved') body.cancelReserve = true
  const r = await post('table-clean', body)
  return !!(r && r.success)
}

// 释放脏数据：把「用餐中/待清台」的桌台逐一尝试清台
// 注意：后端 table-clean 只接受「待清台 / 已预订」，对残留的「用餐中」无单桌台会拒绝，
//       这类数据请用 php scripts/kds_reset.php 或后端门店管理页处理。
async function releaseStaleTables() {
  const rows = await listTables()
  const busy = rows.filter((r) => r._state === 'dining' || r._state === 'cleaning')
  let n = 0
  for (const t of busy) {
    if (await freeTable(t.Id)) n++
  }
  console.log(`  复位桌台 ${n} 个（共尝试 ${busy.length} 个）`)
  return n
}

async function pickTable(explicitId) {
  const rows = await listTables()
  printTables(rows)
  if (!rows.length) throw new Error('table-list 无数据，检查后端 table-list 接口')

  if (explicitId) {
    const t = rows.find((r) => Number(r.Id) === Number(explicitId))
    if (!t) throw new Error('找不到桌台 Id=' + explicitId)
    if (t._state === 'idle') return t
    console.log(`  ⚠ 指定桌台 ${t.TableNo}(Id=${t.Id}) 当前为「${t.Status}」→ 尝试清台`)
    const ok = await freeTable(t.Id)
    if (!ok) throw new Error(`桌台 ${t.TableNo} 当前为「${t.Status}」且无法自动清台（需先结账或手工清台）`)
    return Object.assign({}, t, { Status: '空闲', _state: 'idle', OrderId: 0 })
  }

  // 1) 优先直接找空闲
  let t = rows.find((r) => r._state === 'idle')
  if (t) return t

  // 2) 没有空闲 → 依次尝试全部「待清台」，直到腾出一个
  const cleaning = rows.filter((r) => r._state === 'cleaning')
  for (const c of cleaning) {
    console.log(`  无空闲桌台 → 尝试复位「待清台」${c.TableNo}(Id=${c.Id})`)
    if (await freeTable(c.Id)) {
      return Object.assign({}, c, { Status: '空闲', _state: 'idle', OrderId: 0 })
    }
  }

  // 3) 仍然没有 → 整体清理一次
  console.log('  无空闲桌台 → 执行一次整体清台')
  await releaseStaleTables()
  const rows2 = await listTables()
  t = rows2.find((r) => r._state === 'idle')
  if (!t) {
    const dining = rows2.filter((r) => r._state === 'dining').map((r) => r.TableNo).join('/')
    throw new Error(`没有任何可用的空闲桌台。当前「用餐中」桌台：${dining}。请先把其中一单结账（或在门店管理页清台）后再造单。`)
  }
  return t
}

async function main() {
  const argv = process.argv.slice(2)
  const argMap = {}
  argv.forEach((a) => {
    const m = /^--([\w-]+)(?:=(.*))?$/.exec(a)
    if (m) argMap[m[1]] = m[2] === undefined ? true : m[2]
  })

  console.log('===== KDS 造单 + 出票验收 =====\n')

  // ---------- Step 0: 只列桌台 ----------
  if (argMap.list) {
    console.log('[0] 桌台状态')
    const rows = await listTables()
    rows.forEach((r) => console.log(`  Id=${String(r.Id).padStart(3)}  ${String(r.TableNo).padEnd(6)} ${String(r.Area).padEnd(6)} ${String(r.Status).padEnd(6)} OrderId=${r.OrderId}`))
    printTables(rows)
    return
  }

  // ---------- Step 0: 可选整体清台 ----------
  if (argMap.clean) {
    console.log('[0] 清理历史占台')
    await releaseStaleTables()
    console.log('')
  }

  // ---------- Step 1: KDS 设备登录 ----------
  console.log('[1] KDS 设备登录（登录后票才会建）')
  const login = await post('kds-login', {
    phone: '13600005511', password: '123456',
    deviceCode: DEVICE, deviceName: '后厨屏（演示）'
  })
  if (login.code !== 200) { console.log('  登录失败:', login.message); return }
  const token = login.data.token
  const kdsH = { 'X-Kds-Token': token, 'X-Machine-Code': DEVICE }
  console.log('  ✓ 设备:', login.data.device.deviceCode, '| 模式:', login.data.device.modes.join('/'))

  // ---------- Step 2: 自动选台 + 开台 ----------
  console.log('\n[2] 选择空闲桌台')
  const table = await pickTable(argMap.table)
  console.log(`  ✓ 选中 ${table.TableNo}（Id=${table.Id}，${table.Area}）`)

  console.log(`\n[3] 开台 table-open  (${table.TableNo} id=${table.Id})`)
  let open = await post('table-open', { tableId: table.Id, people: 2, operatorNo: OPERATOR, device: 'KDS演示' })
  if (!open.success) {
    console.log('  开台失败:', open.message, '→ 自动清台后重试一次')
    freeTable(table.Id)
    open = await post('table-open', { tableId: table.Id, people: 2, operatorNo: OPERATOR, device: 'KDS演示' })
  }
  console.log('  success =', open.success, '|', open.message)
  if (!open.success) { console.log('  开台仍然失败，中止'); return }
  const orderId = open.data && (open.data.orderId || open.data.Id)
  console.log('  ✓ 订单 Id =', orderId)

  // ---------- Step 4: 下单 ----------
  console.log('\n[4] 下单 table-order-submit  (3 道菜)')
  const items = [
    { productId: 1, qty: 2, spec: '中辣', note: '不要香菜' },
    { productId: 2, qty: 1, spec: '例份' },
    { productId: 4, qty: 3 }
  ]
  const submit = await post('table-order-submit', {
    orderId, items, operatorNo: OPERATOR, device: 'KDS演示'
  })
  console.log('  success =', submit.success, '|', submit.message)

  // ---------- Step 5: KDS 出票 ----------
  console.log('\n[5] KDS 轮询出票 kds-poll')
  await sleep(700)
  const poll = await post('kds-poll', {}, kdsH)
  if (poll.code !== 200) { console.log('  poll 失败:', poll.code, poll.message); return }
  const d = poll.data
  console.log('  计数:', JSON.stringify(d.counts))
  for (const t of d.tickets) {
    console.log('   ·', t.name, '×' + t.totalQty, '| 桌台', t.tableNo, '|', t.state,
      '| 规格', t.spec || '-', '| 备注', t.itemNote || '-', '| 等待', t.waitMin + '分')
  }
  console.log('  ✓ 出票', d.tickets.length, '条')

  // ---------- Step 6: 划菜演练 ----------
  console.log('\n[6] 划菜演练：配菜 → 制作 → 传菜')
  const first = d.tickets.find((t) => t.state === 'pending_prep')
  if (first) {
    for (const stage of ['prep', 'cook', 'serve']) {
      const r = await post('kds-prep', { stage, items: [{ id: first.id, qty: first.totalQty }] }, kdsH)
      console.log(`  ${stage.padEnd(6)} ${first.name} → ${r.message}`)
      await sleep(200)
    }
    const p2 = await post('kds-poll', {}, kdsH)
    const t2 = p2.data.tickets.find((x) => x.id === first.id)
    console.log('  ✓ ' + first.name + ' 终态 =', t2.state, '(应为 done)')
    console.log('  更新后计数:', JSON.stringify(p2.data.counts))
  }

  console.log('\n===== 验收完成 =====')
  console.log(`桌台=${table.TableNo}(Id=${table.Id}) | 订单Id=${orderId} | 设备令牌=${token}`)
  console.log('提示：该单未结账会继续占台；下次直接重跑本脚本会自动换空闲桌台，或用 --clean 清台。')
}

main().catch(async (e) => {
  console.error('FAIL', e.message)
  process.exit(1)
})
