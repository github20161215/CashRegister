/**
 * 四端共用幂等键核心判定的统一测试向量（C41-04）。
 *
 * 无第三方依赖，直接用 node 运行：node tools/idempotency-core-tests.js
 *
 * 四层校验：
 *   1) 保留 / 清除判定矩阵（shouldKeepClientActionId，四端统一口径）；
 *   2) 收银端槽管理乱序回执模拟（C41-01：下单与催菜响应乱序不清错槽）；
 *   3) KDS 键生命周期模拟（C41-02：5xx 带 E_* body 保留、400 E_* 清、网络异常保留）；
 *   4) 四端副本与源文件字节一致（防止各自改副本造成口径分叉）。
 */
'use strict'

const fs = require('fs')
const path = require('path')

const ROOT = path.resolve(__dirname, '..')
const CORE = require(path.join(ROOT, 'shared', 'idempotency-core.js'))
// 收银端副本可直接 require（非 ESM），行为必须与源一致
const POS_CORE = require(path.join(ROOT, 'CashRegister', 'wwwroot', 'js', 'idempotency.js'))

let PASS = 0
let FAIL = 0

function eq(name, actual, expected) {
  const a = JSON.stringify(actual)
  const e = JSON.stringify(expected)
  if (a === e) {
    PASS++
    console.log('  PASS  ' + name)
  } else {
    FAIL++
    console.log('  FAIL  ' + name + '\n        期望: ' + e + '\n        实际: ' + a)
  }
}

const IN_FLIGHT = 'E_ACTION_IN_FLIGHT'
const CONFLICT = 'E_ACTION_CONFLICT'

/* ---------------- 1) 保留 / 清除判定矩阵 ---------------- */

console.log('== 判定矩阵：保留（原 ID 原样重试）==')
eq('网络异常保留（无论状态码/错误码）', CORE.shouldKeepClientActionId(0, CONFLICT, true), true)
eq('网络异常保留（无状态无码）', CORE.shouldKeepClientActionId(0, '', true), true)
eq('HTTP 500 保留', CORE.shouldKeepClientActionId(500, '', false), true)
eq('HTTP 502 保留（即使带业务错误码）', CORE.shouldKeepClientActionId(502, CONFLICT, false), true)
eq('HTTP 503 带 E_* body 仍保留（C41-02 回归）', CORE.shouldKeepClientActionId(503, 'E_DB_DOWN', false), true)
eq('409 E_ACTION_IN_FLIGHT 保留', CORE.shouldKeepClientActionId(409, IN_FLIGHT, false), true)

console.log('== 判定矩阵：清除（本次动作终结）==')
eq('明确成功语义由调用方处理，函数只答保留与否', CORE.shouldKeepClientActionId(200, '', false), false)
eq('HTTP 400 E_ACTION_CONFLICT 清除', CORE.shouldKeepClientActionId(400, CONFLICT, false), false)
eq('HTTP 400 E_CROSS_ORDER_RUSH 清除', CORE.shouldKeepClientActionId(400, 'E_CROSS_ORDER_RUSH', false), false)
eq('HTTP 404 清除', CORE.shouldKeepClientActionId(404, '', false), false)
eq('无状态无码（未确认但非网络异常标记）清除', CORE.shouldKeepClientActionId(0, '', false), false)

console.log('== 判定矩阵：边界 ==')
eq('status 为字符串 "500" 也按数值判定', CORE.shouldKeepClientActionId('500', '', false), true)
eq('status 为字符串 "400" 清除', CORE.shouldKeepClientActionId('400', CONFLICT, false), false)
eq('code 大小写敏感（小写不算在途）', CORE.shouldKeepClientActionId(409, 'e_action_in_flight', false), false)

/* ---------------- 2) 收银端乱序回执模拟（C41-01） ---------------- */

