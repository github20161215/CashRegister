/**
 * KDS 业务接口封装
 */
import api from './request.js'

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
  flag(flag, on, ids) { return api.request('tblgoods/kds-flag', { flag, on, items: ids.map((id) => ({ id })) }) },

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
  printerDelete(id) { return api.request('tblgoods/printer-delete', { id }) }
}
