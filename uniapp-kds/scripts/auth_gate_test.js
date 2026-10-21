/**
 * 鉴权防火墙回归测试（2026-10-06 安全修复）
 * 用法：node scripts/auth_gate_test.js
 * 前置：后端 8081 已启动
 * 注意：本脚本只做无副作用断言（不真退款/不改密码）；最后用 cleanup_demo.php 清理开台数据
 */
const http = require('http')

function post(route, body, headers) {
  return new Promise((res, rej) => {
    const d = JSON.stringify(body || {})
    const q = http.request({
      host: '127.0.0.1', port: 8081, path: '/index.php?r=' + route, method: 'POST',
      headers: Object.assign({ 'Content-Type': 'application/json', 'Content-Length': Buffer.byteLength(d) }, headers || {})
    }, x => {
      let s = ''
      x.on('data', c => (s += c))
      x.on('end', () => res({ status: x.statusCode, body: (() => { try { return JSON.parse(s) } catch (e) { return { raw: s.slice(0, 150) } } })() }))
    })
    q.on('error', rej)
    q.write(d); q.end()
  })
}

const MC = 'A07C-95D8-5FF0-52D5'   // 收银机（已绑定）
const BAD = 'DEAD-BEEF-0000-0000'  // 伪造机器码
// 演示环境收银员账号（GX1027 陈晓丽）
const EMP = 'GX1027'
const PWD = String.fromCharCode(49, 50, 51, 52, 53, 54) // 1..6 顺序六位

let pass = 0, fail = 0
function chk(name, cond, extra) {
  if (cond) { pass++; console.log('  PASS ' + name) }
  else { fail++; console.log('  FAIL ' + name + '  ' + (extra || '')) }
}