console.log('== 收银端：乱序回执模拟（codex C41-01 场景）==')
{
  const slots = CORE.createPendingActionSlots(['order', 'rush'])
  // 催菜先发起（在途），下单随后发起（在途）——两槽各持一键
  const rushId = slots.take('rush', () => 'pos_RUSH_1')
  const orderId = slots.take('order', () => 'pos_ORDER_1')
  eq('两槽各持一键', [slots.peek('order'), slots.peek('rush')], ['pos_ORDER_1', 'pos_RUSH_1'])

  // 下单响应先到（成功）。旧实现按全局 lastAction==='kdsFlag' 会清 rush 槽——错误；
  // 新实现按回执自带 actionKind='order' 只清 order 槽
  slots.resolve('order', { success: true, httpStatus: 200, code: '', networkError: false })
  eq('下单成功只清 order 槽', [slots.peek('order'), slots.peek('rush')], ['', 'pos_RUSH_1'])

  // 随后催菜网络异常回执到达：保留 rush 键，重试原样复用同一 ID
  slots.resolve('rush', { success: false, httpStatus: 0, code: '', networkError: true })
  eq('催菜网络异常保留 rush 键', slots.peek('rush'), 'pos_RUSH_1')
  eq('催菜重试复用同一 ID（take 不换新）', slots.take('rush', () => 'pos_RUSH_NEW'), 'pos_RUSH_1')

  // 催菜重试又遇 5xx：仍保留
  slots.resolve('rush', { success: false, httpStatus: 502, code: '', networkError: false })
  eq('催菜 5xx 保留 rush 键', slots.peek('rush'), 'pos_RUSH_1')

  // 催菜重试最终 400 业务错误：终结换新
  slots.resolve('rush', { success: false, httpStatus: 400, code: CONFLICT, networkError: false })
  eq('催菜 400 E_ACTION_CONFLICT 清键', slots.peek('rush'), '')
  eq('清键后 take 生成新 ID', slots.take('rush', () => 'pos_RUSH_2'), 'pos_RUSH_2')
}

console.log('== 收银端：反向乱序（催菜响应先到，下单在途不受影响）==')
{
  const slots = CORE.createPendingActionSlots(['order', 'rush'])
  const rushId = slots.take('rush', () => 'pos_RUSH_A')
  const orderId = slots.take('order', () => 'pos_ORDER_A')
  eq('发起顺序 rush→order', [rushId, orderId], ['pos_RUSH_A', 'pos_ORDER_A'])

  // 催菜响应先到（成功）：只清 rush
  slots.resolve('rush', { success: true, httpStatus: 200, code: '', networkError: false })
  eq('催菜成功只清 rush 槽', [slots.peek('order'), slots.peek('rush')], ['pos_ORDER_A', ''])

  // 下单回执网络异常：order 键保留，重试复用
  slots.resolve('order', { success: false, httpStatus: 0, code: '', networkError: true })
  eq('下单网络异常保留 order 键', slots.peek('order'), 'pos_ORDER_A')
  eq('下单重试复用同一 ID', slots.take('order', () => 'pos_ORDER_B'), 'pos_ORDER_A')
}

console.log('== 收银端：撤单 cancel 槽闭环（C50-01）==')
{
  const slots = CORE.createPendingActionSlots(['order', 'rush', 'cancel'])
  const cancelId = slots.take('cancel', () => 'pos_CANCEL_1')
  eq('撤单槽生成独立 ID', cancelId, 'pos_CANCEL_1')
  // 成功回执：清 cancel 槽
  slots.resolve('cancel', { success: true, httpStatus: 200, code: '', networkError: false })
  eq('撤单成功清 cancel 槽', slots.peek('cancel'), '')
  // 下一次撤单换新 ID
  eq('撤单成功后新动作换新 ID', slots.take('cancel', () => 'pos_CANCEL_2'), 'pos_CANCEL_2')
  // 网络异常：保留，重试复用
  slots.resolve('cancel', { success: false, httpStatus: 0, code: '', networkError: true })
  eq('撤单网络异常保留 cancel 槽', slots.peek('cancel'), 'pos_CANCEL_2')
  eq('撤单网络重试复用同一 ID', slots.take('cancel', () => 'pos_CANCEL_NEW'), 'pos_CANCEL_2')
  // 明确 4xx：清槽
  slots.resolve('cancel', { success: false, httpStatus: 400, code: 'E_ORDER_STATUS', networkError: false })
  eq('撤单明确 4xx 失败清 cancel 槽', slots.peek('cancel'), '')
  // 不影响 order/rush 槽
  slots.take('order', () => 'pos_ORDER_C'); slots.take('rush', () => 'pos_RUSH_C')
  slots.resolve('cancel', { success: true, httpStatus: 200, code: '', networkError: false })
  eq('撤单清槽不影响其他动作槽', [slots.peek('order'), slots.peek('rush')], ['pos_ORDER_C', 'pos_RUSH_C'])
}

