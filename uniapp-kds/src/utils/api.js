/**
 * KDS 业务接口封装
 */
import api from './request.js'
import IdempotencyCore from './idempotency.js'

/**
 * 客户端动作幂等键（C33-01/R-2.6）：端前缀 kds_ + uuid。
 * 后端 kds-flag 强制 clientActionId，同一动作重试必须原样重发（只更新一次 rush、只写一个 rush 事件）。
 * ID 绑定「用户动作」：按 flag/on/ids 载荷指纹分槽，明确响应后清空；网络异常保留复用。
 * 不同勾选/标记同时也各自持键，避免两个在途动作复用一个 ID 后互相触发载荷冲突。
 */
const pendingFlagActionIds = Object.create(null)

function newActionId() {
  const rand = () => Math.random().toString(16).slice(2, 10)
  return 'kds_' + Date.now().toString(16) + '-' + rand() + '-' + rand() + '-' + rand()
}

export default {
  /** 连通探测（免鉴权） */
  ping(host) { return api.ping(host) },

  /** 登录（账号密码 + 设备绑定） */
  login(phone, password) {
    return api.request('tblgoods/kds-login', {
      phone, password, deviceCode: api.deviceCode(), deviceName: ''
    }, { auth: false })
  },

  /** 设备配置 + 档口列表 */
  deviceGet() { return api.request('tblgoods/kds-device-get', {}) },

  /** 本店菜品名（设置页「不合并菜品」选项，脱敏只回名字） */
  goodsNames() { return api.request('tblgoods/kds-goods-names', {}) },

  /** 保存设备配置 */
  deviceSave(patch) { return api.request('tblgoods/kds-device-save', patch) },

  /** 轮询拉单 */
  poll() { return api.request('tblgoods/kds-poll', {}) },

  /** 划菜 stage: prep|cook|serve，items: [{id, qty}] */
  prep(stage, items) { return api.request('tblgoods/kds-prep', { stage, items }) },

  /** 撤销划菜 to: pending_prep|pending_cook|pending_serve */
  revert(to, ids) { return api.request('tblgoods/kds-revert', { to, items: ids.map((id) => ({ id })) }) },

  /** 标记 flag: call|cook|rush|none */
  flag(flag, on, ids) {
    const itemIds = Array.from(new Set((ids || []).map(Number).filter((id) => id > 0)))
      .sort((a, b) => a - b)
    const key = JSON.stringify([flag, on ? 1 : 0, itemIds])
    // 同一载荷动作重试复用同一 ID；不同动作可使用独立键并行，不互相顶键。
    if (!pendingFlagActionIds[key]) pendingFlagActionIds[key] = newActionId()
    const actionId = pendingFlagActionIds[key]
    return api.request('tblgoods/kds-flag', {
      flag, on, items: itemIds.map((id) => ({ id })), clientActionId: actionId
    }).then((res) => {
      delete pendingFlagActionIds[key]   // 明确成功 → 本次动作终结
      return res
    }, (err) => {
      // 幂等键保留条件（C40-03/C41-04，四端统一纯函数 shouldKeepClientActionId）：
      //   保留原 ID 重试：① 网络异常/超时（request 的 fail 分支，networkError=true）；
      //   ② HTTP 5xx（statusCode >= 500，服务端临时故障 → 同 ID 原样重发，C41-02 起可拿到）；
      //   ③ 409 E_ACTION_IN_FLIGHT（并发在途，退避重试原样复用）。
      //   仅「确定不可重试的 4xx 业务错误」（后端 E_* 错误码）清键，
      //   避免同一 ID 反复 400 E_ACTION_CONFLICT 卡死。
      const e = (err && typeof err === 'object') ? err : {}
      if (!IdempotencyCore.shouldKeepClientActionId(e.statusCode, e.code, !!e.networkError)) {
        delete pendingFlagActionIds[key]
      }
      throw err
    })
  },

  /** 退菜通知确认 */
  returnAck(ids) { return api.request('tblgoods/kds-return-ack', { items: ids.map((id) => ({ id })) }) },

  /**
   * 打印划菜单（后端直发网络打印机）
   * @param {Array}  items      [{id, qty?}]  qty 不传 = 打剩余未划数量
   * @param {Object} opts       { stage?, printerId?, copies?, stallRoute?, preview? }
   */
  print(items, opts = {}) {
    return api.request('tblgoods/kds-print', Object.assign({ items }, opts))
  },

  // ============ 档口 / 打印机（复用收银端接口） ============

  /** 档口列表（含绑定打印机 + 可绑定打印机选项） */
  stallList() { return api.request('tblgoods/stall-list', {}) },

  /** 新增/编辑档口：{id?, name, code, printerId, autoPrint} */
  stallSave(patch) { return api.request('tblgoods/stall-save', patch) },

  /** 档口出单打印开关：{id, autoPrint} */
  stallAuto(id, autoPrint) { return api.request('tblgoods/stall-auto', { id, autoPrint }) },

  /** 打印机列表（本店全部，含停用/未绑定地址） */
  printerList() { return api.request('tblgoods/printerslist', {}) },

  /** 保存打印机：{id?, name, type, connection, address, localName, paperSpec, isDefault, enabled} */
  printerSave(patch) { return api.request('tblgoods/printer-save', patch) },

  /** 打印机启用/停用：{id, enabled} */
  printerToggle(id, enabled) { return api.request('tblgoods/printer-toggle', { id, enabled }) },

  /** 设为默认打印机：{id} */
  printerSetDefault(id) { return api.request('tblgoods/printer-set-default', { id }) },

  /** 打印机自检（打测试页）：{id} */
  printerTest(id) { return api.request('tblgoods/printer-test', { id }) },

  /** 打印机连通性检测：{ids?} 不传=全店 */
  printerDetect(ids) { return api.request('tblgoods/printer-detect', { ids: ids || [] }) },

  /** 删除打印机：{id} */
  printerDelete(id) { return api.request('tblgoods/printer-delete', { id }) },

  // ============ KDS 阶段路由 / 打印模板 ============

  /** 打印模板列表 */
  templateList() { return api.request('tblgoods/kds-template-list', {}) },

  /** 保存打印模板：{id?, name, stage, title, subtitle, footer, enabled} */
  templateSave(patch) { return api.request('tblgoods/kds-template-save', patch) },

  /** 删除打印模板：{id} */
  templateDelete(id) { return api.request('tblgoods/kds-template-delete', { id }) }
}
