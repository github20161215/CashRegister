/**
 * API统一出口
 */
import order from './order'
import goods from './goods'
import member from './member'
import table from './table'
import { get, post, put, del, upload } from './request'

// 认证相关
export const auth = {
  // 登录
  login(data) {
    return post('/tblgoods/login', data)
  },
  // 重置密码
  resetPwd(employeeNo, newPwd) {
    return post('/tblgoods/loginresetpwd', { employeeNo, newPwd })
  },
  // 退出登录
  logout() {
    uni.removeStorageSync('token')
    uni.removeStorageSync('user_info')
    return Promise.resolve()
  }
}

// 系统设置
export const system = {
  // 获取设置
  getSettings() {
    return get('/tblgoods/settingslist')
  },
  // 保存设置
  saveSettings(data) {
    return post('/tblgoods/settingssave', data)
  },
  // 全部设置
  getAllSettings() {
    return get('/tblgoods/settingsall')
  }
}

// 报表
export const report = {
  // 营业汇总
  getSummary(range = 'today') {
    return get('/tblgoods/reportsummary', { range })
  }
}

// 打印
export const printer = {
  // 打印机列表
  getList() {
    return get('/tblgoods/printerslist')
  }
}

// 档口
export const stall = {
  // 档口列表
  getList() {
    return get('/tblgoods/stallslist')
  },
  // 更新档口状态
  updateStatus(id, status) {
    return post('/tblgoods/updatestallsstatus', { id, status })
  }
}

// 库存
export const stock = {
  // 库存列表
  getList() {
    return get('/tblgoods/stocklist')
  }
}

// 交接班
export const shift = {
  // 交接班汇总
  getSummary() {
    return get('/tblgoods/shiftsummary')
  }
}

export {
  order,
  goods,
  member,
  table,
  get,
  post,
  put,
  del,
  upload
}

export default {
  auth,
  order,
  goods,
  member,
  table,
  system,
  report,
  printer,
  stall,
  stock,
  shift
}