console.log('== 收银端：409 在途并发（E_ACTION_IN_FLIGHT 保留）==')
{
  const slots = CORE.createPendingActionSlots(['order', 'rush'])
  slots.take('rush', () => 'pos_RUSH_X')
  slots.resolve('rush', { success: false, httpStatus: 409, code: IN_FLIGHT, networkError: false })
  eq('409 E_ACTION_IN_FLIGHT 保留 rush 键', slots.peek('rush'), 'pos_RUSH_X')
  // 防御：回执槽名未知时一律不动槽
  slots.resolve('unknown', { success: true, httpStatus: 200, code: '', networkError: false })
  eq('未知槽名回执不影响任何槽', slots.peek('rush'), 'pos_RUSH_X')
}

/* ---------------- 3) KDS 键生命周期模拟（C41-02） ---------------- */

console.log('== KDS：催菜幂等键生命周期（request.js reject 透传 statusCode 后）==')
{
  // 模拟 api.js flag() 的 error 分支语义：shouldKeep 决定是否清 pendingFlagActionId
  function onError(pending, err) {
    const e = (err && typeof err === 'object') ? err : {}
    return CORE.shouldKeepClientActionId(e.statusCode, e.code, !!e.networkError) ? pending : ''
  }
  let pending = 'kds_FLAG_1'

  // C41-02 关键场景：5xx 带 E_* body。旧 request.js reject(body) 不带 statusCode，
  // 旧判定会把「字符串 E_* 业务码」误判成可清键 → 现在必须保留
  pending = onError(pending, { code: 'E_DB_DOWN', message: '内部错误', statusCode: 500 })
  eq('500 带 E_* body 保留键（C41-02 回归）', pending, 'kds_FLAG_1')

  // 502 非 JSON 响应（bad response Error 带 statusCode）
  pending = onError(pending, { message: 'bad response', statusCode: 502 })
  eq('502 非 JSON 保留键', pending, 'kds_FLAG_1')

  // 409 E_ACTION_IN_FLIGHT：保留退避重试
  pending = onError(pending, { code: IN_FLIGHT, statusCode: 409 })
  eq('409 E_ACTION_IN_FLIGHT 保留键', pending, 'kds_FLAG_1')

  // 网络异常 / 超时（fail 分支 networkError=true）
  pending = onError(pending, { errMsg: 'request:fail timeout', networkError: true, statusCode: 0 })
  eq('网络超时保留键', pending, 'kds_FLAG_1')

  // 400 E_CROSS_ORDER_RUSH：确定不可重试的 4xx 业务错误 → 清键
  pending = onError(pending, { code: 'E_CROSS_ORDER_RUSH', statusCode: 400 })
  eq('400 E_CROSS_ORDER_RUSH 清键', pending, '')

  // 400 后下一次动作换新 ID
  pending = 'kds_FLAG_2'
  pending = onError(pending, { code: CONFLICT, statusCode: 400 })
  eq('400 E_ACTION_CONFLICT 清键（防卡死）', pending, '')
}

/* ---------------- 4) 混合催菜分区（M5 R-9.1/R-9.3） ---------------- */

console.log('== 混合催菜：全有票 / 全无票 / 混合 ==')
{
  eq('全有票只进入 kds 分区', CORE.partitionRushSelection([
    { id: 11, ticketId: 101 }, { lineId: 12, ticketId: 102 }
  ]), {
    withTicket: [{ lineId: 11, ticketId: 101 }, { lineId: 12, ticketId: 102 }],
    withoutTicket: []
  })

  eq('全无票只进入 print-event 分区', CORE.partitionRushSelection([
    { id: 21, ticketId: 0 }, { lineId: 22 }
  ]), {
    withTicket: [],
    withoutTicket: [{ lineId: 21, ticketId: 0 }, { lineId: 22, ticketId: 0 }]
  })

  eq('混合选择按 ticketId 严格互斥分区', CORE.partitionRushSelection([
    { id: 31, ticketId: 301 }, { id: 32 }, { id: 33, ticketId: 303 }, { id: 34, ticketId: 0 }
  ]), {
    withTicket: [{ lineId: 31, ticketId: 301 }, { lineId: 33, ticketId: 303 }],
    withoutTicket: [{ lineId: 32, ticketId: 0 }, { lineId: 34, ticketId: 0 }]
  })

  const dedup = CORE.partitionRushSelection([
    { id: 41, ticketId: 401 }, { id: 41, ticketId: 401 }, { id: 42 }, { id: 42 }
  ])
  eq('同一 lineId 不会重复或同时进入两分区', dedup, {
    withTicket: [{ lineId: 41, ticketId: 401 }],
    withoutTicket: [{ lineId: 42, ticketId: 0 }]
  })
}