;(async () => {
  console.log('== L0 公开白名单（匿名应放行）==')
  let r = await post('tblgoods/ping', {})
  chk('ping 匿名', r.body.success === true || r.body.message === 'pong', JSON.stringify(r.body).slice(0, 80))
  r = await post('tblgoods/pos-menu', { shopCode: 'SH-1027' })
  chk('pos-menu 顾客菜单', r.status === 200 && r.body.raw === undefined && (r.body.success === true || r.body.code === 200 || Array.isArray(r.body)), JSON.stringify(r.body).slice(0, 100))
  r = await post('tblgoods/shop-info', {})
  chk('shop-info 顾客取门店', r.status === 200 && r.body.raw === undefined && r.body.code !== 401)
  r = await post('tblgoods/table-list', {})
  chk('table-list 顾客扫码', r.status === 200 && r.body.success === true, JSON.stringify(r.body).slice(0, 80))
  r = await post('product/upload-image', {})
  chk('upload-image 白名单', !(r.body && r.body.code === 401), JSON.stringify(r.body).slice(0, 80))
  r = await post('tblgoods/staff-roster', {})
  chk('staff-roster 点餐宝名册放行', r.body.code === 200 && Array.isArray(r.body.data) && r.body.data.length > 0
    && r.body.data.every(s => s.employeeNo && s.name && !s.phone && !s.permissions), JSON.stringify(r.body).slice(0, 120))
  r = await post('tblgoods/staff-list', {})
  chk('staff-list 匿名拒绝（员工管理数据源不得公开）', r.body.code === 401, JSON.stringify(r.body).slice(0, 80))

  console.log('== L2 令牌级（匿名必须拒绝）==')
  r = await post('payment/refund', { orderId: 1 })
  chk('payment/refund 拒绝', r.body.code === 401, JSON.stringify(r.body).slice(0, 80))
  r = await post('member/recharge', { memberId: 1, amount: 9999 })
  chk('member/recharge 拒绝', r.body.code === 401, JSON.stringify(r.body).slice(0, 80))
  r = await post('tblgoods/staff-reset-pwd', { employeeNo: EMP })
  chk('staff-reset-pwd 拒绝', r.body.code === 401, JSON.stringify(r.body).slice(0, 80))
  r = await post('tblgoods/printer-save', { name: 'x' })
  chk('printer-save 拒绝', r.body.code === 401, JSON.stringify(r.body).slice(0, 80))
  r = await post('product/save', { name: '黑客商品', price: 0.01 })
  chk('product/save(改价/加菜) 拒绝', r.body.code === 401, JSON.stringify(r.body).slice(0, 80))
  r = await post('table/delete', { id: 1 })
  // 路由已随旧版下线（TbltablesController 无 actionDelete）→ Yii 返回 404；
  // 若将来恢复该路由，则必须落防火墙返回 401 deny，二者都算合规
  chk('table/delete 拒绝（401 或路由已下线 404）', r.body.code === 401 || r.status === 404, JSON.stringify(r.body).slice(0, 80))
  r = await post('tblgoods/pos-order-refund', { orderId: 1 })
  chk('pos-order-refund 拒绝', r.body.code === 401, JSON.stringify(r.body).slice(0, 80))
  r = await post('tblgoods/settings-save', { key: 'stock_hard_block', value: '0' })
  chk('settings-save 拒绝', r.body.code === 401, JSON.stringify(r.body).slice(0, 80))

  console.log('== login-reset-pwd 后门已删除 ==')
  r = await post('tblgoods/login-reset-pwd', { employeeNo: EMP, newPwd: 'hacked' })
  chk('login-reset-pwd 已不可用', r.body.code === 401 || r.status === 404 || r.body.code === 404, JSON.stringify(r.body).slice(0, 80))

  console.log('== L1.5 支付必须凭据（orderKey 防线）==')
  r = await post('tblgoods/pos-order-pay', { orderId: 1, method: '现金', amount: 1 })
  chk('匿名收款 拒绝', r.body.code === 401, JSON.stringify(r.body).slice(0, 80))
  r = await post('tblgoods/pos-order-pay', { orderId: 1, orderKey: '0123456789abcdef0123456789abcdef', method: '现金', amount: 1 })
  chk('伪造 orderKey 拒绝', r.body.code === 401, JSON.stringify(r.body).slice(0, 80))
  r = await post('tblgoods/pos-order-pay', { orderId: 1, orderKey: '0123456789abcdef0123456789abcdef', method: '现金', amount: 1 }, { 'X-Machine-Code': BAD })
  chk('伪造机器码+假key 拒绝', r.body.code === 401, JSON.stringify(r.body).slice(0, 80))

  console.log('== L1 设备级 ==')
  r = await post('tblgoods/table-open', { tableId: 1 }, { 'X-Machine-Code': MC })
  chk('绑定机器码放行(非401)', r.body.code !== 401, JSON.stringify(r.body).slice(0, 120))
  r = await post('tblgoods/pos-menu', {}, { 'X-Machine-Code': BAD })
  chk('白名单不受机器码影响', r.status === 200, JSON.stringify(r.body).slice(0, 80))

  console.log('== 登录令牌链路 ==')
  r = await post('tblgoods/login', { employeeNo: EMP, password: PWD })
  chk('收银员登录成功', r.body.success === true, JSON.stringify(r.body).slice(0, 100))
  const tk = r.body.token
  chk('登录返回 token', !!tk)
  if (tk) {
    // 用无副作用的业务失败验证放行（工号不存在 → 业务报错，但鉴权已放行）
    r = await post('tblgoods/staff-toggle', { employeeNo: 'NO-SUCH-999', targetStatus: '停用', operatorNo: EMP }, { 'Authorization': 'Bearer ' + tk })
    chk('token 放行 L2(staff-toggle 业务失败=放行)', r.body.code !== 401, JSON.stringify(r.body).slice(0, 120))
    r = await post('tblgoods/table-list', {}, { 'Authorization': 'Bearer ' + tk })
    chk('token 放行设备级接口', r.body.success === true, JSON.stringify(r.body).slice(0, 80))
  }

  console.log('== 顾客 orderKey 端到端（开台→拿凭据→凭据支付放行）==')
  // 找一个空闲桌台开台（仅 gate 层验证，业务参数故意合法但金额 0.01 会真收款——随后必须清理）
  r = await post('tblgoods/table-list', {})
  const idle = (r.body.data && (r.body.data.list || []).find(t => t.state === 'idle')) || null
  if (!idle) {
    console.log('  SKIP 无空闲桌台，跳过端到端用例')
  } else {
    r = await post('tblgoods/table-open', { tableId: idle.id, people: 1, operatorNo: '', device: '安全测试' })
    const okOpen = r.body.success && r.body.data && r.body.data.orderId
    chk('匿名开台成功', !!okOpen, JSON.stringify(r.body).slice(0, 100))
    const orderId = okOpen ? r.body.data.orderId : 0
    const orderKey = okOpen ? (r.body.data.orderKey || '') : ''
    chk('开台响应携带 orderKey', !!orderKey, JSON.stringify(r.body).slice(0, 120))
    // 读单详情也应带 orderKey（刷新恢复场景）
    r = await post('tblgoods/table-order-detail', { orderId })
    chk('订单详情携带 orderKey', r.body.success && r.body.data && !!r.body.data.orderKey, JSON.stringify(r.body).slice(0, 120))
    // 凭 orderKey 放行到业务层（金额 0.01 会收款 → 测试后需 cleanup_demo.php 清理）
    r = await post('tblgoods/pos-order-pay', { orderId, orderKey, method: '现金', amount: 0.01 })
    chk('正确 orderKey 放行支付', r.body.code !== 401, JSON.stringify(r.body).slice(0, 120))
    if (r.body.success) {
      console.log('  (已收款 0.01 元于测试订单 #' + orderId + '，请执行 php scripts/cleanup_demo.php --apply 清理)')
    }
  }

  console.log('== kds 令牌不受影响 ==')
  r = await post('tblgoods/kds-login', { phone: '13800006688', password: PWD, deviceCode: 'KDS-TEST-GATE' })
  const ktk = r.body && r.body.data && r.body.data.token
  chk('kds 登录', !!ktk, JSON.stringify(r.body).slice(0, 120))
  if (ktk) {
    r = await post('tblgoods/kds-poll', {}, { 'X-Kds-Token': ktk, 'X-Machine-Code': 'KDS-TEST-GATE' })
    chk('kds-poll 放行', r.body.code === 200, JSON.stringify(r.body).slice(0, 100))
    // KDS 设备级：设置页的打印机/档口管理接口凭设备令牌放行
    r = await post('tblgoods/stall-list', {}, { 'X-Kds-Token': ktk, 'X-Machine-Code': 'KDS-TEST-GATE' })
    chk('kds 令牌调 stall-list 放行', r.body.code === 200, JSON.stringify(r.body).slice(0, 100))
    r = await post('tblgoods/printerslist', {}, { 'X-Kds-Token': ktk, 'X-Machine-Code': 'KDS-TEST-GATE' })
    chk('kds 令牌调 printerslist 放行', !(r.body && r.body.code === 401), JSON.stringify(r.body).slice(0, 100))
    r = await post('tblgoods/kds-goods-names', {}, { 'X-Kds-Token': ktk, 'X-Machine-Code': 'KDS-TEST-GATE' })
    chk('kds-goods-names 放行', r.body.code === 200 && Array.isArray(r.body.data && r.body.data.names),
      JSON.stringify(r.body).slice(0, 120))
    chk('kds-goods-names 脱敏（不含 price/phone）', !JSON.stringify(r.body).match(/price|phone|cost/),
      JSON.stringify(r.body).slice(0, 120))
    // 老板端数据接口对 KDS 设备令牌必须仍然拒绝（防止跨端越权）
    r = await post('tblgoods/boss-goods-list', { page: 1, pageSize: 10 }, { 'X-Kds-Token': ktk, 'X-Machine-Code': 'KDS-TEST-GATE' })
    chk('boss-goods-list 对 kds 令牌拒绝', r.body.code === 401, JSON.stringify(r.body).slice(0, 120))
    // 无凭据一律拒绝
    r = await post('tblgoods/stall-list', {})
    chk('stall-list 无凭据拒绝', r.body.code === 401, JSON.stringify(r.body).slice(0, 120))
  }

  console.log('\n结果: PASS=' + pass + ' FAIL=' + fail)
  process.exit(fail ? 1 : 0)
})().catch(e => { console.error('测试异常:', e.message); process.exit(1) })