/* ---------------- 5) 四端副本与源文件字节一致 ---------------- */

console.log('== 四端副本一致性 ==')
{
  const src = fs.readFileSync(path.join(ROOT, 'shared', 'idempotency-core.js'))
  const esmWrapper = '\n// ---- ESM wrapper（由 tools/sync-idempotency-core.js 生成，请勿手改）----\nexport default IdempotencyCore\n'
  const copies = [
    ['收银端POS', path.join(ROOT, 'CashRegister', 'wwwroot', 'js', 'idempotency.js'), Buffer.from(src)],
    ['顾客H5', path.join(ROOT, 'uniapp-h5', 'src', 'common', 'idempotency.js'), Buffer.from(src + esmWrapper)],
    ['点餐宝', path.join(ROOT, 'uniapp-waiter', 'src', 'common', 'idempotency.js'), Buffer.from(src + esmWrapper)],
    ['厨显KDS', path.join(ROOT, 'uniapp-kds', 'src', 'utils', 'idempotency.js'), Buffer.from(src + esmWrapper)]
  ]
  copies.forEach(([label, file, want]) => {
    if (!fs.existsSync(file)) {
      FAIL++
      console.log('  FAIL  ' + label + ' 缺少副本: ' + file)
      return
    }
    eq(label + ' 副本与源文件一致', fs.readFileSync(file).equals(want), true)
  })
}

console.log('== 收银端副本行为与源文件一致 ==')
{
  const cases = [
    [500, '', false], [400, CONFLICT, false], [409, IN_FLIGHT, false],
    [0, '', true], [503, 'E_X', false], [200, '', false]
  ]
  cases.forEach((c, i) => {
    eq('case ' + (i + 1) + ' 两份实现结果一致',
      [CORE.shouldKeepClientActionId(...c), POS_CORE.shouldKeepClientActionId(...c)],
      [CORE.shouldKeepClientActionId(...c), CORE.shouldKeepClientActionId(...c)])
  })
}

/* ---------------- 6) M5 客户端接线静态门禁 ---------------- */

console.log('== M5 客户端接线：载荷变化换 ID / 混合催菜分域 ==')
{
  const diancan = fs.readFileSync(path.join(ROOT, 'CashRegister', 'wwwroot', 'diancan.js'), 'utf8')
  const h5 = fs.readFileSync(path.join(ROOT, 'uniapp-h5', 'src', 'pages', 'h5', 'settlement', 'settlement.vue'), 'utf8')
  const waiter = fs.readFileSync(path.join(ROOT, 'uniapp-waiter', 'src', 'pages', 'waiter', 'order-confirm', 'order-confirm.vue'), 'utf8')
  const kds = fs.readFileSync(path.join(ROOT, 'uniapp-kds', 'src', 'utils', 'api.js'), 'utf8')

  eq('收银端购物车载荷变化清 order 槽', diancan.includes('orderFingerprint') && diancan.includes("slots.clear('order')"), true)
  eq('收银端混合催菜使用共用分区函数', diancan.includes('partitionRushSelection(list)'), true)
  eq('收银端 print-event 使用基础 ID + #evt', diancan.includes("requestId: baseId + '#evt'"), true)
  eq('收银端两分区动作回执分开处理', diancan.includes("'rush-kds'") && diancan.includes("'rush-event'"), true)
  const form1 = fs.readFileSync(path.join(ROOT, 'CashRegister', 'Form1.cs'), 'utf8')
  const api = fs.readFileSync(path.join(ROOT, 'CashRegister', 'ApiClient.cs'), 'utf8')
  eq('撤单回执携带 cancel 槽', diancan.includes("d.actionKind === 'cancel'") && form1.includes('actionKind: "cancel"'), true)
  eq('撤单走原始回执保留 HTTP 状态', api.includes('TableOrderCancelRawAsync') && form1.includes('TableOrderCancelRawAsync'), true)
  eq('H5 载荷变化会清 submitActionId', h5.includes('submitFingerprint') && h5.includes('JSON.stringify(payload)'), true)
  eq('点餐宝载荷变化会清 submitActionId', waiter.includes('submitFingerprint') && waiter.includes('JSON.stringify(payload)'), true)
  eq('KDS 不同动作使用独立在途键（不互相顶键）', kds.includes('pendingFlagActionIds') && kds.includes('JSON.stringify([flag'), true)
}

console.log('\n=== 幂等核心测试 PASS=' + PASS + ' FAIL=' + FAIL + ' ===')
process.exit(FAIL > 0 ? 1 : 0)
